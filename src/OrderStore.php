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
 * Platform side of payment processing: finding, locking, and changing orders.
 */
interface OrderStore
{
    /** The order id for a merchant_ref created by this module, or null. */
    public function findOrderId(string $merchantRef): ?int;

    /**
     * Takes the per-order lock (serialises callbacks and status checks of one order). Waits at most 3 seconds: a
     * callback must be answered fast. Returns false when the lock could not be taken in time.
     */
    public function lock(int $orderId): bool;

    public function unlock(int $orderId): void;

    /**
     * Reads the order again; call it while holding the lock.
     *
     * @throws OrderUnavailableException when the order no longer exists (deleted, purged)
     */
    public function snapshot(int $orderId): OrderSnapshot;

    /**
     * Every checkout session stored for the order, oldest first.
     *
     * @return list<CheckoutSession>
     */
    public function sessions(int $orderId): array;

    /** Adds a session to the order's list; a session already in the list is kept as it is. */
    public function addSession(int $orderId, CheckoutSession $session): void;

    /**
     * Stores a new session with its token: it joins the order's list and becomes the current one (the one the
     * payment page reuses) unless a session of a later attempt is already current. Call it while holding the lock.
     */
    public function storeSession(int $orderId, CheckoutSession $session, string $token): void;

    /** The id of the order's current session (the one the payment page reuses), or null when it has none. */
    public function currentSessionId(int $orderId): ?string;

    /**
     * Stores what CoolPay said about a session of the order (CheckoutSession::OPEN, COMPLETED, or EXPIRED).
     * COMPLETED only after the payment of that session was recorded for the order. EXPIRED is written only over OPEN,
     * never over COMPLETED (a late payment turns an expired session into completed, never the other way round).
     */
    public function setSessionStatus(int $orderId, string $sessionId, string $status): void;

    /**
     * Whether this (reference, status) pair was already processed for the order. Per order, not global: CoolPay
     * references are unique per merchant account, and a shop can move to another account (TEST-0001 again).
     */
    public function isProcessed(int $orderId, string $reference, string $status): bool;

    /** Whether any event with this status was recorded for the order (for example a noted live payment). */
    public function hasEventStatus(int $orderId, string $status): bool;

    /** Remembers that this (reference, status) pair was processed for the order, with the action taken. */
    public function recordEvent(int $orderId, PaymentEvent $event, string $action, string $reason): void;

    /**
     * Records $event->reference as the payment of the order and moves it to the paid state, with $note (if any) as a
     * staff note. Atomic: returns false (and changes nothing) when another reference is already recorded. Idempotent
     * for the reference already recorded: it finishes the orders (of the group) not yet in the paid state, without a
     * second payment for those already done. Throws when an order is not in the paid state afterwards (a state
     * change that failed or did not take), so the payment never counts as recorded for an order that is not paid.
     */
    public function markPaid(int $orderId, PaymentEvent $event, ?string $note): bool;

    /** Records the payment reference without changing the order state. Atomic like markPaid(). */
    public function recordPayment(int $orderId, PaymentEvent $event): bool;

    /** Moves the order to the review state (payment error) when $changeState is true; $note (if any) either way. */
    public function hold(int $orderId, PaymentEvent $event, bool $changeState, ?string $note): void;

    /** Cancels the order if it still awaits payment, with $note (if any). */
    public function cancel(int $orderId, ?string $note): void;

    /** Adds a staff-only note to the order. */
    public function addNote(int $orderId, string $note): void;
}
