import { expect, test, type APIRequestContext } from '@playwright/test';
import { createHmac } from 'node:crypto';
import { dashboardContext, resendCallback } from '../lib/coolpay';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { merchant, PHP, SHOP_DIR } from '../lib/env';
import {
  addToCart,
  ageSessions,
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

/** Runs SQL on the shop database ({p} = table prefix): renames that simulate a database fault. */
function sql(statement: string): void {
  psJson(`
    if (!Db::getInstance()->execute(str_replace('{p}', _DB_PREFIX_, ${JSON.stringify(statement)}))) {
      throw new RuntimeException('SQL failed');
    }
    echo json_encode(['ok' => true]);
  `);
}

const FAULT_MODULE = 'coolpaye2efault';

/** Installs a module whose hook fails once in the paid state change of the given order (e2e fixture, never shipped). */
function installFaultModule(orderId: number): void {
  fs.cpSync(path.join(__dirname, '..', 'fixtures', FAULT_MODULE), path.join(SHOP_DIR, 'modules', FAULT_MODULE), { recursive: true });
  execFileSync(PHP, ['-d', 'memory_limit=1G', path.join(SHOP_DIR, 'bin/console'), 'prestashop:module', 'install', FAULT_MODULE], { stdio: 'pipe', timeout: 120_000 });
  psJson(`Configuration::updateGlobalValue('COOLPAY_E2E_FAIL_ORDER', ${Number(orderId)}); echo json_encode(['ok' => true]);`);
}

function removeFaultModule(): void {
  try {
    execFileSync(PHP, ['-d', 'memory_limit=1G', path.join(SHOP_DIR, 'bin/console'), 'prestashop:module', 'uninstall', FAULT_MODULE], { stdio: 'pipe', timeout: 120_000 });
  } finally {
    fs.rmSync(path.join(SHOP_DIR, 'modules', FAULT_MODULE), { recursive: true, force: true });
    psJson(`Configuration::deleteByName('COOLPAY_E2E_FAIL_ORDER'); echo json_encode(['ok' => true]);`);
  }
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
  // Leave the payment page: its status polling must not run checks of its own during this test.
  await page.goto('about:blank');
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
  // changes the order state. Real money came in with the live one, so staff see it on the order: reference and
  // amount, once, also though the order never had a live session.
  expect(state.liveCallbackSecret, 'run 00-install first').toBeTruthy();
  const liveBody = body({ merchant_ref: `PS-${pendingId}`, reference: 'PAY-9001', sandbox: false });
  for (let i = 0; i < 2; i++) {
    const liveRes = await post(request, liveBody, state.liveCallbackSecret);
    expect(liveRes.status()).toBe(200);
    expect(await liveRes.json()).toEqual({ received: true, result: 'ignored' });
  }
  const flagBody = body({ merchant_ref: `PS-${pendingId}`, reference: 'TEST-9007', sandbox: false });
  const flagRes = await post(request, flagBody);
  expect(flagRes.status()).toBe(200);
  expect(await flagRes.json()).toEqual({ received: true, result: 'ignored' });

  const noted = order(pendingId);
  expect(noted.state).toBe(pendingBefore.states.awaiting);
  expect(noted.history).toEqual(pendingBefore.history);
  expect(noted.payments).toEqual([]);
  expect(noted.coolpay!.paid_reference).toBeNull();
  expect(noted.events).toEqual([expect.objectContaining({ reference: 'PAY-9001', status: 'LIVE_IGNORED', action: 'note', reason: 'live_payment_in_test_mode' })]);
  const liveNote = 'CoolPay: pembayaran live PAY-9001 sebesar Rp 60.000 masuk, tetapi toko sedang dalam mode uji, jadi status pesanan tidak diubah.';
  expect(noted.note.split(liveNote).length - 1).toBe(1);

  // Callbacks of a payment link or an open payment code of the same account are not payments of a checkout session
  // of this module, whatever merchant_ref they carry: 200, logged, never applied.
  for (const extra of [{ payment_link_id: 'pl_e2e_1', payment_link_code: 'E2E1' }, { payment_type: 'open', parent_reference: 'TEST-OPEN-1' }]) {
    const res = await post(request, body({ merchant_ref: `PS-${pendingId}`, reference: 'TEST-9010', ...extra }));
    expect(res.status()).toBe(200);
    expect(await res.json()).toEqual({ received: true, result: 'not_checkout' });
  }
  // merchant_ref is matched exactly: the same order number in other letter case is another order.
  const lower = await post(request, body({ merchant_ref: `ps-${pendingId}`, reference: 'TEST-9011' }));
  expect(lower.status()).toBe(200);
  expect(await lower.json()).toEqual({ received: true, result: 'unknown_order' });
  const unchanged = order(pendingId);
  expect(unchanged.state).toBe(noted.state);
  expect(unchanged.history).toEqual(noted.history);
  expect(unchanged.events).toEqual(noted.events);
  expect(unchanged.note).toBe(noted.note);

  // The order also gets a live session (paid in live mode before, say).
  psJson(`
    Module::getInstanceByName('coolpay')->repository()->addSession(${pendingId}, new CoolPay\\PrestaShop\\CheckoutSession('cs_live_e2e_${pendingId}', 'live', 60000, time() + 3600));
    echo json_encode(['ok' => true]);
  `);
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

  // A live session that test mode cannot read never ends by its clock (it may hold real money): the order is not
  // cancelled, and the cron adds no note on every run.
  ageSessions(pendingId);
  await runCron(request);
  const waiting = order(pendingId);
  expect(waiting.state).toBe(pendingBefore.states.awaiting);
  expect(waiting.history).toEqual(pendingBefore.history);
  expect(waiting.note).toBe(noted.note);

  // Without that live session: an order with a noted live payment is never cancelled automatically either, even
  // when all its sessions have ended: staff decide. One note says why.
  psJson(`
    Db::getInstance()->delete('coolpay_session', 'id_order = ${pendingId} AND mode = ' . "'live'");
    echo json_encode(['ok' => true]);
  `);
  ageSessions(pendingId);
  await runCron(request);
  ageSessions(pendingId);
  await runCron(request);
  const kept = order(pendingId);
  expect(kept.state).toBe(pendingBefore.states.awaiting);
  expect(kept.history).toEqual(pendingBefore.history);
  const keptNote = 'CoolPay: semua sesi pembayaran pesanan ini berakhir, tetapi pesanan tidak dibatalkan otomatis karena ada pembayaran live yang tercatat di catatan pesanan ini.';
  expect(kept.note.split(keptNote).length - 1).toBe(1);
  expect(kept.note).not.toContain('berakhir tanpa pembayaran');

  // A database fault while the order is looked up is answered 500 (CoolPay retries), never 200 "unknown_order".
  sql('RENAME TABLE `{p}coolpay_order` TO `{p}coolpay_order_e2e`');
  try {
    const fault = await post(request, body({ merchant_ref: `PS-${pendingId}`, reference: 'TEST-9012' }));
    expect(fault.status()).toBe(500);
    expect(await fault.json()).toEqual({ error: 'processing_failed' });
    // PrestaShop 9 on PHP 8 throws on its own (PDO reports errors as exceptions by default). With PDO errors not
    // reported (PHP 7.4, PrestaShop 8.1/8.2) the failed query returns false; the module still throws.
    const silent = psJson<{ raw: unknown; lookup: string }>(`
      $db = Db::getInstance();
      $db->getLink()->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
      $raw = $db->getValue("SELECT id_order FROM " . _DB_PREFIX_ . "coolpay_order WHERE merchant_ref = 'PS-${pendingId}'", false);
      try {
        Module::getInstanceByName('coolpay')->repository()->findOrderIdByMerchantRef('PS-${pendingId}');
        $lookup = 'no exception';
      } catch (CoolPay\\PrestaShop\\Adapter\\DatabaseException $e) {
        $lookup = get_class($e);
      }
      echo json_encode(['raw' => $raw, 'lookup' => $lookup]);
    `);
    expect(silent).toEqual({ raw: false, lookup: 'CoolPay\\PrestaShop\\Adapter\\DatabaseException' });
  } finally {
    sql('RENAME TABLE `{p}coolpay_order_e2e` TO `{p}coolpay_order`');
  }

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
  // References unique to this run: the paid order comes from 01-va-paid and may already have seen an earlier run of
  // this file.
  const run = Date.now().toString(36).toUpperCase();
  const late = body({ event: 'payment.expired', status: 'EXPIRED', reference: `TEST-9006-${run}`, merchant_ref: `PS-${state.paidOrder}`, paid_at: null });
  const lateRes = await post(request, late);
  expect(lateRes.status()).toBe(200);
  expect(await lateRes.json()).toEqual({ received: true, result: 'ignored' });
  const second = body({ reference: `TEST-9005-${run}`, method: 'QRIS', merchant_ref: `PS-${state.paidOrder}` });
  const secondRes = await post(request, second);
  expect(secondRes.status()).toBe(200);
  expect(await secondRes.json()).toEqual({ received: true, result: 'applied' });
  const paidAfter = order(state.paidOrder);
  expect(paidAfter.state).toBe(paidBefore.states.paid);
  expect(paidAfter.history).toEqual(paidBefore.history);
  expect(paidAfter.payments).toEqual(paidBefore.payments);
  expect(paidAfter.coolpay!.paid_reference).toBe(state.paidReference);
  expect(paidAfter.note).toContain(
    `CoolPay: Pembayaran ganda. Referensi TEST-9005-${run} (Rp 60.000) dibayar setelah pesanan lunas dengan referensi ${state.paidReference}. Kembalikan dana ke pelanggan secara manual.`,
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
  // First a database fault while the payment is recorded: an error answered 500, not a lost race (no "Pembayaran
  // ganda" note, nothing recorded as processed). CoolPay's retry then applies it.
  const heldEvents = order(pendingId).events.length;
  sql('ALTER TABLE `{p}coolpay_order` RENAME COLUMN `paid_method` TO `paid_method_e2e`');
  try {
    const fault = await post(request, otherMerchant);
    expect(fault.status()).toBe(500);
    // The same failed claim with PDO errors not reported (PHP 7.4): still an error, not a lost race.
    const silentClaim = psJson<{ claim: string }>(`
      Db::getInstance()->getLink()->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
      try {
        $won = Module::getInstanceByName('coolpay')->repository()->claimPayment(${pendingId}, 'TEST-9013', 'VA_BCA', null);
        $claim = $won ? 'claimed' : 'lost race';
      } catch (CoolPay\\PrestaShop\\Adapter\\DatabaseException $e) {
        $claim = get_class($e);
      }
      echo json_encode(['claim' => $claim]);
    `);
    expect(silentClaim.claim).toBe('CoolPay\\PrestaShop\\Adapter\\DatabaseException');
  } finally {
    sql('ALTER TABLE `{p}coolpay_order` RENAME COLUMN `paid_method_e2e` TO `paid_method`');
  }
  const afterFault = order(pendingId);
  expect(afterFault.state).toBe(afterFault.states.error);
  expect(afterFault.coolpay!.paid_reference).toBeNull();
  expect(afterFault.events).toHaveLength(heldEvents);
  expect(afterFault.note).not.toContain('Pembayaran ganda');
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

  // A copy of the shop: the address recorded with the first checkout session differs from the current one.
  const shopUrl = () => psJson<{ url: string }>(`echo json_encode(['url' => (string) Configuration::get('COOLPAY_SHOP_URL')]);`).url;
  const recorded = shopUrl();
  expect(recorded).toBe('http://localhost:8082/');
  await page.goto(settingsUrl);
  await expect(page.getByText(/Toko ini sekarang berjalan di/)).toHaveCount(0);
  psJson(`Configuration::updateValue('COOLPAY_SHOP_URL', 'https://toko-asli.example/'); echo json_encode(['ok' => true]);`);
  const copyWarning = page.getByText(
    'Toko ini sekarang berjalan di http://localhost:8082/, tetapi sesi pembayaran CoolPay pertamanya dibuat di https://toko-asli.example/. Bila ini salinan toko (staging, uji coba, atau kloning), salinan ini memakai awalan nomor pesanan dan kunci yang sama dengan toko asli',
  );
  const markChecked = page.getByRole('button', { name: 'Tandai sudah diperiksa' });
  const checkedHelp = page.getByText('Tekan setelah salinan ini memakai awalan atau akun CoolPay sendiri, atau bila toko memang pindah ke alamat ini.');
  try {
    await page.goto(settingsUrl);
    await expect(copyWarning).toBeVisible();
    await expect(markChecked).toBeVisible();
    await expect(checkedHelp).toBeVisible();
    // Saving the settings (as a copy would, for any reason) keeps the recorded address and the warning.
    await page.locator('button[name=submitCoolpaySettings]').click();
    await expect(page.getByText('Pengaturan disimpan.')).toBeVisible();
    await expect(copyWarning).toBeVisible();
    expect(shopUrl()).toBe('https://toko-asli.example/');
    // Only the explicit confirmation records the current address.
    await markChecked.click();
    await expect(page.getByText('Alamat http://localhost:8082/ dicatat sebagai alamat toko ini.')).toBeVisible();
    await expect(copyWarning).toHaveCount(0);
    expect(shopUrl()).toBe('http://localhost:8082/');
  } finally {
    psJson(`Configuration::updateValue('COOLPAY_SHOP_URL', ${JSON.stringify(recorded)}); echo json_encode(['ok' => true]);`);
  }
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

test('a payment whose paid state change fails after the claim is finished by the retry, for every order of a split cart, and is never cancelled meanwhile', async ({ page, request }) => {
  const run = Date.now().toString(36).toUpperCase();
  resetCustomerCart();
  await customerLogin(page);
  await addToCart(page, 1);
  await checkoutToPayment(page);
  const firstId = await chooseCoolPayAndOrder(page);
  await waitForMethods(page);
  await page.goto('about:blank');

  // PrestaShop split the cart into two orders (one reference, one CoolPay payment for both): a second order joins.
  const secondId = psJson<{ id: number }>(`
    $copy = (new Order(${firstId}))->duplicateObject();
    if (!Validate::isLoadedObject($copy)) {
      throw new RuntimeException('The second order could not be made.');
    }
    echo json_encode(['id' => (int) $copy->id]);
  `).id;
  const first = order(firstId);
  const second = order(secondId);
  expect(second.reference).toBe(first.reference);
  expect(second.state).toBe(first.states.awaiting);
  const amount = Math.round(first.total + second.total);
  const reference = `TEST-9500-${run}`;
  const paidNote = `CoolPay: pembayaran diterima, referensi ${reference}`;
  const paid = body({ reference, merchant_ref: `PS-${firstId}`, amount, total_paid: amount });

  installFaultModule(secondId);
  try {
    // The reference is claimed and the first order paid, then another module fails in the state change of the second
    // order: an error, answered 5xx so CoolPay sends the callback again.
    const failed = await post(request, paid);
    expect(failed.status()).toBe(500);
    let [one, two] = [order(firstId), order(secondId)];
    expect(one.state).toBe(first.states.paid);
    expect(two.state).toBe(first.states.awaiting);
    expect(one.coolpay?.paid_reference).toBe(reference);
    expect(one.events.filter((e) => e.reference === reference)).toEqual([]);

    // Meanwhile the cron still checks the group (claimed, but an order still awaits payment) and, with every session
    // over, never cancels it.
    ageSessions(firstId);
    await runCron(request);
    [one, two] = [order(firstId), order(secondId)];
    expect(one.coolpay?.last_checked_at, 'checked by the cron').toBeTruthy();
    expect(two.state).toBe(first.states.awaiting);
    expect(one.state).toBe(first.states.paid);

    // The retry finishes the second order only: no second payment for the first, one paid note on each.
    const retried = await post(request, paid);
    expect(retried.status()).toBe(200);
    expect(await retried.json()).toEqual({ received: true, result: 'applied' });
    [one, two] = [order(firstId), order(secondId)];
    for (const done of [one, two]) {
      expect(done.state).toBe(first.states.paid);
      expect(done.history.filter((s) => s === first.states.paid)).toHaveLength(1);
      expect(done.note.split(paidNote).length - 1).toBe(1);
    }
    // One payment row for the group, linked by PrestaShop to the invoice of each order, exactly as when the payment
    // is applied in one go: the retry added none for the first order.
    expect(one.payments).toHaveLength(1);
    expect(one.payments[0].transaction_id).toBe(reference);
    expect(one.events.filter((e) => e.reference === reference)).toEqual([expect.objectContaining({ status: 'PAID', reason: 'repair_paid' })]);

    // A plain replay of the fully applied payment is a duplicate and changes nothing.
    const replay = await post(request, paid);
    expect(replay.status()).toBe(200);
    expect(await replay.json()).toEqual({ received: true, result: 'duplicate' });
    expect([order(firstId), order(secondId)]).toEqual([one, two]);
  } finally {
    removeFaultModule();
  }

  // The expired marker is written only over open, never over completed (the shop's own repository).
  const sessionId = first.sessions[0].session_id;
  const marker = psJson<{ status: string }>(`
    $repository = Module::getInstanceByName('coolpay')->repository();
    $repository->setSessionStatus(${firstId}, ${JSON.stringify(sessionId)}, 'completed');
    $repository->setSessionStatus(${firstId}, ${JSON.stringify(sessionId)}, 'expired');
    echo json_encode(['status' => (string) Db::getInstance()->getValue('SELECT status FROM ' . _DB_PREFIX_ . 'coolpay_session WHERE id_order = ${firstId} AND session_id = ' . "'" . pSQL(${JSON.stringify(sessionId)}) . "'", false)]);
  `);
  expect(marker.status).toBe('completed');
});
