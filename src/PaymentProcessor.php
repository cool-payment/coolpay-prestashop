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

    /**
     * Status recorded for a verified live payment that was not applied, with a staff note (the PAID record stays
     * free). An order with such a record is never cancelled automatically: staff decide.
     */
    public const STATUS_LIVE_IGNORED = 'LIVE_IGNORED';

    /** Why a live payment was not applied (the reason of its LIVE_IGNORED record). */
    public const LIVE_TEST_MODE = 'live_payment_in_test_mode';
    public const LIVE_NO_LIVE_SESSION = 'no_live_session';
    public const LIVE_NOT_CHECKOUT = 'not_checkout_payment';
    public const LIVE_UNKNOWN_SESSION = 'unknown_session';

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
                $this->markSessionsCompleted($orderId, $event);

                return self::result(self::RESULT_DUPLICATE, null, 'already_processed', $orderId);
            }

            try {
                $snapshot = $this->store->snapshot($orderId);
            } catch (OrderUnavailableException $e) {
                $this->logger->warning(sprintf('%s %s (%s) for order %d ignored: %s', $event->type, $event->reference, $event->source, $orderId, $e->getMessage()), $orderId);

                return self::result(self::RESULT_UNKNOWN_ORDER, null, 'order_unavailable', $orderId);
            }

            $sessionProblem = $this->sessionProblem($orderId, $event);
            if ($sessionProblem !== null) {
                // Not recorded: a later status check with the full set of sessions decides again.
                $this->logger->warning(sprintf('%s %s from a status check ignored: %s.', $event->type, $event->reference, $sessionProblem), $orderId);
                if ($sessionProblem === 'unknown_session' && $this->isLivePayment($event)) {
                    $this->noteLivePayment($orderId, $event, self::LIVE_UNKNOWN_SESSION);
                }

                return self::result($sessionProblem === 'unknown_session' ? self::RESULT_REJECTED : self::RESULT_IGNORED, null, $sessionProblem, $orderId);
            }

            if ($event->source === PaymentEvent::SOURCE_CALLBACK && !$this->hasSessionOfMode($orderId, $event->mode() ?? (string) $this->settings->mode())) {
                // This shop never sent the order to CoolPay in that mode: the payment belongs to someone else's
                // session with the same merchant_ref (a copy of the shop with the same prefix and account).
                $this->logger->warning(sprintf(
                    '%s %s (%s) for order %d ignored: the order has no checkout session in that mode.',
                    $event->type,
                    $event->reference,
                    $event->mode() ?? '?',
                    $orderId
                ), $orderId);
                if ($this->isLivePayment($event)) {
                    $this->noteLivePayment($orderId, $event, self::LIVE_NO_LIVE_SESSION);
                }

                return self::result(self::RESULT_IGNORED, null, 'no_session_of_mode', $orderId);
            }

            $decision = DecisionEngine::decide($snapshot, $event, $this->settings->mode());
            if ($decision->action === Decision::CANCEL && $this->store->hasEventStatus($orderId, self::STATUS_LIVE_IGNORED)) {
                // A live payment was noted on this order and not applied: cancelling would contradict that note.
                $decision = new Decision(Decision::NOTE, 'live_payment_noted', sprintf(
                    'CoolPay: %s, tetapi pesanan tidak dibatalkan otomatis karena ada pembayaran live yang tercatat di catatan pesanan ini. Periksa pembayaran itu, lalu ubah status pesanan secara manual.',
                    $event->type === PaymentEvent::TYPE_NEVER_STARTED
                        ? 'pembayaran pesanan ini tidak pernah dimulai dan batas waktunya sudah lewat'
                        : 'semua sesi pembayaran pesanan ini berakhir'
                ));
            }
            if ($decision->action === Decision::REJECT) {
                // Not for the active mode: logged only, the order is not touched, and nothing is recorded so the
                // event can still be applied after the settings are fixed.
                $this->logger->warning(sprintf('%s %s rejected: %s. %s', $event->type, $event->reference, $decision->reason, (string) $decision->note), $orderId);

                return self::result(self::RESULT_REJECTED, $decision->action, $decision->reason, $orderId);
            }
            $decision = $this->apply($orderId, $event, $decision);

            $this->store->recordEvent($orderId, $event, $decision->action, $decision->reason);
            $this->markSessionsCompleted($orderId, $event);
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
     * A verified live payment that is not applied before it reaches an order (the shop works in test mode, or the
     * payment came from a payment link or an open payment code): staff must see it, so an order with that
     * merchant_ref gets a note (once per reference). Never changes the order state.
     */
    public function noteIgnoredLivePayment(PaymentEvent $event, string $reason = self::LIVE_TEST_MODE): void
    {
        $orderId = $event->merchantRef === null ? null : $this->store->findOrderId($event->merchantRef);
        if ($orderId === null) {
            return;
        }
        if (!$this->store->lock($orderId)) {
            // Busy: the caller answers 5xx, so the callback comes again and the note is made then.
            throw new \RuntimeException(sprintf('Could not lock order %d to note live payment %s.', $orderId, $event->reference));
        }
        try {
            $this->store->snapshot($orderId);
            $this->noteLivePayment($orderId, $event, $reason);
        } catch (OrderUnavailableException $e) {
            $this->logger->warning(sprintf('Live payment %s for order %d not noted: %s', $event->reference, $orderId, $e->getMessage()), $orderId);
        } finally {
            $this->store->unlock($orderId);
        }
    }

    /**
     * The staff note for a verified live payment that was not applied, once per reference; call it under the lock.
     */
    private function noteLivePayment(int $orderId, PaymentEvent $event, string $reason): void
    {
        if ($this->store->isProcessed($orderId, $event->reference, self::STATUS_LIVE_IGNORED)) {
            return;
        }
        switch ($reason) {
            case self::LIVE_NO_LIVE_SESSION:
                $why = 'masuk untuk nomor pesanan ini, tetapi toko ini tidak pernah membuat sesi pembayaran live untuk pesanan ini, jadi status pesanan tidak diubah. Pembayaran ini mungkin milik salinan toko lain yang memakai awalan nomor pesanan dan akun CoolPay yang sama.';
                break;
            case self::LIVE_NOT_CHECKOUT:
                $why = 'masuk lewat link pembayaran atau kode bayar dengan nomor pesanan ini, bukan lewat checkout toko, jadi status pesanan tidak diubah.';
                break;
            case self::LIVE_UNKNOWN_SESSION:
                $why = 'ditemukan pada sesi pembayaran yang bukan milik pesanan ini, jadi status pesanan tidak diubah.';
                break;
            default:
                $why = 'masuk, tetapi toko sedang dalam mode uji, jadi status pesanan tidak diubah.';
        }
        $this->store->addNote($orderId, sprintf(
            'CoolPay: pembayaran live %s sebesar %s %s Periksa pembayaran ini di Dashboard CoolPay dan ubah status pesanan secara manual bila perlu.',
            $event->reference,
            DecisionEngine::rupiah($event->amount),
            $why
        ));
        $noted = clone $event;
        $noted->status = self::STATUS_LIVE_IGNORED;
        $this->store->recordEvent($orderId, $noted, Decision::NOTE, $reason);
        $this->logger->warning(sprintf('Live payment %s noted on order %d, not applied: %s.', $event->reference, $orderId, $reason), $orderId);
    }

    private function isLivePayment(PaymentEvent $event): bool
    {
        return $event->isSuccess() && $event->mode() === Settings::MODE_LIVE;
    }

    private function hasSessionOfMode(int $orderId, string $mode): bool
    {
        foreach ($this->store->sessions($orderId) as $session) {
            if ($session->mode === $mode) {
                return true;
            }
        }

        return false;
    }

    /**
     * A payment read from a session is recorded now (applied, held, a duplicate, or already the order's payment):
     * only from here on the session counts as completed. A read whose application failed (lock busy, database fault)
     * leaves the session open, so the next check reads it again.
     */
    private function markSessionsCompleted(int $orderId, PaymentEvent $event): void
    {
        if ($event->source !== PaymentEvent::SOURCE_STATUS_CHECK || !$event->isSuccess()) {
            return;
        }
        foreach ($event->sessionIds as $sessionId) {
            $this->store->setSessionStatus($orderId, $sessionId, CheckoutSession::COMPLETED);
        }
    }

    /**
     * A status-check event must come from sessions of the order, and "every session ended" must still cover all of
     * them (the customer may have opened a new session since the check started): the stored list read now, under the
     * lock, must hold no other session, its current session must be one of them, and none may be completed (a
     * completed session means a payment). An order cancelled because its payment never started must still have no
     * session at all, in any mode: the payment page may have stored one since the order was selected, and then it
     * wins (the order is left to the status check of its sessions).
     */
    private function sessionProblem(int $orderId, PaymentEvent $event): ?string
    {
        if ($event->type === PaymentEvent::TYPE_NEVER_STARTED) {
            return $this->store->sessions($orderId) !== [] || $this->store->currentSessionId($orderId) !== null ? 'session_started' : null;
        }
        if ($event->source !== PaymentEvent::SOURCE_STATUS_CHECK || $event->sessionIds === []) {
            return null;
        }
        $known = CheckoutSession::ids($this->store->sessions($orderId));
        foreach ($event->sessionIds as $id) {
            if (!in_array($id, $known, true)) {
                return 'unknown_session';
            }
        }
        if ($event->type === PaymentEvent::TYPE_SESSION_EXPIRED) {
            $current = $this->store->currentSessionId($orderId);
            if (array_diff($known, $event->sessionIds) !== [] || ($current !== null && !in_array($current, $event->sessionIds, true))) {
                return 'new_session';
            }
            foreach ($this->store->sessions($orderId) as $session) {
                if ($session->status === CheckoutSession::COMPLETED) {
                    return 'completed_session';
                }
            }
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
