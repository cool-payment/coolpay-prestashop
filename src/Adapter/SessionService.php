<?php

/**
 * CoolPay for PrestaShop.
 *
 * @author    PT Hobicode Teknologi Indonesia
 * @copyright 2026 PT Hobicode Teknologi Indonesia
 * @license   MIT
 */

namespace CoolPay\PrestaShop\Adapter;

use CoolPay\Client;
use CoolPay\Exception\ConflictException;
use CoolPay\Exception\ValidationException;
use CoolPay\PrestaShop\Logger;
use CoolPay\PrestaShop\SessionRequest;
use CoolPay\PrestaShop\Settings;

/**
 * Creates the checkout session of an order, or reuses the stored one while it is still open.
 */
final class SessionService
{
    /** @var Client */
    private $client;

    /** @var Repository */
    private $repository;

    /** @var Settings */
    private $settings;

    /** @var Logger */
    private $logger;

    /** @var callable(float): void */
    private $sleep;

    public function __construct(Client $client, Repository $repository, Settings $settings, Logger $logger, ?callable $sleep = null)
    {
        $this->client = $client;
        $this->repository = $repository;
        $this->settings = $settings;
        $this->logger = $logger;
        $this->sleep = $sleep ?: static function (float $seconds): void {
            usleep((int) ($seconds * 1000000));
        };
    }

    /**
     * @return array{session_id: string, token: string, expires_at: int, amount: int}
     *
     * @throws \CoolPay\Exception\CoolPayException when CoolPay refuses or cannot be reached
     */
    public function ensure(\Order $order): array
    {
        $orderId = (int) PrestaShopOrderStore::group($order)[0]->id;
        $locked = $this->repository->lock($orderId, 15);
        try {
            $row = $this->repository->findByOrderId($orderId);
            if ($row === null) {
                throw new \RuntimeException('Order ' . $orderId . ' is not a CoolPay order.');
            }
            $data = OrderMapper::toOrderData($order);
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

            // No stored session, or one that ended, is about to, or has another amount or mode: the next attempt,
            // with a new Idempotency-Key (an old key would only replay the old session).
            $attempt = SessionRequest::nextAttempt($row['session_id'] !== null ? (string) $row['session_id'] : null, (int) $row['session_attempt']);
            $params = SessionRequest::params($data, $this->settings, (string) $row['merchant_ref']);
            $session = $this->create($params, (string) $row['merchant_ref'], $data->total, $attempt);
            $expiresAt = self::expiry($session);
            if ($expiresAt !== false && !SessionRequest::isFresh($expiresAt, time())) {
                // CoolPay replayed the stored answer of an earlier request with this key (an attempt whose answer
                // never reached the shop): that session is too old, so ask once more with the next key.
                $this->logger->info(sprintf('Idempotent replay of an old session for %s (attempt %d): next attempt.', $row['merchant_ref'], $attempt), $orderId);
                $attempt++;
                $session = $this->create($params, (string) $row['merchant_ref'], $data->total, $attempt);
                $expiresAt = self::expiry($session);
            }
            if (!isset($session['id'], $session['token']) || $expiresAt === false) {
                throw new \CoolPay\Exception\UnexpectedValueException('CoolPay answered a checkout session without id, token, or expires_at.');
            }
            $this->repository->saveSession($orderId, (string) $session['id'], (string) $session['token'], $data->total, $expiresAt, $attempt, (string) ($session['mode'] ?? $this->settings->mode()));
            $this->logger->info(sprintf('Checkout session %s created for %s (Rp %d, attempt %d).', $session['id'], $row['merchant_ref'], $data->total, $attempt), $orderId);

            return ['session_id' => (string) $session['id'], 'token' => (string) $session['token'], 'expires_at' => $expiresAt, 'amount' => $data->total];
        } finally {
            if ($locked) {
                $this->repository->unlock($orderId);
            }
        }
    }

    /**
     * @param array<mixed> $session
     *
     * @return int|false
     */
    private static function expiry(array $session)
    {
        return isset($session['expires_at']) && is_string($session['expires_at']) ? strtotime($session['expires_at']) : false;
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<mixed>
     */
    private function create(array $params, string $merchantRef, int $amount, int &$attempt): array
    {
        $retriedKey = false;
        for ($try = 1;; $try++) {
            $key = SessionRequest::idempotencyKey($merchantRef, $amount, $attempt);
            try {
                return $this->client->checkoutSessions->create($params, ['idempotency_key' => $key]);
            } catch (ConflictException $e) {
                // The same key is still being processed by another request: wait for its answer.
                if ($try >= 4) {
                    throw $e;
                }
                ($this->sleep)(1.0);
            } catch (ValidationException $e) {
                // The key was already used with another body (settings changed since): use a new attempt once.
                if ($retriedKey || stripos($e->getMessage(), 'idempotency') === false) {
                    throw $e;
                }
                $retriedKey = true;
                $attempt++;
            }
        }
    }
}
