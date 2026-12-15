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
 * Logging with secrets masked. Errors and warnings are always written; info only in debug mode.
 */
final class Logger
{
    public const ERROR = 'error';
    public const WARNING = 'warning';
    public const INFO = 'info';

    /** @var callable(string, string, int|null): void */
    private $sink;

    /** @var bool */
    private $debug;

    /**
     * @param callable(string, string, int|null): void $sink receives (level, masked message, order id)
     */
    public function __construct(callable $sink, bool $debug)
    {
        $this->sink = $sink;
        $this->debug = $debug;
    }

    public function error(string $message, ?int $orderId = null): void
    {
        $this->write(self::ERROR, $message, $orderId);
    }

    public function warning(string $message, ?int $orderId = null): void
    {
        $this->write(self::WARNING, $message, $orderId);
    }

    public function info(string $message, ?int $orderId = null): void
    {
        if ($this->debug) {
            $this->write(self::INFO, $message, $orderId);
        }
    }

    /**
     * Removes CoolPay keys, callback secrets, bearer tokens, and session tokens from a text.
     */
    public static function mask(string $text): string
    {
        $text = (string) preg_replace('/(Bearer\s+)[A-Za-z0-9._~+\/=-]+/i', '$1****', $text);
        $text = (string) preg_replace('/\b(cp_(?:test|live)_(?:sk|whsec|pk|ck)_)[A-Za-z0-9_-]+/', '$1****', $text);
        $text = (string) preg_replace('/("?token"?\s*[:=]\s*"?)[A-Za-z0-9_-]{20,}/i', '$1****', $text);

        return $text;
    }

    private function write(string $level, string $message, ?int $orderId): void
    {
        try {
            ($this->sink)($level, '[CoolPay] ' . self::mask($message), $orderId);
        } catch (\Throwable $e) {
            // Logging must never break a payment flow.
        }
    }
}
