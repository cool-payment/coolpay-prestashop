<?php

/**
 * e2e test helper, never shipped: another module whose hook fails in PrestaShop's paid state change of one order,
 * once (the order id is in the global configuration value COOLPAY_E2E_FAIL_ORDER). Installed and removed by the test.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class Coolpaye2efault extends Module
{
    public function __construct()
    {
        $this->name = 'coolpaye2efault';
        $this->tab = 'others';
        $this->version = '1.0.0';
        $this->author = 'CoolPay e2e';
        $this->need_instance = 0;
        parent::__construct();
        $this->displayName = 'CoolPay e2e fault';
        $this->description = 'Test helper: fails the paid state change of one order once.';
        $this->ps_versions_compliancy = ['min' => '8.0.0', 'max' => _PS_VERSION_];
    }

    public function install()
    {
        return parent::install() && $this->registerHook('actionPaymentConfirmation');
    }

    /**
     * Runs first in OrderHistory::changeIdOrderState() for the paid state, before the order changes. PrestaShop
     * swallows an Exception from a module hook outside debug mode, so the failure is a PHP Error (a TypeError in
     * another module, say), which does reach the caller.
     */
    public function hookActionPaymentConfirmation(array $params): void
    {
        $orderId = (int) ($params['id_order'] ?? 0);
        if ($orderId > 0 && (int) Configuration::getGlobalValue('COOLPAY_E2E_FAIL_ORDER') === $orderId) {
            Configuration::updateGlobalValue('COOLPAY_E2E_FAIL_ORDER', 0);
            throw new Error('e2e: another module failed in the paid state change of order ' . $orderId);
        }
    }
}
