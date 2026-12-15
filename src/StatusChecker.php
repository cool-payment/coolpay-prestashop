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
 * Reads a checkout session (`GET /v1/checkout/sessions/{id}`) and applies its result like a
 * callback. Used by the confirmation page and the cron for hosts that cannot receive callbacks.
 */
final class StatusChecker
{
    /** CoolPay asks merchants to check one session at most every 10 seconds. */
    public const MIN_INTERVAL_SECONDS = 10;

    /** @var callable(string): array<mixed> */
    private $retrieve;

    /** @var PaymentProcessor */
    private $processor;

    /**
     * @param callable(string): array<mixed> $retrieve returns the session for an id
     */
    public function __construct(callable $retrieve, PaymentProcessor $processor)
    {
        $this->retrieve = $retrieve;
        $this->processor = $processor;
    }

    /**
     * @return array{result: string, action: string|null, reason: string, order_id: int|null}|null null while the session is still open
     */
    public function check(string $sessionId, string $expectedMerchantRef): ?array
    {
        $session = ($this->retrieve)($sessionId);
        $event = PaymentEvent::fromSession($session);
        if ($event === null) {
            return null;
        }
        // The session must belong to this order: never let another merchant_ref through this path.
        if ($event->merchantRef !== null && $event->merchantRef !== $expectedMerchantRef) {
            return ['result' => PaymentProcessor::RESULT_REJECTED, 'action' => null, 'reason' => 'merchant_ref_mismatch', 'order_id' => null];
        }
        $event->merchantRef = $expectedMerchantRef;

        return $this->processor->process($event);
    }

    public static function isDue(?int $lastCheckedAt, int $now): bool
    {
        return $lastCheckedAt === null || $now - $lastCheckedAt >= self::MIN_INTERVAL_SECONDS;
    }
}
