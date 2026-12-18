import { expect, test } from '@playwright/test';
import { callbackStatuses, dashboardContext, payInSimulator } from '../lib/coolpay';
import {
  addToCart,
  ageSessions,
  allowStatusCheck,
  blockCallbacks,
  checkoutToPayment,
  chooseBcaVa,
  chooseCoolPayAndOrder,
  cronSelects,
  customerLogin,
  installFaultModule,
  order,
  placedAgo,
  popupFrame,
  psJson,
  removeFaultModule,
  resetCustomerCart,
  runCron,
  unblockCallbacks,
  waitForMethods,
  waitForOrderState,
} from '../lib/ps';

/**
 * An abandoned checkout that comes back: the stored session is reused while 20 minutes or more remain; with less,
 * the module asks CoolPay for a new session with the next Idempotency-Key (the old key would replay the old session).
 * Every session of the order is kept: a bill of an older session can still be paid until that session ends, and the
 * status check finds such a payment even when callbacks never arrive, also on an order placed days ago, and finishes
 * a payment whose reference was claimed before the shop failed to mark the order paid, however old the order is.
 */
test('every session of an order counts: reuse, renewal, and payments found by the status check while callbacks are blocked', async ({ page, browser, request }) => {
  test.setTimeout(900_000);
  resetCustomerCart();
  await customerLogin(page);
  await addToCart(page, 1);
  await checkoutToPayment(page);
  const id = await chooseCoolPayAndOrder(page);
  const oldVa = await chooseBcaVa(await waitForMethods(page));
  const first = order(id).coolpay!;
  expect(first.session_attempt).toBe(1);

  // Coming back while plenty of time remains: the same session, still showing the BCA bill chosen before.
  await page.reload();
  await expect(popupFrame(page).getByText('Nomor virtual account BCA')).toBeVisible({ timeout: 90_000 });
  expect(order(id).coolpay!.session_id).toBe(first.session_id);

  // Coming back with 10 minutes left (the customer left the page open): CoolPay is asked first whether the session
  // was paid (no), then a new session is made, attempt 2. Both are kept.
  psJson(`
    Db::getInstance()->update('coolpay_order', ['session_expires_at' => time() + 600, 'last_checked_at' => null], 'id_order = ${id}', 0, true);
    echo json_encode(['ok' => true]);
  `);
  await page.reload();
  await waitForMethods(page);
  const renewed = order(id);
  const second = renewed.coolpay!;
  expect(second.session_attempt).toBe(2);
  expect(second.session_id).not.toBe(first.session_id);
  expect(second.session_token).not.toBe(first.session_token);
  expect(second.session_expires_at).toBeGreaterThan(Math.floor(Date.now() / 1000) + 3000);
  expect(second.merchant_ref).toBe(`PS-${id}`);
  expect(renewed.sessions.map((s) => [s.session_id, s.attempt, s.mode])).toEqual([
    [first.session_id, 1, 'sandbox'],
    [second.session_id, 2, 'sandbox'],
  ]);
  await page.goto('about:blank');

  // The first session's time runs out; the second is still open, so the cron does not cancel the order.
  ageSessions(id, [first.session_id]);
  await runCron(request);
  expect(order(id).state).toBe(renewed.states.awaiting);
  expect(order(id).events).toEqual([]);

  // A second order, paid on its only session, to check the payment page before it replaces a session.
  resetCustomerCart();
  await addToCart(page, 1);
  await checkoutToPayment(page);
  const otherId = await chooseCoolPayAndOrder(page);
  const otherPayUrl = page.url();
  const otherVa = await chooseBcaVa(await waitForMethods(page));
  await page.goto('about:blank');

  // A third order, also paid while callbacks are blocked.
  resetCustomerCart();
  await addToCart(page, 1);
  await checkoutToPayment(page);
  const thirdId = await chooseCoolPayAndOrder(page);
  const thirdVa = await chooseBcaVa(await waitForMethods(page));
  await page.goto('about:blank');

  const dashboard = await dashboardContext(browser);
  const dash = await dashboard.newPage();
  blockCallbacks();
  let refs: string[] = [];
  let faultInstalled = false;
  try {
    // The customer pays the bill of the OLD session of the first order, then the bill of the second order, while
    // the shop refuses every callback (a firewall in front of the shop).
    const oldRef = await payInSimulator(dash, oldVa);
    const otherRef = await payInSimulator(dash, otherVa);
    const thirdRef = await payInSimulator(dash, thirdVa);
    refs = [oldRef, otherRef, thirdRef];
    await expect.poll(() => callbackStatuses(dashboard, oldRef), { timeout: 90_000, intervals: [2000, 3000, 5000] }).toContain('retrying');
    expect(order(id).state).toBe(renewed.states.awaiting);
    expect(order(otherId).state).toBe(renewed.states.awaiting);
    expect(order(thirdId).state).toBe(renewed.states.awaiting);

    // The customer of the second order comes back when its session has 10 minutes left: before making a new
    // session, the module reads the stored one, finds the payment, and shows the confirmation. No new session.
    psJson(`
      Db::getInstance()->update('coolpay_order', ['session_expires_at' => time() + 600, 'last_checked_at' => null], 'id_order = ${otherId}', 0, true);
      echo json_encode(['ok' => true]);
    `);
    await page.goto(otherPayUrl);
    await page.waitForURL(/controller=order-confirmation/);
    const other = await waitForOrderState(otherId, 'paid', 10_000);
    expect(other.sessions).toHaveLength(1);
    expect(other.coolpay!.session_attempt).toBe(1);
    expect(other.coolpay!.paid_reference).toBe(otherRef);
    expect(other.events).toEqual([expect.objectContaining({ reference: otherRef, status: 'PAID', action: 'mark_paid', source: 'status_check' })]);

    // The cron reads every open session of the first order and finds the payment on the old one. The order was placed
    // 49 hours ago: the cron follows an order by its sessions (the newest one is still open), not by that day.
    placedAgo(id, 49 * 3600);
    expect(cronSelects(id)).toBe(true);
    // In the same run another module fails in the paid state change of the third order, after its reference is
    // claimed: an error; the order still awaits payment and its session stays open, to be read again.
    faultInstalled = true;
    installFaultModule(thirdId);
    allowStatusCheck(id);
    allowStatusCheck(thirdId);
    await runCron(request);
    const paid = await waitForOrderState(id, 'paid', 10_000);
    expect(paid.coolpay!.paid_reference).toBe(oldRef);
    expect(paid.payments).toEqual([expect.objectContaining({ transaction_id: oldRef, amount: 60000 })]);
    expect(paid.events).toEqual([expect.objectContaining({ reference: oldRef, status: 'PAID', action: 'mark_paid', source: 'status_check' })]);
    expect(paid.sessions.find((s) => s.session_id === first.session_id)!.status).toBe('completed');
    let third = order(thirdId);
    expect(third.state).toBe(renewed.states.awaiting);
    expect(third.coolpay!.paid_reference).toBe(thirdRef);
    expect(third.payments).toEqual([]);
    expect(third.events).toEqual([]);
    expect(third.sessions.map((s) => s.status)).toEqual(['open']);

    // Days later: the order was placed 72 hours ago and its only session ended 49 hours ago. The claimed reference
    // alone keeps it in the cron's set (finishing a recorded payment never times out): without the claim the cron
    // would not select it.
    placedAgo(thirdId, 72 * 3600);
    ageSessions(thirdId, undefined, 49 * 3600);
    expect(cronSelects(thirdId)).toBe(true);
    psJson(`Db::getInstance()->update('coolpay_order', ['paid_reference' => null], 'id_order = ${thirdId}', 0, true); echo json_encode(['ok' => true]);`);
    expect(cronSelects(thirdId)).toBe(false);
    psJson(`Db::getInstance()->update('coolpay_order', ['paid_reference' => pSQL(${JSON.stringify(thirdRef)})], 'id_order = ${thirdId}'); echo json_encode(['ok' => true]);`);
    expect(cronSelects(thirdId)).toBe(true);

    // The cron reads the session again, finds the payment with the claimed reference, and finishes it: paid, one
    // payment row, one paid note, the session completed.
    await runCron(request);
    third = await waitForOrderState(thirdId, 'paid', 10_000);
    expect(third.payments).toEqual([expect.objectContaining({ transaction_id: thirdRef, amount: 60000 })]);
    expect(third.history.filter((s) => s === renewed.states.paid)).toHaveLength(1);
    expect(third.note.split(`CoolPay: pembayaran diterima, referensi ${thirdRef}`).length - 1).toBe(1);
    expect(third.events).toEqual([expect.objectContaining({ reference: thirdRef, status: 'PAID', action: 'mark_paid', reason: 'repair_paid', source: 'status_check' })]);
    expect(third.sessions.map((s) => s.status)).toEqual(['completed']);
  } finally {
    try {
      if (faultInstalled) {
        removeFaultModule();
      }
    } finally {
      unblockCallbacks();
    }
  }

  // Once the shop answers again, CoolPay's retries arrive and are recognised as already processed.
  for (const ref of refs) {
    await expect.poll(() => callbackStatuses(dashboard, ref), { timeout: 360_000, intervals: [5000, 10000, 15000] }).toEqual(['succeeded']);
  }
  expect(order(id).events).toHaveLength(1);
  expect(order(otherId).events).toHaveLength(1);
  expect(order(thirdId).events).toHaveLength(1);
  await dashboard.close();
});
