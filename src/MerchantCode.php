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
 * The merchant code shown in the settings is learnt from verified callbacks, never typed. It never decides whether a
 * payment counts: a verified signature already proves the callback was signed with this shop's callback secret. A
 * callback with another code is a configuration warning (log and admin notice) and is still applied.
 */
final class MerchantCode
{
    public const PATTERN = '/^[A-Za-z0-9-]{3,32}$/';

    /** Nothing to do: no usable code in the callback. */
    public const NONE = 'none';
    /** No code stored yet: store this one. */
    public const LEARN = 'learn';
    /** Same code as stored. */
    public const MATCH = 'match';
    /** Another code than the stored one: warn, still apply the event. */
    public const MISMATCH = 'mismatch';

    private function __construct()
    {
    }

    public static function compare(string $known, ?string $fromCallback): string
    {
        if ($fromCallback === null || preg_match(self::PATTERN, $fromCallback) !== 1) {
            return self::NONE;
        }
        if ($known === '') {
            return self::LEARN;
        }

        return hash_equals($known, $fromCallback) ? self::MATCH : self::MISMATCH;
    }
}
