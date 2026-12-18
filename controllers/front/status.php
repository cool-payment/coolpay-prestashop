<?php

/**
 * CoolPay for PrestaShop.
 *
 * @author    PT Hobicode Teknologi Indonesia
 * @copyright 2026 PT Hobicode Teknologi Indonesia
 * @license   MIT
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

use CoolPay\Exception\CoolPayException;
use CoolPay\PrestaShop\OrderSnapshot;
use CoolPay\PrestaShop\StatusChecker;

/**
 * Payment status as JSON.
 *
 * - ?id_order=..&key=.. : one order, for the confirmation and payment pages. While the order awaits
 *   payment it also reads its checkout sessions from CoolPay (at most every 10 seconds per order,
 *   without retries: a customer is waiting).
 * - ?cron=<token> : re-checks the orders that still await payment, until 48 hours after their newest
 *   session ended (orders with a claimed payment: always), shop by shop with each shop's own keys:
 *   applies payments whose callback did not arrive, and cancels orders whose sessions have all
 *   ended. Then it cancels, without reading CoolPay, orders older than 48 hours whose payment never
 *   started (no checkout session at all). Required: it is the only way unpaid orders get cancelled.
 */
class CoolpayStatusModuleFrontController extends ModuleFrontController
{
    /** @var Coolpay */
    public $module;

    public $ajax = true;

    public $content_only = true;

    /**
     * The cron follows an awaiting order until 48 hours after its newest session ended (claimed payments: always), and
     * cancels an order whose payment never started once its CoolPay row is 48 hours old.
     */
    private const CRON_WINDOW_SECONDS = 172800;
    private const CRON_BATCH = 50;
    /**
     * Orders whose payment never started, per shop and run: a step of its own after the status checks, so they never
     * take the place of an order that needs a CoolPay read. Each one is a state change (stock, e-mail), not a read.
     */
    private const CRON_NEVER_STARTED_BATCH = 20;

    protected function displayMaintenancePage()
    {
        // The cron must work in maintenance mode; customer pages are not shown here anyway.
    }

    protected function displayRestrictedCountryPage()
    {
    }

    public function postProcess()
    {
        $cron = (string) Tools::getValue('cron');
        if ($cron !== '') {
            $this->respond($this->runCron($cron));
        }

        $order = $this->module->orderFromRequest();
        if ($order === null) {
            $this->respond([404, ['error' => 'not_found']]);
        }

        $state = $this->module->customerState($order);
        $settings = $this->module->settingsForShop((int) $order->id_shop);
        if (
            $state['state'] === OrderSnapshot::STATE_AWAITING && $settings->isConfigured()
            && $this->module->repository()->claimStatusCheck((int) $order->id, time(), StatusChecker::MIN_INTERVAL_SECONDS)
        ) {
            $row = $this->module->repository()->findByOrderId((int) $order->id);
            try {
                // Only sessions of the active mode are read (an order is never marked paid by the other mode).
                $this->module->statusChecker($settings, true)->checkOrder((int) $order->id, (string) $row['merchant_ref'], $settings->mode(), time());
                $state = $this->module->customerState($order);
            } catch (CoolPayException $e) {
                $this->module->logger()->warning('Status check for order ' . $order->id . ' failed: ' . $e->getMessage(), (int) $order->id);
            } catch (\Throwable $e) {
                // Lock busy, a database fault, or another module failing in the paid state change: read again later.
                $this->module->logger()->warning('Status check for order ' . $order->id . ' skipped: ' . $e->getMessage(), (int) $order->id);
            }
        }

        $this->respond([200, $state]);
    }

    /**
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function runCron(string $token): array
    {
        $expected = (string) Configuration::getGlobalValue(Coolpay::CONFIG_CRON_TOKEN);
        if ($expected === '' || !hash_equals($expected, $token)) {
            return [403, ['error' => 'forbidden']];
        }
        Configuration::updateGlobalValue(Coolpay::CONFIG_CRON_LAST_RUN, time());

        $repository = $this->module->repository();
        $sessionsEndAfter = time() - self::CRON_WINDOW_SECONDS;
        $placedBefore = $sessionsEndAfter;
        $summary = ['checked' => 0, 'changed' => 0, 'open' => 0, 'errors' => 0];
        $configured = 0;
        $shopIds = Shop::isFeatureActive() ? array_map('intval', Shop::getShops(true, null, true)) : [(int) $this->context->shop->id];
        foreach ($shopIds as $shopId) {
            // Each shop with its own settings (keys, mode) and only its own orders.
            $settings = $this->module->settingsForShop($shopId);
            if (!$settings->isConfigured()) {
                continue;
            }
            ++$configured;
            $checker = $this->module->statusChecker($settings);
            $mode = $settings->mode();
            foreach ($repository->awaitingForStatusCheck($this->module->awaitingStateId(), $sessionsEndAfter, self::CRON_BATCH, $mode, $shopId) as $row) {
                $orderId = (int) $row['id_order'];
                if (!$repository->claimStatusCheck($orderId, time(), StatusChecker::MIN_INTERVAL_SECONDS)) {
                    continue;
                }
                ++$summary['checked'];
                try {
                    $result = $checker->checkOrder($orderId, (string) $row['merchant_ref'], $mode, time());
                    if ($result === null) {
                        ++$summary['open'];
                    } elseif ($result['result'] === 'applied') {
                        ++$summary['changed'];
                    }
                } catch (\Throwable $e) {
                    ++$summary['errors'];
                    $this->module->logger()->warning('Cron status check for order ' . $orderId . ' failed: ' . $e->getMessage(), $orderId);
                }
            }
            foreach ($repository->neverStartedForCancel($this->module->awaitingStateId(), $placedBefore, self::CRON_NEVER_STARTED_BATCH, $shopId) as $row) {
                $orderId = (int) $row['id_order'];
                if (!$repository->claimStatusCheck($orderId, time(), StatusChecker::MIN_INTERVAL_SECONDS)) {
                    continue;
                }
                ++$summary['checked'];
                try {
                    $result = $checker->cancelNeverStarted((string) $row['merchant_ref'], $mode);
                    ++$summary[$result['result'] === 'applied' ? 'changed' : 'open'];
                } catch (\Throwable $e) {
                    ++$summary['errors'];
                    $this->module->logger()->warning('Cron cancel of order ' . $orderId . ' (payment never started) failed: ' . $e->getMessage(), $orderId);
                }
            }
        }
        if ($configured === 0) {
            return [503, ['error' => 'not_configured']];
        }

        return [200, $summary];
    }

    /**
     * @param array{0: int, 1: array<string, mixed>} $response
     */
    private function respond(array $response): void
    {
        http_response_code($response[0]);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($response[1]);
        exit;
    }
}
