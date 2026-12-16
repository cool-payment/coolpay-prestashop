import { expect, test, type APIRequestContext } from '@playwright/test';
import { createHmac } from 'node:crypto';
import { dashboardContext, resendCallback } from '../lib/coolpay';
import { merchant } from '../lib/env';
import {
  addToCart,
  boLogin,
  boUrl,
  checkoutToPayment,
  chooseCoolPayAndOrder,
  cronToken,
  customerLogin,
  order,
  psJson,
  resetCustomerCart,
  runCron,
  waitForMethods,
} from '../lib/ps';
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

/** Posts a callback signed with the sandbox callback secret (or the given one). */
async function post(request: APIRequestContext, raw: string, secret?: string) {
  return request.post(CALLBACK, { data: raw, headers: { 'content-type': 'application/json', 'x-coolpay-signature': sign(raw, secret) } });
}

test('forged, other-mode, replayed, late, double, unknown, deleted, other-merchant, and wrong-amount callbacks are handled without wrong state changes', async ({ page, request, browser }) => {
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
  // changes the order state.
  expect(state.liveCallbackSecret, 'run 00-install first').toBeTruthy();
  const liveBody = body({ merchant_ref: `PS-${pendingId}`, reference: 'PAY-9001', sandbox: false });
  const liveRes = await post(request, liveBody, state.liveCallbackSecret);
  expect(liveRes.status()).toBe(200);
  expect(await liveRes.json()).toEqual({ received: true, result: 'ignored' });
  const flagBody = body({ merchant_ref: `PS-${pendingId}`, reference: 'TEST-9007', sandbox: false });
  const flagRes = await post(request, flagBody);
  expect(flagRes.status()).toBe(200);
  expect(await flagRes.json()).toEqual({ received: true, result: 'ignored' });

  const pendingAfter = order(pendingId);
  expect(pendingAfter.state).toBe(pendingBefore.states.awaiting);
  expect(pendingAfter.events).toEqual([]);
  expect(pendingAfter.payments).toEqual([]);
  expect(pendingAfter.note).toBe(pendingBefore.note);

  // A live PAID for an order that has a live session (it was paid in live mode, then the shop went back to test
  // mode) is still ignored, but staff see it on the order: reference and amount, once.
  psJson(`
    Module::getInstanceByName('coolpay')->repository()->addSession(${pendingId}, new CoolPay\\PrestaShop\\CheckoutSession('cs_live_e2e_${pendingId}', 'live', 60000, time() + 3600));
    echo json_encode(['ok' => true]);
  `);
  for (let i = 0; i < 2; i++) {
    const res = await post(request, liveBody, state.liveCallbackSecret);
    expect(await res.json()).toEqual({ received: true, result: 'ignored' });
  }
  const noted = order(pendingId);
  expect(noted.state).toBe(pendingBefore.states.awaiting);
  expect(noted.payments).toEqual([]);
  expect(noted.coolpay!.paid_reference).toBeNull();
  expect(noted.events).toEqual([expect.objectContaining({ reference: 'PAY-9001', status: 'LIVE_IGNORED', action: 'note', reason: 'live_payment_in_test_mode' })]);
  const liveNote = 'CoolPay: pembayaran live PAY-9001 sebesar Rp 60.000 masuk, tetapi toko sedang dalam mode uji, jadi status pesanan tidak diubah.';
  expect(noted.note.split(liveNote).length - 1).toBe(1);

  // The cron batch is filtered by mode in SQL: in live mode only orders with a live session are read, so orders
  // of the other mode can never fill the batch.
  const batches = psJson<{ live: number[]; sandbox: number[]; liveWithoutLiveSession: number }>(`
    $r = Module::getInstanceByName('coolpay')->repository();
    $args = [(int) Configuration::get('COOLPAY_OS_AWAITING'), date('Y-m-d H:i:s', time() - 172800), 500];
    $ids = function (string $mode) use ($r, $args) {
      return array_map('intval', array_column($r->awaitingForStatusCheck($args[0], $args[1], $args[2], $mode, (int) Context::getContext()->shop->id), 'id_order'));
    };
    $live = $ids('live');
    $without = 0;
    foreach ($live as $id) {
      $has = (int) Db::getInstance()->getValue("SELECT COUNT(*) FROM " . _DB_PREFIX_ . "coolpay_session WHERE id_order = $id AND mode = 'live'", false);
      $without += $has === 0 ? 1 : 0;
    }
    echo json_encode(['live' => $live, 'sandbox' => $ids('sandbox'), 'liveWithoutLiveSession' => $without]);
  `);
  expect(batches.live).toContain(pendingId);
  expect(batches.liveWithoutLiveSession).toBe(0);
  expect(batches.sandbox).toContain(pendingId);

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
  const replayed = await post(request, replay);
  expect(replayed.status()).toBe(200);
  expect(await replayed.json()).toEqual({ received: true, result: 'duplicate' });
  expect(order(state.paidOrder)).toEqual(paidBefore);

  // A late "expired" for the paid order is ignored; a second PAID reference is noted as a double payment.
  const late = body({ event: 'payment.expired', status: 'EXPIRED', reference: 'TEST-9006', merchant_ref: `PS-${state.paidOrder}`, paid_at: null });
  const lateRes = await post(request, late);
  expect(lateRes.status()).toBe(200);
  expect(await lateRes.json()).toEqual({ received: true, result: 'ignored' });
  const second = body({ reference: 'TEST-9005', method: 'QRIS', merchant_ref: `PS-${state.paidOrder}` });
  const secondRes = await post(request, second);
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
  const unknownRes = await post(request, unknown);
  expect(unknownRes.status()).toBe(200);
  expect(await unknownRes.json()).toEqual({ received: true, result: 'unknown_order' });
  expect(eventCount()).toBe(before);

  // 4. Valid signature, an order CoolPay knows but the shop no longer has (row purged): a permanent condition, so
  // 200 and a log line, never a 5xx that would hold the merchant's callback queue for an hour.
  const ghost = 999998;
  psJson(`
    $r = Module::getInstanceByName('coolpay')->repository();
    Db::getInstance()->delete('coolpay_order', 'id_order = ${ghost}');
    echo json_encode(['created' => $r->create(${ghost}, 1, 'PS-${ghost}', 'GHOSTORDR', 60000)]);
  `);
  const ghostRes = await post(request, body({ merchant_ref: `PS-${ghost}`, reference: 'TEST-9008' }));
  expect(ghostRes.status()).toBe(200);
  expect(await ghostRes.json()).toEqual({ received: true, result: 'unknown_order' });
  psJson(`Db::getInstance()->delete('coolpay_order', 'id_order = ${ghost}'); echo json_encode(['ok' => true]);`);
  expect(eventCount()).toBe(before);

  // 5. Valid signature, amount below the order total: the order is held for review, not paid.
  const short = body({ merchant_ref: `PS-${pendingId}`, reference: 'TEST-9004', amount: 59000, total_paid: 59000 });
  const shortRes = await post(request, short);
  expect(shortRes.status()).toBe(200);
  expect(await shortRes.json()).toEqual({ received: true, result: 'applied' });
  const held = order(pendingId);
  expect(held.state).toBe(held.states.error);
  expect(held.coolpay!.paid_reference).toBeNull();
  expect(held.coolpay!.hold_reference).toBe('TEST-9004');
  expect(held.payments).toEqual([]);
  expect(held.note).toContain('CoolPay: nominal pembayaran Rp 59.000 tidak sama dengan total pesanan Rp 60.000 (referensi TEST-9004). Pesanan ditahan untuk diperiksa.');

  // 6. Valid signature, another merchant code than the one learnt: the signature already proves the callback is for
  // this shop, so the payment is applied; the shop records a notice for the settings page.
  expect(psJson<{ code: string }>(`echo json_encode(['code' => (string) Configuration::get('COOLPAY_MERCHANT_CODE')]);`).code).toBe(merchant().COOLPAY_MERCHANT_CODE);
  const otherMerchant = body({ merchant_ref: `PS-${pendingId}`, merchant_code: 'MRC-0000001', reference: 'TEST-9003' });
  const otherRes = await post(request, otherMerchant);
  expect(otherRes.status()).toBe(200);
  expect(await otherRes.json()).toEqual({ received: true, result: 'applied' });
  const paidOther = order(pendingId);
  expect(paidOther.state).toBe(paidOther.states.paid);
  expect(paidOther.coolpay!.paid_reference).toBe('TEST-9003');
  const notice = psJson<{ code: string; notice: Record<string, unknown> | null }>(
    `echo json_encode(['code' => (string) Configuration::get('COOLPAY_MERCHANT_CODE'), 'notice' => json_decode((string) Configuration::get('COOLPAY_MERCHANT_CODE_NOTICE'), true)]);`,
  );
  expect(notice.code).toBe(merchant().COOLPAY_MERCHANT_CODE);
  expect(notice.notice).toEqual(expect.objectContaining({ code: 'MRC-0000001', reference: 'TEST-9003' }));
});

test('the settings page: learnt merchant code, its notice, the prefix rule, and the cron warnings', async ({ page, request }) => {
  const token = await boLogin(page);
  const settingsUrl = boUrl('improve/modules/manage/action/configure/coolpay', token);

  await page.goto(settingsUrl);
  await expect(page.locator('#COOLPAY_MERCHANT_CODE_VIEW')).toHaveValue(merchant().COOLPAY_MERCHANT_CODE);
  await expect(page.locator('#COOLPAY_MERCHANT_CODE_VIEW')).toHaveAttribute('readonly', /.*/);
  await expect(page.getByText(`membawa kode merchant MRC-0000001, padahal toko ini mencatat kode merchant ${merchant().COOLPAY_MERCHANT_CODE}`)).toBeVisible();

  // A prefix ending in a digit is refused: PS-1 + 23 would be the same merchant_ref as PS- + 123.
  await page.locator('#COOLPAY_REF_PREFIX').fill('PS-1');
  await page.locator('button[name=submitCoolpaySettings]').click();
  await expect(page.getByText('Awalan nomor pesanan harus 1 sampai 20 karakter berupa huruf, angka, tanda - atau _, dan tidak boleh diakhiri angka (misalnya PS-).')).toBeVisible();
  expect(psJson<{ p: string }>(`echo json_encode(['p' => (string) Configuration::get('COOLPAY_REF_PREFIX')]);`).p).toBe('PS-');

  // The cron: never run, then run, then stale.
  psJson(`Configuration::deleteByName('COOLPAY_CRON_LAST_RUN'); echo json_encode(['ok' => true]);`);
  await page.goto(settingsUrl);
  await expect(page.getByText('Cron cek status belum pernah berjalan.')).toBeVisible();
  await runCron(request);
  const lastRun = psJson<{ t: number }>(`echo json_encode(['t' => (int) Configuration::getGlobalValue('COOLPAY_CRON_LAST_RUN')]);`).t;
  expect(Math.abs(lastRun - Date.now() / 1000)).toBeLessThan(120);
  await page.goto(settingsUrl);
  await expect(page.getByText(/Cron cek status/)).toHaveCount(0);
  psJson(`Configuration::updateGlobalValue('COOLPAY_CRON_LAST_RUN', time() - 7200); echo json_encode(['ok' => true]);`);
  await page.goto(settingsUrl);
  await expect(page.getByText(/Cron cek status terakhir berjalan pada .+, lebih dari satu jam lalu\./)).toBeVisible();
  await runCron(request);
});

test('turning off Aktif di checkout hides CoolPay at checkout while callbacks keep working', async ({ page, browser, request }) => {
  const bo = await browser.newPage();
  const token = await boLogin(bo);
  const settingsUrl = boUrl('improve/modules/manage/action/configure/coolpay', token);
  const setCheckout = async (on: boolean) => {
    await bo.goto(settingsUrl);
    await bo.locator(on ? '#COOLPAY_CHECKOUT_ENABLED_on' : '#COOLPAY_CHECKOUT_ENABLED_off').check({ force: true });
    await bo.locator('button[name=submitCoolpaySettings]').click();
    await expect(bo.getByText('Pengaturan disimpan.')).toBeVisible();
  };

  try {
    await setCheckout(false);
    await expect(bo.getByText('CoolPay disembunyikan di checkout. Callback, status pembayaran, dan cron tetap berjalan untuk pesanan yang sudah menunggu pembayaran.')).toBeVisible();

    resetCustomerCart();
    await customerLogin(page);
    await addToCart(page, 1);
    await checkoutToPayment(page);
    // The payment step is open; CoolPay is not offered (in the lab shop it is then the only method, so PrestaShop says
    // no payment method is available).
    await expect(page.locator('#checkout-payment-step .content')).toBeVisible();
    await expect(page.locator('.payment-option').filter({ hasText: 'Bayar dengan CoolPay' })).toHaveCount(0);

    // The module stays enabled: callbacks and the cron still answer.
    const res = await post(request, body({ merchant_ref: 'PS-999999', reference: 'TEST-9009' }));
    expect(res.status()).toBe(200);
    expect(await res.json()).toEqual({ received: true, result: 'unknown_order' });
    expect((await request.get(`/index.php?fc=module&module=coolpay&controller=status&cron=${cronToken()}`)).status()).toBe(200);
  } finally {
    await setCheckout(true);
    await bo.close();
  }
  // Back on: the same checkout (addresses and delivery already confirmed) offers CoolPay again.
  await page.goto('/index.php?controller=order');
  await expect(page.locator('#checkout-payment-step')).toHaveClass(/-current/);
  await expect(page.locator('.payment-option').filter({ hasText: 'Bayar dengan CoolPay' })).toBeVisible();
  resetCustomerCart();
});

test('the cron status check needs its token', async ({ request }) => {
  const token = cronToken();
  expect(token).toMatch(/^[a-f0-9]{40}$/);
  const wrong = await request.get(`/index.php?fc=module&module=coolpay&controller=status&cron=${'0'.repeat(40)}`);
  expect(wrong.status()).toBe(403);
  const ok = await request.get(`/index.php?fc=module&module=coolpay&controller=status&cron=${token}`);
  expect(ok.status()).toBe(200);
  expect(await ok.json()).toEqual(expect.objectContaining({ checked: expect.any(Number), changed: expect.any(Number), open: expect.any(Number), errors: 0 }));
});
