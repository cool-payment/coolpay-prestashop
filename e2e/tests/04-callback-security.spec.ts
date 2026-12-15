import { expect, test } from '@playwright/test';
import { createHmac } from 'node:crypto';
import { dashboardContext, resendCallback } from '../lib/coolpay';
import { merchant } from '../lib/env';
import { addToCart, checkoutToPayment, chooseCoolPayAndOrder, customerLogin, order, psJson, resetCustomerCart, waitForMethods } from '../lib/ps';
import { loadState } from '../lib/state';

const CALLBACK = '/index.php?fc=module&module=coolpay&controller=callback';

function body(fields: Record<string, unknown>): string {
  return JSON.stringify({
    event: 'payment.succeeded',
    reference: 'TEST-9001',
    merchant_code: merchant().COOLPAY_MERCHANT_CODE,
    merchant_ref: 'PS-0',
    amount: 60000,
    fee: 4000,
    total_paid: 60000,
    method: 'VA_BCA',
    status: 'PAID',
    paid_at: new Date().toISOString(),
    sandbox: true,
    ...fields,
  });
}

/** sha256=<hex HMAC of the raw body>, with the callback secret of the test merchant (never printed). */
function sign(raw: string, secret = merchant().COOLPAY_CALLBACK_SECRET): string {
  return 'sha256=' + createHmac('sha256', secret).update(raw).digest('hex');
}

function eventCount(): number {
  return psJson<{ n: number }>(`echo json_encode(['n' => (int) Db::getInstance()->getValue('SELECT COUNT(*) FROM ' . _DB_PREFIX_ . 'coolpay_event', false)]);`).n;
}

test('forged, other-mode, replayed, late, double, unknown, and wrong-amount callbacks are handled without wrong state changes', async ({ page, request, browser }) => {
  const state = loadState();
  expect(state.paidOrder, 'run 01-va-paid first').toBeTruthy();

  // A fresh order that awaits payment.
  resetCustomerCart();
  await customerLogin(page);
  await addToCart(page, 1);
  await checkoutToPayment(page);
  const pendingId = await chooseCoolPayAndOrder(page);
  await waitForMethods(page);
  const pendingBefore = order(pendingId);
  expect(pendingBefore.state).toBe(pendingBefore.states.awaiting);

  // 1. Forged: wrong secret, zero signature, malformed or missing header, body changed after signing: 401.
  const forged = body({ merchant_ref: `PS-${pendingId}`, amount: 60000, total_paid: 60000 });
  for (const signature of [sign(forged, 'cp_test_whsec_not_the_real_secret'), 'sha256=' + '0'.repeat(64), 'sha256=abc', '']) {
    const res = await request.post(CALLBACK, { data: forged, headers: { 'content-type': 'application/json', 'x-coolpay-signature': signature } });
    expect(res.status()).toBe(401);
    expect(await res.json()).toEqual({ error: 'invalid_signature' });
  }
  const missing = await request.post(CALLBACK, { data: forged, headers: { 'content-type': 'application/json' } });
  expect(missing.status()).toBe(401);
  const tampered = await request.post(CALLBACK, {
    data: forged.replace('"amount":60000', '"amount":6000'),
    headers: { 'content-type': 'application/json', 'x-coolpay-signature': sign(forged) },
  });
  expect(tampered.status()).toBe(401);
  // A Buffer: Playwright would JSON-encode a string that is not valid JSON.
  const malformed = await request.post(CALLBACK, { data: Buffer.from('{"event":'), headers: { 'content-type': 'application/json', 'x-coolpay-signature': sign('{"event":') } });
  expect(malformed.status()).toBe(400);
  expect((await request.get(CALLBACK)).status()).toBe(405);

  // Both modes share the callback URL: a callback signed with the live secret while the shop works in test mode,
  // or a sandbox-signed one that says it is live, is answered 200 "ignored" (so the queue keeps moving) and never
  // touches the order.
  expect(state.liveCallbackSecret, 'run 00-install first').toBeTruthy();
  const liveBody = body({ merchant_ref: `PS-${pendingId}`, reference: 'PAY-9001', sandbox: false });
  const liveRes = await request.post(CALLBACK, { data: liveBody, headers: { 'content-type': 'application/json', 'x-coolpay-signature': sign(liveBody, state.liveCallbackSecret) } });
  expect(liveRes.status()).toBe(200);
  expect(await liveRes.json()).toEqual({ received: true, result: 'ignored' });
  const flagBody = body({ merchant_ref: `PS-${pendingId}`, reference: 'TEST-9007', sandbox: false });
  const flagRes = await request.post(CALLBACK, { data: flagBody, headers: { 'content-type': 'application/json', 'x-coolpay-signature': sign(flagBody) } });
  expect(flagRes.status()).toBe(200);
  expect(await flagRes.json()).toEqual({ received: true, result: 'ignored' });

  const pendingAfter = order(pendingId);
  expect(pendingAfter.state).toBe(pendingBefore.states.awaiting);
  expect(pendingAfter.events).toEqual([]);
  expect(pendingAfter.payments).toEqual([]);
  expect(pendingAfter.note).toBe(pendingBefore.note);

  // 2. Replayed: CoolPay sends the PAID callback of the paid order again (dashboard "Kirim ulang"): ignored.
  const paidBefore = order(state.paidOrder);
  expect(paidBefore.state).toBe(paidBefore.states.paid);
  const dashboard = await dashboardContext(browser);
  try {
    const resent = await resendCallback(dashboard, state.paidTransactionId);
    expect(resent.statusCode).toBe(200);
    expect(resent.responseBody).toEqual({ received: true, result: 'duplicate' });
  } finally {
    await dashboard.close();
  }
  // The same callback signed by us (a replay of a captured request) is ignored the same way.
  const replay = body({ reference: state.paidReference, merchant_ref: `PS-${state.paidOrder}` });
  const replayed = await request.post(CALLBACK, { data: replay, headers: { 'content-type': 'application/json', 'x-coolpay-signature': sign(replay) } });
  expect(replayed.status()).toBe(200);
  expect(await replayed.json()).toEqual({ received: true, result: 'duplicate' });
  expect(order(state.paidOrder)).toEqual(paidBefore);

  // A late "expired" for the paid order is ignored; a second PAID reference is noted as a double payment.
  const late = body({ event: 'payment.expired', status: 'EXPIRED', reference: 'TEST-9006', merchant_ref: `PS-${state.paidOrder}`, paid_at: null });
  const lateRes = await request.post(CALLBACK, { data: late, headers: { 'content-type': 'application/json', 'x-coolpay-signature': sign(late) } });
  expect(lateRes.status()).toBe(200);
  expect(await lateRes.json()).toEqual({ received: true, result: 'ignored' });
  const second = body({ reference: 'TEST-9005', method: 'QRIS', merchant_ref: `PS-${state.paidOrder}` });
  const secondRes = await request.post(CALLBACK, { data: second, headers: { 'content-type': 'application/json', 'x-coolpay-signature': sign(second) } });
  expect(secondRes.status()).toBe(200);
  expect(await secondRes.json()).toEqual({ received: true, result: 'applied' });
  const paidAfter = order(state.paidOrder);
  expect(paidAfter.state).toBe(paidBefore.states.paid);
  expect(paidAfter.history).toEqual(paidBefore.history);
  expect(paidAfter.payments).toEqual(paidBefore.payments);
  expect(paidAfter.coolpay!.paid_reference).toBe(state.paidReference);
  expect(paidAfter.note).toContain(
    `CoolPay: Pembayaran ganda. Referensi TEST-9005 (Rp 60.000) dibayar setelah pesanan lunas dengan referensi ${state.paidReference}. Kembalikan dana ke pelanggan secara manual.`,
  );

  // 3. Valid signature, unknown merchant_ref: 200 so CoolPay stops retrying, nothing recorded.
  const before = eventCount();
  const unknown = body({ merchant_ref: 'PS-999999', reference: 'TEST-9002' });
  const unknownRes = await request.post(CALLBACK, { data: unknown, headers: { 'content-type': 'application/json', 'x-coolpay-signature': sign(unknown) } });
  expect(unknownRes.status()).toBe(200);
  expect(await unknownRes.json()).toEqual({ received: true, result: 'unknown_order' });
  expect(eventCount()).toBe(before);

  // 4. Valid signature, another merchant code: answered, ignored, the order keeps waiting.
  expect(psJson<{ code: string }>(`echo json_encode(['code' => (string) Configuration::get('COOLPAY_MERCHANT_CODE')]);`).code).toBe(merchant().COOLPAY_MERCHANT_CODE);
  const otherMerchant = body({ merchant_ref: `PS-${pendingId}`, merchant_code: 'MRC-0000001', reference: 'TEST-9003' });
  const otherRes = await request.post(CALLBACK, { data: otherMerchant, headers: { 'content-type': 'application/json', 'x-coolpay-signature': sign(otherMerchant) } });
  expect(otherRes.status()).toBe(200);
  expect(await otherRes.json()).toEqual({ received: true, result: 'rejected' });
  expect(order(pendingId).state).toBe(pendingBefore.states.awaiting);

  // 5. Valid signature, amount below the order total: the order is held for review, not paid.
  const short = body({ merchant_ref: `PS-${pendingId}`, reference: 'TEST-9004', amount: 59000, total_paid: 59000 });
  const shortRes = await request.post(CALLBACK, { data: short, headers: { 'content-type': 'application/json', 'x-coolpay-signature': sign(short) } });
  expect(shortRes.status()).toBe(200);
  expect(await shortRes.json()).toEqual({ received: true, result: 'applied' });
  const held = order(pendingId);
  expect(held.state).toBe(held.states.error);
  expect(held.coolpay!.paid_reference).toBeNull();
  expect(held.coolpay!.hold_reference).toBe('TEST-9004');
  expect(held.payments).toEqual([]);
  expect(held.note).toContain('CoolPay: nominal pembayaran Rp 59.000 tidak sama dengan total pesanan Rp 60.000 (referensi TEST-9004). Pesanan ditahan untuk diperiksa.');
});

test('the cron status check needs its token', async ({ request }) => {
  const token = psJson<{ t: string }>(`echo json_encode(['t' => (string) Configuration::get('COOLPAY_CRON_TOKEN')]);`).t;
  expect(token).toMatch(/^[a-f0-9]{40}$/);
  const wrong = await request.get(`/index.php?fc=module&module=coolpay&controller=status&cron=${'0'.repeat(40)}`);
  expect(wrong.status()).toBe(403);
  const ok = await request.get(`/index.php?fc=module&module=coolpay&controller=status&cron=${token}`);
  expect(ok.status()).toBe(200);
  expect(await ok.json()).toEqual(expect.objectContaining({ checked: expect.any(Number), changed: expect.any(Number), open: expect.any(Number), errors: 0 }));
});
