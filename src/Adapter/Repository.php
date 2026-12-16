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

/**
 * The module tables: one row per CoolPay order (its current session and payment), one row per checkout session the
 * order ever had, and one row per processed event.
 */
final class Repository
{
    public const ORDER_TABLE = 'coolpay_order';
    public const SESSION_TABLE = 'coolpay_session';
    public const EVENT_TABLE = 'coolpay_event';

    /** Wait for the order lock at most this long: a callback must be answered within about 3 seconds. */
    public const LOCK_TIMEOUT_SECONDS = 3;

    /** @var \Db */
    private $db;

    public function __construct(?\Db $db = null)
    {
        $this->db = $db ?: \Db::getInstance();
    }

    public static function installSql(): array
    {
        $engine = defined('_MYSQL_ENGINE_') ? _MYSQL_ENGINE_ : 'InnoDB';

        return [
            'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . self::ORDER_TABLE . '` (
                `id_coolpay_order` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `id_order` INT UNSIGNED NOT NULL,
                `id_shop` INT UNSIGNED NOT NULL DEFAULT 1,
                `merchant_ref` VARCHAR(64) NOT NULL,
                `order_reference` VARCHAR(32) NOT NULL DEFAULT \'\',
                `amount` BIGINT UNSIGNED NOT NULL,
                `session_id` VARCHAR(64) NULL,
                `session_token` VARCHAR(128) NULL,
                `session_amount` BIGINT UNSIGNED NULL,
                `session_expires_at` INT UNSIGNED NULL,
                `session_attempt` INT UNSIGNED NOT NULL DEFAULT 0,
                `session_mode` VARCHAR(10) NULL,
                `paid_reference` VARCHAR(64) NULL,
                `paid_method` VARCHAR(32) NULL,
                `paid_at` VARCHAR(40) NULL,
                `hold_reference` VARCHAR(64) NULL,
                `last_checked_at` INT UNSIGNED NULL,
                `date_add` DATETIME NOT NULL,
                `date_upd` DATETIME NOT NULL,
                PRIMARY KEY (`id_coolpay_order`),
                UNIQUE KEY `coolpay_order_merchant_ref` (`merchant_ref`),
                UNIQUE KEY `coolpay_order_id_order` (`id_order`),
                KEY `coolpay_order_date_add` (`date_add`)
            ) ENGINE=' . $engine . ' DEFAULT CHARSET=utf8mb4',
            'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . self::SESSION_TABLE . '` (
                `id_coolpay_session` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `id_order` INT UNSIGNED NOT NULL,
                `session_id` VARCHAR(64) NOT NULL,
                `mode` VARCHAR(10) NOT NULL,
                `amount` BIGINT UNSIGNED NOT NULL,
                `expires_at` INT UNSIGNED NOT NULL,
                `attempt` INT UNSIGNED NOT NULL DEFAULT 0,
                `status` VARCHAR(16) NOT NULL DEFAULT \'open\',
                `date_add` DATETIME NOT NULL,
                `date_upd` DATETIME NOT NULL,
                PRIMARY KEY (`id_coolpay_session`),
                UNIQUE KEY `coolpay_session_order_session` (`id_order`, `session_id`)
            ) ENGINE=' . $engine . ' DEFAULT CHARSET=utf8mb4',
            'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . self::EVENT_TABLE . '` (
                `id_coolpay_event` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `id_order` INT UNSIGNED NOT NULL,
                `reference` VARCHAR(80) NOT NULL,
                `status` VARCHAR(16) NOT NULL,
                `event` VARCHAR(40) NOT NULL,
                `amount` BIGINT NULL,
                `method` VARCHAR(32) NULL,
                `action` VARCHAR(32) NOT NULL,
                `reason` VARCHAR(64) NOT NULL,
                `source` VARCHAR(16) NOT NULL,
                `date_add` DATETIME NOT NULL,
                PRIMARY KEY (`id_coolpay_event`),
                UNIQUE KEY `coolpay_event_order_reference_status` (`id_order`, `reference`, `status`)
            ) ENGINE=' . $engine . ' DEFAULT CHARSET=utf8mb4',
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByOrderId(int $orderId): ?array
    {
        $row = $this->db->getRow('SELECT * FROM `' . _DB_PREFIX_ . self::ORDER_TABLE . '` WHERE `id_order` = ' . (int) $orderId, false);

        return is_array($row) && $row !== [] ? $row : null;
    }

    public function findOrderIdByMerchantRef(string $merchantRef): ?int
    {
        $id = $this->db->getValue('SELECT `id_order` FROM `' . _DB_PREFIX_ . self::ORDER_TABLE . "` WHERE `merchant_ref` = '" . pSQL($merchantRef) . "'", false);

        return $id ? (int) $id : null;
    }

    /**
     * Creates the CoolPay row of an order, or confirms the one already there. Idempotent.
     *
     * @return bool false when no row for the order exists afterwards: its merchant_ref is already taken by another
     *              order (for example after a prefix change), so CoolPay could never tell the two apart
     */
    public function create(int $orderId, int $shopId, string $merchantRef, string $orderReference, int $amount): bool
    {
        $now = date('Y-m-d H:i:s');
        $this->db->insert(self::ORDER_TABLE, [
            'id_order' => $orderId,
            'id_shop' => $shopId,
            'merchant_ref' => pSQL($merchantRef),
            'order_reference' => pSQL($orderReference),
            'amount' => $amount,
            'session_attempt' => 0,
            'date_add' => $now,
            'date_upd' => $now,
        ], false, true, \Db::INSERT_IGNORE);
        $row = $this->findByOrderId($orderId);

        return $row !== null && (string) $row['merchant_ref'] !== '';
    }

    public function updateAmount(int $orderId, int $amount): void
    {
        $this->db->update(self::ORDER_TABLE, ['amount' => $amount, 'date_upd' => date('Y-m-d H:i:s')], '`id_order` = ' . (int) $orderId);
    }

    /**
     * Stores a new session: it joins the order's session list, and becomes the current one (the one the payment page
     * reuses) unless a session of a later attempt is already current. Plain atomic statements, no lock needed.
     */
    public function saveSession(int $orderId, string $sessionId, string $token, int $amount, int $expiresAt, int $attempt, string $mode): void
    {
        $this->addSession($orderId, new CheckoutSession($sessionId, $mode, $amount, $expiresAt, $attempt));
        $this->db->update(self::ORDER_TABLE, [
            'session_id' => pSQL($sessionId),
            'session_token' => pSQL($token),
            'session_amount' => $amount,
            'session_expires_at' => $expiresAt,
            'session_attempt' => $attempt,
            'session_mode' => pSQL($mode),
            'date_upd' => date('Y-m-d H:i:s'),
        ], '`id_order` = ' . (int) $orderId . ' AND `session_attempt` <= ' . (int) $attempt);
    }

    /** Remembers the highest attempt number used, also when its key gave no session. */
    public function bumpAttempt(int $orderId, int $attempt): void
    {
        $this->db->execute('UPDATE `' . _DB_PREFIX_ . self::ORDER_TABLE . '` SET `session_attempt` = GREATEST(`session_attempt`, ' . (int) $attempt . ')
            WHERE `id_order` = ' . (int) $orderId);
    }

    public function addSession(int $orderId, CheckoutSession $session): void
    {
        $now = date('Y-m-d H:i:s');
        $this->db->insert(self::SESSION_TABLE, [
            'id_order' => $orderId,
            'session_id' => pSQL($session->id),
            'mode' => pSQL($session->mode),
            'amount' => $session->amount,
            'expires_at' => $session->expiresAt,
            'attempt' => $session->attempt,
            'status' => pSQL($session->status),
            'date_add' => $now,
            'date_upd' => $now,
        ], false, true, \Db::INSERT_IGNORE);
    }

    /**
     * Every session of the order, oldest first. The current session of the order row is added to the list when it
     * is missing there (rows written before the session list existed).
     *
     * @return list<CheckoutSession>
     */
    public function sessions(int $orderId): array
    {
        $order = $this->findByOrderId($orderId);
        if ($order !== null && !empty($order['session_id']) && $order['session_expires_at'] !== null) {
            $this->addSession($orderId, new CheckoutSession(
                (string) $order['session_id'],
                (string) $order['session_mode'],
                (int) $order['session_amount'],
                (int) $order['session_expires_at'],
                (int) $order['session_attempt']
            ));
        }
        $rows = $this->db->executeS('SELECT * FROM `' . _DB_PREFIX_ . self::SESSION_TABLE . '` WHERE `id_order` = ' . (int) $orderId
            . ' ORDER BY `id_coolpay_session` ASC', true, false);
        $sessions = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $sessions[] = new CheckoutSession(
                (string) $row['session_id'],
                (string) $row['mode'],
                (int) $row['amount'],
                (int) $row['expires_at'],
                (int) $row['attempt'],
                (string) $row['status']
            );
        }

        return $sessions;
    }

    public function setSessionStatus(int $orderId, string $sessionId, string $status): void
    {
        $this->db->update(self::SESSION_TABLE, ['status' => pSQL($status), 'date_upd' => date('Y-m-d H:i:s')], '`id_order` = ' . (int) $orderId . " AND `session_id` = '" . pSQL($sessionId) . "'");
    }

    /**
     * Atomically records the payment reference unless another one is already recorded.
     */
    public function claimPayment(int $orderId, string $reference, ?string $method, ?string $paidAt): bool
    {
        $ref = pSQL($reference);
        $this->db->execute('UPDATE `' . _DB_PREFIX_ . self::ORDER_TABLE . "`
            SET `paid_reference` = '" . $ref . "', `paid_method` = " . ($method === null ? 'NULL' : "'" . pSQL($method) . "'") . ',
                `paid_at` = ' . ($paidAt === null ? 'NULL' : "'" . pSQL($paidAt) . "'") . ", `date_upd` = '" . date('Y-m-d H:i:s') . "'
            WHERE `id_order` = " . (int) $orderId . " AND (`paid_reference` IS NULL OR `paid_reference` = '" . $ref . "')");
        $stored = $this->db->getValue('SELECT `paid_reference` FROM `' . _DB_PREFIX_ . self::ORDER_TABLE . '` WHERE `id_order` = ' . (int) $orderId, false);

        return $stored === $reference;
    }

    public function setHoldReference(int $orderId, string $reference): void
    {
        $this->db->update(self::ORDER_TABLE, ['hold_reference' => pSQL($reference), 'date_upd' => date('Y-m-d H:i:s')], '`id_order` = ' . (int) $orderId);
    }

    /**
     * Claims the right to run a status check now: true for at most one caller per interval.
     */
    public function claimStatusCheck(int $orderId, int $now, int $interval): bool
    {
        $this->db->execute('UPDATE `' . _DB_PREFIX_ . self::ORDER_TABLE . '` SET `last_checked_at` = ' . (int) $now . '
            WHERE `id_order` = ' . (int) $orderId . ' AND (`last_checked_at` IS NULL OR `last_checked_at` <= ' . (int) ($now - $interval) . ')');

        return (int) $this->db->Affected_Rows() === 1;
    }

    public function isProcessed(int $orderId, string $reference, string $status): bool
    {
        return (bool) $this->db->getValue('SELECT 1 FROM `' . _DB_PREFIX_ . self::EVENT_TABLE . '`
            WHERE `id_order` = ' . (int) $orderId . " AND `reference` = '" . pSQL($reference) . "' AND `status` = '" . pSQL($status) . "'", false);
    }

    public function recordEvent(int $orderId, string $reference, string $status, string $event, ?int $amount, ?string $method, string $action, string $reason, string $source): void
    {
        $this->db->insert(self::EVENT_TABLE, [
            'id_order' => $orderId,
            'reference' => pSQL($reference),
            'status' => pSQL($status),
            'event' => pSQL($event),
            'amount' => $amount,
            'method' => $method === null ? null : pSQL($method),
            'action' => pSQL($action),
            'reason' => pSQL($reason),
            'source' => pSQL($source),
            'date_add' => date('Y-m-d H:i:s'),
        ], true, true, \Db::INSERT_IGNORE);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function events(int $orderId, int $limit = 20): array
    {
        $rows = $this->db->executeS('SELECT * FROM `' . _DB_PREFIX_ . self::EVENT_TABLE . '` WHERE `id_order` = ' . (int) $orderId
            . ' ORDER BY `id_coolpay_event` DESC LIMIT ' . (int) $limit, true, false);

        return is_array($rows) ? $rows : [];
    }

    /**
     * Orders of one shop still awaiting payment, created after $since, with a session of the active mode (the only
     * mode the shop's key can read), least recently checked first. Filtering the mode here, not in the caller, keeps
     * orders of the other mode from filling every batch.
     *
     * @return list<array<string, mixed>>
     */
    public function awaitingForStatusCheck(int $awaitingStateId, string $since, int $limit, string $mode, int $shopId): array
    {
        $rows = $this->db->executeS('SELECT c.* FROM `' . _DB_PREFIX_ . self::ORDER_TABLE . '` c
            INNER JOIN `' . _DB_PREFIX_ . 'orders` o ON o.`id_order` = c.`id_order`
            WHERE o.`current_state` = ' . (int) $awaitingStateId . '
              AND c.`id_shop` = ' . (int) $shopId . "
              AND c.`paid_reference` IS NULL
              AND c.`date_add` >= '" . pSQL($since) . "'
              AND (c.`session_mode` = '" . pSQL($mode) . "' OR EXISTS (
                SELECT 1 FROM `" . _DB_PREFIX_ . self::SESSION_TABLE . "` s
                WHERE s.`id_order` = c.`id_order` AND s.`mode` = '" . pSQL($mode) . "'))
            ORDER BY c.`last_checked_at` IS NULL DESC, c.`last_checked_at` ASC
            LIMIT " . (int) $limit, true, false);

        return is_array($rows) ? $rows : [];
    }

    public function lock(int $orderId, int $timeout = self::LOCK_TIMEOUT_SECONDS): bool
    {
        return (string) $this->db->getValue("SELECT GET_LOCK('" . pSQL(self::lockName($orderId)) . "', " . (int) $timeout . ')', false) === '1';
    }

    public function unlock(int $orderId): void
    {
        $this->db->getValue("SELECT RELEASE_LOCK('" . pSQL(self::lockName($orderId)) . "')", false);
    }

    private static function lockName(int $orderId): string
    {
        return 'coolpay_' . substr(md5(_DB_NAME_ . '|' . _DB_PREFIX_), 0, 12) . '_' . $orderId;
    }
}
