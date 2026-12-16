<?php

declare(strict_types=1);

namespace CoolPay\PrestaShop\Tests\Unit;

use CoolPay\PrestaShop\Logger;
use CoolPay\PrestaShop\Settings;
use PHPUnit\Framework\TestCase;

final class SettingsAndLoggerTest extends TestCase
{
    private const KEY = 'cp_test_sk_AbCdEfGhIjKlMnOpQrStUvWx';
    private const SECRET = 'cp_test_whsec_AbCdEfGhIjKlMnOp';
    private const LIVE_KEY = 'cp_live_sk_ZyXwVuTsRqPoNmLkJiHgFe';
    private const LIVE_SECRET = 'cp_live_whsec_ZyXwVuTsRqPoNmLk';

    /**
     * @param list<string> $methods
     */
    private static function settings(string $mode = 'sandbox', bool $live = true, array $methods = [], int $ttl = 86400, string $prefix = 'PS-', string $code = ''): Settings
    {
        return new Settings(
            ['sandbox' => self::KEY, 'live' => $live ? self::LIVE_KEY : ''],
            ['sandbox' => self::SECRET, 'live' => $live ? self::LIVE_SECRET : ''],
            $mode,
            $code,
            $methods,
            $ttl,
            $prefix
        );
    }

    public function testTheModeSelectorPicksTheKeyPair(): void
    {
        $sandbox = self::settings('sandbox');
        self::assertSame('sandbox', $sandbox->mode());
        self::assertSame(self::KEY, $sandbox->secretKey());
        self::assertSame(self::SECRET, $sandbox->callbackSecret());
        self::assertTrue($sandbox->isConfigured());

        $live = self::settings('live');
        self::assertSame('live', $live->mode());
        self::assertSame(self::LIVE_KEY, $live->secretKey());
        self::assertSame(self::LIVE_SECRET, $live->callbackSecret());
        self::assertTrue($live->isConfigured());

        // Both callback secrets are offered to the callback check, whatever the active mode.
        self::assertSame(['sandbox' => self::SECRET, 'live' => self::LIVE_SECRET], $sandbox->callbackSecrets());
        self::assertSame(['sandbox' => self::SECRET], self::settings('sandbox', false)->callbackSecrets());

        self::assertFalse(self::settings('live', false)->isConfigured(), 'live chosen without live keys');
        self::assertSame('sandbox', (new Settings([], [], 'nonsense'))->mode());
        self::assertFalse((new Settings([], []))->isConfigured());
    }

    public function testKeysOfTheWrongModeOrKindAreIgnored(): void
    {
        $swapped = new Settings(['sandbox' => self::LIVE_KEY, 'live' => self::KEY], ['sandbox' => self::LIVE_SECRET, 'live' => self::SECRET], 'sandbox');
        self::assertSame('', $swapped->secretKey());
        self::assertSame([], $swapped->callbackSecrets());
        self::assertFalse($swapped->isConfigured());

        $kinds = new Settings(['sandbox' => self::SECRET], ['sandbox' => self::KEY]);
        self::assertFalse($kinds->isConfigured(), 'a callback secret is not a secret key');
        self::assertSame('live', Settings::keyMode(self::LIVE_KEY));
        self::assertSame('sandbox', Settings::callbackSecretMode(self::SECRET));
        self::assertNull(Settings::keyMode(self::SECRET));
    }

    public function testDefaultsAndValidation(): void
    {
        $settings = self::settings('sandbox', true, ['qris', 'VA BCA', 'va_bca', ''], 120, 'bad prefix!', ' MRC-1 ');

        self::assertSame('MRC-1', $settings->merchantCode());
        self::assertSame(['qris', 'va_bca'], $settings->methods());
        self::assertSame(3600, $settings->sessionTtl());
        self::assertSame('PS-', $settings->prefix());
        self::assertSame('PS-42', $settings->merchantRef(42));
    }

    public function testThePrefixMustEndWithANonDigit(): void
    {
        // PS-1 + 23 would equal PS- + 123: two prefixes must never give the same merchant_ref.
        foreach (['PS-', 'TOKO_', 'A', 'shop-b-'] as $prefix) {
            self::assertSame(1, preg_match(Settings::PREFIX_PATTERN, $prefix), $prefix);
            self::assertSame($prefix . '7', self::settings('sandbox', true, [], 86400, $prefix)->merchantRef(7));
        }
        foreach (['PS-1', '', '1', 'PS 1-', str_repeat('A', 21), 'PS-12-'] as $prefix) {
            if ($prefix === 'PS-12-') {
                self::assertSame(1, preg_match(Settings::PREFIX_PATTERN, $prefix), 'digits inside are fine');
                continue;
            }
            self::assertSame(0, preg_match(Settings::PREFIX_PATTERN, $prefix), $prefix);
            self::assertSame('PS-7', self::settings('sandbox', true, [], 86400, $prefix)->merchantRef(7), 'falls back to the default');
        }
    }

    public function testSecretsAreMaskedForTheBackOffice(): void
    {
        self::assertSame("cp_test_sk_\u{2022}\u{2022}\u{2022}\u{2022}\u{2022}\u{2022}\u{2022}\u{2022}UvWx", Settings::mask(self::KEY));
        self::assertStringNotContainsString('AbCdEf', Settings::mask(self::SECRET));
        self::assertSame('', Settings::mask(''));
    }

    public function testApiAndPopupBaseCanOnlyBeOverriddenByTheEnvironment(): void
    {
        putenv('COOLPAY_API_BASE');
        putenv('COOLPAY_JS_BASE');
        self::assertSame('https://api.coolpay.id', Settings::apiBase());
        self::assertSame('https://coolpay.id', Settings::jsBase());

        putenv('COOLPAY_API_BASE=http://127.0.0.1:3043/');
        putenv('COOLPAY_JS_BASE=https://local.coolpay.id');
        self::assertSame('http://127.0.0.1:3043', Settings::apiBase());
        self::assertSame('https://local.coolpay.id', Settings::jsBase());

        putenv('COOLPAY_API_BASE=javascript:alert(1)');
        self::assertSame('https://api.coolpay.id', Settings::apiBase());

        // Plain http only for loopback hosts.
        putenv('COOLPAY_API_BASE=http://api.coolpay.id');
        self::assertSame('https://api.coolpay.id', Settings::apiBase());
        putenv('COOLPAY_JS_BASE=http://local.coolpay.id');
        self::assertSame('https://coolpay.id', Settings::jsBase());
        putenv('COOLPAY_API_BASE=http://localhost:3043');
        self::assertSame('http://localhost:3043', Settings::apiBase());

        putenv('COOLPAY_API_BASE');
        putenv('COOLPAY_JS_BASE');
    }

    public function testBaseUrlsMustBeHttpsExceptLoopback(): void
    {
        foreach (['https://api.coolpay.id', 'https://api-sandbox.example.id:8443/base', 'http://localhost', 'http://localhost:3043', 'http://127.0.0.1:3043', 'http://[::1]:3043'] as $ok) {
            self::assertTrue(Settings::isAllowedBase($ok), $ok);
        }
        foreach (['http://api.coolpay.id', 'http://10.0.0.5:3043', 'http://127.0.0.1.evil.example', 'http://localhost.evil.example', 'http://user@localhost', 'ftp://api.coolpay.id', 'https://', '//api.coolpay.id', 'https://api.coolpay.id?x=1', ''] as $bad) {
            self::assertFalse(Settings::isAllowedBase($bad), $bad);
        }
    }

    public function testLoggerMasksSecretsAndHonoursDebug(): void
    {
        $lines = [];
        $sink = static function (string $level, string $message) use (&$lines): void {
            $lines[] = $level . ' ' . $message;
        };

        (new Logger($sink, false))->info('hidden in production');
        self::assertSame([], $lines);

        $logger = new Logger($sink, true);
        $logger->error('key ' . self::KEY . ' secret ' . self::SECRET . ' header Authorization: Bearer ' . self::KEY);
        $logger->info('{"token":"' . str_repeat('t', 43) . '"}');

        self::assertSame('error [CoolPay] key cp_test_sk_**** secret cp_test_whsec_**** header Authorization: Bearer ****', $lines[0]);
        self::assertSame('info [CoolPay] {"token":"****"}', $lines[1]);
    }

    public function testLoggingFailureNeverBreaksTheCaller(): void
    {
        $logger = new Logger(static function (): void {
            throw new \RuntimeException('disk full');
        }, true);

        $logger->error('still fine');
        $this->addToAssertionCount(1);
    }
}
