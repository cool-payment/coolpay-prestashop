<?php

declare(strict_types=1);

namespace CoolPay\PrestaShop\Tests\Unit;

use CoolPay\PrestaShop\CheckoutSession;
use CoolPay\PrestaShop\Logger;
use CoolPay\PrestaShop\OrderSnapshot;
use CoolPay\PrestaShop\PaymentEvent;
use CoolPay\PrestaShop\PaymentProcessor;
use CoolPay\PrestaShop\SessionRecorder;
use CoolPay\PrestaShop\Settings;
use CoolPay\PrestaShop\StatusChecker;
use CoolPay\PrestaShop\Tests\Support\FakeOrderStore;
use PHPUnit\Framework\TestCase;

/**
 * A new session is created over HTTP outside the order lock, then stored under the lock with the order read fresh.
 * A status check (cron or a customer poll) can run while the create call is in flight; both orders of events must
 * end with the session recorded and the customer never paying an order that is already cancelled.
 */
final class SessionRecorderTest extends TestCase
{
    private const NOW = 1800000000;

    /** @var FakeOrderStore */
    private $store;

    /** @var list<string> */
    private $logs = [];

    protected function setUp(): void
    {
        $this->store = new FakeOrderStore();
        $this->store->addOrder(31, 'PS-31', 135000);
        // The first session ended: the payment page is making a second one.
        $this->store->storeSession(31, new CheckoutSession('sess-1', 'sandbox', 135000, self::NOW - 7200, 1), 'tok-1');
        $this->logs = [];
    }

    private function logger(): Logger
    {
        return new Logger(function (string $level, string $message): void {
            $this->logs[] = $message;
        }, true);
    }

    private function checker(): StatusChecker
    {
        $settings = new Settings(['sandbox' => 'cp_test_sk_' . str_repeat('k', 24)], ['sandbox' => 'cp_test_whsec_' . str_repeat('w', 24)], 'sandbox');

        return new StatusChecker(static function (string $id): array {
            // CoolPay: every session is still open without a payment.
            return ['id' => $id, 'status' => 'open', 'mode' => 'sandbox', 'merchant_ref' => 'PS-31', 'payment' => null];
        }, new PaymentProcessor($this->store, $settings, $this->logger()), $this->store, $this->logger());
    }

    public function testAStatusCheckThatCancelsFirstGetsTheSessionRecordedButNotHandedOut(): void
    {
        // The cron cancels the order while the create call for sess-2 is in flight...
        $result = $this->checker()->checkOrder(31, 'PS-31', 'sandbox', self::NOW);
        self::assertSame('cancel', $result['action']);
        self::assertSame(OrderSnapshot::STATE_CANCELLED, $this->store->orders[31]['state']);

        // ...then the answer arrives: the session is recorded (a later payment on it is found), but the customer does
        // not get it and sees the order's real state instead.
        $handOut = (new SessionRecorder($this->store, $this->logger()))->record(31, new CheckoutSession('sess-2', 'sandbox', 135000, self::NOW + 3600, 2), 'tok-2', []);

        self::assertFalse($handOut);
        self::assertSame(['sess-1', 'sess-2'], CheckoutSession::ids($this->store->sessions(31)));
        self::assertSame('sess-2', $this->store->currentSessionId(31));
        self::assertSame(0, $this->store->locks, 'the lock is released');
        self::assertStringContainsString('no longer awaits payment (cancelled): not given to the customer', end($this->logs));
    }

    public function testAStatusCheckThatDecidesAfterTheSessionIsStoredDoesNotCancel(): void
    {
        // The check read the old list (sess-1 only, ended) before the new session was stored...
        $ended = PaymentEvent::sessionsEnded('PS-31', ['sess-1'], 'sandbox');
        $handOut = (new SessionRecorder($this->store, $this->logger()))->record(31, new CheckoutSession('sess-2', 'sandbox', 135000, self::NOW + 3600, 2), 'tok-2', []);
        self::assertTrue($handOut);

        // ...and decides under the lock afterwards: the fresh list has sess-2, so the order is not cancelled.
        $settings = new Settings(['sandbox' => 'cp_test_sk_' . str_repeat('k', 24)], ['sandbox' => 'cp_test_whsec_' . str_repeat('w', 24)], 'sandbox');
        $result = (new PaymentProcessor($this->store, $settings, $this->logger()))->process($ended);

        self::assertSame('ignored', $result['result']);
        self::assertSame('new_session', $result['reason']);
        self::assertSame(OrderSnapshot::STATE_AWAITING, $this->store->orders[31]['state']);
        // And a full check now reads sess-2 (open, not past its time): still no cancel.
        self::assertNull($this->checker()->checkOrder(31, 'PS-31', 'sandbox', self::NOW));
        self::assertSame(OrderSnapshot::STATE_AWAITING, $this->store->orders[31]['state']);
    }

    public function testAnOrderCancelledWhileTheSessionIsStoredUnderTheLockIsSeenFresh(): void
    {
        // The order changes between the create call and the snapshot taken under the lock.
        $this->store->beforeSnapshot = static function (FakeOrderStore $store): void {
            $store->orders[31]['state'] = OrderSnapshot::STATE_PAID;
        };

        $handOut = (new SessionRecorder($this->store, $this->logger()))->record(31, new CheckoutSession('sess-2', 'sandbox', 135000, self::NOW + 3600, 2), 'tok-2', [
            new CheckoutSession('sess-replayed', 'sandbox', 135000, self::NOW - 60, 1),
        ]);

        self::assertFalse($handOut);
        self::assertSame(['sess-1', 'sess-replayed', 'sess-2'], CheckoutSession::ids($this->store->sessions(31)));
    }

    public function testABusyLockStoresNothingAndHandsNothingOut(): void
    {
        $this->store->lockAvailable = false;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Could not lock order 31 to store checkout session sess-2.');
        try {
            (new SessionRecorder($this->store, $this->logger()))->record(31, new CheckoutSession('sess-2', 'sandbox', 135000, self::NOW + 3600, 2), 'tok-2', []);
        } finally {
            self::assertSame(['sess-1'], CheckoutSession::ids($this->store->sessions(31)));
        }
    }
}
