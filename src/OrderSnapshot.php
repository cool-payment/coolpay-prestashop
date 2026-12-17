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
 * The payment-relevant state of one order, read under the order lock.
 */
final class OrderSnapshot
{
    /** In the "Awaiting CoolPay payment" state. */
    public const STATE_AWAITING = 'awaiting';
    /** In the platform's "payment accepted" state. */
    public const STATE_PAID = 'paid';
    /** Cancelled (by CoolPay or by the merchant). */
    public const STATE_CANCELLED = 'cancelled';
    /** Held for review (payment error), for example after an amount mismatch. */
    public const STATE_HOLD = 'hold';
    /** Any other state the merchant moved the order to (shipped, refunded, ...). */
    public const STATE_OTHER = 'other';

    /** @var int */
    public $orderId;

    /** @var string */
    public $merchantRef;

    /** @var string */
    public $state;

    /** @var int|null current order total in whole rupiah; null when it is not a whole rupiah amount */
    public $amount;

    /** @var string|null CoolPay reference already recorded as the payment of this order */
    public $paidReference;

    /** @var string ISO code of the ORDER's own currency (CoolPay only takes IDR) */
    public $currency;

    /**
     * @var bool another order of the same group still awaits payment (a platform that splits one cart into several
     *           orders, which CoolPay sees as one payment)
     */
    public $groupAwaiting;

    public function __construct(int $orderId, string $merchantRef, string $state, ?int $amount, ?string $paidReference, string $currency = 'IDR', bool $groupAwaiting = false)
    {
        $this->orderId = $orderId;
        $this->merchantRef = $merchantRef;
        $this->state = $state;
        $this->amount = $amount;
        $this->paidReference = $paidReference;
        $this->currency = strtoupper($currency);
        $this->groupAwaiting = $groupAwaiting;
    }

    public function isRupiah(): bool
    {
        return $this->currency === 'IDR';
    }
}
