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
 * The payment state machine. Pure: it only reads the snapshot and the event.
 *
 * Rules (CoolPay callback contract):
 * - a payment wins over failures: after a PAID reference, later FAILED/EXPIRED events change nothing;
 * - a late payment on a cancelled order still marks it paid;
 * - a second PAID reference on a paid order is a duplicate payment to refund by hand;
 * - the amount must equal the order total, otherwise the order is held for review;
 * - FAILED/EXPIRED only cancel an order that is still awaiting payment.
 */
final class DecisionEngine
{
    private function __construct()
    {
    }

    public static function decide(OrderSnapshot $order, PaymentEvent $event, ?string $mode, string $merchantCode = ''): Decision
    {
        // An order only changes for an event of the active mode (callbacks of the other mode share the URL).
        $eventMode = $event->sandbox === null ? null : ($event->sandbox ? Settings::MODE_SANDBOX : Settings::MODE_LIVE);
        if ($mode === null || $eventMode !== $mode) {
            return new Decision(Decision::REJECT, 'mode_mismatch', sprintf(
                'CoolPay: %s diabaikan karena mode %s tidak sama dengan mode toko (%s).',
                $event->reference,
                $eventMode ?? '?',
                $mode ?? '?'
            ));
        }
        if ($merchantCode !== '' && $event->merchantCode !== null && !hash_equals($merchantCode, $event->merchantCode)) {
            return new Decision(Decision::REJECT, 'merchant_mismatch', sprintf(
                'CoolPay: callback %s diabaikan karena kode merchant %s tidak sama dengan kode di pengaturan (%s).',
                $event->reference,
                $event->merchantCode,
                $merchantCode
            ));
        }

        if ($event->isSuccess()) {
            return self::onSuccess($order, $event);
        }
        if ($event->isFailure()) {
            return self::onFailure($order, $event);
        }

        return new Decision(Decision::IGNORE, 'unknown_event');
    }

    private static function onSuccess(OrderSnapshot $order, PaymentEvent $event): Decision
    {
        $repairable = [OrderSnapshot::STATE_AWAITING, OrderSnapshot::STATE_CANCELLED, OrderSnapshot::STATE_HOLD];

        if ($order->paidReference !== null && $order->paidReference !== $event->reference) {
            return new Decision(Decision::DOUBLE_PAYMENT, 'double_payment', sprintf(
                'CoolPay: Pembayaran ganda. Referensi %s (%s) dibayar setelah pesanan lunas dengan referensi %s. Kembalikan dana ke pelanggan secara manual.',
                $event->reference,
                self::rupiah($event->amount),
                $order->paidReference
            ));
        }
        if ($order->paidReference === $event->reference) {
            // Already recorded; only repair an order whose state change did not finish.
            if (in_array($order->state, $repairable, true)) {
                return new Decision(Decision::MARK_PAID, 'repair_paid', null);
            }

            return new Decision(Decision::IGNORE, 'already_paid');
        }

        if ($event->amount === null || $event->amount !== $order->amount) {
            $changeState = in_array($order->state, [OrderSnapshot::STATE_AWAITING, OrderSnapshot::STATE_CANCELLED], true);

            return new Decision(Decision::HOLD, 'amount_mismatch', sprintf(
                'CoolPay: nominal pembayaran %s tidak sama dengan total pesanan %s (referensi %s). Pesanan ditahan untuk diperiksa.',
                self::rupiah($event->amount),
                self::rupiah($order->amount),
                $event->reference
            ), $changeState);
        }

        $paid = sprintf(
            'referensi %s%s, %s.',
            $event->reference,
            $event->method !== null ? ', metode ' . $event->method : '',
            self::rupiah($event->amount)
        );
        if ($order->state === OrderSnapshot::STATE_AWAITING) {
            return new Decision(Decision::MARK_PAID, 'paid', 'CoolPay: pembayaran diterima, ' . $paid);
        }
        if ($order->state === OrderSnapshot::STATE_CANCELLED) {
            return new Decision(Decision::MARK_PAID, 'late_payment', 'CoolPay: pembayaran terlambat diterima untuk pesanan yang sudah dibatalkan, ' . $paid);
        }
        if ($order->state === OrderSnapshot::STATE_HOLD) {
            return new Decision(Decision::MARK_PAID, 'paid_after_hold', 'CoolPay: pembayaran diterima, ' . $paid . ' Periksa catatan sebelumnya untuk pembayaran yang ditahan.');
        }

        return new Decision(Decision::RECORD_PAYMENT, 'state_changed_by_merchant', 'CoolPay: pembayaran diterima, ' . $paid . ' Status pesanan tidak diubah karena sudah diubah secara manual.');
    }

    private static function onFailure(OrderSnapshot $order, PaymentEvent $event): Decision
    {
        if ($order->paidReference !== null) {
            return new Decision(Decision::IGNORE, 'failure_after_payment');
        }
        if ($order->state !== OrderSnapshot::STATE_AWAITING) {
            return new Decision(Decision::IGNORE, 'not_awaiting');
        }

        if ($event->type === PaymentEvent::TYPE_SESSION_EXPIRED) {
            $note = 'CoolPay: waktu pembayaran habis tanpa pembayaran. Pesanan dibatalkan.';
        } else {
            $note = sprintf(
                'CoolPay: tagihan %s %s. Pesanan dibatalkan.',
                $event->reference,
                $event->type === PaymentEvent::TYPE_FAILED ? 'gagal dibayar' : 'kedaluwarsa'
            );
        }

        return new Decision(Decision::CANCEL, $event->type === PaymentEvent::TYPE_FAILED ? 'failed' : 'expired', $note);
    }

    public static function rupiah(?int $amount): string
    {
        if ($amount === null) {
            return 'Rp ?';
        }

        return 'Rp ' . number_format($amount, 0, ',', '.');
    }
}
