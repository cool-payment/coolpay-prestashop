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
 * One checkout session of an order, as stored by the module.
 *
 * A new session is created when the stored one has under 20 minutes left, but the bills of the older session stay
 * payable until its own `expires_at`. So every session of an order counts: a payment on any of them pays the order,
 * and the order is cancelled only when all of them have ended.
 */
final class CheckoutSession
{
    /** Final status not known yet (CoolPay said `open`, or nobody asked). */
    public const OPEN = 'open';
    /** CoolPay said `completed`: a bill of the session was paid. */
    public const COMPLETED = 'completed';
    /** CoolPay said `expired`: the session ended without a payment. */
    public const EXPIRED = 'expired';

    /**
     * Seconds added to a stored `expires_at` before the shop treats the session as over on its own clock, so a server
     * clock that runs a little fast never ends a session CoolPay still keeps open.
     */
    public const CLOCK_GRACE_SECONDS = 120;

    /** @var string */
    public $id;

    /** @var string sandbox or live */
    public $mode;

    /** @var int */
    public $amount;

    /** @var int unix time the session ends */
    public $expiresAt;

    /** @var int */
    public $attempt;

    /** @var string */
    public $status;

    public function __construct(string $id, string $mode, int $amount, int $expiresAt, int $attempt = 0, string $status = self::OPEN)
    {
        $this->id = $id;
        $this->mode = $mode === Settings::MODE_LIVE ? Settings::MODE_LIVE : Settings::MODE_SANDBOX;
        $this->amount = $amount;
        $this->expiresAt = $expiresAt;
        $this->attempt = $attempt;
        $this->status = in_array($status, [self::OPEN, self::COMPLETED, self::EXPIRED], true) ? $status : self::OPEN;
    }

    /** Its stored end time (plus the clock grace) has passed. */
    public function hasPassed(int $now): bool
    {
        return $this->expiresAt + self::CLOCK_GRACE_SECONDS <= $now;
    }

    /** CoolPay already told how the session ended. */
    public function isSettled(): bool
    {
        return $this->status !== self::OPEN;
    }

    /**
     * The ids of the sessions.
     *
     * @param list<CheckoutSession> $sessions
     *
     * @return list<string>
     */
    public static function ids(array $sessions): array
    {
        $ids = [];
        foreach ($sessions as $session) {
            $ids[] = $session->id;
        }

        return $ids;
    }
}
