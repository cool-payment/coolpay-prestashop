<?php

declare(strict_types=1);

namespace CoolPay\PrestaShop\Tests\Unit;

use CoolPay\Exception\NetworkException;
use CoolPay\PrestaShop\CheckoutSession;
use CoolPay\PrestaShop\Logger;
use CoolPay\PrestaShop\OrderSnapshot;
use CoolPay\PrestaShop\PaymentProcessor;
use CoolPay\PrestaShop\Settings;
use CoolPay\PrestaShop\StatusChecker;
use CoolPay\PrestaShop\Tests\Support\FakeOrderStore;
use PHPUnit\Framework\TestCase;

/**
 * The fallback status check over every session of an order (callbacks blocked by a firewall).
 */
final class StatusCheckerTest extends TestCase
{
    private const NOW = 1800000000;

    /** @var FakeOrderStore */
    private $store;

    /** @var array<string, array<string, mixed>> session answers of CoolPay by id */
    private $answers = [];

    /** @var list<string> */
    private $reads = [];

    protected function setUp(): void
    {
        $this->store = new FakeOrderStore();
        $this->store->addOrder(31, 'PS-31', 135000);
        $this->answers = [];
        $this->reads = [];
    }

    private function checker(string $mode = 'sandbox'): StatusChecker
    {
        $settings = new Settings(
            ['sandbox' => 'cp_test_sk_' . str_repeat('k', 24), 'live' => 'cp_live_sk_' . str_repeat('l', 24)],
            ['sandbox' => 'cp_test_whsec_' . str_repeat('w', 24), 'live' => 'cp_live_whsec_' . str_repeat('v', 24)],
            $mode
        );
        $logger = new Logger(static function (): void {
        }, false);

        return new StatusChecker(function (string $id): array {
            $this->reads[] = $id;
            if (!isset($this->answers[$id])) {
                throw new NetworkException('Could not reach CoolPay.');
            }

            return $this->answers[$id];
        }, new PaymentProcessor($this->store, $settings, $logger), $this->store, $logger);
    }

    private function session(string $id, int $expiresIn, string $mode = 'sandbox'): void
    {
        $this->store->addSession(31, new CheckoutSession($id, $mode, 135000, self::NOW + $expiresIn));
    }

    private function answer(string $id, string $status, ?array $payment = null, string $merchantRef = 'PS-31'): void
    {
        $this->answers[$id] = ['id' => $id, 'status' => $status, 'mode' => 'sandbox', 'merchant_ref' => $merchantRef, 'amount' => 135000, 'payment' => $payment];
    }

    private static function paidBill(string $reference, string $merchantRef = 'PS-31'): array
    {
        return ['reference' => $reference, 'merchant_ref' => $merchantRef, 'status' => 'PAID', 'amount' => 135000, 'method' => 'QRIS', 'sandbox' => true];
    }

    public function testAPaymentOnAnOlderStillOpenSessionPaysTheOrder(): void
    {
        // The customer paid the first session's VA after a second session was created.
        $this->session('sess-1', 600);
        $this->session('sess-2', 86000);
        $this->answer('sess-1', 'completed', self::paidBill('TEST-0009'));
        $this->answer('sess-2', 'open');

        $result = $this->checker()->checkOrder(31, 'PS-31', 'sandbox', self::NOW);

        self::assertSame('applied', $result['result']);
        self::assertSame('mark_paid', $result['action']);
        self::assertSame(['sess-2', 'sess-1'], $this->reads, 'every open session is read, newest first');
        self::assertSame('TEST-0009', $this->store->orders[31]['paid_reference']);
        self::assertSame(CheckoutSession::COMPLETED, $this->store->sessions[31][0]->status);
    }

    public function testAnOpenSessionWithAFailedBillChangesNothing(): void
    {
        $this->session('sess-1', 3600);
        $this->answer('sess-1', 'open', ['reference' => 'TEST-0010', 'status' => 'FAILED', 'amount' => 135000]);

        self::assertNull($this->checker()->checkOrder(31, 'PS-31', 'sandbox', self::NOW));
        self::assertSame(OrderSnapshot::STATE_AWAITING, $this->store->orders[31]['state']);
        self::assertSame([], $this->store->events);
    }

    public function testTheOrderIsCancelledOnlyWhenEverySessionHasEnded(): void
    {
        $this->session('sess-1', -7200);
        $this->session('sess-2', 3600);
        $this->answer('sess-1', 'expired');
        $this->answer('sess-2', 'open');

        // One session still open: the order waits.
        self::assertNull($this->checker()->checkOrder(31, 'PS-31', 'sandbox', self::NOW));
        self::assertSame(OrderSnapshot::STATE_AWAITING, $this->store->orders[31]['state']);
        self::assertSame(CheckoutSession::EXPIRED, $this->store->sessions[31][0]->status);

        // Later the second one ends too: cancelled, once, with a note.
        $this->answer('sess-2', 'expired');
        $this->reads = [];
        $result = $this->checker()->checkOrder(31, 'PS-31', 'sandbox', self::NOW + 7200);

        self::assertSame(['sess-2'], $this->reads, 'a session already read as expired is not read again');
        self::assertSame('cancel', $result['action']);
        self::assertSame('sessions_ended', $result['reason']);
        self::assertSame(OrderSnapshot::STATE_CANCELLED, $this->store->orders[31]['state']);
        self::assertSame('CoolPay: semua sesi pembayaran pesanan ini berakhir tanpa pembayaran. Pesanan dibatalkan.', $this->store->notes[31][0]);
        self::assertArrayHasKey('31|sessions:sess-2|EXPIRED', $this->store->events);
    }

    public function testAnUnpaidSessionPastItsStoredEndTimeCountsAsEnded(): void
    {
        // CoolPay shows no payment, and the end time CoolPay gave for the session has passed (with clock grace).
        $this->session('sess-1', -(CheckoutSession::CLOCK_GRACE_SECONDS + 1));
        $this->answer('sess-1', 'open');

        $result = $this->checker()->checkOrder(31, 'PS-31', 'sandbox', self::NOW);

        self::assertSame('cancel', $result['action']);

        // Within the clock grace it does not.
        $this->setUp();
        $this->session('sess-1', -60);
        $this->answer('sess-1', 'open');
        self::assertNull($this->checker()->checkOrder(31, 'PS-31', 'sandbox', self::NOW));
    }

    public function testASessionThatCouldNotBeReadKeepsTheOrderOpen(): void
    {
        $this->session('sess-1', -7200);
        $this->session('sess-2', -3600);
        $this->answer('sess-1', 'expired');
        // sess-2: CoolPay cannot be reached.

        self::assertNull($this->checker()->checkOrder(31, 'PS-31', 'sandbox', self::NOW));
        self::assertSame(OrderSnapshot::STATE_AWAITING, $this->store->orders[31]['state']);
    }

    public function testThePaymentPageNeverCancels(): void
    {
        $this->session('sess-1', -7200);
        $this->answer('sess-1', 'expired');

        self::assertNull($this->checker()->checkOrder(31, 'PS-31', 'sandbox', self::NOW, false));
        self::assertSame(OrderSnapshot::STATE_AWAITING, $this->store->orders[31]['state']);
    }

    public function testSessionsOfTheOtherModeAreNotReadAndCountOnlyByTheirEndTime(): void
    {
        $this->session('sess-live', 3600, 'live');
        $this->session('sess-1', -7200);
        $this->answer('sess-1', 'expired');

        self::assertNull($this->checker()->checkOrder(31, 'PS-31', 'sandbox', self::NOW));
        self::assertSame(['sess-1'], $this->reads, 'the sandbox key cannot read a live session');

        $result = $this->checker()->checkOrder(31, 'PS-31', 'sandbox', self::NOW + 7200);
        self::assertSame('cancel', $result['action']);
    }

    public function testASessionAnsweringForAnotherOrderIsIgnored(): void
    {
        $this->session('sess-1', 3600);
        $this->answer('sess-1', 'completed', self::paidBill('TEST-0011', 'PS-99'), 'PS-99');

        self::assertNull($this->checker()->checkOrder(31, 'PS-31', 'sandbox', self::NOW));
        self::assertNull($this->store->orders[31]['paid_reference']);

        // A payment naming another merchant_ref inside a session of this order is ignored as well.
        $this->answer('sess-1', 'completed', self::paidBill('TEST-0011', 'PS-99'));
        self::assertNull($this->checker()->checkOrder(31, 'PS-31', 'sandbox', self::NOW));
        self::assertNull($this->store->orders[31]['paid_reference']);
    }

    public function testAtMostFiveSessionsAreReadPerCheck(): void
    {
        for ($i = 1; $i <= 7; $i++) {
            $this->session('sess-' . $i, -7200);
            $this->answer('sess-' . $i, 'expired');
        }

        self::assertNull($this->checker()->checkOrder(31, 'PS-31', 'sandbox', self::NOW), 'two sessions are still unread');
        self::assertSame(['sess-7', 'sess-6', 'sess-5', 'sess-4', 'sess-3'], $this->reads);
        $result = $this->checker()->checkOrder(31, 'PS-31', 'sandbox', self::NOW);
        self::assertSame('cancel', $result['action']);
    }

    public function testNoSessionNoCancel(): void
    {
        self::assertNull($this->checker()->checkOrder(31, 'PS-31', 'sandbox', self::NOW));
        self::assertSame([], $this->reads);
    }

    public function testStatusCheckIsRateLimitedPerOrder(): void
    {
        self::assertTrue(StatusChecker::isDue(null, 1000));
        self::assertFalse(StatusChecker::isDue(995, 1000));
        self::assertTrue(StatusChecker::isDue(990, 1000));
    }
}
