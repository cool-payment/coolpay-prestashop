<?php

declare(strict_types=1);

namespace CoolPay\PrestaShop\Tests\Unit;

use CoolPay\PrestaShop\Logger;
use CoolPay\PrestaShop\OrderSnapshot;
use CoolPay\PrestaShop\PaymentEvent;
use CoolPay\PrestaShop\PaymentProcessor;
use CoolPay\PrestaShop\Settings;
use CoolPay\PrestaShop\StatusChecker;
use CoolPay\PrestaShop\Tests\Support\FakeOrderStore;
use PHPUnit\Framework\TestCase;

final class PaymentProcessorTest extends TestCase
{
    /** @var FakeOrderStore */
    private $store;

    protected function setUp(): void
    {
        $this->store = new FakeOrderStore();
        $this->store->addOrder(31, 'PS-31', 135000);
    }

    private function processor(): PaymentProcessor
    {
        $settings = new Settings(['sandbox' => 'cp_test_sk_' . str_repeat('k', 24)], ['sandbox' => 'cp_test_whsec_' . str_repeat('w', 24)], 'sandbox');

        return new PaymentProcessor($this->store, $settings, new Logger(static function (): void {
        }, false));
    }

    private static function paid(string $reference, int $amount = 135000, string $source = PaymentEvent::SOURCE_CALLBACK): PaymentEvent
    {
        return new PaymentEvent(PaymentEvent::TYPE_SUCCEEDED, $reference, 'PAID', 'PS-31', $amount, true, 'MRC-1', 'QRIS', null, $source);
    }

    public function testConcurrentPaymentThatLosesTheAtomicClaimBecomesADoublePayment(): void
    {
        // Another request records TEST-0001 between our snapshot and our claim.
        $this->store->beforeClaim = static function (FakeOrderStore $store): void {
            $store->orders[31]['paid_reference'] = 'TEST-0001';
            $store->orders[31]['state'] = OrderSnapshot::STATE_PAID;
            $store->beforeClaim = null;
        };

        $result = $this->processor()->process(self::paid('TEST-0002'));

        self::assertSame('applied', $result['result']);
        self::assertSame('double_payment', $result['action']);
        self::assertSame('TEST-0001', $this->store->orders[31]['paid_reference']);
        self::assertStringContainsString('Pembayaran ganda', $this->store->notes[31][0]);
        self::assertSame('double_payment', $this->store->events['31|TEST-0002|PAID']['action']);
    }

    public function testStatusCheckAndCallbackForTheSamePaymentApplyOnce(): void
    {
        $first = $this->processor()->process(self::paid('TEST-0001', 135000, PaymentEvent::SOURCE_STATUS_CHECK));
        $second = $this->processor()->process(self::paid('TEST-0001'));

        self::assertSame('applied', $first['result']);
        self::assertSame('duplicate', $second['result']);
        self::assertSame(['markPaid:TEST-0001'], $this->store->calls);
    }

    public function testTheSameReferenceForAnotherOrderIsNotADuplicate(): void
    {
        // After a move to another CoolPay account, references start again at TEST-0001.
        $this->store->addOrder(32, 'PS-32', 135000);
        $this->processor()->process(self::paid('TEST-0001'));
        $other = new PaymentEvent(PaymentEvent::TYPE_SUCCEEDED, 'TEST-0001', 'PAID', 'PS-32', 135000, true, 'MRC-2', 'QRIS', null, PaymentEvent::SOURCE_CALLBACK);

        $result = $this->processor()->process($other);

        self::assertSame('applied', $result['result']);
        self::assertSame(OrderSnapshot::STATE_PAID, $this->store->orders[32]['state']);
        self::assertSame('TEST-0001', $this->store->orders[32]['paid_reference']);
    }

    public function testLockFailureThrowsSoTheCallerAnswers5xx(): void
    {
        $this->store->lockAvailable = false;

        $this->expectException(\RuntimeException::class);
        $this->processor()->process(self::paid('TEST-0001'));
    }

    public function testStatusCheckOfACompletedSessionMarksPaid(): void
    {
        $checker = new StatusChecker(static function (string $id): array {
            return [
                'id' => $id,
                'status' => 'completed',
                'mode' => 'sandbox',
                'merchant_ref' => 'PS-31',
                'amount' => 135000,
                'payment' => ['reference' => 'TEST-0009', 'merchant_ref' => 'PS-31', 'status' => 'PAID', 'amount' => 135000, 'method' => 'QRIS', 'sandbox' => true],
            ];
        }, $this->processor());

        $result = $checker->check('sess-1', 'PS-31');

        self::assertSame('mark_paid', $result['action']);
        self::assertSame('TEST-0009', $this->store->orders[31]['paid_reference']);
        self::assertSame('status_check', PaymentEvent::SOURCE_STATUS_CHECK);
    }

    public function testStatusCheckOfAnOpenSessionChangesNothingEvenAfterAFailedBill(): void
    {
        $checker = new StatusChecker(static function (string $id): array {
            return [
                'id' => $id,
                'status' => 'open',
                'mode' => 'sandbox',
                'merchant_ref' => 'PS-31',
                'amount' => 135000,
                'payment' => ['reference' => 'TEST-0010', 'status' => 'FAILED', 'amount' => 135000],
            ];
        }, $this->processor());

        self::assertNull($checker->check('sess-1', 'PS-31'));
        self::assertSame(OrderSnapshot::STATE_AWAITING, $this->store->orders[31]['state']);
    }

    public function testStatusCheckOfAnExpiredSessionCancels(): void
    {
        $checker = new StatusChecker(static function (string $id): array {
            return ['id' => $id, 'status' => 'expired', 'mode' => 'sandbox', 'merchant_ref' => 'PS-31', 'amount' => 135000, 'payment' => null];
        }, $this->processor());

        $result = $checker->check('sess-1', 'PS-31');

        self::assertSame('cancel', $result['action']);
        self::assertSame(OrderSnapshot::STATE_CANCELLED, $this->store->orders[31]['state']);
        self::assertArrayHasKey('31|session:sess-1|EXPIRED', $this->store->events);
    }

    public function testStatusCheckRefusesASessionOfAnotherOrder(): void
    {
        $checker = new StatusChecker(static function (string $id): array {
            return ['id' => $id, 'status' => 'completed', 'mode' => 'sandbox', 'merchant_ref' => 'PS-99', 'amount' => 135000,
                'payment' => ['reference' => 'TEST-0011', 'merchant_ref' => 'PS-99', 'status' => 'PAID', 'amount' => 135000]];
        }, $this->processor());

        $result = $checker->check('sess-1', 'PS-31');

        self::assertSame('rejected', $result['result']);
        self::assertNull($this->store->orders[31]['paid_reference']);
    }

    public function testStatusCheckIsRateLimitedPerOrder(): void
    {
        self::assertTrue(StatusChecker::isDue(null, 1000));
        self::assertFalse(StatusChecker::isDue(995, 1000));
        self::assertTrue(StatusChecker::isDue(990, 1000));
    }
}
