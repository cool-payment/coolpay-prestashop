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

use CoolPay\PrestaShop\CallbackHandler;
use CoolPay\PrestaShop\MerchantCode;
use CoolPay\PrestaShop\PaymentEvent;

/**
 * Payment callbacks from CoolPay (server to server). The signature is checked on the raw body.
 */
class CoolpayCallbackModuleFrontController extends ModuleFrontController
{
    /** @var Coolpay */
    public $module;

    public $ajax = true;

    public $content_only = true;

    /** Callbacks must reach the shop also in maintenance mode. */
    protected function displayMaintenancePage()
    {
    }

    /** Callbacks come from CoolPay servers, never from a restricted country visitor. */
    protected function displayRestrictedCountryPage()
    {
    }

    public function postProcess()
    {
        $rawBody = (string) file_get_contents('php://input');
        $signature = isset($_SERVER['HTTP_X_COOLPAY_SIGNATURE']) ? (string) $_SERVER['HTTP_X_COOLPAY_SIGNATURE'] : null;
        $method = isset($_SERVER['REQUEST_METHOD']) ? (string) $_SERVER['REQUEST_METHOD'] : 'GET';

        $module = $this->module;
        $settings = $module->settings();
        $handler = new CallbackHandler(static function () use ($module) {
            return $module->processor();
        }, $settings->callbackSecrets(), $settings->mode(), $module->logger());

        list($status, $body) = $handler->handle($method, $rawBody, $signature);

        // The merchant code is learnt from the first verified callback of the active mode. Another code later is a
        // configuration warning for the settings page; the event itself was applied (the signature proves it).
        $event = $handler->lastEvent();
        if ($event instanceof PaymentEvent) {
            $check = MerchantCode::compare($settings->merchantCode(), $event->merchantCode);
            if ($check === MerchantCode::LEARN) {
                Configuration::updateValue(Coolpay::CONFIG_MERCHANT_CODE, $event->merchantCode);
            } elseif ($check === MerchantCode::MISMATCH) {
                $module->logger()->warning(sprintf(
                    'Callback %s carried merchant code %s, but this shop learnt %s. Applied anyway (valid signature); check the keys.',
                    $event->reference,
                    (string) $event->merchantCode,
                    $settings->merchantCode()
                ));
                Configuration::updateValue(Coolpay::CONFIG_MERCHANT_CODE_NOTICE, json_encode([
                    'code' => $event->merchantCode,
                    'reference' => $event->reference,
                    'at' => time(),
                ]));
            }
        }

        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($body);
        exit;
    }
}
