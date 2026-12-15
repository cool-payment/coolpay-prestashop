import { defineConfig, devices } from '@playwright/test';
import { SITE_URL } from './lib/env';

/**
 * End-to-end tests against a running PrestaShop 9 shop and the CoolPay sandbox of the local dev stack. Tests run
 * one at a time, in file order: they share one shop and one sandbox merchant, and the sandbox allows 20 actions
 * per minute per business.
 */
export default defineConfig({
  testDir: './tests',
  fullyParallel: false,
  workers: 1,
  retries: 0,
  timeout: 240_000,
  expect: { timeout: 30_000 },
  reporter: [['list']],
  use: {
    ...devices['Desktop Chrome'],
    baseURL: SITE_URL,
    viewport: { width: 1280, height: 800 },
    locale: 'id-ID',
    timezoneId: 'Asia/Jakarta',
    headless: true,
    actionTimeout: 30_000,
    navigationTimeout: 60_000,
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
  },
});
