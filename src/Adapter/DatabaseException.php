<?php

/**
 * CoolPay for PrestaShop.
 *
 * @author    PT Hobicode Teknologi Indonesia
 * @copyright 2026 PT Hobicode Teknologi Indonesia
 * @license   MIT
 */

namespace CoolPay\PrestaShop\Adapter;

/**
 * A database fault (a failed query or write). Transient by nature: a callback that meets one is answered 5xx, so
 * CoolPay sends it again.
 */
final class DatabaseException extends \RuntimeException
{
}
