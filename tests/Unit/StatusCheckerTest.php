<?php

declare(strict_types=1);

namespace CoolPay\PrestaShop\Tests\Unit;

use CoolPay\Exception\NetworkException;
use CoolPay\PrestaShop\CheckoutSession;
use CoolPay\PrestaShop\Logger;
use CoolPay\PrestaShop\OrderSnapshot;
use CoolPay\PrestaShop\PaymentProcessor;
use CoolPay\PrestaShop\SessionRecorder;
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

    /** @var callable|null runs during a read, to simulate a concurrent request */
    private $duringRead;

    protected function setUp(): void
    {
        $this->store = new FakeOrderStore();
        $this->store->addOrder(31, 'PS-31', 135000);
        $this->answers = [];
        $this->reads = [];
        $this->duringRead = null;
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
            if ($this->duringRead !== null) {
                ($this->duringRead)($id);
            }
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

    public function testAPaymentWhoseApplicationFailedIsReadAgainAndTheOrderIsNeverCancelled(): void
    {
        // The only session ended by its stored time, but CoolPay says it was paid. The first check cannot take the
        // order lock (a callback holds it): the payment is not recorded and the session must not count as ended.
        $this->session('sess-1', -7200);
        $this->answer('sess-1', 'completed', self::paidBill('TEST-0020'));
        $this->store->lockAvailable = false;

        try {
            $this->checker()->checkOrder(31, 'PS-31', 'sandbox', self::NOW);
            self::fail('the lock failure must reach the caller');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Could not lock order 31', $e->getMessage());
        }
        self::assertSame(CheckoutSession::OPEN, $this->store->sessions[31][0]->status, 'not completed before the payment is recorded');
        self::assertSame(OrderSnapshot::STATE_AWAITING, $this->store->orders[31]['state']);

        // The customer's next poll: the session is read again and the payment applied; the order is never cancelled.
        $this->store->lockAvailable = true;
        $this->reads = [];
        $result = $this->checker()->checkOrder(31, 'PS-31', 'sandbox', self::NOW + 10);

        self::assertSame(['sess-1'], $this->reads);
        self::assertSame('applied', $result['result']);
        self::assertSame(OrderSnapshot::STATE_PAID, $this->store->orders[31]['state']);
        self::assertSame('TEST-0020', $this->store->orders[31]['paid_reference']);
        self::assertSame(CheckoutSession::COMPLETED, $this->store->sessions[31][0]->status);
        self::assertNotContains('cancel', $this->store->calls);

        // And later checks never cancel it either.
        self::assertNull($this->checker()->checkOrder(31, 'PS-31', 'sandbox', self::NOW + 86400));
        self::assertSame(OrderSnapshot::STATE_PAID, $this->store->orders[31]['state']);
    }

    public function testAnAwaitingOrderWithACompletedSessionIsNeverCancelled(): void
    {
        // A completed session means a recorded payment; an order that still awaits payment with one (staff moved it
        // back, for example) is left to staff.
        $this->store->addSession(31, new CheckoutSession('sess-1', 'sandbox', 135000, self::NOW - 7200, 1, CheckoutSession::COMPLETED));
        $this->session('sess-2', -7200);
        $this->answer('sess-2', 'expired');

        self::assertNull($this->checker()->checkOrder(31, 'PS-31', 'sandbox', self::NOW));
        self::assertSame(OrderSnapshot::STATE_AWAITING, $this->store->orders[31]['state']);
        self::assertSame([], $this->store->events);
    }

    public function testAnOrderWithANotedLivePaymentIsNeverCancelledAutomatically(): void
    {
        // A live payment was noted on the order (the shop was in test mode): staff decide, the cron does not cancel.
        $this->store->events['31|PAY-0005|LIVE_IGNORED'] = ['order_id' => 31, 'action' => 'note', 'reason' => 'live_payment_in_test_mode'];
        $this->session('sess-1', -7200);
        $this->answer('sess-1', 'expired');

        $result = $this->checker()->checkOrder(31, 'PS-31', 'sandbox', self::NOW);
        $this->checker()->checkOrder(31, 'PS-31', 'sandbox', self::NOW + 600);

        self::assertSame('applied', $result['result']);
        self::assertSame('note', $result['action']);
        self::assertSame('live_payment_noted', $result['reason']);
        self::assertSame(OrderSnapshot::STATE_AWAITING, $this->store->orders[31]['state']);
        self::assertNotContains('cancel', $this->store->calls);
        self::assertCount(1, $this->store->notes[31], 'one note');
        self::assertStringContainsString('tidak dibatalkan otomatis karena ada pembayaran live', $this->store->notes[31][0]);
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

    public function testALiveSessionThatTestModeCannotReadNeverEndsByItsClock(): void
    {
        // The shop went back to test mode while a live session was open: the test key cannot read it, and it may
        // hold real money. Its end time passed long ago and the sandbox session ended, yet the order is not cancelled.
        $this->session('sess-live', -86400, 'live');
        $this->session('sess-1', -7200);
        $this->answer('sess-1', 'expired');

        self::assertNull($this->checker('sandbox')->checkOrder(31, 'PS-31', 'sandbox', self::NOW));
        self::assertSame(['sess-1'], $this->reads, 'the sandbox key cannot read a live session');
        self::assertNull($this->checker('sandbox')->checkOrder(31, 'PS-31', 'sandbox', self::NOW + 7 * 86400));
        self::assertSame(OrderSnapshot::STATE_AWAITING, $this->store->orders[31]['state']);
        self::assertSame([], $this->store->events);
        self::assertSame([], $this->store->notes, 'no note on every check');

        // Back in live mode the live session is read: it ended without a payment, so the order is cancelled.
        $this->answer('sess-live', 'expired');
        $this->reads = [];
        $result = $this->checker('live')->checkOrder(31, 'PS-31', 'live', self::NOW + 7 * 86400 + 10);

        self::assertSame(['sess-live'], $this->reads);
        self::assertSame('cancel', $result['action']);
        self::assertSame(OrderSnapshot::STATE_CANCELLED, $this->store->orders[31]['state']);
    }

    public function testASandboxSessionOfAShopInLiveModeEndsByItsClock(): void
    {
        // The shop moved from test mode to live: the live key cannot read the old sandbox session, which only held
        // test money, so it counts as ended once its own end time (plus the clock grace) passed.
        $this->session('sess-test', 3600);
        $this->session('sess-live', -7200, 'live');
        $this->answer('sess-live', 'expired');

        self::assertNull($this->checker('live')->checkOrder(31, 'PS-31', 'live', self::NOW), 'the sandbox session is still within its time');
        self::assertSame(['sess-live'], $this->reads, 'the live key cannot read a sandbox session');

        $result = $this->checker('live')->checkOrder(31, 'PS-31', 'live', self::NOW + 3600 + CheckoutSession::CLOCK_GRACE_SECONDS);
        self::assertSame('cancel', $result['action']);
        self::assertSame(OrderSnapshot::STATE_CANCELLED, $this->store->orders[31]['state']);
    }

    public function testAnExpiredReadCountsOnlyAfterTheSessionsOwnEndTime(): void
    {
        // CoolPay turns an expired session into completed when a payment lands late: before the session's own end
        // time (plus the clock grace) an expired read is unsure, nothing is stored, and the next check reads again.
        $this->session('sess-1', 600);
        $this->answer('sess-1', 'expired');

        self::assertNull($this->checker()->checkOrder(31, 'PS-31', 'sandbox', self::NOW));
        self::assertSame(CheckoutSession::OPEN, $this->store->sessions[31][0]->status);
        $this->reads = [];
        self::assertNull($this->checker()->checkOrder(31, 'PS-31', 'sandbox', self::NOW + 600 + CheckoutSession::CLOCK_GRACE_SECONDS - 1));
        self::assertSame(['sess-1'], $this->reads, 'read again');
        self::assertSame(CheckoutSession::OPEN, $this->store->sessions[31][0]->status);
        self::assertSame(OrderSnapshot::STATE_AWAITING, $this->store->orders[31]['state']);
        self::assertSame([], $this->store->events);

        // From its end time plus the grace on, the expired read ends the session.
        $result = $this->checker()->checkOrder(31, 'PS-31', 'sandbox', self::NOW + 600 + CheckoutSession::CLOCK_GRACE_SECONDS);
        self::assertSame('cancel', $result['action']);
        self::assertSame(CheckoutSession::EXPIRED, $this->store->sessions[31][0]->status);
    }

    public function testAnExpiredReadBeforeTheEndTimeLetsALatePaymentThrough(): void
    {
        $this->session('sess-1', 600);
        $this->answer('sess-1', 'expired');
        self::assertNull($this->checker()->checkOrder(31, 'PS-31', 'sandbox', self::NOW));

        // The payment landed late: CoolPay now shows the session completed, and the order is paid.
        $this->answer('sess-1', 'completed', self::paidBill('TEST-0030'));
        $result = $this->checker()->checkOrder(31, 'PS-31', 'sandbox', self::NOW + 10);

        self::assertSame('applied', $result['result']);
        self::assertSame(OrderSnapshot::STATE_PAID, $this->store->orders[31]['state']);
        self::assertSame(CheckoutSession::COMPLETED, $this->store->sessions[31][0]->status);
    }

    public function testTheExpiredMarkerNeverOverwritesACompletedSession(): void
    {
        // A callback records the payment of the session while the check reads it (the read happens before the order
        // lock): the expired answer that comes back does not overwrite completed, and the order is not cancelled.
        $this->session('sess-1', -7200);
        $this->answer('sess-1', 'expired');
        $this->duringRead = function (string $id): void {
            $this->store->orders[31]['paid_reference'] = 'TEST-0031';
            $this->store->orders[31]['state'] = OrderSnapshot::STATE_PAID;
            $this->store->setSessionStatus(31, $id, CheckoutSession::COMPLETED);
        };

        self::assertNull($this->checker()->checkOrder(31, 'PS-31', 'sandbox', self::NOW));
        self::assertSame(CheckoutSession::COMPLETED, $this->store->sessions[31][0]->status);
        self::assertSame(OrderSnapshot::STATE_PAID, $this->store->orders[31]['state']);
        self::assertNotContains('cancel', $this->store->calls);
    }

    public function testAPaidStateChangeThatFailsAfterTheClaimIsFinishedByTheNextCheck(): void
    {
        // The payment is claimed, then the platform's own state change fails (a database fault, or another plugin
        // failing in it): the check is an error, the session stays open, and the next check finishes the payment.
        $this->session('sess-1', 3600);
        $this->answer('sess-1', 'completed', self::paidBill('TEST-0040'));
        $this->store->failStateChangeOf = 31;

        try {
            $this->checker()->checkOrder(31, 'PS-31', 'sandbox', self::NOW);
            self::fail('a failed state change must reach the caller');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('could not be changed', $e->getMessage());
        }
        self::assertSame('TEST-0040', $this->store->orders[31]['paid_reference'], 'claimed');
        self::assertSame(OrderSnapshot::STATE_AWAITING, $this->store->orders[31]['state']);
        self::assertSame(CheckoutSession::OPEN, $this->store->sessions[31][0]->status, 'not completed while the order is not paid');
        self::assertSame([], $this->store->events, 'not recorded');

        $this->reads = [];
        $result = $this->checker()->checkOrder(31, 'PS-31', 'sandbox', self::NOW + 10);

        self::assertSame(['sess-1'], $this->reads, 'read again');
        self::assertSame('applied', $result['result']);
        self::assertSame('repair_paid', $result['reason']);
        self::assertSame(OrderSnapshot::STATE_PAID, $this->store->orders[31]['state']);
        self::assertSame(CheckoutSession::COMPLETED, $this->store->sessions[31][0]->status);
        self::assertSame(['CoolPay: pembayaran diterima, referensi TEST-0040, metode QRIS, Rp 135.000.'], $this->store->notes[31], 'one paid note');
    }

    public function testAnOrderWithAClaimedPaymentThatIsNotPaidIsNeverCancelled(): void
    {
        // The reference was claimed but the platform's state change failed, so the order still awaits payment. All
        // its sessions ended, yet it is not cancelled: the payment is finished by the next callback or check.
        $this->store->orders[31]['paid_reference'] = 'TEST-0050';
        $this->session('sess-1', -7200);
        $this->answer('sess-1', 'expired');

        $result = $this->checker()->checkOrder(31, 'PS-31', 'sandbox', self::NOW);

        self::assertSame('ignored', $result['result']);
        self::assertSame('failure_after_payment', $result['reason']);
        self::assertSame(OrderSnapshot::STATE_AWAITING, $this->store->orders[31]['state']);
        self::assertNotContains('cancel', $this->store->calls);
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

    public function testAnOrderWhosePaymentNeverStartedIsCancelledWithoutReadingCoolPay(): void
    {
        // No session in any mode (the customer left before the payment page made one): nothing to read.
        $result = $this->checker()->cancelNeverStarted('PS-31', 'sandbox');
        $again = $this->checker()->cancelNeverStarted('PS-31', 'sandbox');

        self::assertSame(['result' => 'applied', 'action' => 'cancel', 'reason' => 'never_started', 'order_id' => 31], $result);
        self::assertSame('duplicate', $again['result']);
        self::assertSame([], $this->reads, 'no CoolPay request');
        self::assertSame(OrderSnapshot::STATE_CANCELLED, $this->store->orders[31]['state']);
        self::assertSame(['CoolPay: pembayaran pesanan ini tidak pernah dimulai (tidak ada sesi pembayaran yang dibuat) dan batas waktunya sudah lewat. Pesanan dibatalkan.'], $this->store->notes[31]);
        self::assertSame(['order_id' => 31, 'action' => 'cancel', 'reason' => 'never_started'], $this->store->events['31|never_started|EXPIRED']);
        self::assertSame(0, $this->store->locks, 'the lock is released');
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function startedSessions(): array
    {
        return [
            'sandbox session' => ['sandbox', false],
            'live session (the shop is in test mode)' => ['live', false],
            'current session only' => ['sandbox', true],
        ];
    }

    /**
     * @dataProvider startedSessions
     */
    public function testAnOrderWithASessionOfAnyModeIsNotCancelledAsNeverStarted(string $mode, bool $currentOnly): void
    {
        if ($currentOnly) {
            $this->store->current[31] = ['id' => 'sess-1', 'token' => 'tok', 'attempt' => 1];
        } else {
            $this->session('sess-1', -7200, $mode);
        }

        $result = $this->checker()->cancelNeverStarted('PS-31', 'sandbox');

        self::assertSame('ignored', $result['result']);
        self::assertSame('session_started', $result['reason']);
        self::assertSame([], $this->reads);
        self::assertSame(OrderSnapshot::STATE_AWAITING, $this->store->orders[31]['state']);
        self::assertSame([], $this->store->notes);
        self::assertSame([], $this->store->events, 'nothing recorded: the status check of its sessions decides');
    }

    public function testAnOrderWithAClaimedPaymentIsNotCancelledAsNeverStarted(): void
    {
        $this->store->orders[31]['paid_reference'] = 'TEST-0050';

        $result = $this->checker()->cancelNeverStarted('PS-31', 'sandbox');

        self::assertSame('ignored', $result['result']);
        self::assertSame('failure_after_payment', $result['reason']);
        self::assertSame(OrderSnapshot::STATE_AWAITING, $this->store->orders[31]['state']);
        self::assertNotContains('cancel', $this->store->calls);
        self::assertSame([], $this->store->notes);
    }

    public function testASessionStoredBetweenSelectionAndLockKeepsTheOrderAwaiting(): void
    {
        // The cron picked the order while it had no session; the payment page stored one (under the lock) before the
        // cron took the lock. The payment page wins: its customer got the token.
        self::assertTrue($this->recorder()->record(31, new CheckoutSession('sess-1', 'sandbox', 135000, self::NOW + 3600, 1), 'tok-1', []));

        $result = $this->checker()->cancelNeverStarted('PS-31', 'sandbox');

        self::assertSame('ignored', $result['result']);
        self::assertSame('session_started', $result['reason']);
        self::assertSame(OrderSnapshot::STATE_AWAITING, $this->store->orders[31]['state']);
        self::assertSame([], $this->store->notes);
        self::assertSame([], $this->store->events);
        self::assertSame('sess-1', $this->store->currentSessionId(31));
    }

    public function testThePaymentPageGetsNoTokenAfterANeverStartedCancel(): void
    {
        // The cron cancelled first; the session the payment page made meanwhile is recorded, but no token is given.
        $this->checker()->cancelNeverStarted('PS-31', 'sandbox');

        self::assertFalse($this->recorder()->record(31, new CheckoutSession('sess-1', 'sandbox', 135000, self::NOW + 3600, 1), 'tok-1', []));
        self::assertSame(OrderSnapshot::STATE_CANCELLED, $this->store->orders[31]['state']);
        self::assertSame(['sess-1'], CheckoutSession::ids($this->store->sessions(31)));
    }

    public function testAnOrderNoLongerAwaitingPaymentIsNotCancelledAsNeverStarted(): void
    {
        $this->store->orders[31]['state'] = OrderSnapshot::STATE_OTHER;

        $result = $this->checker()->cancelNeverStarted('PS-31', 'sandbox');

        self::assertSame('not_awaiting', $result['reason']);
        self::assertSame(OrderSnapshot::STATE_OTHER, $this->store->orders[31]['state']);
        self::assertSame([], $this->store->notes);
    }

    public function testANotedLivePaymentKeepsANeverStartedOrderAwaiting(): void
    {
        $this->store->events['31|PAY-0005|LIVE_IGNORED'] = ['order_id' => 31, 'action' => 'note', 'reason' => 'live_payment_in_test_mode'];

        $result = $this->checker()->cancelNeverStarted('PS-31', 'sandbox');

        self::assertSame('note', $result['action']);
        self::assertSame('live_payment_noted', $result['reason']);
        self::assertSame(OrderSnapshot::STATE_AWAITING, $this->store->orders[31]['state']);
        self::assertSame(['CoolPay: pembayaran pesanan ini tidak pernah dimulai dan batas waktunya sudah lewat, tetapi pesanan tidak dibatalkan otomatis karena ada pembayaran live yang tercatat di catatan pesanan ini. Periksa pembayaran itu, lalu ubah status pesanan secara manual.'], $this->store->notes[31]);
    }

    private function recorder(): SessionRecorder
    {
        return new SessionRecorder($this->store, new Logger(static function (): void {
        }, false));
    }

    public function testStatusCheckIsRateLimitedPerOrder(): void
    {
        self::assertTrue(StatusChecker::isDue(null, 1000));
        self::assertFalse(StatusChecker::isDue(995, 1000));
        self::assertTrue(StatusChecker::isDue(990, 1000));
    }
}
