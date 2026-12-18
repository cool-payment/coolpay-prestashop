import { expect, test } from '@playwright/test';
import {
  addSessionRow,
  addToCart,
  allowStatusCheck,
  checkoutToPayment,
  chooseCoolPayAndLeave,
  customerLogin,
  neverStartedSelects,
  order,
  orderLog,
  placedAgo,
  psJson,
  refuseApiKey,
  removeSessionRows,
  resetCustomerCart,
  restoreApiKey,
  runCron,
  setPaidReference,
  storeSessionWhileCronWaits,
} from '../lib/ps';

const HOURS = 3600;
const NEVER_STARTED_NOTE =
  'CoolPay: pembayaran pesanan ini tidak pernah dimulai (tidak ada sesi pembayaran yang dibuat) dan batas waktunya sudah lewat. Pesanan dibatalkan.';

test('an order whose payment never started is cancelled by the cron once it is 48 hours old, without reading CoolPay', async ({ page, request }) => {
  resetCustomerCart();
  await customerLogin(page);
  await addToCart(page, 1);
  await checkoutToPayment(page);
  // The customer leaves before the payment page loads: the order has its CoolPay row but no session at all.
  const { id, payUrl } = await chooseCoolPayAndLeave(page);
  const placed = order(id);
  expect(placed.state).toBe(placed.states.awaiting);
  expect(placed.coolpay).toEqual(expect.objectContaining({ session_id: null, session_mode: null, session_expires_at: null, paid_reference: null }));
  expect(placed.sessions).toEqual([]);

  // 47 hours old: left alone.
  placedAgo(id, 47 * HOURS);
  expect(neverStartedSelects(id)).toBe(false);
  await runCron(request);
  expect(order(id).state).toBe(placed.states.awaiting);
  expect(order(id).note).toBe('');

  // 49 hours old, but with a session of any mode (here a live one, which test mode cannot read) or a claimed payment:
  // never cancelled by this rule.
  placedAgo(id, 49 * HOURS);
  expect(neverStartedSelects(id)).toBe(true);
  addSessionRow(id, 'live');
  expect(neverStartedSelects(id)).toBe(false);
  allowStatusCheck(id);
  await runCron(request);
  expect(order(id).state).toBe(placed.states.awaiting);
  removeSessionRows(id);
  setPaidReference(id, 'TEST-E2E-CLAIM');
  expect(neverStartedSelects(id)).toBe(false);
  allowStatusCheck(id);
  await runCron(request);
  expect(order(id).state).toBe(placed.states.awaiting);
  expect(order(id).note).toBe('');
  expect(order(id).events).toEqual([]);
  setPaidReference(id, null);

  // CoolPay refuses every request of the shop (as during an outage): the cron still cancels the order, because it
  // reads nothing from CoolPay for it.
  allowStatusCheck(id);
  expect(neverStartedSelects(id)).toBe(true);
  refuseApiKey();
  let summary: Record<string, number>;
  try {
    summary = await runCron(request);
  } finally {
    restoreApiKey();
  }
  expect(summary.changed).toBeGreaterThanOrEqual(1);
  const cancelled = order(id);
  expect(cancelled.state).toBe(cancelled.states.cancelled);
  expect(cancelled.history).toEqual([cancelled.states.awaiting, cancelled.states.cancelled]);
  expect(cancelled.note).toContain(NEVER_STARTED_NOTE);
  expect(cancelled.events).toEqual([
    expect.objectContaining({ reference: 'never_started', status: 'EXPIRED', event: 'payment.never_started', action: 'cancel', reason: 'never_started', source: 'status_check' }),
  ]);
  expect(cancelled.sessions).toEqual([]);
  expect(orderLog(id).filter((line) => line.includes('Status check'))).toEqual([]);
  expect(neverStartedSelects(id)).toBe(false);

  // The payment page then shows the cancelled order, as for any other cancelled order, and makes no session.
  await page.goto(payUrl);
  await expect(page.locator('#coolpay-pay')).toHaveAttribute('data-state', 'cancelled');
  await expect(page.locator('#coolpay-pay [role=status]')).toHaveText('Pesanan ini dibatalkan karena pembayaran tidak selesai.');
  await expect(page.locator('#coolpay-pay-button')).toHaveCount(0);
  expect(order(id).sessions).toEqual([]);
  expect(order(id).coolpay!.session_id).toBeNull();
});

test('a session the payment page stores while the cron waits for the order lock wins: the order keeps waiting', async ({ page, request }) => {
  resetCustomerCart();
  await customerLogin(page);
  await addToCart(page, 1);
  await checkoutToPayment(page);
  const { id } = await chooseCoolPayAndLeave(page);
  placedAgo(id, 49 * HOURS);
  allowStatusCheck(id);
  expect(neverStartedSelects(id)).toBe(true);

  // The cron picks the order (no session yet); the payment page stores a session before the cron gets the lock.
  const { cron, sessionId } = await storeSessionWhileCronWaits(id, () => runCron(request));
  expect(cron.errors).toBe(0);
  const after = order(id);
  expect(after.state).toBe(after.states.awaiting);
  expect(after.note).toBe('');
  expect(after.events).toEqual([]);
  expect(after.coolpay!.session_id).toBe(sessionId);
  expect(after.sessions.map((s) => s.session_id)).toEqual([sessionId]);
  expect(orderLog(id).some((line) => line.includes('payment.never_started never_started from a status check ignored: session_started'))).toBe(true);
  expect(neverStartedSelects(id)).toBe(false);

  // From now on the order belongs to the status check of its sessions: once that session has ended (marked here, as
  // the session exists only in this shop), the cron cancels the order the usual way.
  psJson(`
    $past = time() - 2 * 3600;
    Db::getInstance()->update('coolpay_session', ['expires_at' => $past, 'status' => 'expired'], 'id_order = ${id}');
    Db::getInstance()->update('coolpay_order', ['session_expires_at' => $past, 'last_checked_at' => null], 'id_order = ${id}', 0, true);
    echo json_encode(['ok' => true]);
  `);
  await runCron(request);
  const ended = order(id);
  expect(ended.state).toBe(ended.states.cancelled);
  expect(ended.note).toContain('CoolPay: semua sesi pembayaran pesanan ini berakhir tanpa pembayaran. Pesanan dibatalkan.');
  expect(ended.events).toEqual([expect.objectContaining({ reference: `sessions:${sessionId}`, reason: 'sessions_ended' })]);
});

test('a split cart whose payment never started is cancelled as a whole, and only when no order of it has a session or a claim', async ({ page, request }) => {
  resetCustomerCart();
  await customerLogin(page);
  await addToCart(page, 1);
  await checkoutToPayment(page);
  const { id: firstId } = await chooseCoolPayAndLeave(page);
  // PrestaShop split the cart into two orders (one reference, one CoolPay row on the first order for both).
  const secondId = psJson<{ id: number }>(`
    $copy = (new Order(${firstId}))->duplicateObject();
    if (!Validate::isLoadedObject($copy)) {
      throw new RuntimeException('The second order could not be made.');
    }
    echo json_encode(['id' => (int) $copy->id]);
  `).id;
  expect(order(secondId).reference).toBe(order(firstId).reference);
  expect(order(secondId).coolpay).toBeNull();
  placedAgo(firstId, 49 * HOURS);
  placedAgo(secondId, 49 * HOURS);
  const states = order(firstId).states;

  // A session of the group (kept on the row of its first order) leaves the whole group to the normal path.
  addSessionRow(firstId, 'live');
  expect(neverStartedSelects(firstId)).toBe(false);
  allowStatusCheck(firstId);
  await runCron(request);
  expect([order(firstId).state, order(secondId).state]).toEqual([states.awaiting, states.awaiting]);
  removeSessionRows(firstId);

  // So does a claimed payment.
  setPaidReference(firstId, 'TEST-E2E-CLAIM');
  expect(neverStartedSelects(firstId)).toBe(false);
  allowStatusCheck(firstId);
  await runCron(request);
  expect([order(firstId).state, order(secondId).state]).toEqual([states.awaiting, states.awaiting]);
  expect([order(firstId).note, order(secondId).note]).toEqual(['', '']);
  setPaidReference(firstId, null);

  // With neither, the cron cancels the orders of the group together, each with the note.
  allowStatusCheck(firstId);
  expect(neverStartedSelects(firstId)).toBe(true);
  await runCron(request);
  const first = order(firstId);
  const second = order(secondId);
  expect([first.state, second.state]).toEqual([states.cancelled, states.cancelled]);
  expect(first.note).toContain(NEVER_STARTED_NOTE);
  expect(second.note).toContain(NEVER_STARTED_NOTE);
  expect(first.events).toEqual([expect.objectContaining({ reference: 'never_started', action: 'cancel', reason: 'never_started' })]);
});
