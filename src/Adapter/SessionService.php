<?php

/**
 * CoolPay for PrestaShop.
 *
 * @author    PT Hobicode Teknologi Indonesia
 * @copyright 2026 PT Hobicode Teknologi Indonesia
 * @license   MIT
 */

namespace CoolPay\PrestaShop\Adapter;

use CoolPay\PrestaShop\CheckoutSession;
use CoolPay\PrestaShop\Logger;
use CoolPay\PrestaShop\SessionCreator;
use CoolPay\PrestaShop\SessionRecorder;
use CoolPay\PrestaShop\SessionRequest;
use CoolPay\PrestaShop\Settings;
use CoolPay\PrestaShop\StatusChecker;

/**
 * Gives the payment page the checkout session of an order: the stored one while it has at least 20 minutes left,
 * otherwise a new one. Before a new one is made, the open sessions of the order are read once: a session paid while
 * callbacks did not arrive is applied instead.
 *
 * The order lock is never held across a CoolPay call (they take seconds, and a callback for the order must not wait
 * for them). A new session is stored afterwards under the lock, with the order read fresh: when the order stopped
 * awaiting payment meanwhile (a status check cancelled it, a callback paid it), the session is recorded but not given
 * to the customer.
 */
final class SessionService
{
    /** @var SessionCreator */
    private $creator;

    /** @var Repository */
    private $repository;

    /** @var Settings */
    private $settings;

    /** @var Logger */
    private $logger;

    /** @var StatusChecker */
    private $checker;

    /** @var SessionRecorder */
    private $recorder;

    public function __construct(SessionCreator $creator, Repository $repository, Settings $settings, Logger $logger, StatusChecker $checker, SessionRecorder $recorder)
    {
        $this->creator = $creator;
        $this->repository = $repository;
        $this->settings = $settings;
        $this->logger = $logger;
        $this->checker = $checker;
        $this->recorder = $recorder;
    }

    /**
     * The session to open in the popup, or null when the order no longer awaits payment (a stored session turned out
     * to be paid, or the order changed while the new session was made): show the order's real state instead.
     *
     * @return array{session_id: string, token: string, expires_at: int, amount: int}|null
     *
     * @throws \CoolPay\Exception\CoolPayException when CoolPay refuses or cannot be reached
     * @throws \InvalidArgumentException           when the order cannot be paid with CoolPay (not in rupiah, ...)
     * @throws \RuntimeException                   when no usable session could be created or stored
     */
    public function ensure(\Order $order): ?array
    {
        $orderId = (int) PrestaShopOrderStore::group($order)[0]->id;
        $row = $this->repository->findByOrderId($orderId);
        if ($row === null) {
            throw new \RuntimeException('Order ' . $orderId . ' is not a CoolPay order.');
        }
        $data = OrderMapper::toOrderData($order);
        $merchantRef = (string) $row['merchant_ref'];
        // Refuses an order that is not in rupiah before anything is stored or sent.
        $params = SessionRequest::params($data, $this->settings, $merchantRef);
        if ($data->total !== (int) $row['amount']) {
            $this->repository->updateAmount($orderId, $data->total);
        }

        $storedAmount = $row['session_amount'] !== null ? (int) $row['session_amount'] : null;
        $storedExpiry = $row['session_expires_at'] !== null ? (int) $row['session_expires_at'] : null;
        $storedMode = $row['session_mode'] !== null ? (string) $row['session_mode'] : null;
        if (SessionRequest::canReuse($row['session_id'], $row['session_token'], $storedAmount, $storedExpiry, $data->total, time(), $storedMode, $this->settings->mode())) {
            return [
                'session_id' => (string) $row['session_id'],
                'token' => (string) $row['session_token'],
                'expires_at' => (int) $storedExpiry,
                'amount' => $data->total,
            ];
        }

        // A session is about to be replaced: one of the order's sessions may have been paid already.
        if ($this->hasOpenSession($orderId) && $this->repository->claimStatusCheck($orderId, time(), StatusChecker::MIN_INTERVAL_SECONDS)) {
            $result = $this->checker->checkOrder($orderId, $merchantRef, $this->settings->mode(), time(), false);
            if ($result !== null && in_array($result['result'], ['applied', 'duplicate'], true)) {
                return null;
            }
        }

        // No stored session, or one that ended, is about to, or has another amount or mode: the next attempt, with a
        // new Idempotency-Key (an old key would only replay the old session).
        try {
            $created = $this->creator->create(
                $params,
                $merchantRef,
                $data->total,
                SessionRequest::nextAttempt((int) $row['session_attempt']),
                $this->settings->mode(),
                time()
            );
        } finally {
            // Also after a failure: the keys tried are never tried again for this order.
            $this->repository->bumpAttempt($orderId, $this->creator->lastAttempt());
        }
        $session = new CheckoutSession($created['id'], $created['mode'], $data->total, $created['expires_at'], $created['attempt']);
        if (!$this->recorder->record($orderId, $session, $created['token'], $created['replayed'])) {
            return null;
        }
        $this->logger->info(sprintf('Checkout session %s created for %s (Rp %d, attempt %d).', $created['id'], $merchantRef, $data->total, $created['attempt']), $orderId);

        return ['session_id' => $created['id'], 'token' => $created['token'], 'expires_at' => $created['expires_at'], 'amount' => $data->total];
    }

    private function hasOpenSession(int $orderId): bool
    {
        foreach ($this->repository->sessions($orderId) as $session) {
            if ($session->mode === $this->settings->mode() && $session->status === CheckoutSession::OPEN) {
                return true;
            }
        }

        return false;
    }
}
