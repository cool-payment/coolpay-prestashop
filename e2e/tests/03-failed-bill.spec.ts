import { expect, test } from '@playwright/test';
import { changeStatusInDashboard, dashboardContext, transactionByVa } from '../lib/coolpay';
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
  resetCustomerCart,
  waitForMethods,
  waitForOrderState,
} from '../lib/ps';

test('a bill set to failed in the sandbox cancels the order that still awaits payment', async ({ page, browser }) => {
  resetCustomerCart();
  await customerLogin(page);
  await addToCart(page, 1);
  await checkoutToPayment(page);
  const id = await chooseCoolPayAndOrder(page);
  const va = await chooseBcaVa(await waitForMethods(page));

  const dashboard = await dashboardContext(browser);
  const bill = await transactionByVa(dashboard, va);
  await changeStatusInDashboard(await dashboard.newPage(), bill.ref, 'Gagal');
  await dashboard.close();

  const info = await waitForOrderState(id, 'cancelled');
  expect(info.coolpay!.paid_reference).toBeNull();
  expect(info.payments).toEqual([]);
  expect(info.history).toEqual([info.states.awaiting, info.states.cancelled]);
  expect(info.events).toEqual([expect.objectContaining({ reference: bill.ref, status: 'FAILED', event: 'payment.failed', action: 'cancel' })]);
  expect(info.note).toContain(`CoolPay: tagihan ${bill.ref} gagal dibayar. Pesanan dibatalkan.`);

  // Opening the payment page again shows the cancellation, without a payment button.
  await page.reload();
  await expect(page.locator('#coolpay-pay .alert-danger')).toHaveText('Pesanan ini dibatalkan karena pembayaran tidak selesai.');
  await expect(page.locator('#coolpay-pay-button')).toHaveCount(0);

  const bo = await browser.newPage({ viewport: { width: 1280, height: 800 } });
  const token = await boLogin(bo);
  await boOpenOrder(bo, token, id);
  await expect(bo.locator('#historyTabContent tbody tr').first()).toContainText('Dibatalkan');
  await bo.locator('#historyTab').evaluate((el) => {
    el.scrollIntoView({ block: 'start' });
    window.scrollBy(0, -70);
  });
  await bo.screenshot({ path: shot('11-order-cancelled.png') });
  await bo.close();
});
