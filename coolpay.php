<?php

/**
 * CoolPay for PrestaShop: QRIS and Virtual Account payments through the CoolPay popup.
 *
 * @author    PT Hobicode Teknologi Indonesia
 * @copyright 2026 PT Hobicode Teknologi Indonesia
 * @license   MIT
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

if (is_file(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
}

use CoolPay\Client;
use CoolPay\Exception\ApiErrorException;
use CoolPay\Exception\AuthenticationException;
use CoolPay\Exception\CoolPayException;
use CoolPay\Exception\NetworkException;
use CoolPay\Exception\PermissionException;
use CoolPay\Exception\RateLimitException;
use CoolPay\PrestaShop\Adapter\PrestaShopOrderStore;
use CoolPay\PrestaShop\Adapter\Repository;
use CoolPay\PrestaShop\Adapter\SessionService;
use CoolPay\PrestaShop\Logger;
use CoolPay\PrestaShop\OrderSnapshot;
use CoolPay\PrestaShop\PaymentProcessor;
use CoolPay\PrestaShop\Settings;
use CoolPay\PrestaShop\StatusChecker;
use CoolPay\Util\Money;
use PrestaShop\PrestaShop\Core\Payment\PaymentOption;

class Coolpay extends PaymentModule
{
    public const CONFIG_MODE = 'COOLPAY_MODE';
    public const CONFIG_TEST_SECRET_KEY = 'COOLPAY_TEST_SECRET_KEY';
    public const CONFIG_TEST_CALLBACK_SECRET = 'COOLPAY_TEST_CALLBACK_SECRET';
    public const CONFIG_LIVE_SECRET_KEY = 'COOLPAY_LIVE_SECRET_KEY';
    public const CONFIG_LIVE_CALLBACK_SECRET = 'COOLPAY_LIVE_CALLBACK_SECRET';
    public const CONFIG_MERCHANT_CODE = 'COOLPAY_MERCHANT_CODE';
    public const CONFIG_METHODS = 'COOLPAY_METHODS';
    public const CONFIG_METHODS_CACHE = 'COOLPAY_METHODS_CACHE';
    public const CONFIG_SESSION_TTL = 'COOLPAY_SESSION_TTL';
    public const CONFIG_PREFIX = 'COOLPAY_REF_PREFIX';
    public const CONFIG_DEBUG = 'COOLPAY_DEBUG';
    public const CONFIG_CRON_TOKEN = 'COOLPAY_CRON_TOKEN';
    public const CONFIG_OS_AWAITING = 'COOLPAY_OS_AWAITING';

    /** @var string[] Currencies the module accepts (declared: PHP 8.2 deprecates dynamic properties). */
    public $limited_currencies = ['IDR'];

    /** Settings removed on uninstall (the order state id is kept so a reinstall reuses the state). */
    private const CONFIG_KEYS = [
        self::CONFIG_MODE,
        self::CONFIG_TEST_SECRET_KEY,
        self::CONFIG_TEST_CALLBACK_SECRET,
        self::CONFIG_LIVE_SECRET_KEY,
        self::CONFIG_LIVE_CALLBACK_SECRET,
        self::CONFIG_MERCHANT_CODE,
        self::CONFIG_METHODS,
        self::CONFIG_METHODS_CACHE,
        self::CONFIG_SESSION_TTL,
        self::CONFIG_PREFIX,
        self::CONFIG_DEBUG,
        self::CONFIG_CRON_TOKEN,
    ];

    /** Settings field names of the key pairs, by mode. */
    private const KEY_FIELDS = [
        Settings::MODE_SANDBOX => [self::CONFIG_TEST_SECRET_KEY, self::CONFIG_TEST_CALLBACK_SECRET],
        Settings::MODE_LIVE => [self::CONFIG_LIVE_SECRET_KEY, self::CONFIG_LIVE_CALLBACK_SECRET],
    ];

    private const HOOKS = [
        'paymentOptions',
        'displayPaymentReturn',
        'displayOrderDetail',
        'displayAdminOrderMainBottom',
    ];

    /** @var Settings|null */
    private $settingsCache;

    public function __construct()
    {
        $this->name = 'coolpay';
        $this->tab = 'payments_gateways';
        $this->version = '1.0.0';
        $this->author = 'PT Hobicode Teknologi Indonesia';
        $this->need_instance = 0;
        $this->ps_versions_compliancy = ['min' => '8.1.0', 'max' => '9.99.99'];
        $this->bootstrap = true;
        $this->controllers = ['validation', 'pay', 'callback', 'status'];
        $this->currencies = true;
        $this->currencies_mode = 'checkbox';

        parent::__construct();

        $this->displayName = 'CoolPay';
        $this->description = $this->l('Accept QRIS and Virtual Account payments through the CoolPay payment popup.');
        $this->confirmUninstall = $this->l('Uninstall CoolPay? Orders still awaiting payment will no longer be updated.');
    }

    public function install()
    {
        if (!class_exists(Client::class)) {
            $this->_errors[] = $this->l('The CoolPay library is missing from the module folder. Install the module from the official zip file.');

            return false;
        }

        return parent::install()
            && $this->registerHook(self::HOOKS)
            && $this->installTables()
            && $this->installOrderState()
            && $this->installConfiguration();
    }

    public function uninstall()
    {
        foreach (self::CONFIG_KEYS as $key) {
            Configuration::deleteByName($key);
        }
        $this->uninstallOrderState();

        // The coolpay_order and coolpay_event tables are kept on purpose: they link orders to
        // payments, so callbacks for older orders still match after a reinstall.
        return parent::uninstall();
    }

    private function installTables(): bool
    {
        foreach (Repository::installSql() as $sql) {
            if (!Db::getInstance()->execute($sql)) {
                return false;
            }
        }

        return true;
    }

    private function installOrderState(): bool
    {
        $stateId = (int) Configuration::get(self::CONFIG_OS_AWAITING);
        $state = new OrderState($stateId ?: null);
        if (!Validate::isLoadedObject($state)) {
            $state = new OrderState();
        }
        $names = [];
        foreach (Language::getLanguages(false) as $language) {
            $names[(int) $language['id_lang']] = $language['iso_code'] === 'id'
                ? 'Menunggu pembayaran CoolPay'
                : 'Awaiting CoolPay payment';
        }
        $state->name = $names;
        $state->module_name = $this->name;
        $state->color = '#2F6FED';
        $state->send_email = false;
        $state->invoice = false;
        $state->logable = false;
        $state->paid = false;
        $state->shipped = false;
        $state->delivery = false;
        $state->hidden = false;
        $state->unremovable = true;
        $state->pdf_invoice = false;
        $state->pdf_delivery = false;
        $state->deleted = false;
        if (!$state->save()) {
            return false;
        }

        return Configuration::updateGlobalValue(self::CONFIG_OS_AWAITING, (int) $state->id);
    }

    private function uninstallOrderState(): void
    {
        // Soft delete: existing orders keep their history, and a reinstall restores the same state.
        $state = new OrderState((int) Configuration::get(self::CONFIG_OS_AWAITING));
        if (Validate::isLoadedObject($state)) {
            $state->deleted = true;
            $state->save();
        }
    }

    private function installConfiguration(): bool
    {
        $defaults = [
            self::CONFIG_MODE => Settings::MODE_SANDBOX,
            self::CONFIG_SESSION_TTL => Settings::DEFAULT_SESSION_TTL,
            self::CONFIG_PREFIX => Settings::DEFAULT_PREFIX,
            self::CONFIG_DEBUG => 0,
            self::CONFIG_METHODS => '[]',
        ];
        foreach ($defaults as $key => $value) {
            if (Configuration::get($key) === false) {
                Configuration::updateValue($key, $value);
            }
        }
        if (!Configuration::get(self::CONFIG_CRON_TOKEN)) {
            Configuration::updateGlobalValue(self::CONFIG_CRON_TOKEN, bin2hex(random_bytes(20)));
        }

        return true;
    }

    // ------------------------------------------------------------------ services

    public function settings(): Settings
    {
        if ($this->settingsCache === null) {
            $methods = json_decode((string) Configuration::get(self::CONFIG_METHODS), true);
            $this->settingsCache = new Settings(
                [
                    Settings::MODE_SANDBOX => (string) Configuration::get(self::CONFIG_TEST_SECRET_KEY),
                    Settings::MODE_LIVE => (string) Configuration::get(self::CONFIG_LIVE_SECRET_KEY),
                ],
                [
                    Settings::MODE_SANDBOX => (string) Configuration::get(self::CONFIG_TEST_CALLBACK_SECRET),
                    Settings::MODE_LIVE => (string) Configuration::get(self::CONFIG_LIVE_CALLBACK_SECRET),
                ],
                (string) Configuration::get(self::CONFIG_MODE),
                (string) Configuration::get(self::CONFIG_MERCHANT_CODE),
                is_array($methods) ? $methods : [],
                (int) (Configuration::get(self::CONFIG_SESSION_TTL) ?: Settings::DEFAULT_SESSION_TTL),
                (string) (Configuration::get(self::CONFIG_PREFIX) !== false ? Configuration::get(self::CONFIG_PREFIX) : Settings::DEFAULT_PREFIX),
                (bool) Configuration::get(self::CONFIG_DEBUG)
            );
        }

        return $this->settingsCache;
    }

    public function client(?string $secretKey = null): Client
    {
        return new Client($secretKey ?? $this->settings()->secretKey(), [
            'base_url' => Settings::apiBase(),
            'timeout' => 20,
            'connect_timeout' => 8,
            'app_info' => [
                'name' => 'CoolPay-PrestaShop',
                'version' => $this->version,
                'platform' => 'PrestaShop ' . _PS_VERSION_,
            ],
        ]);
    }

    public function logger(): Logger
    {
        return new Logger(static function (string $level, string $message, ?int $orderId): void {
            $severity = $level === Logger::ERROR ? 3 : ($level === Logger::WARNING ? 2 : 1);
            PrestaShopLogger::addLog($message, $severity, null, $orderId ? 'Order' : null, $orderId ?: null, true);
        }, $this->settings()->debug());
    }

    public function repository(): Repository
    {
        return new Repository();
    }

    public function orderStore(): PrestaShopOrderStore
    {
        return new PrestaShopOrderStore($this->repository(), $this->awaitingStateId(), $this->displayName);
    }

    public function processor(): PaymentProcessor
    {
        return new PaymentProcessor($this->orderStore(), $this->settings(), $this->logger());
    }

    public function statusChecker(): StatusChecker
    {
        $client = $this->client();

        return new StatusChecker(static function (string $sessionId) use ($client): array {
            return $client->checkoutSessions->retrieve($sessionId);
        }, $this->processor());
    }

    public function sessionService(): SessionService
    {
        return new SessionService($this->client(), $this->repository(), $this->settings(), $this->logger());
    }

    public function awaitingStateId(): int
    {
        return (int) Configuration::get(self::CONFIG_OS_AWAITING);
    }

    // ------------------------------------------------------------------ checkout

    /** IDR, Rp 10.000 to Rp 100.000.000, configured keys, and the module allowed for the currency. */
    public function isAvailableForCart(Cart $cart): bool
    {
        if (!$this->active || !$this->settings()->isConfigured()) {
            return false;
        }
        $currency = new Currency((int) $cart->id_currency);
        if (!Validate::isLoadedObject($currency) || strtoupper((string) $currency->iso_code) !== 'IDR' || !$this->checkCurrency($cart)) {
            return false;
        }
        try {
            $total = Money::toRupiah(round((float) $cart->getOrderTotal(true, Cart::BOTH), 2));
        } catch (InvalidArgumentException $e) {
            return false;
        }

        return $total >= Client::MIN_AMOUNT && $total <= Client::MAX_AMOUNT;
    }

    public function checkCurrency(Cart $cart): bool
    {
        $orderCurrency = new Currency((int) $cart->id_currency);
        $moduleCurrencies = $this->getCurrency((int) $cart->id_currency);
        if (is_array($moduleCurrencies)) {
            foreach ($moduleCurrencies as $moduleCurrency) {
                if ((int) $orderCurrency->id === (int) $moduleCurrency['id_currency']) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Creates the CoolPay row of a new order (merchant_ref and amount). */
    public function registerOrder(Order $order): void
    {
        $first = PrestaShopOrderStore::group($order)[0];
        $this->repository()->create(
            (int) $first->id,
            (int) $first->id_shop,
            $this->settings()->merchantRef((int) $first->id),
            (string) $first->reference,
            PrestaShopOrderStore::groupTotal($first)
        );
    }

    /**
     * The order named by id_order and key (the customer's secure key) in the request, or null.
     */
    public function orderFromRequest(): ?Order
    {
        $order = new Order((int) Tools::getValue('id_order'));
        $key = (string) Tools::getValue('key');
        if (!Validate::isLoadedObject($order) || $order->module !== $this->name || $key === '' || !hash_equals((string) $order->secure_key, $key)) {
            return null;
        }
        $first = PrestaShopOrderStore::group($order)[0];

        return $this->repository()->findByOrderId((int) $first->id) === null ? null : $first;
    }

    /**
     * State shown to the customer: paid, awaiting, cancelled, hold, or other.
     *
     * @return array{state: string, reference: string|null, message: string}
     */
    public function customerState(Order $order): array
    {
        $row = $this->repository()->findByOrderId((int) $order->id);
        $order = new Order((int) $order->id);
        $state = $this->orderStore()->stateOf((int) $order->current_state);
        $reference = $row !== null && $row['paid_reference'] ? (string) $row['paid_reference'] : null;
        if ($reference !== null && $state !== OrderSnapshot::STATE_CANCELLED && $state !== OrderSnapshot::STATE_HOLD) {
            $state = OrderSnapshot::STATE_PAID;
        }
        $messages = [
            OrderSnapshot::STATE_PAID => $this->l('Payment received. Thank you!'),
            OrderSnapshot::STATE_AWAITING => $this->l('Waiting for payment confirmation from CoolPay.'),
            OrderSnapshot::STATE_CANCELLED => $this->l('This order was cancelled because the payment was not completed.'),
            OrderSnapshot::STATE_HOLD => $this->l('Your payment is being checked. The store will contact you.'),
            OrderSnapshot::STATE_OTHER => $this->l('Your order is being processed by the store.'),
        ];

        return ['state' => $state, 'reference' => $reference, 'message' => $messages[$state]];
    }

    public function payUrl(Order $order): string
    {
        return $this->context->link->getModuleLink($this->name, 'pay', ['id_order' => (int) $order->id, 'key' => $order->secure_key], true);
    }

    public function statusUrl(Order $order): string
    {
        return $this->context->link->getModuleLink($this->name, 'status', ['id_order' => (int) $order->id, 'key' => $order->secure_key], true);
    }

    public function confirmationUrl(Order $order): string
    {
        return $this->context->link->getPageLink('order-confirmation', true, (int) $order->id_lang, [
            'id_cart' => (int) $order->id_cart,
            'id_module' => (int) $this->id,
            'id_order' => (int) $order->id,
            'key' => $order->secure_key,
        ]);
    }

    public function callbackUrl(): string
    {
        return $this->context->link->getModuleLink($this->name, 'callback', [], true);
    }

    public function cronUrl(): string
    {
        return $this->context->link->getModuleLink($this->name, 'status', ['cron' => (string) Configuration::get(self::CONFIG_CRON_TOKEN)], true);
    }

    // ------------------------------------------------------------------ hooks

    /**
     * @param array<string, mixed> $params
     *
     * @return list<PaymentOption>
     */
    public function hookPaymentOptions($params)
    {
        $cart = isset($params['cart']) ? $params['cart'] : $this->context->cart;
        if (!$cart instanceof Cart || !$this->isAvailableForCart($cart)) {
            return [];
        }
        $this->context->smarty->assign(['coolpay_description' => $this->l('QRIS and Virtual Account')]);

        $option = new PaymentOption();
        $option->setModuleName($this->name)
            ->setCallToActionText($this->l('Pay with CoolPay'))
            ->setAction($this->context->link->getModuleLink($this->name, 'validation', [], true))
            ->setAdditionalInformation($this->fetch('module:coolpay/views/templates/hook/payment_option.tpl'))
            ->setLogo(Media::getMediaPath(_PS_MODULE_DIR_ . $this->name . '/views/img/coolpay-option.png'));

        return [$option];
    }

    /**
     * @param array<string, mixed> $params
     */
    public function hookDisplayPaymentReturn($params)
    {
        $order = isset($params['order']) ? $params['order'] : null;
        if (!$this->active || !$order instanceof Order || $order->module !== $this->name) {
            return '';
        }
        $first = PrestaShopOrderStore::group($order)[0];
        if ($this->repository()->findByOrderId((int) $first->id) === null) {
            return '';
        }
        $state = $this->customerState($first);
        $this->context->controller->registerStylesheet('coolpay-css', 'modules/' . $this->name . '/views/css/coolpay.css', ['media' => 'all', 'priority' => 200]);
        $this->context->controller->registerJavascript('coolpay-return', 'modules/' . $this->name . '/views/js/return.js', ['position' => 'bottom', 'priority' => 200]);
        $this->context->smarty->assign([
            'coolpay_state' => $state,
            'coolpay_status_url' => $this->statusUrl($first),
            'coolpay_pay_url' => $this->payUrl($first),
            'coolpay_order_reference' => $first->reference,
            'coolpay_total' => $this->formatRupiah(PrestaShopOrderStore::groupTotal($first)),
        ]);

        return $this->fetch('module:coolpay/views/templates/hook/payment_return.tpl');
    }

    /**
     * "Bayar sekarang" on the customer's order page while the order still awaits payment.
     *
     * @param array<string, mixed> $params
     */
    public function hookDisplayOrderDetail($params)
    {
        $order = isset($params['order']) ? $params['order'] : null;
        if (!$this->active || !$order instanceof Order || $order->module !== $this->name) {
            return '';
        }
        $first = PrestaShopOrderStore::group($order)[0];
        if ($this->repository()->findByOrderId((int) $first->id) === null) {
            return '';
        }
        $this->context->smarty->assign([
            'coolpay_state' => $this->customerState($first),
            'coolpay_pay_url' => $this->payUrl($first),
        ]);

        return $this->fetch('module:coolpay/views/templates/hook/order_detail.tpl');
    }

    /**
     * CoolPay panel on the back-office order page.
     *
     * @param array<string, mixed> $params
     */
    public function hookDisplayAdminOrderMainBottom($params)
    {
        $order = new Order((int) (isset($params['id_order']) ? $params['id_order'] : 0));
        if (!Validate::isLoadedObject($order) || $order->module !== $this->name) {
            return '';
        }
        $first = PrestaShopOrderStore::group($order)[0];
        $row = $this->repository()->findByOrderId((int) $first->id);
        if ($row === null) {
            return '';
        }
        $this->context->smarty->assign([
            'coolpay_row' => $row,
            'coolpay_amount' => $this->formatRupiah((int) $row['amount']),
            'coolpay_session_expires' => $row['session_expires_at'] ? date('Y-m-d H:i:s', (int) $row['session_expires_at']) : '',
            'coolpay_events' => $this->repository()->events((int) $first->id),
        ]);

        return $this->fetch('module:coolpay/views/templates/hook/admin_order.tpl');
    }

    public function formatRupiah(int $amount): string
    {
        return 'Rp ' . number_format($amount, 0, ',', '.');
    }

    // ------------------------------------------------------------------ back office

    public function getContent()
    {
        $output = '';
        // HelperForm always posts a hidden submitCoolpaySettings field, so the test button is checked first.
        if (Tools::isSubmit('submitCoolpayTest')) {
            $output .= $this->testConnection();
        } elseif (Tools::isSubmit('submitCoolpaySettings')) {
            $output .= $this->saveSettings();
        }

        $settings = $this->settings();
        if ($settings->isConfigured()) {
            $output .= $this->displayInformation(sprintf(
                $this->l('Active mode: %s. Callbacks of the other mode are answered but never change an order.'),
                $this->modeLabel($settings->mode())
            ));
        } else {
            $output .= $this->displayWarning(sprintf(
                $this->l('Enter the secret key and the callback secret of the active mode (%s) from the CoolPay Dashboard, Integration menu, to show CoolPay at checkout.'),
                $this->modeLabel($settings->mode())
            ));
        }

        return $output . $this->renderForm();
    }

    private function modeLabel(string $mode): string
    {
        return $mode === Settings::MODE_LIVE ? $this->l('Live') : $this->l('Test mode (sandbox)');
    }

    /**
     * A key typed in the field of one mode: null when it fits, else the error to show.
     */
    private function keyFieldError(string $value, string $mode, bool $isCallbackSecret): ?string
    {
        if ($value === '') {
            return null;
        }
        $found = $isCallbackSecret ? Settings::callbackSecretMode($value) : Settings::keyMode($value);
        if ($found === $mode) {
            return null;
        }
        if (!$isCallbackSecret && Settings::callbackSecretMode($value) !== null) {
            return $this->l('A callback secret (cp_..._whsec_) was entered in a secret key field. Enter it in the callback secret field.');
        }
        if ($isCallbackSecret && Settings::keyMode($value) !== null) {
            return $this->l('A secret key (cp_..._sk_) was entered in a callback secret field. Enter it in the secret key field.');
        }
        if ($mode === Settings::MODE_SANDBOX) {
            return $isCallbackSecret
                ? $this->l('The sandbox callback secret must start with cp_test_whsec_.')
                : $this->l('The sandbox secret key must start with cp_test_sk_.');
        }

        return $isCallbackSecret
            ? $this->l('The live callback secret must start with cp_live_whsec_.')
            : $this->l('The live secret key must start with cp_live_sk_.');
    }

    private function saveSettings(): string
    {
        $errors = [];
        $keys = [];
        $changedKey = false;
        foreach (self::KEY_FIELDS as $mode => $fields) {
            foreach ($fields as $index => $field) {
                $stored = (string) Configuration::get($field);
                $typed = trim((string) Tools::getValue($field), " \t\n\r\0\x0B");
                $error = $this->keyFieldError($typed, $mode, $index === 1);
                if ($error !== null) {
                    $errors[] = $error;
                }
                $keys[$field] = $typed !== '' ? $typed : $stored;
                $changedKey = $changedKey || ($typed !== '' && $typed !== $stored);
            }
        }

        $mode = (string) Tools::getValue(self::CONFIG_MODE);
        if (!in_array($mode, [Settings::MODE_SANDBOX, Settings::MODE_LIVE], true)) {
            $mode = Settings::MODE_SANDBOX;
        }
        [$keyField, $secretField] = self::KEY_FIELDS[$mode];
        if ($errors === [] && $mode !== $this->settings()->mode() && ($keys[$keyField] === '' || $keys[$secretField] === '')) {
            $errors[] = sprintf($this->l('Enter the secret key and the callback secret of %s before you switch to it.'), $this->modeLabel($mode));
        }

        $merchantCode = trim((string) Tools::getValue(self::CONFIG_MERCHANT_CODE), " \t\n\r\0\x0B");
        if ($merchantCode !== '' && preg_match('/^[A-Za-z0-9-]{3,32}$/', $merchantCode) !== 1) {
            $errors[] = $this->l('The merchant code looks wrong. Copy it from the CoolPay Dashboard, for example MRC-1234567.');
        }
        $ttlInput = trim((string) Tools::getValue(self::CONFIG_SESSION_TTL), " \t\n\r\0\x0B");
        if (preg_match('/^\d{1,6}$/', $ttlInput) !== 1 || (int) $ttlInput < Settings::MIN_SESSION_TTL || (int) $ttlInput > Settings::MAX_SESSION_TTL) {
            $errors[] = sprintf($this->l('The payment time limit must be %d to %d seconds.'), Settings::MIN_SESSION_TTL, Settings::MAX_SESSION_TTL);
        }
        $prefix = trim((string) Tools::getValue(self::CONFIG_PREFIX), " \t\n\r\0\x0B");
        if (preg_match(Settings::PREFIX_PATTERN, $prefix) !== 1) {
            $errors[] = $this->l('The order number prefix may only use letters, digits, "-" and "_", at most 20 characters.');
        }

        if ($errors !== []) {
            // Strings from l() are already HTML-escaped.
            return $this->displayError(implode('<br>', array_unique($errors)));
        }

        $methods = [];
        foreach ($this->cachedMethods() as $method) {
            if (Tools::getValue('COOLPAY_METHOD_' . $method['id'])) {
                $methods[] = $method['id'];
            }
        }
        if ($changedKey && $merchantCode === (string) Configuration::get(self::CONFIG_MERCHANT_CODE)) {
            // Maybe another account: forget the merchant code learnt from earlier callbacks (learnt again).
            $merchantCode = '';
        }

        foreach ($keys as $field => $value) {
            Configuration::updateValue($field, $value);
        }
        Configuration::updateValue(self::CONFIG_MODE, $mode);
        Configuration::updateValue(self::CONFIG_MERCHANT_CODE, $merchantCode);
        Configuration::updateValue(self::CONFIG_METHODS, json_encode($methods));
        Configuration::updateValue(self::CONFIG_SESSION_TTL, (int) $ttlInput);
        Configuration::updateValue(self::CONFIG_PREFIX, $prefix);
        Configuration::updateValue(self::CONFIG_DEBUG, (int) (bool) Tools::getValue(self::CONFIG_DEBUG));
        $this->settingsCache = null;

        return $this->displayConfirmation($this->l('Settings saved.'));
    }

    /** Tests the secret key of the chosen mode: the one typed in the form, else the stored one. */
    private function testConnection(): string
    {
        $mode = (string) Tools::getValue(self::CONFIG_MODE, $this->settings()->mode());
        $mode = $mode === Settings::MODE_LIVE ? Settings::MODE_LIVE : Settings::MODE_SANDBOX;
        $typed = trim((string) Tools::getValue(self::KEY_FIELDS[$mode][0]), " \t\n\r\0\x0B");
        $key = $typed !== '' ? $typed : $this->settings()->secretKeyFor($mode);
        if (Settings::keyMode($key) !== $mode) {
            return $this->displayError(sprintf($this->l('Enter a valid secret key of %s first.'), $this->modeLabel($mode)));
        }
        try {
            $answer = $this->client($key)->paymentMethods->all(['include_unavailable' => true]);
        } catch (CoolPayException $e) {
            $this->logger()->warning('Connection test failed: ' . $e->getMessage());

            return $this->displayError($this->apiErrorMessage($e));
        }

        $items = isset($answer['items']) && is_array($answer['items']) ? $answer['items'] : [];
        $cache = [];
        $available = 0;
        foreach ($items as $item) {
            if (!is_array($item) || !isset($item['code'], $item['name'])) {
                continue;
            }
            $cache[] = ['id' => (string) $item['code'], 'name' => (string) $item['name'], 'available' => !empty($item['available'])];
            if (!empty($item['available'])) {
                ++$available;
            }
        }
        Configuration::updateValue(self::CONFIG_METHODS_CACHE, json_encode($cache));

        return $this->displayConfirmation(sprintf($this->l('Connected to CoolPay. Mode: %s. Active payment methods: %d.'), $this->modeLabel($mode), $available));
    }

    /** Indonesian-first message for a failed API call (never the key, never the raw body). */
    public function apiErrorMessage(CoolPayException $e): string
    {
        if ($e instanceof AuthenticationException) {
            return $this->l('CoolPay refused the secret key. Check the key in the CoolPay Dashboard, Integration menu.');
        }
        if ($e instanceof PermissionException) {
            if ($e->getErrorCode() === 'live_mode_unavailable') {
                return $this->l('Live mode is not open for your account yet. Use the sandbox key (cp_test_sk_) for now.');
            }

            return $this->l('CoolPay refused the request. If you use an IP allowlist, add this server IP in the CoolPay Dashboard, Security settings.');
        }
        if ($e instanceof RateLimitException) {
            return $this->l('Too many requests to CoolPay. Wait a moment and try again.');
        }
        if ($e instanceof NetworkException) {
            return $this->l('This server cannot reach CoolPay. Check the internet connection or firewall of the server.');
        }
        if ($e instanceof ApiErrorException) {
            return sprintf($this->l('CoolPay answered with an error (%s). Try again, or contact CoolPay support with request ID %s.'), (string) $e->getErrorCode(), (string) $e->getRequestId());
        }

        return $this->l('Unexpected answer from CoolPay. Try again in a moment.');
    }

    /**
     * @return list<array{id: string, name: string, available: bool}>
     */
    private function cachedMethods(): array
    {
        $cache = json_decode((string) Configuration::get(self::CONFIG_METHODS_CACHE), true);

        return is_array($cache) ? array_values(array_filter($cache, static function ($item) {
            return is_array($item) && isset($item['id'], $item['name']) && preg_match('/^[a-z0-9_]{1,32}$/', (string) $item['id']) === 1;
        })) : [];
    }

    /**
     * A key field: always empty in the form, the stored value only shown masked.
     *
     * @return array<string, mixed>
     */
    private function keyInput(string $name, string $label, string $placeholder, string $stored, string $help): array
    {
        return [
            'type' => 'text',
            'label' => $label,
            'name' => $name,
            'placeholder' => $placeholder,
            'autocomplete' => 'off',
            'desc' => $stored !== '' ? sprintf($this->l('Saved: %s. Leave empty to keep it.'), Settings::mask($stored)) : $help,
        ];
    }

    private function renderForm(): string
    {
        $settings = $this->settings();
        $methods = [];
        foreach ($this->cachedMethods() as $method) {
            $methods[] = [
                'id' => $method['id'],
                'name' => $method['name'] . (empty($method['available']) ? ' (' . $this->l('not active in your account') . ')' : ''),
            ];
        }

        $inputs = [
            [
                'type' => 'select',
                'label' => $this->l('Mode'),
                'name' => self::CONFIG_MODE,
                'options' => [
                    'query' => [
                        ['id' => Settings::MODE_SANDBOX, 'name' => $this->l('Test mode (sandbox)')],
                        ['id' => Settings::MODE_LIVE, 'name' => $this->l('Live')],
                    ],
                    'id' => 'id',
                    'name' => 'name',
                ],
                'desc' => $this->l('The shop takes payments in this mode only. Both modes use the same callback URL; callbacks of the other mode are answered and ignored.'),
            ],
            $this->keyInput(self::CONFIG_TEST_SECRET_KEY, $this->l('Sandbox secret key'), 'cp_test_sk_...', $settings->secretKeyFor(Settings::MODE_SANDBOX), $this->l('From the CoolPay Dashboard, Integration menu, Sandbox. Keep it secret.')),
            $this->keyInput(self::CONFIG_TEST_CALLBACK_SECRET, $this->l('Sandbox callback secret'), 'cp_test_whsec_...', $settings->callbackSecretFor(Settings::MODE_SANDBOX), $this->l('Used to check that payment callbacks really come from CoolPay.')),
            $this->keyInput(self::CONFIG_LIVE_SECRET_KEY, $this->l('Live secret key'), 'cp_live_sk_...', $settings->secretKeyFor(Settings::MODE_LIVE), $this->l('From the CoolPay Dashboard, Integration menu, Live. Can stay empty until your account is live.')),
            $this->keyInput(self::CONFIG_LIVE_CALLBACK_SECRET, $this->l('Live callback secret'), 'cp_live_whsec_...', $settings->callbackSecretFor(Settings::MODE_LIVE), $this->l('Used to check that payment callbacks really come from CoolPay.')),
            [
                'type' => 'text',
                'label' => $this->l('Merchant code'),
                'name' => self::CONFIG_MERCHANT_CODE,
                'class' => 'fixed-width-xl',
                'desc' => $this->l('Optional, for example MRC-1234567. Callbacks for another merchant code are ignored. Filled in automatically by the first valid callback.'),
            ],
            [
                'type' => 'checkbox',
                'label' => $this->l('Payment methods'),
                'name' => 'COOLPAY_METHOD',
                'values' => ['query' => $methods, 'id' => 'id', 'name' => 'name'],
                'desc' => $methods === []
                    ? $this->l('Press "Test connection" to load the methods of your account. Without a choice, every active method is offered.')
                    : $this->l('Leave all unticked to offer every method that is active in your account.'),
            ],
            [
                'type' => 'text',
                'label' => $this->l('Payment time limit (seconds)'),
                'name' => self::CONFIG_SESSION_TTL,
                'class' => 'fixed-width-md',
                'desc' => sprintf($this->l('How long the customer can pay. Default %d (24 hours), minimum %d (1 hour).'), Settings::DEFAULT_SESSION_TTL, Settings::MIN_SESSION_TTL),
            ],
            [
                'type' => 'text',
                'label' => $this->l('Order number prefix'),
                'name' => self::CONFIG_PREFIX,
                'class' => 'fixed-width-md',
                'desc' => $this->l('Sent to CoolPay before the order ID, for example PS-12. Use a different prefix for each shop on the same CoolPay account.'),
            ],
            [
                'type' => 'switch',
                'label' => $this->l('Debug log'),
                'name' => self::CONFIG_DEBUG,
                'is_bool' => true,
                'values' => [
                    ['id' => 'coolpay_debug_on', 'value' => 1, 'label' => $this->l('Yes')],
                    ['id' => 'coolpay_debug_off', 'value' => 0, 'label' => $this->l('No')],
                ],
                'desc' => $this->l('Writes every CoolPay step to Advanced Parameters > Logs. Keys and secrets are always hidden.'),
            ],
            [
                'type' => 'text',
                'label' => $this->l('Callback URL'),
                'name' => 'COOLPAY_CALLBACK_URL_VIEW',
                'readonly' => true,
                'desc' => $this->l('Enter this URL in the CoolPay Dashboard, Integration menu, Callback URL. CoolPay sends payment results there.'),
            ],
            [
                'type' => 'text',
                'label' => $this->l('Status check URL (cron)'),
                'name' => 'COOLPAY_CRON_URL_VIEW',
                'readonly' => true,
                'desc' => $this->l('Optional. If your server firewall blocks callbacks, call this URL every 5 minutes from a cron job. It checks orders from the last 48 hours that still await payment.'),
            ],
        ];

        $form = [
            'form' => [
                'legend' => ['title' => $this->l('CoolPay settings'), 'icon' => 'icon-cogs'],
                'input' => $inputs,
                'submit' => ['title' => $this->l('Save'), 'name' => 'submitCoolpaySettings'],
                'buttons' => [
                    [
                        'type' => 'submit',
                        'title' => $this->l('Test connection'),
                        'name' => 'submitCoolpayTest',
                        'icon' => 'process-icon-refresh',
                        'class' => 'pull-right',
                    ],
                ],
            ],
        ];

        $values = [
            self::CONFIG_MODE => $settings->mode(),
            self::CONFIG_TEST_SECRET_KEY => '',
            self::CONFIG_TEST_CALLBACK_SECRET => '',
            self::CONFIG_LIVE_SECRET_KEY => '',
            self::CONFIG_LIVE_CALLBACK_SECRET => '',
            self::CONFIG_MERCHANT_CODE => $settings->merchantCode(),
            self::CONFIG_SESSION_TTL => $settings->sessionTtl(),
            self::CONFIG_PREFIX => $settings->prefix(),
            self::CONFIG_DEBUG => (int) $settings->debug(),
            'COOLPAY_CALLBACK_URL_VIEW' => $this->callbackUrl(),
            'COOLPAY_CRON_URL_VIEW' => $this->cronUrl(),
        ];
        foreach ($methods as $method) {
            $values['COOLPAY_METHOD_' . $method['id']] = in_array($method['id'], $settings->methods(), true);
        }

        $helper = new HelperForm();
        $helper->module = $this;
        $helper->name_controller = $this->name;
        $helper->identifier = $this->identifier;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex = AdminController::$currentIndex . '&configure=' . $this->name;
        $helper->default_form_language = (int) Configuration::get('PS_LANG_DEFAULT');
        $helper->allow_employee_form_lang = (int) Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG');
        $helper->show_toolbar = false;
        $helper->submit_action = 'submitCoolpaySettings';
        $helper->tpl_vars = ['fields_value' => $values];

        return $helper->generateForm([$form]);
    }
}
