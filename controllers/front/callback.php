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

use CoolPay\PrestaShop\Adapter\EarlyResponse;
use CoolPay\PrestaShop\Adapter\OrderMails;
use CoolPay\PrestaShop\CallbackHandler;
use CoolPay\PrestaShop\MerchantCode;
use CoolPay\PrestaShop\PaymentEvent;

/**
 * Payment callbacks from CoolPay (server to server). The signature is checked on the raw body. The order state changes
 * under the order lock; the customer e-mails of that change are sent after the answer has gone out.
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
        OrderMails::defer();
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

        EarlyResponse::send($status, (string) json_encode($body));
        OrderMails::send();
        exit;
    }
}
