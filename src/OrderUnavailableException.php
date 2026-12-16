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
 * The order of a payment event can no longer be loaded (deleted or purged). A permanent condition: the callback is
 * answered 200 and logged, because a retry by CoolPay cannot fix it and would hold the merchant's callback queue.
 */
final class OrderUnavailableException extends \RuntimeException
{
}
