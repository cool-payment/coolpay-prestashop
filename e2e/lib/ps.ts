import { expect, type FrameLocator, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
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
