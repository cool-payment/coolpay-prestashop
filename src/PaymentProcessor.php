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
 */
final class PaymentProcessor
{
    public const RESULT_APPLIED = 'applied';
    public const RESULT_IGNORED = 'ignored';
    public const RESULT_DUPLICATE = 'duplicate';
    public const RESULT_UNKNOWN_ORDER = 'unknown_order';
    public const RESULT_REJECTED = 'rejected';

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
     * @throws \RuntimeException when the order lock cannot be taken (answer 5xx so CoolPay retries)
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

            $snapshot = $this->store->snapshot($orderId);
            $decision = DecisionEngine::decide($snapshot, $event, $this->settings->mode(), $this->settings->merchantCode());
            $decision = $this->apply($orderId, $event, $decision);

            if ($decision->action === Decision::REJECT) {
                // Not for this shop setup (other mode, other merchant): logged only, the order is not touched,
                // and nothing is recorded so the event can still be applied after the settings are fixed.
                $this->logger->warning(sprintf('%s %s rejected: %s. %s', $event->type, $event->reference, $decision->reason, (string) $decision->note), $orderId);

                return self::result(self::RESULT_REJECTED, $decision->action, $decision->reason, $orderId);
            }
            if ($decision->note !== null) {
                $this->store->addNote($orderId, $decision->note);
            }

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

    private function apply(int $orderId, PaymentEvent $event, Decision $decision): Decision
    {
        switch ($decision->action) {
            case Decision::MARK_PAID:
                if (!$this->store->markPaid($orderId, $event)) {
                    return $this->lostRace($orderId, $event);
                }
                break;
            case Decision::RECORD_PAYMENT:
                if (!$this->store->recordPayment($orderId, $event)) {
                    return $this->lostRace($orderId, $event);
                }
                break;
            case Decision::HOLD:
                $this->store->hold($orderId, $event, $decision->changeState);
                break;
            case Decision::CANCEL:
                $this->store->cancel($orderId);
                break;
            default:
                // DOUBLE_PAYMENT, IGNORE, and REJECT change no state.
                break;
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
