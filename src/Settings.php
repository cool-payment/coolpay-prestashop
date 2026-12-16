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
 * The module settings as plain values, so the payment logic does not depend on PrestaShop.
 */
final class Settings
{
    public const DEFAULT_API_BASE = 'https://api.coolpay.id';
    public const DEFAULT_JS_BASE = 'https://coolpay.id';

    public const DEFAULT_SESSION_TTL = 86400;
    public const MIN_SESSION_TTL = 3600;
    public const MAX_SESSION_TTL = 86400;

    public const DEFAULT_PREFIX = 'PS-';
    /**
     * 1 to 20 letters, digits, "-" or "_", ending with a character that is not a digit, so two prefixes can never
     * give the same merchant_ref (`PS-1` + `23` would equal `PS-` + `123`).
     */
    public const PREFIX_PATTERN = '/^[A-Za-z0-9_-]{0,19}[A-Za-z_-]$/';

    public const SECRET_KEY_PATTERN = '/^cp_(test|live)_sk_[A-Za-z0-9_-]{16,256}$/';
    public const CALLBACK_SECRET_PATTERN = '/^cp_(test|live)_whsec_[A-Za-z0-9_-]{8,256}$/';

    public const MODE_SANDBOX = 'sandbox';
    public const MODE_LIVE = 'live';

    /** @var array<string, string> secret key per mode */
    private $secretKeys;

    /** @var array<string, string> callback secret per mode */
    private $callbackSecrets;

    /** @var string */
    private $activeMode;

    /** @var string */
    private $merchantCode;

    /** @var list<string> */
    private $methods;

    /** @var int */
    private $sessionTtl;

    /** @var string */
    private $prefix;

    /** @var bool */
    private $debug;

    /**
     * Both modes share one callback URL at CoolPay, so the shop keeps a sandbox pair and a live pair of keys and
     * a selector for the mode it works in. A key stored under the wrong mode is ignored.
     *
     * @param array<string, string> $secretKeys      ['sandbox' => cp_test_sk_..., 'live' => cp_live_sk_...]
     * @param array<string, string> $callbackSecrets ['sandbox' => cp_test_whsec_..., 'live' => cp_live_whsec_...]
     * @param list<string>          $methods         allowed method codes; empty means every method of the account
     */
    public function __construct(
        array $secretKeys,
        array $callbackSecrets,
        string $activeMode = self::MODE_SANDBOX,
        string $merchantCode = '',
        array $methods = [],
        int $sessionTtl = self::DEFAULT_SESSION_TTL,
        string $prefix = self::DEFAULT_PREFIX,
        bool $debug = false
    ) {
        $this->secretKeys = [];
        $this->callbackSecrets = [];
        foreach ([self::MODE_SANDBOX, self::MODE_LIVE] as $mode) {
            $key = trim((string) ($secretKeys[$mode] ?? ''), " \t\n\r\0\x0B");
            $secret = trim((string) ($callbackSecrets[$mode] ?? ''), " \t\n\r\0\x0B");
            $this->secretKeys[$mode] = self::keyMode($key) === $mode ? $key : '';
            $this->callbackSecrets[$mode] = self::callbackSecretMode($secret) === $mode ? $secret : '';
        }
        $this->activeMode = $activeMode === self::MODE_LIVE ? self::MODE_LIVE : self::MODE_SANDBOX;
        $this->merchantCode = trim($merchantCode, " \t\n\r\0\x0B");
        $this->methods = array_values(array_filter(array_map('strval', $methods), static function ($code) {
            return preg_match('/^[a-z0-9_]{1,32}$/', $code) === 1;
        }));
        $this->sessionTtl = self::clampTtl($sessionTtl);
        $this->prefix = preg_match(self::PREFIX_PATTERN, $prefix) === 1 ? $prefix : self::DEFAULT_PREFIX;
        $this->debug = $debug;
    }

    /** The secret key of the active mode ('' when it is not set). */
    public function secretKey(): string
    {
        return $this->secretKeys[$this->activeMode];
    }

    /** The callback secret of the active mode ('' when it is not set). */
    public function callbackSecret(): string
    {
        return $this->callbackSecrets[$this->activeMode];
    }

    public function secretKeyFor(string $mode): string
    {
        return $this->secretKeys[$mode] ?? '';
    }

    public function callbackSecretFor(string $mode): string
    {
        return $this->callbackSecrets[$mode] ?? '';
    }

    /**
     * Every configured callback secret, by mode. Callbacks of both modes arrive at the same URL, so all of them
     * are tried; the one that verifies tells the mode of the callback.
     *
     * @return array<string, string>
     */
    public function callbackSecrets(): array
    {
        return array_filter($this->callbackSecrets, static function ($secret) {
            return $secret !== '';
        });
    }

    public function merchantCode(): string
    {
        return $this->merchantCode;
    }

    /**
     * @return list<string>
     */
    public function methods(): array
    {
        return $this->methods;
    }

    public function sessionTtl(): int
    {
        return $this->sessionTtl;
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    public function debug(): bool
    {
        return $this->debug;
    }

    /** The active mode has both its secret key and its callback secret. */
    public function isConfigured(): bool
    {
        return $this->secretKey() !== '' && $this->callbackSecret() !== '';
    }

    /** The mode the shop works in: `sandbox` or `live` (the mode selector, not guessed from a key). */
    public function mode(): string
    {
        return $this->activeMode;
    }

    public function merchantRef(int $orderId): string
    {
        return $this->prefix . $orderId;
    }

    public static function keyMode(string $key): ?string
    {
        if (preg_match(self::SECRET_KEY_PATTERN, trim($key, " \t\n\r\0\x0B"), $match) !== 1) {
            return null;
        }

        return $match[1] === 'live' ? self::MODE_LIVE : self::MODE_SANDBOX;
    }

    public static function callbackSecretMode(string $secret): ?string
    {
        if (preg_match(self::CALLBACK_SECRET_PATTERN, trim($secret, " \t\n\r\0\x0B"), $match) !== 1) {
            return null;
        }

        return $match[1] === 'live' ? self::MODE_LIVE : self::MODE_SANDBOX;
    }

    public static function clampTtl(int $ttl): int
    {
        if ($ttl < self::MIN_SESSION_TTL) {
            return self::MIN_SESSION_TTL;
        }

        return $ttl > self::MAX_SESSION_TTL ? self::MAX_SESSION_TTL : $ttl;
    }

    /**
     * A secret shown in the back office: the prefix and the last four characters only.
     */
    public static function mask(string $secret): string
    {
        $secret = trim($secret, " \t\n\r\0\x0B");
        if ($secret === '') {
            return '';
        }
        if (preg_match('/^(cp_(?:test|live)_(?:sk|whsec)_)/', $secret, $match) === 1) {
            return $match[1] . str_repeat("\u{2022}", 8) . substr($secret, -4);
        }

        return str_repeat("\u{2022}", 8);
    }

    /**
     * Base URL of the CoolPay API. Only a developer can change it, through the COOLPAY_API_BASE
     * constant (config/defines_custom.inc.php) or environment variable; never from the back office.
     */
    public static function apiBase(): string
    {
        return self::override('COOLPAY_API_BASE', self::DEFAULT_API_BASE);
    }

    /**
     * Origin that serves the popup script `/v1/coolpay.js` (COOLPAY_JS_BASE, same rules as apiBase()).
     */
    public static function jsBase(): string
    {
        return self::override('COOLPAY_JS_BASE', self::DEFAULT_JS_BASE);
    }

    private static function override(string $name, string $default): string
    {
        $value = defined($name) ? (string) constant($name) : (string) getenv($name);
        $value = rtrim(trim($value, " \t\n\r\0\x0B"), '/');

        return self::isAllowedBase($value) ? $value : $default;
    }

    /**
     * A base URL must be https. Plain http is only accepted for loopback hosts (localhost, 127.0.0.1, ::1), for
     * local testing, so a misconfigured server never sends the secret key over an unencrypted connection.
     */
    public static function isAllowedBase(string $url): bool
    {
        if (preg_match('#^(https?)://(\[[0-9A-Fa-f:.]+\]|[^\s/?\#:@\[\]]+)(:\d{1,5})?(/[^\s?\#]*)?$#', $url, $match) !== 1) {
            return false;
        }
        if (strtolower($match[1]) === 'https') {
            return true;
        }

        return \CoolPay\Client::isLoopbackHost($match[2]);
    }
}
