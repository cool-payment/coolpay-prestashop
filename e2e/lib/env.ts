import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

/** The plugin lab folder: secrets, PHP, the PrestaShop site, screenshots. */
export const LAB_DIR = process.env.COOLPAY_LAB_DIR || path.join(os.homedir(), '.local/share/coolpay-plugin-lab');
export const SITE_URL = process.env.PS_SITE_URL || 'http://localhost:8082';
export const SHOP_DIR = process.env.PS_SHOP_DIR || path.join(LAB_DIR, 'sites/prestashop');
export const PHP = process.env.PS_PHP || path.join(LAB_DIR, 'bin/php');
export const SCREENSHOT_DIR = process.env.SCREENSHOT_DIR || path.join(LAB_DIR, 'screenshots/prestashop');
export const MODULE_ZIP = process.env.COOLPAY_MODULE_ZIP || path.join(__dirname, '..', '..', 'dist', 'coolpay-1.0.0.zip');

/** The back-office folder (the installer gives it a random name). */
export function adminDir(): string {
  if (process.env.PS_ADMIN_DIR) return process.env.PS_ADMIN_DIR;
  return fs.readFileSync(path.join(LAB_DIR, 'sites/prestashop-admin-dir.txt'), 'utf8').trim();
}

/** Reads a KEY=VALUE file from the lab secrets folder. Values are never printed. */
export function readSecrets(name: string): Record<string, string> {
  const file = path.join(LAB_DIR, 'secrets', name);
  const out: Record<string, string> = {};
  for (const line of fs.readFileSync(file, 'utf8').split('\n')) {
    const match = /^([A-Z0-9_]+)=(.*)$/.exec(line.trim());
    if (match) out[match[1]] = match[2].replace(/^['"]|['"]$/g, '');
  }
  return out;
}

export const merchant = () => readSecrets('prestashop.env');
export const admin = () => readSecrets('ps-admin.env');
export const customer = () => readSecrets('ps-customer.env');

export function shot(name: string): string {
  fs.mkdirSync(SCREENSHOT_DIR, { recursive: true });
  return path.join(SCREENSHOT_DIR, name);
}
