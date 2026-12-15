import { expect, test } from '@playwright/test';
import { dashboardContext, payInSimulator, transactionByVa } from '../lib/coolpay';
import { shot } from '../lib/env';
import {
  addToCart,
  boLogin,
  boOpenOrder,
  checkoutToPayment,
  chooseBcaVa,
  chooseCoolPayAndOrder,
  customerLogin,
  order,
  popupShot,
  resetCustomerCart,
  waitForMethods,
  waitForOrderState,
} from '../lib/ps';
import { saveState } from '../lib/state';

test('an order paid with BCA Virtual Account turns paid from the callback, with the CoolPay reference', async ({ page, browser }) => {
  resetCustomerCart();
  await customerLogin(page);

  await page.goto('/index.php?id_category=2&controller=category');
  await expect(page.getByText('Kopi Susu Gula Aren').first()).toBeVisible();
  await page.screenshot({ path: shot('01-shop.png') });

  await addToCart(page, 1);
  await checkoutToPayment(page);
  const id = await chooseCoolPayAndOrder(page, '02-checkout-payment-option.png');

  // The order exists before any payment, in "Menunggu pembayaran CoolPay", with its checkout session stored.
  let info = order(id);
  expect(info.state).toBe(info.states.awaiting);
  expect(info.stateName).toBe('Menunggu pembayaran CoolPay');
  expect(info.total).toBe(60000);
  expect(info.coolpay).toMatchObject({ merchant_ref: `PS-${id}`, amount: 60000, session_amount: 60000, session_mode: 'sandbox' });
  expect(info.coolpay!.session_id).toBeTruthy();

  const popup = await waitForMethods(page);
  await popupShot(page, '03-popup-methods.png');
  const va = await chooseBcaVa(popup);
  await popupShot(page, '04-popup-va.png');

  // Nothing in the browser can mark the order paid: it is still awaiting while the bill is open.
  expect(order(id).state).toBe(info.states.awaiting);

  const dashboard = await dashboardContext(browser);
  const dash = await dashboard.newPage();
  const reference = await payInSimulator(dash, va, '05-dashboard-simulator.png');
  expect(reference).toMatch(/^[A-Z]+-\d+$/);

  await expect(popup.getByText('Terima kasih, pembayaran Anda berhasil.')).toBeVisible({ timeout: 90_000 });
  await popupShot(page, '06-popup-paid.png');

  // The payment page goes to the order confirmation once the popup closes; the page shows the server state.
  await page.waitForURL(/controller=order-confirmation/, { timeout: 60_000 });
  const block = page.locator('#coolpay-return');
  await expect(block).toContainText('Pembayaran diterima. Terima kasih!', { timeout: 60_000 });
  await expect(block).toContainText(reference);
  await block.scrollIntoViewIfNeeded();
  await page.screenshot({ path: shot('07-confirmation-paid.png') });

  info = await waitForOrderState(id, 'paid');
  expect(info.coolpay!.paid_reference).toBe(reference);
  expect(info.payments).toHaveLength(1);
  expect(info.payments[0]).toMatchObject({ transaction_id: reference, amount: 60000 });
  expect(info.history).toEqual([info.states.awaiting, info.states.paid]);
  expect(info.events).toEqual([
    expect.objectContaining({ reference, status: 'PAID', event: 'payment.succeeded', amount: 60000, action: 'mark_paid', source: 'callback' }),
  ]);
  expect(info.note).toContain(`CoolPay: pembayaran diterima, referensi ${reference}`);

  // Back office: paid state, the CoolPay reference as transaction ID, and the CoolPay panel.
  const bo = await browser.newPage({ viewport: { width: 1280, height: 800 } });
  const token = await boLogin(bo);
  await boOpenOrder(bo, token, id);
  await expect(bo.locator('#coolpay-paid-reference')).toContainText(reference);
  await expect(bo.locator('#historyTabContent tbody tr').first()).toContainText('Pembayaran diterima');
  await expect(bo.locator('#view_order_payments_block')).toContainText(reference);
  await expect(bo.locator('#coolpay-admin-order')).toContainText(`PS-${id}`);
  // Status history, the order note, and the payment with its transaction ID in one view.
  await bo.locator('#historyTab').evaluate((el) => {
    el.scrollIntoView({ block: 'start' });
    window.scrollBy(0, -70);
  });
  await bo.screenshot({ path: shot('08-admin-order-paid.png') });

  const bill = await transactionByVa(dashboard, va);
  saveState({ paidOrder: id, paidReference: reference, paidTransactionId: bill.id });
  await bo.close();
  await dashboard.close();
});
