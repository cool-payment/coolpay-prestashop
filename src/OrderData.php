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
 * What the checkout session needs from a platform order, in whole rupiah.
 */
final class OrderData
{
    /** @var int */
    public $orderId;

    /** @var string order number shown to the customer, used in the summary line "Pesanan #..." */
    public $orderReference;

    /** @var int order total in whole rupiah */
    public $total;

    /** @var int shipping in whole rupiah (part of $total) */
    public $shipping;

    /** @var list<array{name: string, qty: int|float|string, price: int|float|string}> */
    public $lines;

    /** @var string */
    public $customerName;

    /** @var string */
    public $customerEmail;

    /** @var string */
    public $customerPhone;

    /** @var string ISO code of the ORDER's own currency */
    public $currency;

    /**
     * @param list<array{name: string, qty: int|float|string, price: int|float|string}> $lines
     */
    public function __construct(
        int $orderId,
        string $orderReference,
        int $total,
        int $shipping,
        array $lines,
        string $customerName = '',
        string $customerEmail = '',
        string $customerPhone = '',
        string $currency = 'IDR'
    ) {
        $this->orderId = $orderId;
        $this->orderReference = $orderReference;
        $this->total = $total;
        $this->shipping = $shipping;
        $this->lines = $lines;
        $this->customerName = $customerName;
        $this->customerEmail = $customerEmail;
        $this->customerPhone = $customerPhone;
        $this->currency = strtoupper($currency);
    }
}
