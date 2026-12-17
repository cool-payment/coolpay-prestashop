<?php

/**
 * CoolPay for PrestaShop.
 *
 * @author    PT Hobicode Teknologi Indonesia
 * @copyright 2026 PT Hobicode Teknologi Indonesia
 * @license   MIT
 */

namespace CoolPay\PrestaShop;

use CoolPay\Exception\SignatureVerificationException;
use CoolPay\Exception\UnexpectedValueException;
use CoolPay\Webhook;

/**
 * The callback endpoint without the platform: verifies the raw body and maps outcomes to HTTP.
 *
 * CoolPay sends the callbacks of both modes to the same URL, in one ordered queue per merchant, and retries a
 * refused callback for about an hour while holding every later one. So only real faults are refused:
 * 401 when no configured callback secret verifies the signature, 400 malformed body, 405 not POST,
 * 503 not configured, 500 lock timeout or database fault (CoolPay retries). Everything verified gets 200: callbacks
 * of the other mode, unknown or deleted orders are logged and ignored (a live payment in test mode also gets a staff
 * note on its order). No CoolPay API call is made here: the answer depends on stored data only.
 */
final class CallbackHandler
{
    public const MAX_BODY_BYTES = 65536;

    public const RESULT_IGNORED_MODE = 'ignored';

    /** A payment from a payment link or an open payment code: answered, logged, never applied. */
    public const RESULT_NOT_CHECKOUT = 'not_checkout';

    /** @var callable(): PaymentProcessor */
    private $processorFactory;

    /** @var array<string, string> callback secret per mode */
    private $callbackSecrets;

    /** @var string */
    private $activeMode;

    /** @var Logger */
    private $logger;

    /** @var PaymentEvent|null the last verified event of the active mode, for the caller */
    private $lastEvent;

    /**
     * @param callable(): PaymentProcessor $processorFactory built only after the signature is valid
     * @param array<string, string>        $callbackSecrets  every configured callback secret, by mode
     */
    public function __construct(callable $processorFactory, array $callbackSecrets, string $activeMode, Logger $logger)
    {
        $this->processorFactory = $processorFactory;
        // Only secrets stored under the mode their prefix names (Settings guarantees it; checked again here).
        $this->callbackSecrets = [];
        foreach ($callbackSecrets as $secretMode => $secret) {
            if (is_string($secret) && $secret !== '' && Webhook::secretMode($secret) === $secretMode) {
                $this->callbackSecrets[$secretMode] = $secret;
            }
        }
        $this->activeMode = $activeMode;
        $this->logger = $logger;
    }

    /**
     * @return array{0: int, 1: array<string, mixed>} HTTP status and JSON body
     */
    public function handle(string $method, string $rawBody, ?string $signature): array
    {
        $this->lastEvent = null;
        if (strtoupper($method) !== 'POST') {
            return [405, ['error' => 'method_not_allowed']];
        }
        if ($this->callbackSecrets === []) {
            $this->logger->error('Callback received but no callback secret is configured.');

            return [503, ['error' => 'not_configured']];
        }
        if (strlen($rawBody) > self::MAX_BODY_BYTES) {
            return [400, ['error' => 'malformed_body']];
        }

        // The secret that verifies the signature tells the mode of the callback. Webhook::verify() checks every
        // configured secret in constant time (all of them, also after a match) and returns the mode of the match.
        $mode = Webhook::verify($rawBody, $signature, array_values($this->callbackSecrets));
        $secret = $mode !== null ? (string) ($this->callbackSecrets[$mode] ?? '') : '';
        if ($mode === null || $secret === '') {
            $this->logger->warning('Callback refused: ' . self::signatureProblem($signature));

            return [401, ['error' => 'invalid_signature']];
        }

        try {
            $body = Webhook::constructEvent($rawBody, $signature, $secret);
        } catch (SignatureVerificationException $e) {
            // Not reachable after Webhook::verify(); kept so a library change cannot turn into a 500.
            $this->logger->warning('Callback refused: ' . $e->getMessage());

            return [401, ['error' => 'invalid_signature']];
        } catch (UnexpectedValueException $e) {
            $this->logger->warning('Callback refused: ' . $e->getMessage());

            return [400, ['error' => 'malformed_body']];
        }

        $event = PaymentEvent::fromCallback($body);
        if (!in_array($event->type, [PaymentEvent::TYPE_SUCCEEDED, PaymentEvent::TYPE_FAILED, PaymentEvent::TYPE_EXPIRED], true)) {
            $this->logger->info('Callback event ' . $event->type . ' ' . $event->reference . ' is not handled by this module.');

            return [200, ['received' => true, 'result' => 'unsupported_event']];
        }

        $flagMode = $event->sandbox === null ? $mode : ($event->sandbox ? Settings::MODE_SANDBOX : Settings::MODE_LIVE);
        if ($flagMode !== $mode) {
            $this->logger->warning(sprintf(
                'Callback %s %s ignored: signed with the %s callback secret but marked %s.',
                $event->type,
                $event->reference,
                $mode,
                $flagMode
            ));

            return [200, ['received' => true, 'result' => self::RESULT_IGNORED_MODE]];
        }
        if ($event->isFromLinkOrOpenCode()) {
            // This module only creates checkout sessions. A payment link or an open payment code of the same account
            // can carry any merchant_ref, so its payment is never taken as the payment of an order.
            $this->logger->warning(sprintf(
                'Callback %s %s (%s) ignored: it comes from a payment link or an open payment code, not from a checkout session of this module.',
                $event->type,
                $event->reference,
                $mode
            ));
            if ($mode === Settings::MODE_LIVE && $event->isSuccess() && !$this->noteLivePayment($event, PaymentProcessor::LIVE_NOT_CHECKOUT)) {
                return [500, ['error' => 'processing_failed']];
            }

            return [200, ['received' => true, 'result' => self::RESULT_NOT_CHECKOUT]];
        }
        if ($mode !== $this->activeMode) {
            $this->logger->warning(sprintf(
                'Callback %s %s (%s) ignored: the shop works in %s mode. No order was changed.',
                $event->type,
                $event->reference,
                $mode,
                $this->activeMode
            ));
            // Real money came in while the shop is in test mode: staff must see it on the order, not only in a log.
            if ($mode === Settings::MODE_LIVE && $event->isSuccess() && !$this->noteLivePayment($event, PaymentProcessor::LIVE_TEST_MODE)) {
                return [500, ['error' => 'processing_failed']];
            }

            return [200, ['received' => true, 'result' => self::RESULT_IGNORED_MODE]];
        }
        // From here on the event mode is the verified one.
        $event->sandbox = $mode === Settings::MODE_SANDBOX;
        $this->lastEvent = $event;

        try {
            $outcome = ($this->processorFactory)()->process($event);
        } catch (\Throwable $e) {
            $this->logger->error(sprintf('Callback %s %s failed: %s', $event->type, $event->reference, $e->getMessage()));

            return [500, ['error' => 'processing_failed']];
        }

        return [200, ['received' => true, 'result' => $outcome['result']]];
    }

    /**
     * A staff note for a verified live payment that is not applied. False when it could not be made (order busy,
     * database fault): the callback is then answered 5xx and comes again (the note is made once per reference).
     */
    private function noteLivePayment(PaymentEvent $event, string $reason): bool
    {
        $event->sandbox = false;
        try {
            ($this->processorFactory)()->noteIgnoredLivePayment($event, $reason);

            return true;
        } catch (\Throwable $e) {
            $this->logger->error(sprintf('Live payment %s could not be noted: %s', $event->reference, $e->getMessage()));

            return false;
        }
    }

    public function lastEvent(): ?PaymentEvent
    {
        return $this->lastEvent;
    }

    private static function signatureProblem(?string $signature): string
    {
        if ($signature === null || trim($signature, " \t\n\r\0\x0B") === '') {
            return 'the X-CoolPay-Signature header is missing.';
        }
        if (preg_match('/^sha256=[0-9a-fA-F]{64}$/', trim($signature, " \t\n\r\0\x0B")) !== 1) {
            return 'the X-CoolPay-Signature header is malformed.';
        }

        return 'no configured callback secret matches the signature.';
    }
}
