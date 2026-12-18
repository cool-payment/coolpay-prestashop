<?php

declare(strict_types=1);

namespace CoolPay\PrestaShop\Tests\Unit;

use CoolPay\PrestaShop\Decision;
use CoolPay\PrestaShop\DecisionEngine;
use CoolPay\PrestaShop\OrderSnapshot;
use CoolPay\PrestaShop\PaymentEvent;
use PHPUnit\Framework\TestCase;

final class DecisionEngineTest extends TestCase
{
    private static function order(string $state = OrderSnapshot::STATE_AWAITING, ?string $paidReference = null, ?int $amount = 60000, string $currency = 'IDR'): OrderSnapshot
    {
        return new OrderSnapshot(7, 'PS-7', $state, $amount, $paidReference, $currency);
    }

    private static function paid(string $reference = 'TEST-0001', int $amount = 60000, ?bool $sandbox = true, ?string $merchantCode = 'MRC-1234567'): PaymentEvent
    {
        return new PaymentEvent(PaymentEvent::TYPE_SUCCEEDED, $reference, 'PAID', 'PS-7', $amount, $sandbox, $merchantCode, 'VA_BCA');
    }

    private static function failure(string $type, string $reference = 'TEST-0001'): PaymentEvent
    {
        $status = $type === PaymentEvent::TYPE_FAILED ? 'FAILED' : 'EXPIRED';

        return new PaymentEvent($type, $reference, $status, 'PS-7', 60000, true, 'MRC-1234567', 'VA_BCA');
    }

    public function testPaymentMarksAnAwaitingOrderPaid(): void
    {
        $decision = DecisionEngine::decide(self::order(), self::paid(), 'sandbox', 'MRC-1234567');

        self::assertSame(Decision::MARK_PAID, $decision->action);
        self::assertSame('paid', $decision->reason);
        self::assertSame('CoolPay: pembayaran diterima, referensi TEST-0001, metode VA_BCA, Rp 60.000.', $decision->note);
    }

    public function testSamePaymentAgainChangesNothing(): void
    {
        $decision = DecisionEngine::decide(self::order(OrderSnapshot::STATE_PAID, 'TEST-0001'), self::paid(), 'sandbox');

        self::assertSame(Decision::IGNORE, $decision->action);
        self::assertSame('already_paid', $decision->reason);
        self::assertNull($decision->note);
    }

    public function testSamePaymentRepairsAnOrderWhoseStateChangeDidNotFinish(): void
    {
        $decision = DecisionEngine::decide(self::order(OrderSnapshot::STATE_AWAITING, 'TEST-0001'), self::paid(), 'sandbox');

        self::assertSame(Decision::MARK_PAID, $decision->action);
        self::assertSame('repair_paid', $decision->reason);
        // The note comes last in "mark paid", so the failed attempt never wrote it.
        self::assertSame('CoolPay: pembayaran diterima, referensi TEST-0001, metode VA_BCA, Rp 60.000.', $decision->note);
    }

    public function testSamePaymentFinishesAGroupWhoseOtherOrderStillAwaitsPayment(): void
    {
        // A cart split into several orders: the first one is paid, another still awaits payment after a fault.
        $order = new OrderSnapshot(7, 'PS-7', OrderSnapshot::STATE_PAID, 60000, 'TEST-0001', 'IDR', true);

        $decision = DecisionEngine::decide($order, self::paid(), 'sandbox');

        self::assertSame(Decision::MARK_PAID, $decision->action);
        self::assertSame('repair_paid', $decision->reason);
    }

    public function testSecondPaidReferenceIsADuplicatePaymentWithoutStateChange(): void
    {
        $decision = DecisionEngine::decide(self::order(OrderSnapshot::STATE_PAID, 'TEST-0001'), self::paid('TEST-0002'), 'sandbox');

        self::assertSame(Decision::DOUBLE_PAYMENT, $decision->action);
        self::assertStringContainsString('Pembayaran ganda', (string) $decision->note);
        self::assertStringContainsString('TEST-0002', (string) $decision->note);
        self::assertStringContainsString('TEST-0001', (string) $decision->note);
    }

    public function testLateExpiryOrFailureAfterPaymentIsIgnored(): void
    {
        foreach ([PaymentEvent::TYPE_EXPIRED, PaymentEvent::TYPE_FAILED, PaymentEvent::TYPE_SESSION_EXPIRED] as $type) {
            $decision = DecisionEngine::decide(self::order(OrderSnapshot::STATE_PAID, 'TEST-0001'), self::failure($type, 'TEST-0003'), 'sandbox');
            self::assertSame(Decision::IGNORE, $decision->action, $type);
            self::assertSame('failure_after_payment', $decision->reason, $type);
        }
        // Even when the merchant already moved the paid order on (shipped).
        $decision = DecisionEngine::decide(self::order(OrderSnapshot::STATE_OTHER, 'TEST-0001'), self::failure(PaymentEvent::TYPE_EXPIRED), 'sandbox');
        self::assertSame(Decision::IGNORE, $decision->action);
    }

    public function testAFailedOrExpiredBillOnlyAddsAStaffNote(): void
    {
        // A bill ends, the session goes on: the customer can still choose another method (popup-checkout.md 7).
        $failed = DecisionEngine::decide(self::order(), self::failure(PaymentEvent::TYPE_FAILED), 'sandbox');
        self::assertSame(Decision::NOTE, $failed->action);
        self::assertSame('bill_failed', $failed->reason);
        self::assertSame('CoolPay: tagihan TEST-0001 (VA_BCA) gagal dibayar. Pelanggan masih bisa membayar dengan metode lain sampai waktu pembayaran habis. Status pesanan tidak diubah.', $failed->note);

        $expired = DecisionEngine::decide(self::order(), self::failure(PaymentEvent::TYPE_EXPIRED), 'sandbox');
        self::assertSame(Decision::NOTE, $expired->action);
        self::assertSame('bill_expired', $expired->reason);
        self::assertSame('CoolPay: tagihan TEST-0001 (VA_BCA) kedaluwarsa. Pelanggan masih bisa membayar dengan metode lain sampai waktu pembayaran habis. Status pesanan tidak diubah.', $expired->note);
    }

    public function testTheEndOfEverySessionCancelsAnAwaitingOrder(): void
    {
        $event = PaymentEvent::sessionsEnded('PS-7', ['s-1', 's-2'], 'sandbox');
        $decision = DecisionEngine::decide(self::order(), $event, 'sandbox');

        self::assertSame(Decision::CANCEL, $decision->action);
        self::assertSame('sessions_ended', $decision->reason);
        self::assertSame('CoolPay: semua sesi pembayaran pesanan ini berakhir tanpa pembayaran. Pesanan dibatalkan.', $decision->note);
        self::assertSame('sessions:s-2', $event->reference);
        self::assertSame(['s-1', 's-2'], $event->sessionIds);
    }

    public function testAnAwaitingOrderWhosePaymentNeverStartedIsCancelled(): void
    {
        $event = PaymentEvent::neverStarted('PS-7', 'sandbox');
        $decision = DecisionEngine::decide(self::order(), $event, 'sandbox');

        self::assertSame(Decision::CANCEL, $decision->action);
        self::assertSame('never_started', $decision->reason);
        self::assertSame('CoolPay: pembayaran pesanan ini tidak pernah dimulai (tidak ada sesi pembayaran yang dibuat) dan batas waktunya sudah lewat. Pesanan dibatalkan.', $decision->note);
        self::assertSame('never_started', $event->reference);
        self::assertSame([], $event->sessionIds);
        self::assertSame(PaymentEvent::SOURCE_STATUS_CHECK, $event->source);

        // A claimed payment, or an order no longer awaiting payment, is never cancelled by it.
        self::assertSame('failure_after_payment', DecisionEngine::decide(self::order(OrderSnapshot::STATE_AWAITING, 'TEST-0001'), $event, 'sandbox')->reason);
        self::assertSame('not_awaiting', DecisionEngine::decide(self::order(OrderSnapshot::STATE_CANCELLED), $event, 'sandbox')->reason);
    }

    public function testFailureNeverTouchesAnOrderThatIsNotAwaitingPayment(): void
    {
        foreach ([OrderSnapshot::STATE_CANCELLED, OrderSnapshot::STATE_HOLD, OrderSnapshot::STATE_OTHER, OrderSnapshot::STATE_PAID] as $state) {
            $decision = DecisionEngine::decide(self::order($state), self::failure(PaymentEvent::TYPE_FAILED), 'sandbox');
            self::assertSame(Decision::IGNORE, $decision->action, $state);
            self::assertSame('not_awaiting', $decision->reason, $state);
        }
    }

    public function testAPaymentForAnOrderNotInRupiahIsHeldNeverPaid(): void
    {
        $decision = DecisionEngine::decide(self::order(OrderSnapshot::STATE_AWAITING, null, 60000, 'usd'), self::paid('TEST-0008'), 'sandbox');

        self::assertSame(Decision::HOLD, $decision->action);
        self::assertSame('currency_mismatch', $decision->reason);
        self::assertTrue($decision->changeState);
        self::assertSame('CoolPay: pembayaran Rp 60.000 (referensi TEST-0008) diterima untuk pesanan dalam mata uang USD, bukan rupiah. Pesanan ditahan untuk diperiksa.', $decision->note);

        // Also on a cancelled order (a late payment) and whatever the amount.
        self::assertSame(Decision::HOLD, DecisionEngine::decide(self::order(OrderSnapshot::STATE_CANCELLED, null, 60000, 'EUR'), self::paid('TEST-0008'), 'sandbox')->action);
        self::assertSame(Decision::HOLD, DecisionEngine::decide(self::order(OrderSnapshot::STATE_AWAITING, null, null, 'USD'), self::paid('TEST-0008'), 'sandbox')->action);
    }

    public function testAmountMismatchHoldsTheOrderForReview(): void
    {
        $decision = DecisionEngine::decide(self::order(), self::paid('TEST-0004', 50000), 'sandbox');

        self::assertSame(Decision::HOLD, $decision->action);
        self::assertTrue($decision->changeState);
        self::assertSame('CoolPay: nominal pembayaran Rp 50.000 tidak sama dengan total pesanan Rp 60.000 (referensi TEST-0004). Pesanan ditahan untuk diperiksa.', $decision->note);

        // A merchant-handled order only gets the note.
        $other = DecisionEngine::decide(self::order(OrderSnapshot::STATE_OTHER), self::paid('TEST-0004', 50000), 'sandbox');
        self::assertSame(Decision::HOLD, $other->action);
        self::assertFalse($other->changeState);

        // No amount at all is a mismatch too, in the event or in the order (a total that is not whole rupiah).
        $missing = DecisionEngine::decide(self::order(), new PaymentEvent(PaymentEvent::TYPE_SUCCEEDED, 'TEST-0005', 'PAID', 'PS-7', null, true), 'sandbox');
        self::assertSame(Decision::HOLD, $missing->action);
        self::assertSame(Decision::HOLD, DecisionEngine::decide(self::order(OrderSnapshot::STATE_AWAITING, null, null), self::paid(), 'sandbox')->action);
    }

    public function testLatePaymentOnACancelledOrderStillMarksItPaid(): void
    {
        $decision = DecisionEngine::decide(self::order(OrderSnapshot::STATE_CANCELLED), self::paid(), 'sandbox');

        self::assertSame(Decision::MARK_PAID, $decision->action);
        self::assertSame('late_payment', $decision->reason);
        self::assertStringContainsString('terlambat', (string) $decision->note);
    }

    public function testPaymentAfterAHoldMarksPaidAndPointsToTheHeldPayment(): void
    {
        $decision = DecisionEngine::decide(self::order(OrderSnapshot::STATE_HOLD), self::paid('TEST-0006'), 'sandbox');

        self::assertSame(Decision::MARK_PAID, $decision->action);
        self::assertSame('paid_after_hold', $decision->reason);
    }

    public function testPaymentOnAnOrderTheMerchantMovedOnIsRecordedWithoutStateChange(): void
    {
        foreach ([OrderSnapshot::STATE_OTHER, OrderSnapshot::STATE_PAID] as $state) {
            $decision = DecisionEngine::decide(self::order($state), self::paid(), 'sandbox');
            self::assertSame(Decision::RECORD_PAYMENT, $decision->action, $state);
        }
    }

    public function testEventOfAnotherModeIsRejected(): void
    {
        $live = DecisionEngine::decide(self::order(), self::paid('PAY-0001', 60000, false), 'sandbox');
        self::assertSame(Decision::REJECT, $live->action);
        self::assertSame('mode_mismatch', $live->reason);

        $sandbox = DecisionEngine::decide(self::order(), self::paid('TEST-0001', 60000, true), 'live');
        self::assertSame(Decision::REJECT, $sandbox->action);

        // An event whose mode is unknown never marks an order paid.
        self::assertSame(Decision::REJECT, DecisionEngine::decide(self::order(), self::paid('TEST-0001', 60000, null), 'sandbox')->action);
        self::assertSame(Decision::REJECT, DecisionEngine::decide(self::order(), self::paid('TEST-0001', 60000, true), null)->action);
    }

    public function testTheMerchantCodeNeverDropsAPayment(): void
    {
        // A verified signature proves the callback; the code in it is not judged here (see MerchantCode).
        $decision = DecisionEngine::decide(self::order(), self::paid('TEST-0001', 60000, true, 'MRC-7654321'), 'sandbox');

        self::assertSame(Decision::MARK_PAID, $decision->action);
    }

    public function testRupiahFormat(): void
    {
        self::assertSame('Rp 100.000.000', DecisionEngine::rupiah(100000000));
        self::assertSame('Rp 10.000', DecisionEngine::rupiah(10000));
        self::assertSame('Rp ?', DecisionEngine::rupiah(null));
    }
}
