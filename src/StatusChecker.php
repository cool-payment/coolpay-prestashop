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
     * session has ended: read as expired, or read as unpaid after its own `expires_at` passed; a session of the other
     * mode counts as ended once its `expires_at` passed.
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
            if ($status === CheckoutSession::EXPIRED) {
                $this->store->setSessionStatus($orderId, $session->id, CheckoutSession::EXPIRED);
                $endedNow[] = $session->id;
            } elseif ($status === CheckoutSession::OPEN && $session->hasPassed($now)) {
                // CoolPay shows no payment, and the session's own end time has passed.
                $endedNow[] = $session->id;
            } elseif ($status !== CheckoutSession::OPEN) {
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
            $ended = $session->status === CheckoutSession::EXPIRED
                || in_array($session->id, $endedNow, true)
                || ($session->mode !== $mode && $session->hasPassed($now));
            if (!$ended) {
                return null;
            }
        }

        return $this->processor->process(PaymentEvent::sessionsEnded($merchantRef, CheckoutSession::ids($sessions), $mode));
    }

    public static function isDue(?int $lastCheckedAt, int $now): bool
    {
        return $lastCheckedAt === null || $now - $lastCheckedAt >= self::MIN_INTERVAL_SECONDS;
    }
}
