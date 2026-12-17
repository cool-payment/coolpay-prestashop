<?php

declare(strict_types=1);

namespace CoolPay\PrestaShop\Tests\Support;

use CoolPay\PrestaShop\CheckoutSession;
use CoolPay\PrestaShop\OrderSnapshot;
use CoolPay\PrestaShop\OrderStore;
use CoolPay\PrestaShop\OrderUnavailableException;
use CoolPay\PrestaShop\PaymentEvent;

/**
 * In-memory OrderStore that behaves like the PrestaShop one: an order row with a state, a paid
 * reference claimed atomically, notes, and a (reference, status) event log.
 */
final class FakeOrderStore implements OrderStore
{
    /** @var array<int, array{merchant_ref: string, state: string, amount: ?int, paid_reference: ?string, hold_reference: ?string, currency: string, deleted: bool}> */
    public $orders = [];

    /** @var array<int, list<CheckoutSession>> */
    public $sessions = [];

    /** @var array<int, array{id: string, token: string, attempt: int}> the current session of each order */
    public $current = [];

    /** @var callable|null runs at the start of snapshot(), to simulate a concurrent request */
    public $beforeSnapshot;

    /** @var array<int, list<string>> */
    public $notes = [];

    /** @var array<string, array{order_id: int, action: string, reason: string}> */
    public $events = [];

    /** @var list<string> */
    public $calls = [];

    /** @var bool */
    public $lockAvailable = true;

    /** @var int */
    public $locks = 0;

    /** @var callable|null runs inside markPaid() before the claim, to simulate a concurrent request */
    public $beforeClaim;

    /** @var array<int, array<int, string>> the other orders of an order's group (id => state), like a split cart */
    public $siblings = [];

    /**
     * @var int|null the order whose state change fails once, after the payment was claimed (a database fault, or
     *               another module failing in PrestaShop's paid state change)
     */
    public $failStateChangeOf;

    /** @var list<int> every move of an order into the paid state (PrestaShop adds a payment row for each one) */
    public $paidTransitions = [];

    public function addOrder(int $orderId, string $merchantRef, ?int $amount, string $state = OrderSnapshot::STATE_AWAITING, string $currency = 'IDR'): void
    {
        $this->orders[$orderId] = [
            'merchant_ref' => $merchantRef,
            'state' => $state,
            'amount' => $amount,
            'paid_reference' => null,
            'hold_reference' => null,
            'currency' => $currency,
            'deleted' => false,
        ];
    }

    public function addSession(int $orderId, CheckoutSession $session): void
    {
        foreach ($this->sessions[$orderId] ?? [] as $known) {
            if ($known->id === $session->id) {
                return;
            }
        }
        $this->sessions[$orderId][] = $session;
    }

    public function storeSession(int $orderId, CheckoutSession $session, string $token): void
    {
        $this->addSession($orderId, $session);
        if (!isset($this->current[$orderId]) || $this->current[$orderId]['attempt'] <= $session->attempt) {
            $this->current[$orderId] = ['id' => $session->id, 'token' => $token, 'attempt' => $session->attempt];
        }
        $this->calls[] = 'storeSession:' . $session->id;
    }

    public function currentSessionId(int $orderId): ?string
    {
        return $this->current[$orderId]['id'] ?? null;
    }

    public function hasEventStatus(int $orderId, string $status): bool
    {
        foreach (array_keys($this->events) as $key) {
            [$id, , $recorded] = explode('|', $key);
            if ((int) $id === $orderId && $recorded === $status) {
                return true;
            }
        }

        return false;
    }

    public function findOrderId(string $merchantRef): ?int
    {
        foreach ($this->orders as $id => $order) {
            if ($order['merchant_ref'] === $merchantRef) {
                return $id;
            }
        }

        return null;
    }

    public function lock(int $orderId): bool
    {
        if (!$this->lockAvailable) {
            return false;
        }
        ++$this->locks;

        return true;
    }

    public function unlock(int $orderId): void
    {
        --$this->locks;
    }

    public function snapshot(int $orderId): OrderSnapshot
    {
        if ($this->beforeSnapshot !== null) {
            ($this->beforeSnapshot)($this);
        }
        $order = $this->orders[$orderId];
        if ($order['deleted']) {
            throw new OrderUnavailableException('the order no longer exists.');
        }

        $groupAwaiting = in_array(OrderSnapshot::STATE_AWAITING, $this->siblings[$orderId] ?? [], true);

        return new OrderSnapshot($orderId, $order['merchant_ref'], $order['state'], $order['amount'], $order['paid_reference'], $order['currency'], $groupAwaiting);
    }

    public function sessions(int $orderId): array
    {
        return $this->sessions[$orderId] ?? [];
    }

    public function setSessionStatus(int $orderId, string $sessionId, string $status): void
    {
        foreach ($this->sessions[$orderId] ?? [] as $session) {
            // Like the repository: expired is written only over open, never over completed.
            if ($session->id === $sessionId && ($status !== CheckoutSession::EXPIRED || $session->status === CheckoutSession::OPEN)) {
                $session->status = $status;
            }
        }
        $this->calls[] = 'session:' . $sessionId . ':' . $status;
    }

    public function isProcessed(int $orderId, string $reference, string $status): bool
    {
        return isset($this->events[$orderId . '|' . $reference . '|' . $status]);
    }

    public function recordEvent(int $orderId, PaymentEvent $event, string $action, string $reason): void
    {
        $this->events[$orderId . '|' . $event->reference . '|' . $event->status] = ['order_id' => $orderId, 'action' => $action, 'reason' => $reason];
    }

    public function markPaid(int $orderId, PaymentEvent $event, ?string $note): bool
    {
        if ($this->beforeClaim !== null) {
            ($this->beforeClaim)($this);
        }
        if (!$this->claim($orderId, $event->reference)) {
            return false;
        }
        // Like PrestaShopOrderStore: every order of the group in id order, skipping those already paid.
        $ids = array_merge([$orderId], array_keys($this->siblings[$orderId] ?? []));
        sort($ids);
        foreach ($ids as $id) {
            $state = $id === $orderId ? $this->orders[$orderId]['state'] : $this->siblings[$orderId][$id];
            if ($state === OrderSnapshot::STATE_PAID) {
                continue;
            }
            if ($this->failStateChangeOf === $id) {
                $this->failStateChangeOf = null;
                throw new \RuntimeException(sprintf('The state of order %d could not be changed.', $id));
            }
            if ($id === $orderId) {
                $this->orders[$orderId]['state'] = OrderSnapshot::STATE_PAID;
            } else {
                $this->siblings[$orderId][$id] = OrderSnapshot::STATE_PAID;
            }
            $this->paidTransitions[] = $id;
        }
        $this->calls[] = 'markPaid:' . $event->reference;
        if ($note !== null) {
            $this->addNote($orderId, $note);
        }

        return true;
    }

    public function recordPayment(int $orderId, PaymentEvent $event): bool
    {
        $this->calls[] = 'recordPayment:' . $event->reference;

        return $this->claim($orderId, $event->reference);
    }

    public function hold(int $orderId, PaymentEvent $event, bool $changeState, ?string $note): void
    {
        $this->orders[$orderId]['hold_reference'] = $event->reference;
        if ($changeState) {
            $this->orders[$orderId]['state'] = OrderSnapshot::STATE_HOLD;
        }
        $this->calls[] = 'hold:' . $event->reference . ($changeState ? '' : ':note-only');
        if ($note !== null) {
            $this->addNote($orderId, $note);
        }
    }

    public function cancel(int $orderId, ?string $note): void
    {
        if ($this->orders[$orderId]['state'] === OrderSnapshot::STATE_AWAITING) {
            $this->orders[$orderId]['state'] = OrderSnapshot::STATE_CANCELLED;
            $this->calls[] = 'cancel';
        }
        if ($note !== null) {
            $this->addNote($orderId, $note);
        }
    }

    public function addNote(int $orderId, string $note): void
    {
        $this->notes[$orderId][] = $note;
    }

    private function claim(int $orderId, string $reference): bool
    {
        $current = $this->orders[$orderId]['paid_reference'];
        if ($current !== null && $current !== $reference) {
            return false;
        }
        $this->orders[$orderId]['paid_reference'] = $reference;

        return true;
    }
}
