import { expect, test } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { merchant, MODULE_ZIP, PHP, SHOP_DIR, shot } from '../lib/env';
import { boLogin, boUrl, psJson } from '../lib/ps';
import { saveState } from '../lib/state';

/** Removes an earlier install so the zip goes through the normal back-office upload every run. */
function removeEarlierInstall(): void {
  const installed = psJson<{ installed: boolean }>(`echo json_encode(['installed' => (bool) Module::isInstalled('coolpay')]);`).installed;
  if (installed) {
    execFileSync(PHP, ['-d', 'memory_limit=1G', path.join(SHOP_DIR, 'bin/console'), 'prestashop:module', 'uninstall', 'coolpay'], { stdio: 'pipe', timeout: 120_000 });
  }
  fs.rmSync(path.join(SHOP_DIR, 'modules/coolpay'), { recursive: true, force: true });
}

test('the module zip installs from the back office and connects to the CoolPay sandbox', async ({ page }) => {
  expect(fs.existsSync(MODULE_ZIP), `build the zip first: ${MODULE_ZIP}`).toBeTruthy();
  removeEarlierInstall();
  const m = merchant();

  const token = await boLogin(page);
  await page.goto(boUrl('improve/modules/manage', token));
  await page.locator('#page-header-desc-configuration-add_module').click();
  await page.locator('#importDropzone input[type=file], input.dz-hidden-input').first().setInputFiles(MODULE_ZIP);
  await expect(page.locator('.module-import-success')).toBeVisible({ timeout: 120_000 });
  await expect(page.locator('.module-import-success')).toContainText('Modul terpasang!');

  const installed = psJson<{ installed: boolean; state: string; hooks: string[] }>(`
    $m = Module::getInstanceByName('coolpay');
    $s = new OrderState((int) Configuration::get('COOLPAY_OS_AWAITING'), (int) Configuration::get('PS_LANG_DEFAULT'));
    $hooks = [];
    foreach (['paymentOptions', 'displayPaymentReturn', 'displayOrderDetail', 'displayAdminOrderMainBottom'] as $h) {
      if ($m->isRegisteredInHook($h)) { $hooks[] = $h; }
    }
    echo json_encode(['installed' => (bool) Module::isInstalled('coolpay'), 'state' => (string) $s->name, 'deleted' => (bool) $s->deleted, 'hooks' => $hooks]);
  `);
  expect(installed).toMatchObject({ installed: true, state: 'Menunggu pembayaran CoolPay', deleted: false });
  expect(installed.hooks).toHaveLength(4);

  // Settings: a sandbox pair and a live pair plus the mode selector; keys are typed once, then only shown masked.
  await page.goto(boUrl('improve/modules/manage/action/configure/coolpay', token));
  await expect(page.getByText('Pengaturan CoolPay')).toBeVisible();
  await expect(page.locator('#COOLPAY_MODE')).toHaveValue('sandbox');

  // Live cannot be chosen before its keys are there.
  await page.locator('#COOLPAY_MODE').selectOption('live');
  await page.locator('button[name=submitCoolpaySettings]').click();
  await expect(page.getByText('Isi kunci rahasia dan rahasia callback untuk Live sebelum memilih mode itu.')).toBeVisible();
  // A key of the wrong mode is refused.
  await page.locator('#COOLPAY_LIVE_SECRET_KEY').fill(m.COOLPAY_SECRET_KEY);
  await page.locator('button[name=submitCoolpaySettings]').click();
  await expect(page.getByText('Kunci rahasia live harus diawali cp_live_sk_.')).toBeVisible();

  // The sandbox pair of the test merchant, and a live pair made up for this test (live keys are not issued yet):
  // the live callback secret lets 04-callback-security sign a live callback.
  const live = { key: 'cp_live_sk_' + randomBytes(18).toString('hex'), secret: 'cp_live_whsec_' + randomBytes(18).toString('hex') };
  saveState({ liveCallbackSecret: live.secret });
  await page.locator('#COOLPAY_MODE').selectOption('sandbox');
  await page.locator('#COOLPAY_TEST_SECRET_KEY').fill(m.COOLPAY_SECRET_KEY);
  await page.locator('#COOLPAY_TEST_CALLBACK_SECRET').fill(m.COOLPAY_CALLBACK_SECRET);
  await page.locator('#COOLPAY_LIVE_SECRET_KEY').fill(live.key);
  await page.locator('#COOLPAY_LIVE_CALLBACK_SECRET').fill(live.secret);
  await page.locator('button[name=submitCoolpaySettings]').click();
  await expect(page.getByText('Pengaturan disimpan.')).toBeVisible();
  for (const field of ['#COOLPAY_TEST_SECRET_KEY', '#COOLPAY_TEST_CALLBACK_SECRET', '#COOLPAY_LIVE_SECRET_KEY', '#COOLPAY_LIVE_CALLBACK_SECRET']) {
    await expect(page.locator(field)).toHaveValue('');
  }
  for (const prefix of ['cp_test_sk_', 'cp_test_whsec_', 'cp_live_sk_', 'cp_live_whsec_']) {
    await expect(page.getByText(new RegExp(`Tersimpan: ${prefix}•+`))).toBeVisible();
  }
  await expect(page.getByText('Mode aktif: Mode uji (sandbox).')).toBeVisible();
  expect(await page.locator('#COOLPAY_CALLBACK_URL_VIEW').inputValue()).toBe(m.COOLPAY_CALLBACK_URL);

  await page.locator('button[name=submitCoolpayTest]').click();
  await expect(page.getByText(/Terhubung ke CoolPay\. Mode: Mode uji \(sandbox\)\. Metode pembayaran aktif: \d+\./)).toBeVisible();
  await expect(page.locator('input[name^=COOLPAY_METHOD_]').first()).toBeAttached();

  const html = await page.content();
  expect(html).not.toContain(m.COOLPAY_SECRET_KEY);
  expect(html).not.toContain(m.COOLPAY_CALLBACK_SECRET);
  expect(html).not.toContain(live.key);
  expect(html).not.toContain(live.secret);
  await page.evaluate(() => window.scrollTo(0, 0));
  await page.waitForLoadState('networkidle');
  await page.screenshot({ path: shot('09-admin-settings.png') });

  const config = psJson<{ configured: boolean; mode: string; secrets: string[] }>(`
    $s = Module::getInstanceByName('coolpay')->settings();
    echo json_encode(['configured' => $s->isConfigured(), 'mode' => $s->mode(), 'secrets' => array_keys($s->callbackSecrets())]);
  `);
  expect(config).toEqual({ configured: true, mode: 'sandbox', secrets: ['sandbox', 'live'] });
});
