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

/**
 * The customer confirmed "Bayar dengan CoolPay": create the order in "Awaiting CoolPay payment",
 * then send the customer to the payment page.
 */
class CoolpayValidationModuleFrontController extends ModuleFrontController
{
    /** @var Coolpay */
    public $module;

    public function postProcess()
    {
        $cart = $this->context->cart;
        $orderPage = $this->context->link->getPageLink('order', true, null, ['step' => 3]);

        if (!$cart instanceof Cart || !$cart->id || !$cart->id_customer || !$cart->id_address_delivery || !$cart->id_address_invoice) {
            Tools::redirect($orderPage);
        }

        // The cart already became an order (double submit, back button): continue with that order.
        if ($cart->orderExists()) {
            $order = new Order((int) Order::getIdByCartId((int) $cart->id));
            if (Validate::isLoadedObject($order) && $order->module === $this->module->name && (int) $order->id_customer === (int) $cart->id_customer) {
                Tools::redirect($this->module->payUrl($order));
            }
            Tools::redirect($orderPage);
        }

        $allowed = false;
        foreach (Module::getPaymentModules() as $paymentModule) {
            if ($paymentModule['name'] === $this->module->name) {
                $allowed = true;
                break;
            }
        }
        if (!$allowed || !$this->module->isAvailableForCart($cart)) {
            $this->errors[] = $this->module->l('CoolPay is not available for this cart. Choose another payment method.', 'validation');
            $this->redirectWithNotifications($orderPage);
        }

        $customer = new Customer((int) $cart->id_customer);
        if (!Validate::isLoadedObject($customer)) {
            Tools::redirect($orderPage);
        }

        $total = (float) $cart->getOrderTotal(true, Cart::BOTH);
        $this->module->validateOrder(
            (int) $cart->id,
            $this->module->awaitingStateId(),
            $total,
            $this->module->displayName,
            null,
            [],
            (int) $cart->id_currency,
            false,
            $customer->secure_key
        );

        $order = new Order((int) $this->module->currentOrder);
        if (!Validate::isLoadedObject($order)) {
            $this->errors[] = $this->module->l('The order could not be created. Please try again.', 'validation');
            $this->redirectWithNotifications($orderPage);
        }
        $this->module->registerOrder($order);

        Tools::redirect($this->module->payUrl($order));
    }
}
