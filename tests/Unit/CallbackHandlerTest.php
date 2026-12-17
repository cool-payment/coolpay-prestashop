<?php

declare(strict_types=1);

namespace CoolPay\PrestaShop\Tests\Unit;

use CoolPay\PrestaShop\CallbackHandler;
use CoolPay\PrestaShop\CheckoutSession;
use CoolPay\PrestaShop\Logger;
use CoolPay\PrestaShop\MerchantCode;
use CoolPay\PrestaShop\OrderSnapshot;
use CoolPay\PrestaShop\PaymentProcessor;
use CoolPay\PrestaShop\Settings;
use CoolPay\PrestaShop\Tests\Support\FakeOrderStore;
use CoolPay\Webhook;
use PHPUnit\Framework\TestCase;

/**
 * The callback endpoint end to end, without PrestaShop: raw body, signature, state machine, HTTP status.
 */
final class CallbackHandlerTest extends TestCase
{
    private const SECRET = 'cp_test_whsec_0123456789abcdefghijklmnop';
    private const LIVE_SECRET = 'cp_live_whsec_qrstuvwxyz0123456789abcd';

    /** @var FakeOrderStore */
    private $store;

    /** @var list<array{0: string, 1: string}> */
    private $logs = [];

    protected function setUp(): void
    {
        $this->store = new FakeOrderStore();
        $this->store->addOrder(21, 'PS-21', 60000);
        // The shop sent the order to CoolPay in test mode: only then does a sandbox payment belong to it.
        $this->store->addSession(21, new CheckoutSession('sess-21', 'sandbox', 60000, time() + 3600));
        $this->logs = [];
    }

    /**
     * @param array<string, string> $secrets callback secrets by mode (both modes by default)
     */
    private function handler(?array $secrets = null, string $merchantCode = '', string $mode = 'sandbox'): CallbackHandler
    {
        $logger = new Logger(function (string $level, string $message): void {
            $this->logs[] = [$level, $message];
        }, true);
        $secrets = $secrets ?? ['sandbox' => self::SECRET, 'live' => self::LIVE_SECRET];
        $settings = new Settings(
            ['sandbox' => 'cp_test_sk_' . str_repeat('k', 24), 'live' => 'cp_live_sk_' . str_repeat('l', 24)],
            $secrets,
            $mode,
            $merchantCode
        );
        $store = $this->store;

        return new CallbackHandler(static function () use ($store, $settings, $logger): PaymentProcessor {
            return new PaymentProcessor($store, $settings, $logger);
        }, $settings->callbackSecrets(), $settings->mode(), $logger);
    }

    private static function body(array $overrides = []): string
    {
        return (string) json_encode($overrides + [
            'event' => 'payment.succeeded',
            'reference' => 'TEST-0007',
            'merchant_code' => 'MRC-7606899',
            'merchant_ref' => 'PS-21',
            'amount' => 60000,
            'fee' => 4000,
            'total_paid' => 60000,
            'method' => 'VA_BCA',
            'status' => 'PAID',
            'paid_at' => '2026-12-16T01:02:03.000Z',
            'sandbox' => true,
        ], JSON_UNESCAPED_SLASHES);
    }

    private function post(string $body, ?string $signature = null, ?CallbackHandler $handler = null): array
    {
        return ($handler ?? $this->handler())->handle('POST', $body, $signature ?? Webhook::computeSignature($body, self::SECRET));
    }

    public function testValidPaidCallbackMarksTheOrderPaid(): void
    {
        [$status, $body] = $this->post(self::body());

        self::assertSame(200, $status);
        self::assertSame(['received' => true, 'result' => 'applied'], $body);
        self::assertSame(OrderSnapshot::STATE_PAID, $this->store->orders[21]['state']);
        self::assertSame('TEST-0007', $this->store->orders[21]['paid_reference']);
        self::assertSame(['markPaid:TEST-0007'], $this->store->calls);
        self::assertSame(0, $this->store->locks, 'the order lock is released');
    }

    public function testReplayedCallbackIsIgnored(): void
    {
        $raw = self::body();
        $this->post($raw);
        [$status, $body] = $this->post($raw);

        self::assertSame(200, $status);
        self::assertSame('duplicate', $body['result']);
        self::assertSame(['markPaid:TEST-0007'], $this->store->calls, 'the state change ran once');
        self::assertCount(1, $this->store->notes[21]);
    }

    /**
     * @return iterable<string, array{0: string|null, 1: string|null}>
     */
    public static function badSignatures(): iterable
    {
        $body = self::body();
        yield 'wrong secret' => [Webhook::computeSignature($body, 'cp_test_whsec_not-the-shop-secret'), null];
        yield 'live secret of another shop' => [Webhook::computeSignature($body, 'cp_live_whsec_not-the-shop-secret'), null];
        yield 'zero signature' => ['sha256=' . str_repeat('0', 64), null];
        yield 'malformed header' => ['sha256=abc', null];
        yield 'missing header' => [null, null];
        yield 'empty header' => ['', null];
        yield 'tampered body' => [Webhook::computeSignature($body, self::SECRET), str_replace('60000', '6000', $body)];
    }

    /**
     * @dataProvider badSignatures
     */
    public function testBadSignatureGets401AndChangesNothing(?string $signature, ?string $tamperedBody): void
    {
        [$status, $body] = $this->handler()->handle('POST', $tamperedBody ?? self::body(), $signature);

        self::assertSame(401, $status);
        self::assertSame(['error' => 'invalid_signature'], $body);
        self::assertSame(OrderSnapshot::STATE_AWAITING, $this->store->orders[21]['state']);
        self::assertSame([], $this->store->calls);
        self::assertSame([], $this->store->events);
    }

    public function testSignedBodyThatIsNotACallbackGets400(): void
    {
        foreach (['not json', '[]', '{"event":"payment.succeeded"}'] as $raw) {
            [$status, $body] = $this->post($raw);
            self::assertSame(400, $status, $raw);
            self::assertSame(['error' => 'malformed_body'], $body);
        }
        self::assertSame([], $this->store->calls);
    }

    public function testUnknownMerchantRefGets200AndIsLogged(): void
    {
        [$status, $body] = $this->post(self::body(['merchant_ref' => 'PS-999']));

        self::assertSame(200, $status);
        self::assertSame('unknown_order', $body['result']);
        self::assertSame([], $this->store->calls);
        self::assertStringContainsString('unknown merchant_ref PS-999', $this->logs[0][1]);

        [$status] = $this->post(self::body(['merchant_ref' => null]));
        self::assertSame(200, $status);
    }

    public function testLateExpiredAfterPaidDoesNotCancel(): void
    {
        $this->post(self::body());
        [$status, $body] = $this->post(self::body(['event' => 'payment.expired', 'status' => 'EXPIRED', 'paid_at' => null]));

        self::assertSame(200, $status);
        self::assertSame('ignored', $body['result']);
        self::assertSame(OrderSnapshot::STATE_PAID, $this->store->orders[21]['state']);
        self::assertNotContains('cancel', $this->store->calls);
    }

    public function testAFailedOrExpiredBillKeepsTheOrderAwaitingWithANote(): void
    {
        // payment.failed / payment.expired end one bill; the customer can still pay in the same session.
        [$status, $body] = $this->post(self::body(['event' => 'payment.failed', 'status' => 'FAILED', 'paid_at' => null]));
        self::assertSame(200, $status);
        self::assertSame('applied', $body['result']);
        [$status] = $this->post(self::body(['event' => 'payment.expired', 'status' => 'EXPIRED', 'reference' => 'TEST-0009', 'method' => 'QRIS', 'paid_at' => null]));
        self::assertSame(200, $status);

        self::assertSame(OrderSnapshot::STATE_AWAITING, $this->store->orders[21]['state']);
        self::assertSame([], $this->store->calls);
        self::assertStringContainsString('tagihan TEST-0007 (VA_BCA) gagal dibayar', $this->store->notes[21][0]);
        self::assertStringContainsString('tagihan TEST-0009 (QRIS) kedaluwarsa', $this->store->notes[21][1]);

        // A payment in the same session afterwards still marks the order paid.
        [, $body] = $this->post(self::body(['reference' => 'TEST-0010']));
        self::assertSame('applied', $body['result']);
        self::assertSame(OrderSnapshot::STATE_PAID, $this->store->orders[21]['state']);
    }

    public function testSecondPaidReferenceIsFlaggedAsDoublePayment(): void
    {
        $this->post(self::body());
        [$status] = $this->post(self::body(['reference' => 'TEST-0008', 'method' => 'QRIS']));

        self::assertSame(200, $status);
        self::assertSame('TEST-0007', $this->store->orders[21]['paid_reference']);
        self::assertSame(['markPaid:TEST-0007'], $this->store->calls);
        self::assertStringContainsString('Pembayaran ganda', end($this->store->notes[21]));
    }

    public function testAmountMismatchHoldsTheOrder(): void
    {
        [$status] = $this->post(self::body(['amount' => 59000, 'total_paid' => 59000]));

        self::assertSame(200, $status);
        self::assertSame(OrderSnapshot::STATE_HOLD, $this->store->orders[21]['state']);
        self::assertNull($this->store->orders[21]['paid_reference']);
        self::assertStringContainsString('tidak sama dengan total pesanan', $this->store->notes[21][0]);
    }

    public function testLiveCallbackWhileTheShopIsInTestModeIsAnsweredAndOnlyNoted(): void
    {
        // Both modes share the callback URL: a live callback must not block the queue (200) nor change the order, but
        // real money came in, so staff see it on the order (also when the order never had a live session).
        $raw = self::body(['sandbox' => false, 'reference' => 'PAY-0001']);
        [$status, $body] = $this->post($raw, Webhook::computeSignature($raw, self::LIVE_SECRET));

        self::assertSame(200, $status);
        self::assertSame(['received' => true, 'result' => 'ignored'], $body);
        self::assertSame(OrderSnapshot::STATE_AWAITING, $this->store->orders[21]['state']);
        self::assertNull($this->store->orders[21]['paid_reference']);
        self::assertSame([], $this->store->calls);
        self::assertCount(1, $this->store->notes[21]);
        self::assertStringContainsString('pembayaran live PAY-0001 sebesar Rp 60.000 masuk, tetapi toko sedang dalam mode uji', $this->store->notes[21][0]);
        self::assertSame(['order_id' => 21, 'action' => 'note', 'reason' => 'live_payment_in_test_mode'], $this->store->events['21|PAY-0001|LIVE_IGNORED']);
    }

    public function testLivePaymentWhileTheShopIsInTestModeIsNotedOnAnOrderWithALiveSession(): void
    {
        $this->store->addSession(21, new CheckoutSession('live-session', 'live', 60000, time() + 3600));
        $raw = self::body(['sandbox' => false, 'reference' => 'PAY-0001']);

        [$status, $body] = $this->post($raw, Webhook::computeSignature($raw, self::LIVE_SECRET));
        $this->post($raw, Webhook::computeSignature($raw, self::LIVE_SECRET));

        self::assertSame(200, $status);
        self::assertSame(['received' => true, 'result' => 'ignored'], $body);
        self::assertSame(OrderSnapshot::STATE_AWAITING, $this->store->orders[21]['state']);
        self::assertNull($this->store->orders[21]['paid_reference']);
        self::assertSame([], $this->store->calls);
        self::assertCount(1, $this->store->notes[21], 'one note per reference');
        self::assertStringContainsString('pembayaran live PAY-0001 sebesar Rp 60.000 masuk, tetapi toko sedang dalam mode uji', $this->store->notes[21][0]);
        // The PAID record stays free: once the shop is live, the same callback can still be applied.
        self::assertArrayNotHasKey('21|PAY-0001|PAID', $this->store->events);
        self::assertSame('note', $this->store->events['21|PAY-0001|LIVE_IGNORED']['action']);
        [, $body] = $this->post($raw, Webhook::computeSignature($raw, self::LIVE_SECRET), $this->handler(null, '', 'live'));
        self::assertSame('applied', $body['result']);
        self::assertSame('PAY-0001', $this->store->orders[21]['paid_reference']);
    }

    public function testSandboxCallbackWhileTheShopIsLiveIsAnsweredAndIgnored(): void
    {
        $this->store->addSession(21, new CheckoutSession('test-session', 'sandbox', 60000, time() + 3600));
        $raw = self::body();
        [$status, $body] = $this->post($raw, null, $this->handler(null, '', 'live'));

        self::assertSame(200, $status);
        self::assertSame('ignored', $body['result']);
        self::assertSame([], $this->store->calls);
        self::assertArrayNotHasKey(21, $this->store->notes, 'sandbox callbacks in live mode: log only');
    }

    public function testLiveCallbackIsAppliedWhenTheShopIsLive(): void
    {
        $this->store->addSession(21, new CheckoutSession('live-21', 'live', 60000, time() + 3600));
        $raw = self::body(['sandbox' => false, 'reference' => 'PAY-0001']);
        [$status, $body] = $this->post($raw, Webhook::computeSignature($raw, self::LIVE_SECRET), $this->handler(null, '', 'live'));

        self::assertSame(200, $status);
        self::assertSame('applied', $body['result']);
        self::assertSame('PAY-0001', $this->store->orders[21]['paid_reference']);
    }

    public function testLivePaymentForAnOrderWithoutALiveSessionIsNotedNotApplied(): void
    {
        // The shop is live, but it never sent this order to CoolPay in live mode: the payment belongs to another
        // session with the same merchant_ref (for example a copy of the shop with the same prefix and account).
        $raw = self::body(['sandbox' => false, 'reference' => 'PAY-0002']);
        $live = $this->handler(null, '', 'live');

        [$status, $body] = $this->post($raw, Webhook::computeSignature($raw, self::LIVE_SECRET), $live);
        $this->post($raw, Webhook::computeSignature($raw, self::LIVE_SECRET), $live);

        self::assertSame(200, $status);
        self::assertSame(['received' => true, 'result' => 'ignored'], $body);
        self::assertSame(OrderSnapshot::STATE_AWAITING, $this->store->orders[21]['state']);
        self::assertNull($this->store->orders[21]['paid_reference']);
        self::assertSame([], $this->store->calls);
        self::assertCount(1, $this->store->notes[21], 'one note per reference');
        self::assertStringContainsString('pembayaran live PAY-0002 sebesar Rp 60.000 masuk untuk nomor pesanan ini, tetapi toko ini tidak pernah membuat sesi pembayaran live', $this->store->notes[21][0]);
        self::assertSame('no_live_session', $this->store->events['21|PAY-0002|LIVE_IGNORED']['reason']);
        self::assertArrayNotHasKey('21|PAY-0002|PAID', $this->store->events);
    }

    public function testSandboxPaymentForAnOrderWithoutASandboxSessionIsOnlyLogged(): void
    {
        $this->store->sessions[21] = [];

        [$status, $body] = $this->post(self::body());

        self::assertSame(200, $status);
        self::assertSame(['received' => true, 'result' => 'ignored'], $body);
        self::assertNull($this->store->orders[21]['paid_reference']);
        self::assertArrayNotHasKey(21, $this->store->notes);
        self::assertSame([], $this->store->events);
        self::assertStringContainsString('the order has no checkout session in that mode', end($this->logs)[1]);
    }

    public function testPaymentLinkAndOpenCodeCallbacksAreAnsweredButNeverApplied(): void
    {
        // The plugin only creates checkout sessions; links and open payment codes of the same account are not orders.
        foreach ([['payment_link_id' => 'pl_123', 'payment_link_code' => 'ABC'], ['payment_type' => 'open', 'parent_reference' => 'OPN-1']] as $i => $extra) {
            [$status, $body] = $this->post(self::body($extra + ['reference' => 'TEST-08' . $i]));

            self::assertSame(200, $status);
            self::assertSame(['received' => true, 'result' => 'not_checkout'], $body);
        }
        self::assertSame(OrderSnapshot::STATE_AWAITING, $this->store->orders[21]['state']);
        self::assertNull($this->store->orders[21]['paid_reference']);
        self::assertSame([], $this->store->calls);
        self::assertSame([], $this->store->events);
        self::assertArrayNotHasKey(21, $this->store->notes, 'sandbox: log only');
        self::assertStringContainsString('payment link or an open payment code', end($this->logs)[1]);

        // A live one is real money: noted once on the order with that merchant_ref, never applied.
        $raw = self::body(['payment_link_id' => 'pl_456', 'sandbox' => false, 'reference' => 'PAY-0003']);
        [, $body] = $this->post($raw, Webhook::computeSignature($raw, self::LIVE_SECRET), $this->handler(null, '', 'live'));
        self::assertSame('not_checkout', $body['result']);
        self::assertNull($this->store->orders[21]['paid_reference']);
        self::assertStringContainsString('masuk lewat link pembayaran atau kode bayar', $this->store->notes[21][0]);
        self::assertSame('not_checkout_payment', $this->store->events['21|PAY-0003|LIVE_IGNORED']['reason']);
    }

    public function testMerchantRefIsMatchedExactly(): void
    {
        [$status, $body] = $this->post(self::body(['merchant_ref' => 'ps-21']));

        self::assertSame(200, $status);
        self::assertSame('unknown_order', $body['result']);
        self::assertNull($this->store->orders[21]['paid_reference']);
    }

    public function testSandboxFlagThatDisagreesWithTheVerifyingSecretIsIgnored(): void
    {
        // Signed with the sandbox secret but claims to be live (and the other way round).
        [$status, $body] = $this->post(self::body(['sandbox' => false]));
        self::assertSame(200, $status);
        self::assertSame('ignored', $body['result']);

        $raw = self::body(['sandbox' => true]);
        [$status, $body] = $this->post($raw, Webhook::computeSignature($raw, self::LIVE_SECRET), $this->handler(null, '', 'live'));
        self::assertSame(200, $status);
        self::assertSame('ignored', $body['result']);

        self::assertSame([], $this->store->calls);
        self::assertSame(OrderSnapshot::STATE_AWAITING, $this->store->orders[21]['state']);
    }

    public function testCallbackOfAModeWithoutSecretIsRefused(): void
    {
        // Only the sandbox secret is configured: a live signature cannot be verified.
        $raw = self::body(['sandbox' => false]);
        [$status] = $this->post($raw, Webhook::computeSignature($raw, self::LIVE_SECRET), $this->handler(['sandbox' => self::SECRET]));

        self::assertSame(401, $status);
    }

    public function testAnotherMerchantCodeNeverDropsAVerifiedPayment(): void
    {
        $handler = $this->handler(null, 'MRC-0000001');
        [$status, $body] = $this->post(self::body(), null, $handler);

        self::assertSame(200, $status);
        self::assertSame('applied', $body['result']);
        self::assertSame(OrderSnapshot::STATE_PAID, $this->store->orders[21]['state']);
        // The platform compares the code of the verified event with the learnt one, to warn the admin.
        self::assertSame(MerchantCode::MISMATCH, MerchantCode::compare('MRC-0000001', $handler->lastEvent()->merchantCode));
    }

    public function testMerchantCodeIsLearntThenCompared(): void
    {
        self::assertSame(MerchantCode::LEARN, MerchantCode::compare('', 'MRC-7606899'));
        self::assertSame(MerchantCode::MATCH, MerchantCode::compare('MRC-7606899', 'MRC-7606899'));
        self::assertSame(MerchantCode::MISMATCH, MerchantCode::compare('MRC-7606899', 'MRC-1111111'));
        self::assertSame(MerchantCode::NONE, MerchantCode::compare('', null));
        self::assertSame(MerchantCode::NONE, MerchantCode::compare('', '<script>'));
    }

    public function testVerifiedCallbackForADeletedOrderGets200(): void
    {
        // The order row is gone (deleted or purged): permanent, so no 5xx that CoolPay would retry for an hour.
        $this->store->orders[21]['deleted'] = true;

        [$status, $body] = $this->post(self::body());

        self::assertSame(200, $status);
        self::assertSame(['received' => true, 'result' => 'unknown_order'], $body);
        self::assertSame([], $this->store->calls);
        self::assertSame([], $this->store->events);
        self::assertStringContainsString('no longer exists', end($this->logs)[1]);
    }

    public function testASecretWithWhitespaceInsideIsNeverUsedAndNeverThrows(): void
    {
        // The library throws for whitespace inside a secret; such a secret is filtered out (Webhook::secretMode()).
        $broken = 'cp_live_whsec_qrstuvwxyz 0123456789abcd';
        self::assertNull(Webhook::secretMode($broken));
        $logger = new Logger(static function (): void {
        }, false);
        $store = $this->store;
        $settings = new Settings(['sandbox' => 'cp_test_sk_' . str_repeat('k', 24)], ['sandbox' => self::SECRET], 'sandbox');
        $handler = new CallbackHandler(static function () use ($store, $settings, $logger): PaymentProcessor {
            return new PaymentProcessor($store, $settings, $logger);
        }, ['sandbox' => self::SECRET, 'live' => $broken], 'sandbox', $logger);

        [$status, $body] = $this->post(self::body(), null, $handler);
        self::assertSame(200, $status);
        self::assertSame('applied', $body['result']);

        $raw = self::body(['sandbox' => false]);
        self::assertSame(401, $handler->handle('POST', $raw, Webhook::computeSignature($raw, 'cp_live_whsec_qrstuvwxyz0123456789abcd'))[0]);

        // Whitespace around a secret is fine (normalised by the library).
        $padded = new CallbackHandler(static function () use ($store, $settings, $logger): PaymentProcessor {
            return new PaymentProcessor($store, $settings, $logger);
        }, ['sandbox' => ' ' . self::SECRET . "\n"], 'sandbox', $logger);
        $raw = self::body(['reference' => 'TEST-0011']);
        self::assertSame(200, $padded->handle('POST', $raw, Webhook::computeSignature($raw, self::SECRET))[0]);
    }

    public function testOtherEventsAreAcknowledged(): void
    {
        [$status, $body] = $this->post(self::body(['event' => 'withdrawal.completed', 'status' => 'COMPLETED']));

        self::assertSame(200, $status);
        self::assertSame('unsupported_event', $body['result']);
        self::assertSame([], $this->store->calls);
    }

    public function testLockTimeoutGets500SoCoolPayRetries(): void
    {
        $this->store->lockAvailable = false;

        [$status, $body] = $this->post(self::body());

        self::assertSame(500, $status);
        self::assertSame(['error' => 'processing_failed'], $body);
        self::assertSame([], $this->store->events);
    }

    public function testALivePaymentThatCannotBeNotedGets500SoCoolPayRetries(): void
    {
        // The note is the only trace staff get of that money: a busy order or a database fault must not answer 200.
        $raw = self::body(['sandbox' => false, 'reference' => 'PAY-0009']);
        $this->store->lockAvailable = false;

        [$status, $body] = $this->post($raw, Webhook::computeSignature($raw, self::LIVE_SECRET));

        self::assertSame(500, $status);
        self::assertSame(['error' => 'processing_failed'], $body);
        self::assertArrayNotHasKey(21, $this->store->notes);

        $this->store->lockAvailable = true;
        [$status] = $this->post($raw, Webhook::computeSignature($raw, self::LIVE_SECRET));
        self::assertSame(200, $status);
        self::assertCount(1, $this->store->notes[21]);
    }

    public function testOnlyPostWithAConfiguredSecretIsAccepted(): void
    {
        self::assertSame(405, $this->handler()->handle('GET', '', null)[0]);
        self::assertSame(503, $this->handler([])->handle('POST', self::body(), 'sha256=' . str_repeat('a', 64))[0]);
        self::assertSame(400, $this->post(str_repeat(' ', CallbackHandler::MAX_BODY_BYTES + 1))[0]);
    }

    public function testLogsNeverContainSecrets(): void
    {
        $this->post(self::body(), Webhook::computeSignature(self::body(), 'cp_test_whsec_wrong'));
        foreach ($this->logs as [, $message]) {
            self::assertStringNotContainsString(self::SECRET, $message);
        }
    }
}
