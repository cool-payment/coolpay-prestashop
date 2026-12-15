import { expect, test } from '@playwright/test';
import { addToCart, checkoutToPayment, chooseCoolPayAndOrder, customerLogin, order, psJson, resetCustomerCart, waitForMethods } from '../lib/ps';

/**
 * An abandoned checkout that comes back: the stored session is reused while 20 minutes or more remain; with less,
 * the module asks CoolPay for a new session with the next Idempotency-Key (the old key would replay the old session).
 */
test('a stored session is reused while 20 minutes remain, then replaced under a new idempotency key', async ({ page }) => {
  resetCustomerCart();
  await customerLogin(page);
  await addToCart(page, 1);
  await checkoutToPayment(page);
  const id = await chooseCoolPayAndOrder(page);
  await waitForMethods(page);
  const first = order(id).coolpay!;
  expect(first.session_attempt).toBe(1);

  // Coming back while plenty of time remains: the same session.
  await page.reload();
  await waitForMethods(page);
  expect(order(id).coolpay!.session_id).toBe(first.session_id);

  // Coming back with 10 minutes left (the customer left the page open): a new session, attempt 2.
  psJson(`
    Db::getInstance()->update('coolpay_order', ['session_expires_at' => time() + 600], 'id_order = ${id}');
    echo json_encode(['ok' => true]);
  `);
  await page.reload();
  await waitForMethods(page);
  const second = order(id).coolpay!;
  expect(second.session_attempt).toBe(2);
  expect(second.session_id).not.toBe(first.session_id);
  expect(second.session_token).not.toBe(first.session_token);
  expect(second.session_expires_at).toBeGreaterThan(Math.floor(Date.now() / 1000) + 3000);
  expect(second.merchant_ref).toBe(`PS-${id}`);
});
