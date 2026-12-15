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
     * Takes the per-order lock (serialises callbacks and status checks of one order).
     * Returns false when the lock could not be taken in time.
     */
    public function lock(int $orderId): bool;

    public function unlock(int $orderId): void;

    /** Reads the order again; call it while holding the lock. */
    public function snapshot(int $orderId): OrderSnapshot;

    /**
     * Whether this (reference, status) pair was already processed for the order. Per order, not global: CoolPay
     * references are unique per merchant account, and a shop can move to another account (TEST-0001 again).
     */
    public function isProcessed(int $orderId, string $reference, string $status): bool;

    /** Remembers that this (reference, status) pair was processed for the order, with the action taken. */
    public function recordEvent(int $orderId, PaymentEvent $event, string $action, string $reason): void;

    /**
     * Records $event->reference as the payment of the order and moves it to the paid state.
     * Atomic: returns false (and changes nothing) when another reference is already recorded.
     */
    public function markPaid(int $orderId, PaymentEvent $event): bool;

    /** Records the payment reference without changing the order state. Atomic like markPaid(). */
    public function recordPayment(int $orderId, PaymentEvent $event): bool;

    /** Moves the order to the review state (payment error) when $changeState is true. */
    public function hold(int $orderId, PaymentEvent $event, bool $changeState): void;

    /** Cancels the order. */
    public function cancel(int $orderId): void;

    /** Adds a staff-only note to the order. */
    public function addNote(int $orderId, string $note): void;
}
