<?php

/**
 * CoolPay for PrestaShop.
 *
 * @author    PT Hobicode Teknologi Indonesia
 * @copyright 2026 PT Hobicode Teknologi Indonesia
 * @license   MIT
 */

namespace CoolPay\PrestaShop;

use CoolPay\Exception\CoolPayException;

/**
 * The fallback when callbacks do not arrive: reads the checkout sessions of an order
 * (`GET /v1/checkout/sessions/{id}`) and applies what it finds like a callback. Used by the status endpoint of the
 * customer pages, the payment page (before it replaces a session), and the cron.
 *
 * Every session of the order counts: a payment on an older session that is still open pays the order, and the order
 * is cancelled only when all its sessions have ended, none of them is completed, and none could not be read. The
 * CoolPay reads happen before the order lock is taken; the processor checks under the lock that each result comes
 * from a session of the order, and marks a session completed only after its payment is recorded.
 *
 * Real money is never cancelled on an assumption: a live session that the shop cannot read (it runs in test mode)
 * never counts as ended by its clock, and a session read as expired counts only once its own end time (plus the
 * clock grace) has passed, because CoolPay turns an expired session into completed when a payment lands late.
 *
 * For the cron it also cancels an order whose payment never started (no session at all), without reading CoolPay.
 */
final class StatusChecker
{
    /** CoolPay asks merchants to check one session at most every 10 seconds. */
    public const MIN_INTERVAL_SECONDS = 10;

    /** Most sessions read in one check (newest first); the rest wait for the next check. */
    public const MAX_READS = 5;

    /** @var callable(string): array<mixed> */
    private $retrieve;

    /** @var PaymentProcessor */
    private $processor;

    /** @var OrderStore */
    private $store;

    /** @var Logger */
    private $logger;

    /**
     * @param callable(string): array<mixed> $retrieve returns the session for an id (CoolPay API read)
     */
    public function __construct(callable $retrieve, PaymentProcessor $processor, OrderStore $store, Logger $logger)
    {
        $this->retrieve = $retrieve;
        $this->processor = $processor;
        $this->store = $store;
        $this->logger = $logger;
    }

    /**
     * Reads every session of the order in the active mode whose final status is not known yet (the key of the other
     * mode cannot read its sessions), applies a payment found on any of them, and cancels the order when every known
     * session has ended: read as expired or as unpaid, in both cases after its own `expires_at` (plus the clock
     * grace) passed. A sandbox session of a shop in live mode counts as ended once its `expires_at` passed; a live
     * session of a shop in test mode never does (the order waits until the shop is back in live mode and reads it).
     *
     * @param bool $mayCancel false on the payment page, which is about to give the customer a new session
     *
     * @return array{result: string, action: string|null, reason: string, order_id: int|null}|null null while the order still waits
     */
    public function checkOrder(int $orderId, string $merchantRef, string $mode, int $now, bool $mayCancel = true): ?array
    {
        $sessions = $this->store->sessions($orderId);
        $toRead = [];
        foreach (array_reverse($sessions) as $session) {
            if ($session->mode === $mode && !$session->isSettled() && count($toRead) < self::MAX_READS) {
                $toRead[] = $session;
            }
        }

        $endedNow = [];
        $unsure = count(array_filter($sessions, static function (CheckoutSession $session) use ($mode) {
            return $session->mode === $mode && !$session->isSettled();
        })) - count($toRead);
        $outcome = null;
        foreach ($toRead as $session) {
            try {
                $data = ($this->retrieve)($session->id);
            } catch (CoolPayException $e) {
                ++$unsure;
                $this->logger->warning(sprintf('Status check of session %s for order %d failed: %s', $session->id, $orderId, $e->getMessage()), $orderId);
                continue;
            }
            if (($data['id'] ?? null) !== $session->id || (isset($data['merchant_ref']) && $data['merchant_ref'] !== $merchantRef)) {
                // The session must belong to this order: never let another merchant_ref through this path.
                ++$unsure;
                $this->logger->warning(sprintf('Status check of session %s for order %d answered for another session or merchant_ref: ignored.', $session->id, $orderId), $orderId);
                continue;
            }

            $event = PaymentEvent::fromSession($data);
            if ($event !== null) {
                if ($event->merchantRef !== null && $event->merchantRef !== $merchantRef) {
                    ++$unsure;
                    $this->logger->warning(sprintf('Payment %s of session %s names merchant_ref %s, not %s: ignored.', $event->reference, $session->id, $event->merchantRef, $merchantRef), $orderId);
                    continue;
                }
                $event->merchantRef = $merchantRef;
                $event->sessionIds = [$session->id];
                // The processor marks the session completed once the payment is recorded. When it throws (lock busy,
                // database fault), the session stays open and is read again by the next check.
                $outcome = $this->processor->process($event);
                continue;
            }

            $status = $data['status'] ?? null;
            if (($status === CheckoutSession::EXPIRED || $status === CheckoutSession::OPEN) && $session->hasPassed($now)) {
                // CoolPay shows no payment, and the session's own end time (plus the clock grace) has passed.
                if ($status === CheckoutSession::EXPIRED) {
                    $this->store->setSessionStatus($orderId, $session->id, CheckoutSession::EXPIRED);
                }
                $endedNow[] = $session->id;
            } elseif ($status !== CheckoutSession::OPEN) {
                // Expired before its own end time (a late payment can still turn it into completed), completed
                // without a payment, or a status this module does not know: read again by the next check.
                ++$unsure;
            }
        }

        if ($outcome !== null || !$mayCancel || $unsure > 0 || $sessions === []) {
            return $outcome;
        }
        foreach ($sessions as $session) {
            if ($session->status === CheckoutSession::COMPLETED) {
                // A completed session means a payment: never cancel such an order automatically.
                return null;
            }
            if ($session->status === CheckoutSession::EXPIRED || in_array($session->id, $endedNow, true)) {
                continue;
            }
            if ($session->mode === $mode) {
                return null;
            }
            if ($session->mode === Settings::MODE_LIVE) {
                // The test-mode key cannot read a live session, and it may hold real money: it never ends by its
                // clock. The order is settled when the shop is back in live mode and the session can be read.
                $this->logger->info(sprintf('Order %d is not cancelled: live session %s cannot be read in test mode.', $orderId, $session->id), $orderId);

                return null;
            }
            if (!$session->hasPassed($now)) {
                return null;
            }
        }

        return $this->processor->process(PaymentEvent::sessionsEnded($merchantRef, CheckoutSession::ids($sessions), $mode));
    }

    /**
     * Cancels an order whose payment never started: it awaits payment and never had a checkout session in any mode
     * (the customer left before the payment page made one, or making it failed, for example while CoolPay could not
     * be reached). Nothing is read from CoolPay, because there is nothing to read: a token is only handed out after
     * its session is stored, and a callback is never applied to an order without a session of its mode. The caller
     * picks such orders once they are old enough; under the order lock the processor checks again that the order
     * still awaits payment, still has no session in any mode, and has no claimed payment, so a session stored by the
     * payment page in the meantime wins.
     *
     * @return array{result: string, action: string|null, reason: string, order_id: int|null}
     */
    public function cancelNeverStarted(string $merchantRef, string $mode): array
    {
        return $this->processor->process(PaymentEvent::neverStarted($merchantRef, $mode));
    }

    public static function isDue(?int $lastCheckedAt, int $now): bool
    {
        return $lastCheckedAt === null || $now - $lastCheckedAt >= self::MIN_INTERVAL_SECONDS;
    }
}
