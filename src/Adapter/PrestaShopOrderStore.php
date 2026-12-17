<?php

/**
 * CoolPay for PrestaShop.
 *
 * @author    PT Hobicode Teknologi Indonesia
 * @copyright 2026 PT Hobicode Teknologi Indonesia
 * @license   MIT
 */

namespace CoolPay\PrestaShop\Adapter;

use CoolPay\PrestaShop\CheckoutSession;
use CoolPay\PrestaShop\OrderSnapshot;
use CoolPay\PrestaShop\OrderStore;
use CoolPay\PrestaShop\OrderUnavailableException;
use CoolPay\PrestaShop\PaymentEvent;
use CoolPay\Util\Money;

/**
 * OrderStore on PrestaShop orders. An order "group" is every order sharing one reference (PrestaShop
 * splits a cart into several orders when no single carrier can ship it); CoolPay sees one payment.
 */
final class PrestaShopOrderStore implements OrderStore
{
    /** @var Repository */
    private $repository;

    /** @var int */
    private $awaitingStateId;

    /** @var string payment method name on OrderPayment rows */
    private $paymentMethodName;

    public function __construct(Repository $repository, int $awaitingStateId, string $paymentMethodName)
    {
        $this->repository = $repository;
        $this->awaitingStateId = $awaitingStateId;
        $this->paymentMethodName = $paymentMethodName;
    }

    public function findOrderId(string $merchantRef): ?int
    {
        return $this->repository->findOrderIdByMerchantRef($merchantRef);
    }

    public function lock(int $orderId): bool
    {
        return $this->repository->lock($orderId);
    }

    /** Releases the lock, then sends the e-mails of the state changes made under it (unless deferred). */
    public function unlock(int $orderId): void
    {
        $this->repository->unlock($orderId);
        OrderMails::afterUnlock();
    }

    public function snapshot(int $orderId): OrderSnapshot
    {
        $row = $this->repository->findByOrderId($orderId);
        $order = new \Order($orderId);
        if ($row === null || !\Validate::isLoadedObject($order)) {
            // Deleted is permanent (answered 200); an order that exists but did not load is a fault to retry.
            if ($row !== null && $this->repository->orderExists($orderId)) {
                throw new DatabaseException(sprintf('Order %d exists but could not be loaded.', $orderId));
            }
            throw new OrderUnavailableException('the order no longer exists in PrestaShop.');
        }
        $currency = self::currencyOf($order);
        if ($currency === '' && (int) \Db::getInstance()->getNumberError() !== 0) {
            throw new DatabaseException(sprintf('The currency of order %d could not be loaded.', $orderId));
        }
        try {
            $amount = self::groupTotal($order);
        } catch (\InvalidArgumentException $e) {
            $amount = null;
        }
        // A fault between the state changes of two orders of a group leaves the rest awaiting payment: the same
        // payment then finishes them (the snapshot alone only shows the first order).
        $groupAwaiting = false;
        foreach (self::group($order) as $member) {
            if ((int) $member->id !== $orderId && (int) $member->current_state === $this->awaitingStateId) {
                $groupAwaiting = true;
            }
        }

        return new OrderSnapshot(
            $orderId,
            (string) $row['merchant_ref'],
            $this->stateOf((int) $order->current_state),
            $amount,
            $row['paid_reference'] !== null && $row['paid_reference'] !== '' ? (string) $row['paid_reference'] : null,
            $currency,
            $groupAwaiting
        );
    }

    public function sessions(int $orderId): array
    {
        return $this->repository->sessions($orderId);
    }

    public function addSession(int $orderId, CheckoutSession $session): void
    {
        $this->repository->addSession($orderId, $session);
    }

    public function storeSession(int $orderId, CheckoutSession $session, string $token): void
    {
        $this->repository->storeSession($orderId, $session, $token);
    }

    public function currentSessionId(int $orderId): ?string
    {
        return $this->repository->currentSessionId($orderId);
    }

    public function hasEventStatus(int $orderId, string $status): bool
    {
        return $this->repository->hasEventStatus($orderId, $status);
    }

    public function setSessionStatus(int $orderId, string $sessionId, string $status): void
    {
        $this->repository->setSessionStatus($orderId, $sessionId, $status);
    }

    public function isProcessed(int $orderId, string $reference, string $status): bool
    {
        return $this->repository->isProcessed($orderId, $reference, $status);
    }

    public function recordEvent(int $orderId, PaymentEvent $event, string $action, string $reason): void
    {
        $this->repository->recordEvent($orderId, $event->reference, $event->status, $event->type, $event->amount, $event->method, $action, $reason, $event->source);
    }

    public function markPaid(int $orderId, PaymentEvent $event, ?string $note): bool
    {
        if (!$this->repository->claimPayment($orderId, $event->reference, $event->method, $event->paidAt)) {
            return false;
        }
        $paidState = (int) \Configuration::get('PS_OS_PAYMENT');
        // Orders already in the paid state are skipped (no second payment): a retry finishes only the rest.
        $group = self::group(new \Order($orderId));
        foreach ($group as $order) {
            $this->setState($order, $paidState);
        }
        // The payment counts as recorded only when every order of the group is really paid: a state change that did
        // not take (PrestaShop does not report every failed write) is an error, answered 5xx so it is finished later.
        foreach ($group as $order) {
            if ($this->repository->orderState((int) $order->id) !== $paidState) {
                throw new DatabaseException(sprintf('Order %d is not in the paid state after the payment %s was recorded.', (int) $order->id, $event->reference));
            }
        }
        $this->setTransactionId(new \Order($orderId), $event);
        if ($note !== null) {
            $this->addNote($orderId, $note);
        }

        return true;
    }

    public function recordPayment(int $orderId, PaymentEvent $event): bool
    {
        return $this->repository->claimPayment($orderId, $event->reference, $event->method, $event->paidAt);
    }

    public function hold(int $orderId, PaymentEvent $event, bool $changeState, ?string $note): void
    {
        $this->repository->setHoldReference($orderId, $event->reference);
        if ($changeState) {
            $errorState = (int) \Configuration::get('PS_OS_ERROR');
            foreach (self::group(new \Order($orderId)) as $order) {
                $this->setState($order, $errorState);
            }
        }
        if ($note !== null) {
            $this->addNote($orderId, $note);
        }
    }

    public function cancel(int $orderId, ?string $note): void
    {
        $cancelled = (int) \Configuration::get('PS_OS_CANCELED');
        foreach (self::group(new \Order($orderId)) as $order) {
            if ((int) $order->current_state === $this->awaitingStateId) {
                $this->setState($order, $cancelled);
            }
        }
        if ($note !== null) {
            $this->addNote($orderId, $note);
        }
    }

    public function addNote(int $orderId, string $note): void
    {
        $line = '[' . date('Y-m-d H:i:s') . '] ' . $note;
        foreach (self::group(new \Order($orderId)) as $order) {
            // Plain SQL so a stale Order object elsewhere in the request cannot overwrite the note.
            $ok = \Db::getInstance()->execute('UPDATE `' . _DB_PREFIX_ . "orders`
                SET `note` = IF(`note` IS NULL OR `note` = '', '" . pSQL($line) . "', CONCAT(`note`, '\n', '" . pSQL($line) . "'))
                WHERE `id_order` = " . (int) $order->id);
            if (!$ok) {
                throw new DatabaseException(sprintf('The note of order %d could not be saved.', (int) $order->id));
            }
        }
    }

    /**
     * Order::setCurrentState() without its e-mail: the same order history and state change (stock, invoice number,
     * hooks), with the customer e-mail (and the invoice PDF it attaches) queued until the order lock is released.
     */
    private function setState(\Order $order, int $stateId): void
    {
        if ($stateId <= 0 || (int) $order->current_state === $stateId) {
            return;
        }
        $history = new \OrderHistory();
        $history->id_order = (int) $order->id;
        $history->id_employee = 0;
        $history->changeIdOrderState($stateId, $order, !$order->hasInvoice());
        $numbers = \Db::getInstance()->getRow('SELECT `invoice_number`, `invoice_date`, `delivery_number`, `delivery_date`
            FROM `' . _DB_PREFIX_ . 'orders` WHERE `id_order` = ' . (int) $order->id, false);
        if (is_array($numbers)) {
            $order->invoice_date = $numbers['invoice_date'];
            $order->invoice_number = $numbers['invoice_number'];
            $order->delivery_date = $numbers['delivery_date'];
            $order->delivery_number = $numbers['delivery_number'];
        }
        $order->update();
        if (!$history->add()) {
            throw new DatabaseException(sprintf('The state of order %d could not be changed.', (int) $order->id));
        }
        \Order::cleanHistoryCache();
        OrderMails::queue((int) $history->id, (int) $order->id);
    }

    public function stateOf(int $stateId): string
    {
        if ($stateId === $this->awaitingStateId) {
            return OrderSnapshot::STATE_AWAITING;
        }
        if ($stateId === (int) \Configuration::get('PS_OS_PAYMENT')) {
            return OrderSnapshot::STATE_PAID;
        }
        if ($stateId === (int) \Configuration::get('PS_OS_CANCELED')) {
            return OrderSnapshot::STATE_CANCELLED;
        }
        if ($stateId === (int) \Configuration::get('PS_OS_ERROR')) {
            return OrderSnapshot::STATE_HOLD;
        }

        return OrderSnapshot::STATE_OTHER;
    }

    /**
     * Every order that shares the reference of $order (usually just $order).
     *
     * @return list<\Order>
     */
    public static function group(\Order $order): array
    {
        $orders = [];
        if ($order->reference !== null && $order->reference !== '') {
            foreach (\Order::getByReference($order->reference) as $sibling) {
                if ((int) $sibling->id_customer === (int) $order->id_customer) {
                    $orders[(int) $sibling->id] = $sibling;
                }
            }
        }
        if ($orders === []) {
            $orders[(int) $order->id] = $order;
        }
        ksort($orders);

        return array_values($orders);
    }

    /** ISO code of the order's own currency ('' when it cannot be loaded). */
    public static function currencyOf(\Order $order): string
    {
        $currency = new \Currency((int) $order->id_currency);

        return \Validate::isLoadedObject($currency) ? strtoupper((string) $currency->iso_code) : '';
    }

    /** Total of the group in whole rupiah. */
    public static function groupTotal(\Order $order): int
    {
        $total = 0.0;
        foreach (self::group($order) as $member) {
            $total += (float) $member->total_paid_tax_incl;
        }

        return Money::toRupiah(round($total, 2));
    }

    /**
     * Puts the CoolPay reference on the payment PrestaShop recorded for the paid state, or records
     * the payment when PrestaShop did not (invoices turned off).
     */
    private function setTransactionId(\Order $order, PaymentEvent $event): void
    {
        $payments = \OrderPayment::getByOrderReference($order->reference);
        foreach ($payments as $payment) {
            if ((string) $payment->transaction_id === $event->reference) {
                return;
            }
        }
        foreach ($payments as $payment) {
            if ((string) $payment->transaction_id === '') {
                $payment->transaction_id = $event->reference;
                if ((string) $payment->payment_method === '') {
                    $payment->payment_method = $this->paymentMethodName;
                }
                $payment->update();

                return;
            }
        }
        $order->addOrderPayment((float) self::groupTotal($order), $this->paymentMethodName, $event->reference);
    }
}
