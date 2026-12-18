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
 * - a payment counts as recorded only once the order is really paid: when its reference is claimed but the order (or
 *   another order of its group) still awaits payment, the same payment finishes the job;
 * - the order must be in rupiah and the amount must equal its total, otherwise the order is held for review;
 * - `payment.failed` and `payment.expired` are about one BILL: the customer can still pick another method in the
 *   same session, so they only add a staff note;
 * - an order that still awaits payment is cancelled only when every one of its sessions has ended (status check), or
 *   when it never had a session at all (cron): without a session no token was handed out, so no payment can exist.
 */
final class DecisionEngine
{
    private function __construct()
    {
    }

    public static function decide(OrderSnapshot $order, PaymentEvent $event, ?string $mode): Decision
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
        $paid = sprintf(
            'referensi %s%s, %s.',
            $event->reference,
            $event->method !== null ? ', metode ' . $event->method : '',
            self::rupiah($event->amount)
        );

        if ($order->paidReference !== null && $order->paidReference !== $event->reference) {
            return new Decision(Decision::DOUBLE_PAYMENT, 'double_payment', sprintf(
                'CoolPay: Pembayaran ganda. Referensi %s (%s) dibayar setelah pesanan lunas dengan referensi %s. Kembalikan dana ke pelanggan secara manual.',
                $event->reference,
                self::rupiah($event->amount),
                $order->paidReference
            ));
        }
        if ($order->paidReference === $event->reference) {
            // Claimed, but the platform's own "mark paid" step did not finish (a database fault, or another module
            // failing in it, after the claim): finish it now. Its note was not written either (it comes last).
            if (in_array($order->state, $repairable, true) || $order->groupAwaiting) {
                return new Decision(Decision::MARK_PAID, 'repair_paid', 'CoolPay: pembayaran diterima, ' . $paid);
            }

            return new Decision(Decision::IGNORE, 'already_paid');
        }

        if (!$order->isRupiah()) {
            // CoolPay only takes rupiah: a payment for an order in another currency is never taken as its payment.
            $changeState = in_array($order->state, [OrderSnapshot::STATE_AWAITING, OrderSnapshot::STATE_CANCELLED], true);

            return new Decision(Decision::HOLD, 'currency_mismatch', sprintf(
                'CoolPay: pembayaran %s (referensi %s) diterima untuk pesanan dalam mata uang %s, bukan rupiah. Pesanan ditahan untuk diperiksa.',
                self::rupiah($event->amount),
                $event->reference,
                $order->currency !== '' ? $order->currency : '?'
            ), $changeState);
        }

        if ($event->amount === null || $order->amount === null || $event->amount !== $order->amount) {
            $changeState = in_array($order->state, [OrderSnapshot::STATE_AWAITING, OrderSnapshot::STATE_CANCELLED], true);

            return new Decision(Decision::HOLD, 'amount_mismatch', sprintf(
                'CoolPay: nominal pembayaran %s tidak sama dengan total pesanan %s (referensi %s). Pesanan ditahan untuk diperiksa.',
                self::rupiah($event->amount),
                self::rupiah($order->amount),
                $event->reference
            ), $changeState);
        }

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
            return new Decision(
                Decision::CANCEL,
                'sessions_ended',
                'CoolPay: semua sesi pembayaran pesanan ini berakhir tanpa pembayaran. Pesanan dibatalkan.'
            );
        }
        if ($event->type === PaymentEvent::TYPE_NEVER_STARTED) {
            return new Decision(
                Decision::CANCEL,
                'never_started',
                'CoolPay: pembayaran pesanan ini tidak pernah dimulai (tidak ada sesi pembayaran yang dibuat) dan batas waktunya sudah lewat. Pesanan dibatalkan.'
            );
        }

        // One bill ended; the session goes on and the customer can choose another method.
        $failed = $event->type === PaymentEvent::TYPE_FAILED;

        return new Decision(Decision::NOTE, $failed ? 'bill_failed' : 'bill_expired', sprintf(
            'CoolPay: tagihan %s%s %s. Pelanggan masih bisa membayar dengan metode lain sampai waktu pembayaran habis. Status pesanan tidak diubah.',
            $event->reference,
            $event->method !== null ? ' (' . $event->method . ')' : '',
            $failed ? 'gagal dibayar' : 'kedaluwarsa'
        ));
    }

    public static function rupiah(?int $amount): string
    {
        if ($amount === null) {
            return 'Rp ?';
        }

        return 'Rp ' . number_format($amount, 0, ',', '.');
    }
}
