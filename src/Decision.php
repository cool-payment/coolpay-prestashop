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
 * What to do with an order for one payment event.
 */
final class Decision
{
    /** Move the order to paid and record the reference as its transaction id. */
    public const MARK_PAID = 'mark_paid';
    /** Record the payment and a note, but keep the state the merchant chose. */
    public const RECORD_PAYMENT = 'record_payment';
    /** Amount or currency does not fit the order: hold the order for review. */
    public const HOLD = 'hold';
    /** A second PAID reference on a paid order: note "Pembayaran ganda", no state change. */
    public const DOUBLE_PAYMENT = 'double_payment';
    /** A bill failed or expired while the session goes on: a staff note, no state change. */
    public const NOTE = 'note';
    /** Every session of the order ended without payment: cancel the order that still awaits payment. */
    public const CANCEL = 'cancel';
    /** Nothing to change (late failure after payment, an order not awaiting payment, ...). */
    public const IGNORE = 'ignore';
    /** Refused: the event belongs to another mode than the active one. */
    public const REJECT = 'reject';

    /** @var string */
    public $action;

    /** @var string machine-readable reason, for logs and tests */
    public $reason;

    /** @var string|null Indonesian staff note for the order, null for none */
    public $note;

    /** @var bool whether the hold also changes the order state */
    public $changeState;

    public function __construct(string $action, string $reason, ?string $note = null, bool $changeState = true)
    {
        $this->action = $action;
        $this->reason = $reason;
        $this->note = $note;
        $this->changeState = $changeState;
    }
}
