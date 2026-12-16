import { expect, test } from '@playwright/test';
import { changeStatusInDashboard, dashboardContext, transactionByVa } from '../lib/coolpay';
import { shot } from '../lib/env';
import {
  addToCart,
  ageSessions,
  boLogin,
  boOpenOrder,
  checkoutToPayment,
  chooseBcaVa,
  chooseCoolPayAndOrder,
  customerLogin,
  order,
  popupFrame,
  resetCustomerCart,
  runCron,
  waitForMethods,
  waitForOrderState,
} from '../lib/ps';

test('a failed bill only adds a note; the cron cancels the order once every session has ended', async ({ page, browser, request }) => {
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

  // payment.failed is about that one bill: the session goes on, so the order keeps waiting, with a staff note.
  await expect.poll(() => order(id).events.length, { timeout: 90_000, intervals: [1000, 2000, 3000] }).toBe(1);
  const afterBill = order(id);
  expect(afterBill.state).toBe(afterBill.states.awaiting);
  expect(afterBill.history).toEqual([afterBill.states.awaiting]);
  expect(afterBill.events).toEqual([
    expect.objectContaining({ reference: bill.ref, status: 'FAILED', event: 'payment.failed', action: 'note', reason: 'bill_failed' }),
  ]);
  expect(afterBill.note).toContain(`CoolPay: tagihan ${bill.ref}`);
  expect(afterBill.note).toContain('gagal dibayar. Pelanggan masih bisa membayar dengan metode lain sampai waktu pembayaran habis. Status pesanan tidak diubah.');

  // The customer can still pay: the payment page opens the same session again, which offers another method.
  await page.reload();
  const again = popupFrame(page);
  await expect(again.getByRole('button', { name: 'Coba metode lain' })).toBeVisible({ timeout: 90_000 });
  await again.getByRole('button', { name: 'Coba metode lain' }).click();
  await waitForMethods(page);
  await expect(page.locator('#coolpay-pay-button')).toBeAttached();
  expect(order(id).sessions).toHaveLength(1);
  const payUrl = page.url();
  await page.goto('about:blank');

  // While the session is open, the cron leaves the order alone.
  await runCron(request);
  expect(order(id).state).toBe(afterBill.states.awaiting);

  // The payment time runs out (the stored expires_at moves into the past): the cron confirms with CoolPay that the
  // session has no payment and cancels the order.
  ageSessions(id);
  await runCron(request);
  const info = await waitForOrderState(id, 'cancelled', 30_000);
  expect(info.coolpay!.paid_reference).toBeNull();
  expect(info.payments).toEqual([]);
  expect(info.history).toEqual([info.states.awaiting, info.states.cancelled]);
  const sessionId = info.sessions[0].session_id;
  expect(info.events).toEqual([
    expect.objectContaining({ reference: bill.ref, status: 'FAILED', action: 'note' }),
    expect.objectContaining({ reference: `sessions:${sessionId}`, status: 'EXPIRED', event: 'session.expired', action: 'cancel', reason: 'sessions_ended', source: 'status_check' }),
  ]);
  expect(info.note).toContain('CoolPay: semua sesi pembayaran pesanan ini berakhir tanpa pembayaran. Pesanan dibatalkan.');

  // Opening the payment page again shows the cancellation, without a payment button.
  await page.goto(payUrl);
  await expect(page.locator('#coolpay-pay .alert-danger')).toHaveText('Pesanan ini dibatalkan karena pembayaran tidak selesai.');
  await expect(page.locator('#coolpay-pay-button')).toHaveCount(0);

  const bo = await browser.newPage({ viewport: { width: 1280, height: 800 } });
  const token = await boLogin(bo);
  await boOpenOrder(bo, token, id);
  await expect(bo.locator('#historyTabContent tbody tr').first()).toContainText('Dibatalkan');
  await bo.locator('#historyTab').evaluate((el) => {
    el.scrollIntoView({ block: 'start' });
    window.scrollBy(0, -70);
    // The private note ends with the cancellation note: show that end.
    document.querySelectorAll('textarea').forEach((t) => {
      t.scrollTop = t.scrollHeight;
    });
  });
  await bo.waitForLoadState('networkidle');
  await bo.screenshot({ path: shot('11-order-cancelled.png') });
  await bo.close();
});
