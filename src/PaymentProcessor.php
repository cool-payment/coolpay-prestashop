<?php

/**
 * CoolPay for PrestaShop.
 *
 * @author    PT Hobicode Teknologi Indonesia
 * @copyright 2026 PT Hobicode Teknologi Indonesia
 * @license   MIT
 */

namespace CoolPay\PrestaShop;

/**
 * Applies one payment event to its order: finds the order, takes the order lock, skips events
 * already processed, asks the DecisionEngine, and carries the decision out through the OrderStore.
 *
 * Never calls CoolPay: it decides from the event and stored data only, so a callback is answered fast.
 */
final class PaymentProcessor
{
    public const RESULT_APPLIED = 'applied';
    public const RESULT_IGNORED = 'ignored';
    public const RESULT_DUPLICATE = 'duplicate';
    public const RESULT_UNKNOWN_ORDER = 'unknown_order';
    public const RESULT_REJECTED = 'rejected';

    /** Status recorded for a live payment noted while the shop works in test mode (the PAID record stays free). */
    public const STATUS_LIVE_IGNORED = 'LIVE_IGNORED';

    /** @var OrderStore */
    private $store;

    /** @var Settings */
    private $settings;

    /** @var Logger */
    private $logger;

    public function __construct(OrderStore $store, Settings $settings, Logger $logger)
    {
        $this->store = $store;
        $this->settings = $settings;
        $this->logger = $logger;
    }

    /**
     * @return array{result: string, action: string|null, reason: string, order_id: int|null}
     *
     * @throws \RuntimeException when the order lock cannot be taken or the database fails (answer 5xx so CoolPay
     *                           retries); never for an order that can no longer be loaded (a permanent condition)
     */
    public function process(PaymentEvent $event): array
    {
        $orderId = $event->merchantRef === null ? null : $this->store->findOrderId($event->merchantRef);
        if ($orderId === null) {
            $this->logger->warning(sprintf(
                '%s %s for unknown merchant_ref %s (%s): ignored.',
                $event->type,
                $event->reference,
                $event->merchantRef ?? '(none)',
                $event->source
            ));

            return self::result(self::RESULT_UNKNOWN_ORDER, null, 'unknown_order', null);
        }

        if (!$this->store->lock($orderId)) {
            throw new \RuntimeException('Could not lock order ' . $orderId . ' for CoolPay processing.');
        }
        try {
            if ($this->store->isProcessed($orderId, $event->reference, $event->status)) {
                $this->logger->info(sprintf('%s %s %s already processed (%s).', $event->type, $event->reference, $event->status, $event->source), $orderId);

                return self::result(self::RESULT_DUPLICATE, null, 'already_processed', $orderId);
            }

            $sessionProblem = $this->sessionProblem($orderId, $event);
            if ($sessionProblem !== null) {
                // Not recorded: a later status check with the full set of sessions decides again.
                $this->logger->warning(sprintf('%s %s from a status check ignored: %s.', $event->type, $event->reference, $sessionProblem), $orderId);

                return self::result($sessionProblem === 'unknown_session' ? self::RESULT_REJECTED : self::RESULT_IGNORED, null, $sessionProblem, $orderId);
            }

            try {
                $snapshot = $this->store->snapshot($orderId);
            } catch (OrderUnavailableException $e) {
                $this->logger->warning(sprintf('%s %s (%s) for order %d ignored: %s', $event->type, $event->reference, $event->source, $orderId, $e->getMessage()), $orderId);

                return self::result(self::RESULT_UNKNOWN_ORDER, null, 'order_unavailable', $orderId);
            }

            $decision = DecisionEngine::decide($snapshot, $event, $this->settings->mode());
            if ($decision->action === Decision::REJECT) {
                // Not for the active mode: logged only, the order is not touched, and nothing is recorded so the
                // event can still be applied after the settings are fixed.
                $this->logger->warning(sprintf('%s %s rejected: %s. %s', $event->type, $event->reference, $decision->reason, (string) $decision->note), $orderId);

                return self::result(self::RESULT_REJECTED, $decision->action, $decision->reason, $orderId);
            }
            $decision = $this->apply($orderId, $event, $decision);

            $this->store->recordEvent($orderId, $event, $decision->action, $decision->reason);
            $this->logger->info(sprintf(
                '%s %s (%s, %s) on order %d: %s/%s.',
                $event->type,
                $event->reference,
                $event->status,
                $event->source,
                $orderId,
                $decision->action,
                $decision->reason
            ), $orderId);

            $result = $decision->action === Decision::IGNORE ? self::RESULT_IGNORED : self::RESULT_APPLIED;

            return self::result($result, $decision->action, $decision->reason, $orderId);
        } finally {
            $this->store->unlock($orderId);
        }
    }

    /**
     * A verified live payment that the shop ignores because it works in test mode: staff must see it, so the order
     * gets a note (once per reference) when it has a live session. Never changes the order state.
     */
    public function noteIgnoredLivePayment(PaymentEvent $event): void
    {
        $orderId = $event->merchantRef === null ? null : $this->store->findOrderId($event->merchantRef);
        if ($orderId === null) {
            return;
        }
        if (!$this->store->lock($orderId)) {
            $this->logger->warning(sprintf('Live payment %s for order %d not noted: the order is busy.', $event->reference, $orderId), $orderId);

            return;
        }
        try {
            $hasLiveSession = false;
            foreach ($this->store->sessions($orderId) as $session) {
                $hasLiveSession = $hasLiveSession || $session->mode === Settings::MODE_LIVE;
            }
            if (!$hasLiveSession || $this->store->isProcessed($orderId, $event->reference, self::STATUS_LIVE_IGNORED)) {
                return;
            }
            $this->store->snapshot($orderId);
            $this->store->addNote($orderId, sprintf(
                'CoolPay: pembayaran live %s sebesar %s masuk, tetapi toko sedang dalam mode uji, jadi status pesanan tidak diubah. Periksa pembayaran ini di Dashboard CoolPay dan ubah status pesanan secara manual bila perlu.',
                $event->reference,
                DecisionEngine::rupiah($event->amount)
            ));
            $noted = clone $event;
            $noted->status = self::STATUS_LIVE_IGNORED;
            $this->store->recordEvent($orderId, $noted, Decision::NOTE, 'live_payment_in_test_mode');
        } catch (OrderUnavailableException $e) {
            $this->logger->warning(sprintf('Live payment %s for order %d not noted: %s', $event->reference, $orderId, $e->getMessage()), $orderId);
        } finally {
            $this->store->unlock($orderId);
        }
    }

    /**
     * A status-check event must come from sessions of the order, and "every session ended" must still cover all of
     * them (the customer may have opened a new session since the check started).
     */
    private function sessionProblem(int $orderId, PaymentEvent $event): ?string
    {
        if ($event->source !== PaymentEvent::SOURCE_STATUS_CHECK || $event->sessionIds === []) {
            return null;
        }
        $known = CheckoutSession::ids($this->store->sessions($orderId));
        foreach ($event->sessionIds as $id) {
            if (!in_array($id, $known, true)) {
                return 'unknown_session';
            }
        }
        if ($event->type === PaymentEvent::TYPE_SESSION_EXPIRED && array_diff($known, $event->sessionIds) !== []) {
            return 'new_session';
        }

        return null;
    }

    /**
     * Carries the decision out. A state change writes its note itself; every other decision writes it as a staff
     * note.
     */
    private function apply(int $orderId, PaymentEvent $event, Decision $decision): Decision
    {
        switch ($decision->action) {
            case Decision::MARK_PAID:
                if (!$this->store->markPaid($orderId, $event, $decision->note)) {
                    $decision = $this->lostRace($orderId, $event);
                    $this->store->addNote($orderId, (string) $decision->note);
                }

                return $decision;
            case Decision::RECORD_PAYMENT:
                if (!$this->store->recordPayment($orderId, $event)) {
                    $decision = $this->lostRace($orderId, $event);
                }
                break;
            case Decision::HOLD:
                $this->store->hold($orderId, $event, $decision->changeState, $decision->note);

                return $decision;
            case Decision::CANCEL:
                $this->store->cancel($orderId, $decision->note);

                return $decision;
            default:
                // DOUBLE_PAYMENT, NOTE, and IGNORE change no state.
                break;
        }
        if ($decision->note !== null) {
            $this->store->addNote($orderId, $decision->note);
        }

        return $decision;
    }

    /**
     * The atomic update found another reference already recorded: treat this one as a duplicate payment.
     */
    private function lostRace(int $orderId, PaymentEvent $event): Decision
    {
        $snapshot = $this->store->snapshot($orderId);
        $this->logger->warning(sprintf('Payment %s lost the race on order %d to %s.', $event->reference, $orderId, (string) $snapshot->paidReference), $orderId);

        return new Decision(Decision::DOUBLE_PAYMENT, 'double_payment', sprintf(
            'CoolPay: Pembayaran ganda. Referensi %s (%s) dibayar setelah pesanan lunas dengan referensi %s. Kembalikan dana ke pelanggan secara manual.',
            $event->reference,
            DecisionEngine::rupiah($event->amount),
            (string) $snapshot->paidReference
        ));
    }

    /**
     * @return array{result: string, action: string|null, reason: string, order_id: int|null}
     */
    private static function result(string $result, ?string $action, string $reason, ?int $orderId): array
    {
        return ['result' => $result, 'action' => $action, 'reason' => $reason, 'order_id' => $orderId];
    }
}
