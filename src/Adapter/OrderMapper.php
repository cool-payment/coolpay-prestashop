<?php

/**
 * CoolPay for PrestaShop.
 *
 * @author    PT Hobicode Teknologi Indonesia
 * @copyright 2026 PT Hobicode Teknologi Indonesia
 * @license   MIT
 */

namespace CoolPay\PrestaShop\Adapter;

use CoolPay\PrestaShop\OrderData;
use CoolPay\Util\Money;

/**
 * Reads what the checkout session needs from a PrestaShop order (and the orders sharing its reference).
 */
final class OrderMapper
{
    private function __construct()
    {
    }

    public static function toOrderData(\Order $order): OrderData
    {
        $group = PrestaShopOrderStore::group($order);
        $lines = [];
        $shipping = 0.0;
        foreach ($group as $member) {
            $shipping += (float) $member->total_shipping_tax_incl;
            foreach ($member->getProducts() as $product) {
                $lines[] = [
                    'name' => (string) $product['product_name'],
                    'qty' => (int) $product['product_quantity'],
                    // Unit price as PrestaShop computed it; a fraction makes CheckoutItems send one line.
                    'price' => self::number((float) $product['unit_price_tax_incl']),
                ];
            }
            // Gift wrapping is not an item line: it makes the lines not add up, so one line is sent.
        }

        $customer = new \Customer((int) $order->id_customer);
        $address = new \Address((int) $order->id_address_invoice);
        $phone = '';
        foreach ([(string) $address->phone_mobile, (string) $address->phone] as $candidate) {
            if (trim($candidate, " \t\n\r\0\x0B") !== '') {
                $phone = $candidate;
                break;
            }
        }

        return new OrderData(
            (int) $group[0]->id,
            (string) $order->reference,
            PrestaShopOrderStore::groupTotal($order),
            Money::toRupiah(round($shipping, 2)),
            $lines,
            trim($customer->firstname . ' ' . $customer->lastname, " \t\n\r\0\x0B"),
            (string) $customer->email,
            $phone,
            PrestaShopOrderStore::currencyOf($order)
        );
    }

    /**
     * A whole number as int, anything else as a string CheckoutItems will refuse (so the order is
     * summarised in one line instead of sending a rounded price).
     *
     * @return int|string
     */
    private static function number(float $value)
    {
        $rounded = round($value, 2);
        if (floor($rounded) === $rounded) {
            return (int) $rounded;
        }

        return number_format($rounded, 2, '.', '');
    }
}
