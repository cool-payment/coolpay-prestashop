<?php

declare(strict_types=1);

namespace CoolPay\PrestaShop\Tests\Unit;

use CoolPay\PrestaShop\OrderData;
use CoolPay\PrestaShop\SessionRequest;
use CoolPay\PrestaShop\Settings;
use PHPUnit\Framework\TestCase;

final class SessionRequestTest extends TestCase
{
    private function settings(array $methods = [], int $ttl = 86400): Settings
    {
        return new Settings(['sandbox' => 'cp_test_sk_' . str_repeat('a', 24)], ['sandbox' => 'cp_test_whsec_' . str_repeat('b', 24)], 'sandbox', '', $methods, $ttl, 'PS-');
    }

    public function testOrderWhoseLinesAddUpIsSentLineByLine(): void
    {
        $order = new OrderData(12, 'XKBKNABJK', 110000, 10000, [
            ['name' => 'Kopi Susu Gula Aren', 'qty' => 2, 'price' => 50000],
        ], 'Budi Santoso', 'budi@example.com', '+62 812-3456-7890');

        $params = SessionRequest::params($order, $this->settings(), 'PS-12');

        self::assertSame([
            'merchant_ref' => 'PS-12',
            'amount' => 110000,
            'shipping_fee' => 10000,
            'items' => [['name' => 'Kopi Susu Gula Aren', 'qty' => 2, 'price' => 50000]],
            'expires_in' => 86400,
            'customer' => ['name' => 'Budi Santoso', 'email' => 'budi@example.com', 'phone' => '081234567890'],
        ], $params);
    }

    public function testVoucherMakesOneSummaryLineWithTheOrderReference(): void
    {
        // Paket Kue Basah 125.000 - 10% voucher + shipping 10.000 = 122.500.
        $order = new OrderData(13, 'QWERTYUIO', 122500, 10000, [
            ['name' => 'Paket Kue Basah', 'qty' => 1, 'price' => 125000],
        ], 'Budi Santoso', 'budi@example.com', '021 555 1234');

        $params = SessionRequest::params($order, $this->settings(['qris', 'va_bca']), 'PS-13');

        self::assertSame([['name' => 'Pesanan #QWERTYUIO', 'qty' => 1, 'price' => 112500]], $params['items']);
        self::assertSame(10000, $params['shipping_fee']);
        self::assertSame(['qris', 'va_bca'], $params['methods']);
        // A landline is not an Indonesian mobile number: no phone is sent.
        self::assertSame(['name' => 'Budi Santoso', 'email' => 'budi@example.com'], $params['customer']);
    }

    public function testFractionalPriceAlsoFallsBackToOneLine(): void
    {
        $order = new OrderData(14, 'ABC', 60000, 10000, [
            ['name' => 'Kopi', 'qty' => 3, 'price' => '16666.67'],
        ]);

        $params = SessionRequest::params($order, $this->settings(), 'PS-14');

        self::assertSame([['name' => 'Pesanan #ABC', 'qty' => 1, 'price' => 50000]], $params['items']);
        self::assertArrayNotHasKey('customer', $params);
        self::assertArrayNotHasKey('methods', $params);
    }

    public function testShippingLargerThanTheTotalIsFoldedIntoOneLine(): void
    {
        $order = new OrderData(15, 'DEF', 10000, 25000, [['name' => 'Kopi', 'qty' => 1, 'price' => 50000]]);

        $params = SessionRequest::params($order, $this->settings(), 'PS-15');

        self::assertSame(0, $params['shipping_fee']);
        self::assertSame([['name' => 'Pesanan #DEF', 'qty' => 1, 'price' => 10000]], $params['items']);
    }

    public function testItemsAlwaysAddUpToTheAmount(): void
    {
        foreach ([[110000, 10000, 50000, 2], [122500, 10000, 125000, 1], [50001, 0, 50000, 1]] as [$amount, $shipping, $price, $qty]) {
            $params = SessionRequest::params(new OrderData(1, 'R', $amount, $shipping, [['name' => 'X', 'qty' => $qty, 'price' => $price]]), $this->settings(), 'PS-1');
            $sum = 0;
            foreach ($params['items'] as $item) {
                $sum += $item['qty'] * $item['price'];
            }
            self::assertSame($amount, $sum + $params['shipping_fee']);
        }
    }

    public function testLongCustomerNameIsCutAndBadEmailDropped(): void
    {
        $order = new OrderData(16, 'G', 50000, 0, [['name' => 'Kopi', 'qty' => 1, 'price' => 50000]], str_repeat('Nama ', 40), 'bukan-email', '');

        $params = SessionRequest::params($order, $this->settings(), 'PS-16');

        self::assertSame(100, mb_strlen($params['customer']['name']));
        self::assertArrayNotHasKey('email', $params['customer']);
    }

    public function testSessionLifetimeIsClampedToTheAllowedRange(): void
    {
        $order = new OrderData(17, 'H', 50000, 0, [['name' => 'Kopi', 'qty' => 1, 'price' => 50000]]);

        self::assertSame(3600, SessionRequest::params($order, $this->settings([], 600), 'PS-17')['expires_in']);
        self::assertSame(86400, SessionRequest::params($order, $this->settings([], 999999), 'PS-17')['expires_in']);
    }

    public function testIdempotencyKeyIsStablePerOrderAmountAndAttempt(): void
    {
        $key = SessionRequest::idempotencyKey('PS-12', 110000, 1);

        self::assertSame('PS-12-110000-1', $key);
        self::assertSame($key, SessionRequest::idempotencyKey('PS-12', 110000, 1));
        self::assertNotSame($key, SessionRequest::idempotencyKey('PS-12', 120000, 1));
        self::assertNotSame($key, SessionRequest::idempotencyKey('PS-12', 110000, 2));
        self::assertNotSame($key, SessionRequest::idempotencyKey('PS-13', 110000, 1));
        self::assertSame($key, SessionRequest::idempotencyKey('PS-12', 110000, 0), 'attempt 0 counts as the first attempt');
        self::assertMatchesRegularExpression('/^[\x20-\x7E]{1,255}$/', $key);
    }

    public function testANewSessionAfterAStoredOneUsesTheNextAttempt(): void
    {
        self::assertSame(1, SessionRequest::nextAttempt(0), 'first session');
        self::assertSame(2, SessionRequest::nextAttempt(1), 'the stored session ended or is about to');
        self::assertSame(4, SessionRequest::nextAttempt(3), 'also after keys that gave no session: never restarts');
        // Abandoned checkout: the stored session has 10 minutes left, so it is not reused and the key changes.
        $now = 1_800_000_000;
        self::assertFalse(SessionRequest::canReuse('s1', 'tok', 60000, $now + 600, 60000, $now, 'sandbox', 'sandbox'));
        self::assertSame('PS-12-60000-2', SessionRequest::idempotencyKey('PS-12', 60000, SessionRequest::nextAttempt(1)));
    }

    public function testAnOrderNotInRupiahNeverGetsASession(): void
    {
        // The ORDER's own currency counts, whatever the cart or store currency was.
        $order = new OrderData(17, 'H', 50000, 0, [['name' => 'Kopi', 'qty' => 1, 'price' => 50000]], '', '', '', 'usd');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('IDR only');
        SessionRequest::params($order, $this->settings(), 'PS-17');
    }

    public function testOpenSessionIsReusedOnlyForTheSameAmountWithEnoughTimeLeft(): void
    {
        $now = 1_800_000_000;

        self::assertTrue(SessionRequest::canReuse('s1', 'tok', 50000, $now + 3600, 50000, $now));
        self::assertTrue(SessionRequest::canReuse('s1', 'tok', 50000, $now + 1200, 50000, $now));
        self::assertFalse(SessionRequest::canReuse('s1', 'tok', 50000, $now + 1199, 50000, $now), 'less than 20 minutes left');
        self::assertFalse(SessionRequest::canReuse('s1', 'tok', 50000, $now - 60, 50000, $now), 'ended');
        self::assertTrue(SessionRequest::canReuse('s1', 'tok', 50000, $now + 3600, 50000, $now, 'sandbox', 'sandbox'));
        self::assertFalse(SessionRequest::canReuse('s1', 'tok', 50000, $now + 3600, 50000, $now, 'sandbox', 'live'), 'session of the other mode');
        self::assertFalse(SessionRequest::canReuse('s1', 'tok', 50000, $now + 3600, 50000, $now, null, 'live'), 'session of unknown mode');
        self::assertFalse(SessionRequest::canReuse('s1', 'tok', 50000, $now + 3600, 60000, $now), 'amount changed');
        self::assertFalse(SessionRequest::canReuse(null, null, null, null, 50000, $now), 'no session yet');
        self::assertFalse(SessionRequest::canReuse('s1', '', 50000, $now + 3600, 50000, $now));
    }
}
