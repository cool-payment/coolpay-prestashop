<?php

/**
 * CoolPay for PrestaShop.
 *
 * @author    PT Hobicode Teknologi Indonesia
 * @copyright 2026 PT Hobicode Teknologi Indonesia
 * @license   MIT
 */

namespace CoolPay\PrestaShop;

use CoolPay\Exception\ConflictException;
use CoolPay\Exception\UnexpectedValueException;
use CoolPay\Exception\ValidationException;

/**
 * Creates a checkout session with the Idempotency-Key `<merchant_ref>-<amount>-<attempt>`, moving to the next attempt
 * number when a key can no longer give a usable session:
 * - 422 "idempotency key already used" (the key was sent before with another body): it can never succeed again;
 * - an answer whose session is (almost) over: CoolPay replayed the stored answer of an earlier request with this key.
 * At most MAX_KEYS keys per call, so an order never gets stuck on one key for the 24 hours CoolPay keeps it.
 */
final class SessionCreator
{
    public const MAX_KEYS = 5;

    /** Waits for an answer of the same key that is still being processed (409). */
    private const MAX_CONFLICT_WAITS = 3;

    /** @var callable(array<string, mixed>, string): array<mixed> */
    private $create;

    /** @var callable(float): void */
    private $sleep;

    /** @var Logger */
    private $logger;

    /** @var int the last attempt number create() sent (0 before the first call) */
    private $lastAttempt = 0;

    /**
     * @param callable(array<string, mixed>, string): array<mixed> $create sends the request with the Idempotency-Key
     * @param callable(float): void|null                            $sleep
     */
    public function __construct(callable $create, Logger $logger, ?callable $sleep = null)
    {
        $this->create = $create;
        $this->logger = $logger;
        $this->sleep = $sleep ?: static function (float $seconds): void {
            usleep((int) ($seconds * 1000000));
        };
    }

    /**
     * @param array<string, mixed> $params request body (SessionRequest::params())
     * @param int                  $attempt first attempt number to try (SessionRequest::nextAttempt())
     *
     * @return array{id: string, token: string, expires_at: int, mode: string, attempt: int, replayed: list<CheckoutSession>}
     *               the usable session, the attempt number that gave it, and the older sessions CoolPay replayed
     *               on the way (they belong to the order and stay payable until they end)
     *
     * @throws \CoolPay\Exception\CoolPayException when CoolPay refuses or cannot be reached
     * @throws \RuntimeException                  when MAX_KEYS keys gave no usable session
     */
    public function create(array $params, string $merchantRef, int $amount, int $attempt, string $mode, int $now): array
    {
        $attempt = max(1, $attempt);
        $replayed = [];
        for ($keys = 1; $keys <= self::MAX_KEYS; $keys++, $attempt++) {
            $this->lastAttempt = $attempt;
            $key = SessionRequest::idempotencyKey($merchantRef, $amount, $attempt);
            $session = $this->send($params, $key);
            if ($session === null) {
                $this->logger->info(sprintf('Idempotency-Key of attempt %d for %s was already used with another request: next attempt.', $attempt, $merchantRef));
                continue;
            }
            $expiresAt = isset($session['expires_at']) && is_string($session['expires_at']) ? strtotime($session['expires_at']) : false;
            if (!isset($session['id'], $session['token']) || !is_string($session['id']) || !is_string($session['token']) || $expiresAt === false) {
                throw new UnexpectedValueException('CoolPay answered a checkout session without id, token, or expires_at.');
            }
            $sessionMode = isset($session['mode']) && is_string($session['mode']) ? $session['mode'] : $mode;
            if (!SessionRequest::isFresh($expiresAt, $now)) {
                // The stored answer of an earlier request with this key (its answer never reached the shop): that
                // session is over or about to be, so ask again with the next key. It still belongs to the order.
                $this->logger->info(sprintf('Idempotent replay of an old session for %s (attempt %d): next attempt.', $merchantRef, $attempt));
                $replayed[] = new CheckoutSession($session['id'], $sessionMode, $amount, $expiresAt, $attempt);
                continue;
            }

            return [
                'id' => $session['id'],
                'token' => $session['token'],
                'expires_at' => $expiresAt,
                'mode' => $sessionMode,
                'attempt' => $attempt,
                'replayed' => $replayed,
            ];
        }

        throw new \RuntimeException(sprintf('No usable checkout session for %s after %d Idempotency-Keys.', $merchantRef, self::MAX_KEYS));
    }

    /** The last attempt number the previous create() sent, also when it failed (store it: never send it again). */
    public function lastAttempt(): int
    {
        return $this->lastAttempt;
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<mixed>|null null when CoolPay refused the key as already used with another body
     */
    private function send(array $params, string $key): ?array
    {
        for ($waits = 0;; $waits++) {
            try {
                return ($this->create)($params, $key);
            } catch (ConflictException $e) {
                // The same key is still being processed by another request: wait for its answer.
                if ($waits >= self::MAX_CONFLICT_WAITS) {
                    throw $e;
                }
                ($this->sleep)(1.0);
            } catch (ValidationException $e) {
                if (!$e->isIdempotencyKeyReused()) {
                    throw $e;
                }

                return null;
            }
        }
    }
}
