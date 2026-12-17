<?php

/**
 * CoolPay for PrestaShop.
 *
 * @author    PT Hobicode Teknologi Indonesia
 * @copyright 2026 PT Hobicode Teknologi Indonesia
 * @license   MIT
 */

namespace CoolPay\PrestaShop\Adapter;

/**
 * The customer e-mails of order state changes made under the order lock ("payment accepted", "payment error",
 * "cancelled", with the invoice PDF PrestaShop attaches). A slow mail server must never hold the order lock or make
 * CoolPay wait for the callback answer, so they are sent after the lock is released: right away on the status page,
 * payment page, and cron, and after the answer has gone out in the callback.
 */
final class OrderMails
{
    /** @var list<array{0: int, 1: int}> order history id, order id */
    private static $queue = [];

    /** @var bool */
    private static $deferred = false;

    /** @var bool */
    private static $shutdownHook = false;

    public static function queue(int $historyId, int $orderId): void
    {
        self::$queue[] = [$historyId, $orderId];
        if (!self::$shutdownHook) {
            // A safety net: e-mails still queued when the request ends are sent then.
            register_shutdown_function([self::class, 'send']);
            self::$shutdownHook = true;
        }
    }

    /** The callback: keep the e-mails until send() is called after the answer. */
    public static function defer(): void
    {
        self::$deferred = true;
    }

    /** Called right after the order lock is released. */
    public static function afterUnlock(): void
    {
        if (!self::$deferred) {
            self::send();
        }
    }

    /** Sends every queued e-mail; returns how many were queued. Never throws. */
    public static function send(): int
    {
        $queue = self::$queue;
        self::$queue = [];
        self::$deferred = false;
        foreach ($queue as [$historyId, $orderId]) {
            try {
                $history = new \OrderHistory($historyId);
                if (\Validate::isLoadedObject($history)) {
                    $history->sendEmail(new \Order($orderId));
                }
            } catch (\Throwable $e) {
                \PrestaShopLogger::addLog('[CoolPay] The e-mail of order state change ' . $historyId . ' could not be sent: ' . $e->getMessage(), 2, null, 'Order', $orderId, true);
            }
        }

        return count($queue);
    }
}
