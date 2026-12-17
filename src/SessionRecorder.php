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
 * Stores a checkout session that was created outside the order lock (the CoolPay call takes seconds, and the lock is
 * never held across it). Under the lock the order is read fresh and the session joins its list, so a status check
 * that decides afterwards sees it. A session made for an order that stopped awaiting payment meanwhile (cancelled,
 * paid) is still recorded, but the customer never gets it.
 */
final class SessionRecorder
{
    /** @var OrderStore */
    private $store;

    /** @var Logger */
    private $logger;

    public function __construct(OrderStore $store, Logger $logger)
    {
        $this->store = $store;
        $this->logger = $logger;
    }

    /**
     * @param list<CheckoutSession> $replayed older sessions CoolPay replayed while the new one was made
     *
     * @return bool true when the order still awaits payment: the customer may get the session token
     *
     * @throws \RuntimeException when the order lock cannot be taken in time; nothing is stored and the customer gets
     *                           no session (the next try uses the next attempt)
     */
    public function record(int $orderId, CheckoutSession $session, string $token, array $replayed): bool
    {
        if (!$this->store->lock($orderId)) {
            throw new \RuntimeException(sprintf('Could not lock order %d to store checkout session %s.', $orderId, $session->id));
        }
        try {
            foreach ($replayed as $old) {
                $this->store->addSession($orderId, $old);
            }
            $this->store->storeSession($orderId, $session, $token);
            try {
                $state = $this->store->snapshot($orderId)->state;
            } catch (OrderUnavailableException $e) {
                $state = 'unavailable';
            }
            if ($state !== OrderSnapshot::STATE_AWAITING) {
                $this->logger->warning(sprintf(
                    'Checkout session %s stored for order %d, which no longer awaits payment (%s): not given to the customer.',
                    $session->id,
                    $orderId,
                    $state
                ), $orderId);

                return false;
            }

            return true;
        } finally {
            $this->store->unlock($orderId);
        }
    }
}
