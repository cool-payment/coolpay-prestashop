import { expect, type APIRequestContext, type FrameLocator, type Page } from '@playwright/test';
import { execFileSync, spawn } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { admin, adminDir, customer, PHP, SHOP_DIR, shot, SITE_URL } from './env';

const RUNNER = path.join(__dirname, '..', 'bin', 'ps-run.php');

/** Runs PHP inside the shop (config.inc.php loaded) and parses what it echoes as JSON. */
export function psJson<T = any>(code: string): T {
  const out = execFileSync(PHP, [RUNNER, SHOP_DIR], { input: code, encoding: 'utf8', timeout: 60_000 });
  return JSON.parse(out) as T;
}

export interface OrderInfo {
  id: number;
  reference: string;
  state: number;
  stateName: string;
  total: number;
  note: string;
  history: number[];
  payments: { transaction_id: string; amount: number; payment_method: string }[];
  coolpay: Record<string, any> | null;
  sessions: { session_id: string; mode: string; amount: number; expires_at: number; attempt: number; status: string }[];
  events: Record<string, any>[];
  states: { awaiting: number; paid: number; cancelled: number; error: number };
}

/** Everything the tests check about one order, read straight from the database. */
export function order(id: number): OrderInfo {
  return psJson<OrderInfo>(`
    $id = ${Number(id)};
    $o = new Order($id);
    $lang = (int) Configuration::get('PS_LANG_DEFAULT');
    $state = new OrderState((int) $o->current_state, $lang);
    $payments = [];
    foreach ($o->getOrderPaymentCollection() as $p) {
      $payments[] = ['transaction_id' => (string) $p->transaction_id, 'amount' => (float) $p->amount, 'payment_method' => (string) $p->payment_method];
    }
    $history = array_map('intval', array_column(Db::getInstance()->executeS('SELECT id_order_state FROM ' . _DB_PREFIX_ . 'order_history WHERE id_order = ' . $id . ' ORDER BY id_order_history'), 'id_order_state'));
    $row = Db::getInstance()->getRow('SELECT * FROM ' . _DB_PREFIX_ . 'coolpay_order WHERE id_order = ' . $id, false);
    $events = Db::getInstance()->executeS('SELECT reference, status, event, amount, action, reason, source FROM ' . _DB_PREFIX_ . 'coolpay_event WHERE id_order = ' . $id . ' ORDER BY id_coolpay_event');
    $sessions = array_map(static function ($s) {
      return ['session_id' => $s['session_id'], 'mode' => $s['mode'], 'amount' => (int) $s['amount'], 'expires_at' => (int) $s['expires_at'], 'attempt' => (int) $s['attempt'], 'status' => $s['status']];
    }, Db::getInstance()->executeS('SELECT * FROM ' . _DB_PREFIX_ . 'coolpay_session WHERE id_order = ' . $id . ' ORDER BY id_coolpay_session') ?: []);
    echo json_encode([
      'id' => (int) $o->id,
      'reference' => (string) $o->reference,
      'state' => (int) $o->current_state,
      'stateName' => (string) $state->name,
      'total' => (float) $o->total_paid_tax_incl,
      'note' => (string) $o->note,
      'history' => $history,
      'payments' => $payments,
      'coolpay' => $row ?: null,
      'sessions' => $sessions,
      'events' => $events ?: [],
      'states' => [
        'awaiting' => (int) Configuration::get('COOLPAY_OS_AWAITING'),
        'paid' => (int) Configuration::get('PS_OS_PAYMENT'),
        'cancelled' => (int) Configuration::get('PS_OS_CANCELED'),
        'error' => (int) Configuration::get('PS_OS_ERROR'),
      ],
    ]);
  `);
}

/**
 * Moves the stored end time of sessions of the order into the past (all of them, or the given ones), as if their
 * payment time had run out. CoolPay itself still has them open; the status check then confirms there is no payment.
 */
export function ageSessions(id: number, sessionIds?: string[], secondsAgo = 7200): void {
  psJson(`
    $id = ${Number(id)};
    $ids = json_decode(${JSON.stringify(JSON.stringify(sessionIds ?? null))}, true);
    $past = time() - ${Number(secondsAgo)};
    $db = Db::getInstance();
    foreach ($db->executeS('SELECT session_id FROM ' . _DB_PREFIX_ . 'coolpay_session WHERE id_order = ' . $id) as $s) {
      if ($ids === null || in_array($s['session_id'], $ids, true)) {
        $db->update('coolpay_session', ['expires_at' => $past], 'id_order = ' . $id . " AND session_id = '" . pSQL($s['session_id']) . "'");
        $db->update('coolpay_order', ['session_expires_at' => $past], 'id_order = ' . $id . " AND session_id = '" . pSQL($s['session_id']) . "'");
      }
    }
    // Let the next status check run now (one check per order every 10 seconds).
    $db->update('coolpay_order', ['last_checked_at' => null], 'id_order = ' . $id, 0, true);
    echo json_encode(['ok' => true]);
  `);
}

/** Lets the next status check of the order run now (one check per order every 10 seconds). */
export function allowStatusCheck(id: number): void {
  psJson(`Db::getInstance()->update('coolpay_order', ['last_checked_at' => null], 'id_order = ${Number(id)}', 0, true); echo json_encode(['ok' => true]);`);
}

/** Moves the day the order was placed (the order and its CoolPay row) into the past. */
export function placedAgo(id: number, secondsAgo: number): void {
  psJson(`
    $when = date('Y-m-d H:i:s', time() - ${Number(secondsAgo)});
    Db::getInstance()->update('orders', ['date_add' => $when], 'id_order = ${Number(id)}');
    Db::getInstance()->update('coolpay_order', ['date_add' => $when], 'id_order = ${Number(id)}');
    echo json_encode(['ok' => true]);
  `);
}

/** Whether the cron's query selects the order now (the module's own repository, the cron's 48-hour window). */
export function cronSelects(id: number): boolean {
  return psJson<{ ids: number[] }>(`
    $m = Module::getInstanceByName('coolpay');
    $shopId = (int) Context::getContext()->shop->id;
    $rows = $m->repository()->awaitingForStatusCheck($m->awaitingStateId(), time() - 172800, 1000, $m->settingsForShop($shopId)->mode(), $shopId);
    echo json_encode(['ids' => array_map('intval', array_column($rows, 'id_order'))]);
  `).ids.includes(Number(id));
}

/** Whether the cron's step for orders whose payment never started selects the order now (48 hours, the module's own query). */
export function neverStartedSelects(id: number): boolean {
  return psJson<{ ids: number[] }>(`
    $m = Module::getInstanceByName('coolpay');
    $shopId = (int) Context::getContext()->shop->id;
    $rows = $m->repository()->neverStartedForCancel($m->awaitingStateId(), time() - 172800, 1000, $shopId);
    echo json_encode(['ids' => array_map('intval', array_column($rows, 'id_order'))]);
  `).ids.includes(Number(id));
}

/** Adds a session to the order's session list only (the module's repository), as a session of another mode would be. */
export function addSessionRow(id: number, mode: 'sandbox' | 'live', expiresIn = 3600): string {
  return psJson<{ id: string }>(`
    $sessionId = 'cs_e2e_' . bin2hex(random_bytes(6));
    $row = Module::getInstanceByName('coolpay')->repository()->findByOrderId(${Number(id)});
    Module::getInstanceByName('coolpay')->repository()->addSession(${Number(id)}, new CoolPay\\PrestaShop\\CheckoutSession($sessionId, ${JSON.stringify(mode)}, (int) $row['amount'], time() + ${Number(expiresIn)}, 1));
    echo json_encode(['id' => $sessionId]);
  `).id;
}

/** Sets (or clears, with null) the payment reference claimed for the order. */
export function setPaidReference(id: number, reference: string | null): void {
  psJson(`Db::getInstance()->update('coolpay_order', ['paid_reference' => ${reference === null ? 'null' : `pSQL(${JSON.stringify(reference)})`}], 'id_order = ${Number(id)}', 0, true); echo json_encode(['ok' => true]);`);
}

/** The module's log lines for the order (PrestaShop's log), oldest first. */
export function orderLog(id: number): string[] {
  return psJson<{ lines: string[] }>(`
    $rows = Db::getInstance()->executeS("SELECT message FROM " . _DB_PREFIX_ . "log WHERE object_type = 'Order' AND object_id = ${Number(id)} ORDER BY id_log");
    echo json_encode(['lines' => array_column($rows ?: [], 'message')]);
  `).lines;
}

export function removeSessionRows(id: number): void {
  psJson(`Db::getInstance()->delete('coolpay_session', 'id_order = ${Number(id)}'); echo json_encode(['ok' => true]);`);
}

/**
 * Makes CoolPay refuse every request of the shop, as when the shop cannot reach it: the sandbox secret key is
 * swapped for a random one. The real key is kept inside the shop (never in the test output) and put back by
 * restoreApiKey().
 */
export function refuseApiKey(): void {
  psJson(`
    if ((string) Configuration::getGlobalValue('COOLPAY_E2E_SECRET_KEY_BACKUP') === '') {
      Configuration::updateGlobalValue('COOLPAY_E2E_SECRET_KEY_BACKUP', (string) Configuration::get('COOLPAY_TEST_SECRET_KEY'));
    }
    Configuration::updateValue('COOLPAY_TEST_SECRET_KEY', 'cp_test_sk_' . bin2hex(random_bytes(16)));
    echo json_encode(['ok' => true]);
  `);
}

export function restoreApiKey(): void {
  psJson(`
    $backup = (string) Configuration::getGlobalValue('COOLPAY_E2E_SECRET_KEY_BACKUP');
    if ($backup !== '') {
      Configuration::updateValue('COOLPAY_TEST_SECRET_KEY', $backup);
      Configuration::deleteByName('COOLPAY_E2E_SECRET_KEY_BACKUP');
    }
    echo json_encode(['ok' => $backup !== '']);
  `);
}

/**
 * Plays the payment page in a race with the cron: takes the order lock, waits until the cron has picked the order
 * (its claim sets last_checked_at, right before it waits for the lock), stores a new session under the lock as the
 * payment page does, then lets the lock go. Returns what the cron answered and the id of the stored session.
 */
export async function storeSessionWhileCronWaits<T>(id: number, cron: () => Promise<T>): Promise<{ cron: T; sessionId: string }> {
  const child = spawn(PHP, [RUNNER, SHOP_DIR], { stdio: ['pipe', 'pipe', 'pipe'] });
  let out = '';
  let err = '';
  child.stdout.on('data', (chunk) => (out += chunk));
  child.stderr.on('data', (chunk) => (err += chunk));
  const exited = new Promise<number | null>((resolve) => child.on('close', resolve));
  child.stdin.end(`
    $id = ${Number(id)};
    $repository = Module::getInstanceByName('coolpay')->repository();
    if (!$repository->lock($id, 10)) {
      throw new RuntimeException('The order lock could not be taken.');
    }
    echo json_encode(['locked' => true]), "\n";
    fflush(STDOUT);
    $claimed = false;
    $until = microtime(true) + 60;
    while (!$claimed && microtime(true) < $until) {
      $claimed = Db::getInstance()->getValue('SELECT last_checked_at FROM ' . _DB_PREFIX_ . 'coolpay_order WHERE id_order = ' . $id, false) !== null;
      if (!$claimed) {
        usleep(50000);
      }
    }
    $sessionId = 'cs_e2e_race_' . bin2hex(random_bytes(6));
    if ($claimed) {
      $row = $repository->findByOrderId($id);
      $repository->storeSession($id, new CoolPay\\PrestaShop\\CheckoutSession($sessionId, 'sandbox', (int) $row['amount'], time() + 3600, 1), 'e2e_' . bin2hex(random_bytes(8)));
    }
    $repository->unlock($id);
    echo json_encode(['claimed' => $claimed, 'session' => $sessionId]), "\n";
  `);
  await expect.poll(() => out.includes('"locked"') || err !== '', { timeout: 30_000, intervals: [100] }).toBe(true);
  expect(err).toBe('');
  const answer = await cron();
  expect(await exited).toBe(0);
  const last = JSON.parse(out.trim().split('\n').pop()!) as { claimed: boolean; session: string };
  expect(last.claimed, 'the cron picked the order while the lock was held').toBe(true);
  return { cron: answer, sessionId: last.session };
}

const FAULT_MODULE = 'coolpaye2efault';

/** Installs a module whose hook fails once in the paid state change of the given order (e2e fixture, never shipped). */
export function installFaultModule(orderId: number): void {
  fs.cpSync(path.join(__dirname, '..', 'fixtures', FAULT_MODULE), path.join(SHOP_DIR, 'modules', FAULT_MODULE), { recursive: true });
  execFileSync(PHP, ['-d', 'memory_limit=1G', path.join(SHOP_DIR, 'bin/console'), 'prestashop:module', 'install', FAULT_MODULE], { stdio: 'pipe', timeout: 120_000 });
  psJson(`Configuration::updateGlobalValue('COOLPAY_E2E_FAIL_ORDER', ${Number(orderId)}); echo json_encode(['ok' => true]);`);
}

export function removeFaultModule(): void {
  try {
    execFileSync(PHP, ['-d', 'memory_limit=1G', path.join(SHOP_DIR, 'bin/console'), 'prestashop:module', 'uninstall', FAULT_MODULE], { stdio: 'pipe', timeout: 120_000 });
  } finally {
    fs.rmSync(path.join(SHOP_DIR, 'modules', FAULT_MODULE), { recursive: true, force: true });
    psJson(`Configuration::deleteByName('COOLPAY_E2E_FAIL_ORDER'); echo json_encode(['ok' => true]);`);
  }
}

/**
 * Makes the shop refuse every callback (401), as a firewall that blocks CoolPay would: the sandbox callback secret
 * is swapped for a random one. The real secret is kept inside the shop (never in the test output) and put back by
 * unblockCallbacks(). CoolPay retries the refused callbacks with its backoff.
 */
export function blockCallbacks(): void {
  psJson(`
    if ((string) Configuration::getGlobalValue('COOLPAY_E2E_CALLBACK_SECRET_BACKUP') === '') {
      Configuration::updateGlobalValue('COOLPAY_E2E_CALLBACK_SECRET_BACKUP', (string) Configuration::get('COOLPAY_TEST_CALLBACK_SECRET'));
    }
    Configuration::updateValue('COOLPAY_TEST_CALLBACK_SECRET', 'cp_test_whsec_' . bin2hex(random_bytes(18)));
    echo json_encode(['ok' => true]);
  `);
}

export function unblockCallbacks(): void {
  psJson(`
    $backup = (string) Configuration::getGlobalValue('COOLPAY_E2E_CALLBACK_SECRET_BACKUP');
    if ($backup !== '') {
      Configuration::updateValue('COOLPAY_TEST_CALLBACK_SECRET', $backup);
      Configuration::deleteByName('COOLPAY_E2E_CALLBACK_SECRET_BACKUP');
    }
    echo json_encode(['ok' => $backup !== '']);
  `);
}

export function cronToken(): string {
  return psJson<{ t: string }>(`echo json_encode(['t' => (string) Configuration::get('COOLPAY_CRON_TOKEN')]);`).t;
}

/** Calls the status check cron URL, as the shop's cron job does. */
export async function runCron(request: APIRequestContext): Promise<Record<string, number>> {
  const res = await request.get(`/index.php?fc=module&module=coolpay&controller=status&cron=${cronToken()}`);
  expect(res.status()).toBe(200);
  return res.json();
}

/** Polls the database until the order is in the expected state. */
export async function waitForOrderState(id: number, key: 'awaiting' | 'paid' | 'cancelled' | 'error', timeout = 90_000): Promise<OrderInfo> {
  let last: OrderInfo = order(id);
  await expect
    .poll(
      () => {
        last = order(id);
        return last.state === last.states[key] ? key : `${last.stateName} (${last.state})`;
      },
      { timeout, intervals: [1000, 2000, 3000] },
    )
    .toBe(key);
  return last;
}

/** Removes the customer's carts that never became an order, so every test starts with an empty cart. */
export function resetCustomerCart(): void {
  psJson(`
    $c = new Customer();
    $c = $c->getByEmail(${JSON.stringify(customer().PS_CUSTOMER_EMAIL)});
    $n = 0;
    if ($c) {
      foreach (Db::getInstance()->executeS('SELECT id_cart FROM ' . _DB_PREFIX_ . 'cart WHERE id_customer = ' . (int) $c->id . ' AND id_cart NOT IN (SELECT id_cart FROM ' . _DB_PREFIX_ . 'orders)') as $r) {
        (new Cart((int) $r['id_cart']))->delete();
        $n++;
      }
    }
    echo json_encode(['deleted' => $n]);
  `);
}

// ---------------------------------------------------------------- storefront

export async function customerLogin(page: Page): Promise<void> {
  const c = customer();
  await page.goto('/index.php?controller=authentication');
  await page.locator('#login-form input[name=email]').fill(c.PS_CUSTOMER_EMAIL);
  await page.locator('#login-form input[name=password]').fill(c.PS_CUSTOMER_PASSWORD);
  await page.locator('#submit-login').click();
  await expect(page.locator('a.logout').first()).toBeAttached();
}

export async function addToCart(page: Page, productId: number, quantity = 1): Promise<void> {
  await page.goto(`/index.php?id_product=${productId}&controller=product`);
  if (quantity !== 1) await page.locator('#quantity_wanted').fill(String(quantity));
  await page.locator('button.add-to-cart').click();
  await expect(page.locator('#blockcart-modal')).toBeVisible();
}

/** Walks the classic checkout up to the payment step (saved address, the shop carrier). */
export async function checkoutToPayment(page: Page, voucher?: string): Promise<void> {
  await page.goto('/index.php?controller=order');
  if (voucher) {
    await page.locator('.promo-code-button, a[href="#promo-code"]').first().click();
    await page.locator('#promo-code input[name=discount_name]').fill(voucher);
    await page.locator('#promo-code button[type=submit]').click();
    await expect(page.locator('.block-promo .promo-name').first()).toBeVisible();
  }
  const addresses = page.locator('button[name=confirm-addresses]');
  if (await addresses.isVisible()) await addresses.click();
  const delivery = page.locator('button[name=confirmDeliveryOption]');
  await expect(delivery).toBeVisible();
  await delivery.click();
  await expect(page.locator('#checkout-payment-step')).toHaveClass(/-current/);
}

/** Chooses "Bayar dengan CoolPay", accepts the terms, and places the order. Returns the new order ID. */
export async function chooseCoolPayAndOrder(page: Page, screenshot?: string): Promise<number> {
  const option = page.locator('.payment-option').filter({ hasText: 'Bayar dengan CoolPay' });
  await expect(option).toBeVisible();
  await option.locator('input[name=payment-option]').check({ force: true });
  await expect(page.getByText('QRIS dan Virtual Account')).toBeVisible();
  const terms = page.locator('input[name="conditions_to_approve[terms-and-conditions]"]');
  if (await terms.count()) await terms.check({ force: true });
  if (screenshot) {
    await page.locator('#checkout-payment-step').scrollIntoViewIfNeeded();
    await page.screenshot({ path: shot(screenshot) });
  }
  await page.locator('#payment-confirmation button[type=submit]').click();
  await page.waitForURL(/controller=pay/);
  const id = Number(new URL(page.url()).searchParams.get('id_order'));
  expect(id).toBeGreaterThan(0);
  return id;
}

/**
 * Places the order like chooseCoolPayAndOrder(), but the customer leaves before the payment page loads: the shop's
 * redirect to the payment page is taken, never followed, so the order gets no checkout session. Returns the order ID
 * and the payment page URL the customer did not open.
 */
export async function chooseCoolPayAndLeave(page: Page): Promise<{ id: number; payUrl: string }> {
  let location = '';
  const validation = (url: URL) => url.searchParams.get('module') === 'coolpay' && url.searchParams.get('controller') === 'validation';
  await page.route(validation, async (route) => {
    const response = await route.fetch({ maxRedirects: 0 });
    location = response.headers()['location'] ?? '';
    await route.fulfill({ status: 200, contentType: 'text/html', body: '<p id="coolpay-e2e-left">left</p>' });
  });
  const option = page.locator('.payment-option').filter({ hasText: 'Bayar dengan CoolPay' });
  await option.locator('input[name=payment-option]').check({ force: true });
  const terms = page.locator('input[name="conditions_to_approve[terms-and-conditions]"]');
  if (await terms.count()) await terms.check({ force: true });
  await page.locator('#payment-confirmation button[type=submit]').click();
  await expect(page.locator('#coolpay-e2e-left')).toBeAttached();
  await page.unroute(validation);
  const target = new URL(location, SITE_URL);
  expect(target.searchParams.get('controller')).toBe('pay');
  const id = Number(target.searchParams.get('id_order'));
  expect(id).toBeGreaterThan(0);
  return { id, payUrl: target.pathname + target.search };
}

// ---------------------------------------------------------------- CoolPay popup

/** Screenshot with the popup open; the popup animates between screens, so let the transition end first. */
export async function popupShot(page: Page, name: string): Promise<void> {
  await page.waitForTimeout(1000);
  await page.screenshot({ path: shot(name), animations: 'disabled' });
}

export function popupFrame(page: Page): FrameLocator {
  return page.frameLocator('iframe[title="Pembayaran CoolPay"]');
}

export async function waitForMethods(page: Page): Promise<FrameLocator> {
  const popup = popupFrame(page);
  await expect(popup.getByText('Bayar pakai apa?')).toBeVisible({ timeout: 90_000 });
  return popup;
}

/** Chooses BCA Virtual Account in the popup and returns the VA number (digits only). */
export async function chooseBcaVa(popup: FrameLocator): Promise<string> {
  await popup.getByRole('button', { name: /BCA Virtual Account/ }).click();
  await expect(popup.getByText('Nomor virtual account BCA')).toBeVisible();
  const text = (await popup.getByText(/^\d{4}( \d{1,4})+$/).first().textContent())!.trim();
  const va = text.replace(/\s+/g, '');
  expect(va).toMatch(/^\d{10,20}$/);
  return va;
}

/** Chooses QRIS in the popup and returns the QR content, copied with "Salin isi QR" (test payments only). */
export async function chooseQris(page: Page, popup: FrameLocator): Promise<string> {
  await page.context().grantPermissions(['clipboard-read', 'clipboard-write'], { origin: SITE_URL });
  await popup.getByRole('button', { name: /QRIS/ }).first().click();
  const copy = popup.getByRole('button', { name: 'Salin isi QR' });
  await expect(copy).toBeVisible();
  await page.evaluate(() => navigator.clipboard.writeText(''));
  await copy.click();
  let content = '';
  await expect
    .poll(async () => {
      content = (await page.evaluate(() => navigator.clipboard.readText())).trim();
      return content.length;
    })
    .toBeGreaterThan(20);
  return content;
}

// ---------------------------------------------------------------- back office

/** Signs in to the back office and returns the CSRF token of the session (needed by back-office URLs). */
export async function boLogin(page: Page): Promise<string> {
  const a = admin();
  await page.goto(`/${adminDir()}/`);
  await page.locator('#email').fill(a.PS_ADMIN_EMAIL);
  await page.locator('#passwd').fill(a.PS_ADMIN_PASSWORD);
  await page.locator('#submit_login').click();
  await page.waitForURL(/_token=/);
  return new URL(page.url()).searchParams.get('_token') || '';
}

export function boUrl(route: string, token: string): string {
  return `/${adminDir()}/index.php/${route}?_token=${encodeURIComponent(token)}`;
}

export async function boOpenOrder(page: Page, token: string, id: number): Promise<void> {
  await page.goto(boUrl(`sell/orders/${id}/view`, token));
  await expect(page.locator('#coolpay-admin-order')).toBeAttached();
  await expect(page.locator('#update_order_status_action_input')).toBeAttached();
}
