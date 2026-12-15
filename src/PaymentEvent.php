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
 * One payment status change for an order, from a verified callback or from a session status check.
 */
final class PaymentEvent
{
    public const TYPE_SUCCEEDED = 'payment.succeeded';
    public const TYPE_FAILED = 'payment.failed';
    public const TYPE_EXPIRED = 'payment.expired';
    /** Synthetic: the checkout session ended without a payment (status check only). */
    public const TYPE_SESSION_EXPIRED = 'session.expired';

    public const SOURCE_CALLBACK = 'callback';
    public const SOURCE_STATUS_CHECK = 'status_check';

    /** @var string */
    public $type;

    /** @var string */
    public $reference;

    /** @var string PAID, FAILED, or EXPIRED */
    public $status;

    /** @var string|null */
    public $merchantRef;

    /** @var int|null */
    public $amount;

    /** @var bool|null */
    public $sandbox;

    /** @var string|null */
    public $merchantCode;

    /** @var string|null */
    public $method;

    /** @var string|null */
    public $paidAt;

    /** @var string */
    public $source;

    public function __construct(
        string $type,
        string $reference,
        string $status,
        ?string $merchantRef,
        ?int $amount,
        ?bool $sandbox,
        ?string $merchantCode = null,
        ?string $method = null,
        ?string $paidAt = null,
        string $source = self::SOURCE_CALLBACK
    ) {
        $this->type = $type;
        $this->reference = $reference;
        $this->status = $status;
        $this->merchantRef = $merchantRef;
        $this->amount = $amount;
        $this->sandbox = $sandbox;
        $this->merchantCode = $merchantCode;
        $this->method = $method;
        $this->paidAt = $paidAt;
        $this->source = $source;
    }

    /**
     * From a callback body already verified by \CoolPay\Webhook::constructEvent().
     *
     * @param array<string, mixed> $body
     */
    public static function fromCallback(array $body): self
    {
        return new self(
            (string) $body['event'],
            (string) $body['reference'],
            strtoupper((string) $body['status']),
            self::stringOrNull($body['merchant_ref'] ?? null),
            self::intOrNull($body['amount'] ?? null),
            isset($body['sandbox']) && is_bool($body['sandbox']) ? $body['sandbox'] : null,
            self::stringOrNull($body['merchant_code'] ?? null),
            self::stringOrNull($body['method'] ?? null),
            self::stringOrNull($body['paid_at'] ?? null),
            self::SOURCE_CALLBACK
        );
    }

    /**
     * From `GET /v1/checkout/sessions/{id}`: a paid bill, or the end of a session without payment.
     * Null while the session is still open (a failed or expired bill can still be replaced by the
     * customer in the popup, so only the session end cancels an order here).
     *
     * @param array<string, mixed> $session
     */
    public static function fromSession(array $session): ?self
    {
        $payment = isset($session['payment']) && is_array($session['payment']) ? $session['payment'] : null;
        $sandbox = isset($session['mode']) ? $session['mode'] === Settings::MODE_SANDBOX : null;
        $merchantRef = self::stringOrNull($session['merchant_ref'] ?? null);

        if ($payment !== null && strtoupper((string) ($payment['status'] ?? '')) === 'PAID' && isset($payment['reference'])) {
            return new self(
                self::TYPE_SUCCEEDED,
                (string) $payment['reference'],
                'PAID',
                self::stringOrNull($payment['merchant_ref'] ?? null) ?? $merchantRef,
                self::intOrNull($payment['amount'] ?? null),
                isset($payment['sandbox']) && is_bool($payment['sandbox']) ? $payment['sandbox'] : $sandbox,
                null,
                self::stringOrNull($payment['method'] ?? null),
                self::stringOrNull($payment['paid_at'] ?? null),
                self::SOURCE_STATUS_CHECK
            );
        }

        if (($session['status'] ?? null) === 'expired' && isset($session['id'])) {
            return new self(
                self::TYPE_SESSION_EXPIRED,
                'session:' . (string) $session['id'],
                'EXPIRED',
                $merchantRef,
                self::intOrNull($session['amount'] ?? null),
                $sandbox,
                null,
                null,
                null,
                self::SOURCE_STATUS_CHECK
            );
        }

        return null;
    }

    public function isSuccess(): bool
    {
        return $this->type === self::TYPE_SUCCEEDED && $this->status === 'PAID';
    }

    public function isFailure(): bool
    {
        return in_array($this->type, [self::TYPE_FAILED, self::TYPE_EXPIRED, self::TYPE_SESSION_EXPIRED], true);
    }

    /**
     * @param mixed $value
     */
    private static function stringOrNull($value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param mixed $value
     */
    private static function intOrNull($value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value) && floor($value) === $value) {
            return (int) $value;
        }
        if (is_string($value) && preg_match('/^\d{1,15}$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }
}
