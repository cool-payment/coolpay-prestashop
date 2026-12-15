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
 *   payment it also reads the checkout session from CoolPay (at most every 10 seconds per order).
 * - ?cron=<token> : re-checks every order of the last 48 hours that still awaits payment, for hosts
 *   whose firewall blocks callbacks.
 */
class CoolpayStatusModuleFrontController extends ModuleFrontController
{
    /** @var Coolpay */
    public $module;

    public $ajax = true;

    public $content_only = true;

    private const CRON_WINDOW_SECONDS = 172800;
    private const CRON_BATCH = 50;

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
        if ($state['state'] === OrderSnapshot::STATE_AWAITING && $this->module->settings()->isConfigured()) {
            $row = $this->module->repository()->findByOrderId((int) $order->id);
            // Only sessions of the active mode are read (an order of the other mode is never marked paid).
            if (
                $row !== null && $row['session_id'] && $row['session_mode'] === $this->module->settings()->mode()
                && $this->module->repository()->claimStatusCheck((int) $order->id, time(), StatusChecker::MIN_INTERVAL_SECONDS)
            ) {
                try {
                    $this->module->statusChecker()->check((string) $row['session_id'], (string) $row['merchant_ref']);
                    $state = $this->module->customerState($order);
                } catch (CoolPayException $e) {
                    $this->module->logger()->warning('Status check for order ' . $order->id . ' failed: ' . $e->getMessage(), (int) $order->id);
                } catch (\RuntimeException $e) {
                    $this->module->logger()->warning('Status check for order ' . $order->id . ' skipped: ' . $e->getMessage(), (int) $order->id);
                }
            }
        }

        $this->respond([200, $state]);
    }

    /**
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function runCron(string $token): array
    {
        $expected = (string) Configuration::get(Coolpay::CONFIG_CRON_TOKEN);
        if ($expected === '' || !hash_equals($expected, $token)) {
            return [403, ['error' => 'forbidden']];
        }
        if (!$this->module->settings()->isConfigured()) {
            return [503, ['error' => 'not_configured']];
        }

        $repository = $this->module->repository();
        $checker = $this->module->statusChecker();
        $since = date('Y-m-d H:i:s', time() - self::CRON_WINDOW_SECONDS);
        $summary = ['checked' => 0, 'changed' => 0, 'open' => 0, 'errors' => 0];
        $mode = $this->module->settings()->mode();
        foreach ($repository->awaitingForStatusCheck($this->module->awaitingStateId(), $since, self::CRON_BATCH) as $row) {
            if ($row['session_mode'] !== $mode || !$repository->claimStatusCheck((int) $row['id_order'], time(), StatusChecker::MIN_INTERVAL_SECONDS)) {
                continue;
            }
            ++$summary['checked'];
            try {
                $result = $checker->check((string) $row['session_id'], (string) $row['merchant_ref']);
                if ($result === null) {
                    ++$summary['open'];
                } elseif ($result['result'] === 'applied') {
                    ++$summary['changed'];
                }
            } catch (\Exception $e) {
                ++$summary['errors'];
                $this->module->logger()->warning('Cron status check for order ' . $row['id_order'] . ' failed: ' . $e->getMessage(), (int) $row['id_order']);
            }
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
