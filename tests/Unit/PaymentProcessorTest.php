<?php

declare(strict_types=1);

namespace CoolPay\PrestaShop\Tests\Unit;

use CoolPay\PrestaShop\CheckoutSession;
use CoolPay\PrestaShop\Logger;
use CoolPay\PrestaShop\OrderSnapshot;
use CoolPay\PrestaShop\PaymentEvent;
use CoolPay\PrestaShop\PaymentProcessor;
use CoolPay\PrestaShop\Settings;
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
        $this->store->addSession(31, new CheckoutSession('sess-31', 'sandbox', 135000, time() + 3600));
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
        $this->store->addSession(32, new CheckoutSession('sess-32', 'sandbox', 135000, time() + 3600));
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

    public function testAResultFromASessionThatIsNotOneOfTheOrdersIsIgnored(): void
    {
        $this->store->addSession(31, new CheckoutSession('sess-1', 'sandbox', 135000, time() + 3600));
        $event = self::paid('TEST-0012', 135000, PaymentEvent::SOURCE_STATUS_CHECK);
        $event->sessionIds = ['sess-of-another-order'];

        $result = $this->processor()->process($event);

        self::assertSame('rejected', $result['result']);
        self::assertSame('unknown_session', $result['reason']);
        self::assertNull($this->store->orders[31]['paid_reference']);
        self::assertSame([], $this->store->events);
    }

    public function testTheEndOfAllSessionsIsIgnoredWhenTheOrderGotANewSessionMeanwhile(): void
    {
        $this->store->addSession(31, new CheckoutSession('sess-1', 'sandbox', 135000, time() - 7200));
        $this->store->addSession(31, new CheckoutSession('sess-2', 'sandbox', 135000, time() + 86400));

        $result = $this->processor()->process(PaymentEvent::sessionsEnded('PS-31', ['sess-1'], 'sandbox'));

        self::assertSame('ignored', $result['result']);
        self::assertSame('new_session', $result['reason']);
        self::assertSame(OrderSnapshot::STATE_AWAITING, $this->store->orders[31]['state']);
        self::assertSame([], $this->store->events, 'not recorded: a later check decides again');
    }

    public function testTheEndOfAllSessionsIsIgnoredWhenTheCurrentSessionIsNotInTheList(): void
    {
        // The payment page stored a new current session that the list does not have (yet): never cancel.
        $this->store->current[31] = ['id' => 'sess-new', 'token' => 'tok', 'attempt' => 2];

        $result = $this->processor()->process(PaymentEvent::sessionsEnded('PS-31', ['sess-31'], 'sandbox'));

        self::assertSame('ignored', $result['result']);
        self::assertSame('new_session', $result['reason']);
        self::assertSame(OrderSnapshot::STATE_AWAITING, $this->store->orders[31]['state']);
    }

    public function testTheEndOfAllSessionsIsIgnoredWhenOneOfThemIsCompleted(): void
    {
        $this->store->sessions[31][0]->status = CheckoutSession::COMPLETED;

        $result = $this->processor()->process(PaymentEvent::sessionsEnded('PS-31', ['sess-31'], 'sandbox'));

        self::assertSame('completed_session', $result['reason']);
        self::assertSame(OrderSnapshot::STATE_AWAITING, $this->store->orders[31]['state']);
    }

    public function testASessionIsMarkedCompletedOnlyWithItsRecordedPayment(): void
    {
        $event = self::paid('TEST-0014', 135000, PaymentEvent::SOURCE_STATUS_CHECK);
        $event->sessionIds = ['sess-31'];

        $this->processor()->process($event);

        self::assertSame(['markPaid:TEST-0014', 'session:sess-31:completed'], $this->store->calls, 'after the payment, not before');
        self::assertSame('mark_paid', $this->store->events['31|TEST-0014|PAID']['action']);
    }

    public function testALivePaymentFromASessionThatIsNotOneOfTheOrdersIsNoted(): void
    {
        $settings = new Settings(['live' => 'cp_live_sk_' . str_repeat('l', 24)], ['live' => 'cp_live_whsec_' . str_repeat('w', 24)], 'live');
        $processor = new PaymentProcessor($this->store, $settings, new Logger(static function (): void {
        }, false));
        $event = new PaymentEvent(PaymentEvent::TYPE_SUCCEEDED, 'PAY-0012', 'PAID', 'PS-31', 135000, false, null, 'QRIS', null, PaymentEvent::SOURCE_STATUS_CHECK);
        $event->sessionIds = ['sess-of-another-order'];

        $result = $processor->process($event);

        self::assertSame('unknown_session', $result['reason']);
        self::assertNull($this->store->orders[31]['paid_reference']);
        self::assertStringContainsString('ditemukan pada sesi pembayaran yang bukan milik pesanan ini', $this->store->notes[31][0]);
        self::assertSame('unknown_session', $this->store->events['31|PAY-0012|LIVE_IGNORED']['reason']);
    }

    public function testAnOrderThatCanNoLongerBeLoadedIsAPermanentConditionNotAnError(): void
    {
        $this->store->orders[31]['deleted'] = true;

        $result = $this->processor()->process(self::paid('TEST-0013'));

        self::assertSame('unknown_order', $result['result']);
        self::assertSame('order_unavailable', $result['reason']);
        self::assertSame(0, $this->store->locks, 'the lock is released');
    }

    public function testAPaidStateChangeThatFailsAfterTheClaimIsFinishedByTheRetry(): void
    {
        // The reference is claimed, then the platform's own "mark paid" step fails (a database fault, or another
        // plugin failing in it): an error, so the callback is answered 5xx and CoolPay sends it again.
        $this->store->failStateChangeOf = 31;
        try {
            $this->processor()->process(self::paid('TEST-0060'));
            self::fail('a failed state change must reach the caller');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('could not be changed', $e->getMessage());
        }
        self::assertSame('TEST-0060', $this->store->orders[31]['paid_reference'], 'claimed');
        self::assertSame(OrderSnapshot::STATE_AWAITING, $this->store->orders[31]['state']);
        self::assertSame([], $this->store->events, 'not recorded, so the retry is not a duplicate');
        self::assertSame(0, $this->store->locks, 'the lock is released');

        $result = $this->processor()->process(self::paid('TEST-0060'));

        self::assertSame('applied', $result['result']);
        self::assertSame('mark_paid', $result['action']);
        self::assertSame('repair_paid', $result['reason']);
        self::assertSame(OrderSnapshot::STATE_PAID, $this->store->orders[31]['state']);
        self::assertSame(['CoolPay: pembayaran diterima, referensi TEST-0060, metode QRIS, Rp 135.000.'], $this->store->notes[31], 'one paid note');
        self::assertSame([31], $this->store->paidTransitions, 'one move into the paid state (one payment row)');

        // A plain replay of the fully applied payment is a duplicate and changes nothing.
        $replay = $this->processor()->process(self::paid('TEST-0060'));
        self::assertSame('duplicate', $replay['result']);
        self::assertCount(1, $this->store->notes[31]);
    }

    public function testAGroupWhoseSecondOrderFailedIsFinishedByTheRetry(): void
    {
        // PrestaShop split the cart into orders 31 and 32, paid with one payment. The state change of order 32 fails
        // after order 31 was paid: the retry pays order 32 only, without a second payment for order 31.
        $this->store->siblings[31] = [32 => OrderSnapshot::STATE_AWAITING];
        $this->store->failStateChangeOf = 32;
        try {
            $this->processor()->process(self::paid('TEST-0070'));
            self::fail('a failed state change must reach the caller');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('order 32', $e->getMessage());
        }
        self::assertSame(OrderSnapshot::STATE_PAID, $this->store->orders[31]['state']);
        self::assertSame(OrderSnapshot::STATE_AWAITING, $this->store->siblings[31][32]);
        self::assertSame([], $this->store->events);

        $result = $this->processor()->process(self::paid('TEST-0070'));

        self::assertSame('applied', $result['result']);
        self::assertSame('repair_paid', $result['reason']);
        self::assertSame(OrderSnapshot::STATE_PAID, $this->store->siblings[31][32]);
        self::assertSame([31, 32], $this->store->paidTransitions, 'each order moved into the paid state once');
        self::assertCount(1, $this->store->notes[31], 'one paid note');

        $replay = $this->processor()->process(self::paid('TEST-0070'));
        self::assertSame('duplicate', $replay['result']);
        self::assertSame([31, 32], $this->store->paidTransitions);
    }
}
