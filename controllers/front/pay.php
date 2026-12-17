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
use CoolPay\PrestaShop\Settings;

/**
 * The payment page: opens the CoolPay popup for an order that still awaits payment.
 */
class CoolpayPayModuleFrontController extends ModuleFrontController
{
    /** @var Coolpay */
    public $module;

    public $ssl = true;

    /** @var array<string, mixed> */
    private $view = [];

    public function initContent()
    {
        parent::initContent();

        $order = $this->module->orderFromRequest();
        if ($order === null) {
            Tools::redirect($this->context->link->getPageLink('history', true));
        }

        $state = $this->module->customerState($order);
        $this->view = [
            'coolpay_order_reference' => $order->reference,
            'coolpay_total' => $this->module->formatRupiah(\CoolPay\PrestaShop\Adapter\PrestaShopOrderStore::groupTotal($order)),
            'coolpay_state' => $state,
            'coolpay_confirm_url' => $this->module->confirmationUrl($order),
            'coolpay_status_url' => $this->module->statusUrl($order),
            'coolpay_token' => null,
            'coolpay_error' => null,
        ];

        if ($state['state'] === OrderSnapshot::STATE_PAID || $state['state'] === OrderSnapshot::STATE_OTHER) {
            Tools::redirect($this->module->confirmationUrl($order));
        }

        $settings = $this->module->settingsForShop((int) $order->id_shop);
        if ($state['state'] === OrderSnapshot::STATE_AWAITING) {
            if (!$settings->isConfigured()) {
                $this->view['coolpay_error'] = $this->module->l('Payment is not available right now. Please contact the store.', 'pay');
            } else {
                try {
                    $session = $this->module->sessionService($settings)->ensure($order);
                    if ($session === null) {
                        // The order no longer awaits payment: a stored session was paid (its callback had not
                        // arrived yet), or the order changed while the new session was made. Show its real state.
                        Tools::redirect($this->module->confirmationUrl($order));
                    }
                    $this->module->rememberShopUrl();
                    $this->view['coolpay_token'] = $session['token'];
                } catch (CoolPayException $e) {
                    $this->module->logger()->error('Checkout session for order ' . $order->id . ' failed: ' . $e->getMessage(), (int) $order->id);
                    $this->view['coolpay_error'] = $this->module->l('The payment could not be opened. Please try again in a moment.', 'pay');
                } catch (\InvalidArgumentException $e) {
                    $this->module->logger()->error('Checkout session for order ' . $order->id . ' refused: ' . $e->getMessage(), (int) $order->id);
                    $this->view['coolpay_error'] = $this->module->l('This order cannot be paid with CoolPay. Please contact the store.', 'pay');
                } catch (\RuntimeException $e) {
                    $this->module->logger()->error('Checkout session for order ' . $order->id . ' failed: ' . $e->getMessage(), (int) $order->id);
                    $this->view['coolpay_error'] = $this->module->l('The payment could not be opened. Please try again in a moment.', 'pay');
                }
            }
        }

        $this->context->smarty->assign($this->view);
        $this->setTemplate('module:coolpay/views/templates/front/pay.tpl');
    }

    public function setMedia()
    {
        parent::setMedia();
        $this->registerStylesheet('coolpay-css', 'modules/' . $this->module->name . '/views/css/coolpay.css', ['media' => 'all', 'priority' => 200]);
        $this->registerJavascript('coolpay-popup', Settings::jsBase() . '/v1/coolpay.js', ['server' => 'remote', 'position' => 'bottom', 'priority' => 190]);
        $this->registerJavascript('coolpay-pay', 'modules/' . $this->module->name . '/views/js/pay.js', ['position' => 'bottom', 'priority' => 200]);
    }

    public function getBreadcrumbLinks()
    {
        $breadcrumb = parent::getBreadcrumbLinks();
        $breadcrumb['links'][] = ['title' => $this->module->l('Payment', 'pay'), 'url' => ''];

        return $breadcrumb;
    }
}
