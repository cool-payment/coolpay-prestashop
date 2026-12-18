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
    /** Synthetic: every checkout session of the order ended without a payment (status check only). */
    public const TYPE_SESSION_EXPIRED = 'session.expired';
    /** Synthetic: the order never had a checkout session in any mode, so no payment was ever started (cron only). */
    public const TYPE_NEVER_STARTED = 'payment.never_started';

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

    /**
     * @var list<string> status check only: the session(s) this event was read from. The processor ignores the event
     *                   when one of them is not a session of the order (checked under the order lock).
     */
    public $sessionIds = [];

    /**
     * @var string|null callback only: the payment link the payment came from (`payment_link_id`). This module only
     *                  creates checkout sessions, so such a payment is never applied to an order.
     */
    public $paymentLinkId;

    /**
     * @var string|null callback only: `open` for a payment into an open payment code (`payment_type`); never applied
     *                  either.
     */
    public $paymentType;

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
        $event = new self(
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
        $event->paymentLinkId = isset($body['payment_link_id']) && is_scalar($body['payment_link_id']) && (string) $body['payment_link_id'] !== ''
            ? (string) $body['payment_link_id']
            : null;
        $event->paymentType = isset($body['payment_type']) && is_scalar($body['payment_type']) && (string) $body['payment_type'] !== ''
            ? (string) $body['payment_type']
            : null;

        return $event;
    }

    /**
     * The paid bill of a session read with `GET /v1/checkout/sessions/{id}`, or null when it has none. A failed or
     * expired bill is not an event here: the customer can still pay with another method until the session ends.
     *
     * @param array<string, mixed> $session
     */
    public static function fromSession(array $session): ?self
    {
        $payment = isset($session['payment']) && is_array($session['payment']) ? $session['payment'] : null;
        if ($payment === null || strtoupper((string) ($payment['status'] ?? '')) !== 'PAID' || !isset($payment['reference'])) {
            return null;
        }
        $sandbox = isset($session['mode']) ? $session['mode'] === Settings::MODE_SANDBOX : null;
        $event = new self(
            self::TYPE_SUCCEEDED,
            (string) $payment['reference'],
            'PAID',
            self::stringOrNull($payment['merchant_ref'] ?? null) ?? self::stringOrNull($session['merchant_ref'] ?? null),
            self::intOrNull($payment['amount'] ?? null),
            isset($payment['sandbox']) && is_bool($payment['sandbox']) ? $payment['sandbox'] : $sandbox,
            null,
            self::stringOrNull($payment['method'] ?? null),
            self::stringOrNull($payment['paid_at'] ?? null),
            self::SOURCE_STATUS_CHECK
        );
        if (isset($session['id']) && is_string($session['id'])) {
            $event->sessionIds = [$session['id']];
        }

        return $event;
    }

    /**
     * Every session of the order ended without a payment: the status check confirmed it for each of them.
     *
     * @param list<string> $sessionIds every session of the order that was considered
     */
    public static function sessionsEnded(string $merchantRef, array $sessionIds, string $mode): self
    {
        $event = new self(
            self::TYPE_SESSION_EXPIRED,
            // One record per set of sessions: a session added later gives a new reference.
            'sessions:' . (string) end($sessionIds),
            'EXPIRED',
            $merchantRef,
            null,
            $mode === Settings::MODE_SANDBOX,
            null,
            null,
            null,
            self::SOURCE_STATUS_CHECK
        );
        $event->sessionIds = array_values($sessionIds);

        return $event;
    }

    /**
     * The order never had a checkout session (the customer left before the payment page made one, or making it
     * failed): no token was ever handed out, so no payment can exist. Nothing is read from CoolPay for it.
     */
    public static function neverStarted(string $merchantRef, string $mode): self
    {
        return new self(
            self::TYPE_NEVER_STARTED,
            // One record per order: the order has no session to name.
            'never_started',
            'EXPIRED',
            $merchantRef,
            null,
            $mode === Settings::MODE_SANDBOX,
            null,
            null,
            null,
            self::SOURCE_STATUS_CHECK
        );
    }

    public function isSuccess(): bool
    {
        return $this->type === self::TYPE_SUCCEEDED && $this->status === 'PAID';
    }

    public function isFailure(): bool
    {
        return in_array($this->type, [self::TYPE_FAILED, self::TYPE_EXPIRED, self::TYPE_SESSION_EXPIRED, self::TYPE_NEVER_STARTED], true);
    }

    /**
     * A payment from a payment link or into an open payment code of the same CoolPay account (callback fields
     * `payment_link_id`, `payment_type` = `open`), not from a checkout session this module created.
     */
    public function isFromLinkOrOpenCode(): bool
    {
        return $this->paymentLinkId !== null || $this->paymentType === 'open';
    }

    /** The mode the event belongs to, or null when unknown. */
    public function mode(): ?string
    {
        if ($this->sandbox === null) {
            return null;
        }

        return $this->sandbox ? Settings::MODE_SANDBOX : Settings::MODE_LIVE;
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
