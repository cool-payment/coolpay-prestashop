<?php

/**
 * CoolPay for PrestaShop.
 *
 * @author    PT Hobicode Teknologi Indonesia
 * @copyright 2026 PT Hobicode Teknologi Indonesia
 * @license   MIT
 */

namespace CoolPay\PrestaShop;

use CoolPay\Util\CheckoutItems;
use CoolPay\Util\Phone;

/**
 * Builds `POST /v1/checkout/sessions` for an order, and decides when a stored session can be reused.
 */
final class SessionRequest
{
    /**
     * A stored session is reused only while at least 20 minutes remain: the popup refuses QRIS with less than
     * 15 minutes left (VA needs 10), and the customer needs time to pay.
     */
    public const MIN_REMAINING_SECONDS = 1200;

    private function __construct()
    {
    }

    /**
     * @param string $merchantRef the order's merchant_ref as stored when the order was created
     *
     * @return array<string, mixed> the request body
     *
     * @throws \InvalidArgumentException when the order is not in rupiah (CoolPay only takes IDR)
     */
    public static function params(OrderData $order, Settings $settings, string $merchantRef): array
    {
        if ($order->currency !== 'IDR') {
            throw new \InvalidArgumentException('CoolPay accepts orders in IDR only, this order is in ' . $order->currency . '.');
        }
        $amount = $order->total;
        // A shipping fee larger than the total can only come from a discount on shipping; the
        // session then carries the whole amount as one line.
        $shipping = $order->shipping >= 0 && $order->shipping <= $amount ? $order->shipping : 0;

        $params = [
            'merchant_ref' => $merchantRef,
            'amount' => $amount,
            'shipping_fee' => $shipping,
            'items' => CheckoutItems::build($order->lines, $amount, $shipping, 'Pesanan #' . $order->orderReference),
            'expires_in' => $settings->sessionTtl(),
        ];

        $customer = self::customer($order);
        if ($customer !== []) {
            $params['customer'] = $customer;
        }
        if ($settings->methods() !== []) {
            $params['methods'] = $settings->methods();
        }

        return $params;
    }

    /**
     * `<merchant_ref>-<amount>-<attempt>`, for example PS-12-60000-1. A double click or a retry of the same attempt
     * gets the same session. CoolPay replays the stored answer of a key for 24 hours, so a session that ended (or
     * is about to) is never asked for again with its old key: the caller moves to the next attempt.
     */
    public static function idempotencyKey(string $merchantRef, int $amount, int $attempt): string
    {
        return sprintf('%s-%d-%d', $merchantRef, $amount, max(1, $attempt));
    }

    /**
     * Whether a stored session can be opened again instead of creating a new one.
     *
     * @param int|null    $storedAmount amount of the stored session
     * @param int|null    $expiresAt    unix time the stored session ends
     * @param string|null $storedMode   mode of the stored session; a session of the other mode is never reused
     */
    public static function canReuse(
        ?string $sessionId,
        ?string $token,
        ?int $storedAmount,
        ?int $expiresAt,
        int $amount,
        int $now,
        ?string $storedMode = null,
        ?string $activeMode = null
    ): bool {
        if ($sessionId === null || $sessionId === '' || $token === null || $token === '') {
            return false;
        }
        if ($storedAmount !== $amount || $expiresAt === null) {
            return false;
        }
        if ($activeMode !== null && $storedMode !== $activeMode) {
            return false;
        }

        return self::isFresh($expiresAt, $now);
    }

    /**
     * The attempt number for a new session: 1 for the first one, then the highest attempt used so far + 1 (whether
     * it gave a session or its key was refused), so a new request never reuses an old key and the count never
     * restarts.
     */
    public static function nextAttempt(int $storedAttempt): int
    {
        return max(1, $storedAttempt + 1);
    }

    /** At least MIN_REMAINING_SECONDS left before the session ends. */
    public static function isFresh(int $expiresAt, int $now): bool
    {
        return $expiresAt - $now >= self::MIN_REMAINING_SECONDS;
    }

    /**
     * @return array<string, string>
     */
    private static function customer(OrderData $order): array
    {
        $customer = [];
        $name = trim((string) preg_replace('/\s+/u', ' ', $order->customerName), " \t\n\r\0\x0B");
        if ($name !== '') {
            $customer['name'] = function_exists('mb_substr') ? mb_substr($name, 0, 100, 'UTF-8') : substr($name, 0, 100);
        }
        $email = trim($order->customerEmail, " \t\n\r\0\x0B");
        if ($email !== '' && strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
            $customer['email'] = $email;
        }
        $phone = Phone::normalize($order->customerPhone);
        if ($phone !== null) {
            $customer['phone'] = $phone;
        }

        return $customer;
    }
}
