import { defineConfig, devices } from '@playwright/test';
import * as fs from 'fs';
import * as path from 'path';

// The UX audit (npm run audit:ux): a slower, wider look at the site than the e2e suite — screenshots of
// every screen and state, speed against tests/ux/budgets.json, accessibility, the theme's text on
// BitStream's pages, awkward content, a slow phone. It writes a report (see tests/ux/report.ts) and fails
// only on errors (JS errors, budgets exceeded, broken layouts); warnings are for a person to look at.
const root = path.join(__dirname, '../..');
const envFile = path.join(root, 'tests/.env');
if (fs.existsSync(envFile)) {
  for (const line of fs.readFileSync(envFile, 'utf8').split(/\r?\n/)) {
    const m = line.match(/^\s*([A-Z0-9_]+)\s*=\s*(.*)\s*$/);
    if (m && process.env[m[1]] === undefined) {
      process.env[m[1]] = m[2].replace(/^(['"])(.*)\1$/, '$2');
    }
  }
}
if (!process.env.BITSTREAM_E2E_URL) {
  throw new Error('Set BITSTREAM_E2E_URL in tests/.env (see tests/.env.example and CONTRIBUTING.md).');
}

const output = process.env.BITSTREAM_E2E_OUTPUT_DIR || path.join(root, 'test-results');

export default defineConfig({
  testDir: __dirname,
  outputDir: path.join(output, 'ux-artifacts'),
  timeout: 10 * 60 * 1000,
  expect: { timeout: 10000 },
  fullyParallel: false,
  workers: 1,
  retries: 0,
  reporter: [['list']],
  globalSetup: require.resolve('../e2e/global-setup'),
  use: {
    ...devices['Desktop Chrome'],
    baseURL: process.env.BITSTREAM_E2E_URL,
    ignoreHTTPSErrors: true,
    actionTimeout: 8000, // a control missing at some screen size must not stall the audit
    trace: 'off',
    video: 'off',
    screenshot: 'off',
    storageState: path.join(root, 'tests/.auth/admin.json'),
  },
});
