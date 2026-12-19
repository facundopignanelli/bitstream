import { chromium, FullConfig } from '@playwright/test';
import * as fs from 'fs';
import * as path from 'path';

async function globalSetup(config: FullConfig) {
  const authDir = path.join(__dirname, '../.auth');
  // The plugin folder is served by the web server on the dev site: the saved admin session must
  // only be readable by its owner, or anyone could download it and log in as the test admin.
  if (!fs.existsSync(authDir)) {
    fs.mkdirSync(authDir, { recursive: true, mode: 0o700 });
  }
  fs.chmodSync(authDir, 0o700);

  const adminAuthFile = path.join(authDir, 'admin.json');

  // Check if existing valid auth file exists
  if (fs.existsSync(adminAuthFile)) {
    try {
      const data = JSON.parse(fs.readFileSync(adminAuthFile, 'utf8'));
      // The cookie value is "user|expiration|token|hmac": WordPress ends the session at that time
      // (48 hours after logging in), even though the browser keeps the cookie. Keep an hour to spare.
      const loginCookie = (data.cookies || []).find((c: any) => c.name.startsWith('wordpress_logged_in_'));
      const expiresAt = loginCookie ? Number(decodeURIComponent(loginCookie.value).split('|')[1]) : 0;
      if (expiresAt * 1000 > Date.now() + 60 * 60 * 1000) {
        console.log('[global-setup] Reusing existing valid admin session in tests/.auth/admin.json');
        return;
      }
    } catch (e) {
      // Re-login if file was corrupted
    }
  }

  const browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({
    ignoreHTTPSErrors: true,
  });
  const page = await context.newPage();

  const baseUrl = config.projects[0].use?.baseURL;
  const user = process.env.BITSTREAM_E2E_USER;
  const pass = process.env.BITSTREAM_E2E_PASS;
  if (!baseUrl || !user || !pass) {
    throw new Error('Set BITSTREAM_E2E_URL, BITSTREAM_E2E_USER and BITSTREAM_E2E_PASS in tests/.env (see tests/.env.example and CONTRIBUTING.md).');
  }

  console.log(`[global-setup] Logging in to ${baseUrl}/wp-login.php...`);
  await page.goto(`${baseUrl}/wp-login.php`, { waitUntil: 'domcontentloaded' });

  // Fill in login form
  await page.fill('#user_login', user);
  await page.fill('#user_pass', pass);
  await page.click('#wp-submit');

  // Wait for redirect away from wp-login.php
  await page.waitForURL((url) => !url.pathname.includes('wp-login.php'), { timeout: 15000 }).catch(() => {});

  // Verify login succeeded
  const cookies = await context.cookies();
  const loggedInCookie = cookies.find(c => c.name.startsWith('wordpress_logged_in_'));
  if (!loggedInCookie) {
    throw new Error('WordPress login failed: wordpress_logged_in cookie not found after login submit.');
  }

  console.log('[global-setup] Login successful! Saving admin auth state...');
  await context.storageState({ path: adminAuthFile });
  fs.chmodSync(adminAuthFile, 0o600);
  await browser.close();
}

export default globalSetup;
