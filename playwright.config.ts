import { defineConfig, devices } from '@playwright/test';
import * as fs from 'fs';
import * as path from 'path';

// Settings come from the environment or tests/.env (git-ignored; see tests/.env.example).
const envFile = path.join(__dirname, 'tests/.env');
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

export default defineConfig({
  testDir: './tests/e2e',
  outputDir: process.env.BITSTREAM_E2E_OUTPUT_DIR || path.join(__dirname, 'test-results'),
  timeout: 30000,
  expect: {
    timeout: 10000,
  },
  fullyParallel: false,
  workers: 1, // Single worker prevents concurrency race conditions in WordPress DB
  retries: 0,
  reporter: [['list']],
  globalSetup: require.resolve('./tests/e2e/global-setup'),
  use: {
    baseURL: process.env.BITSTREAM_E2E_URL,
    ignoreHTTPSErrors: true,
    trace: 'off',
    video: 'off',
    screenshot: 'only-on-failure',
  },
  projects: [
    {
      name: 'desktop-chrome',
      use: {
        ...devices['Desktop Chrome'],
        viewport: { width: 1280, height: 800 },
        storageState: path.join(__dirname, 'tests/.auth/admin.json'),
      },
    },
    {
      name: 'mobile-chrome',
      use: {
        ...devices['Pixel 7'],
        viewport: { width: 390, height: 844 },
        hasTouch: true,
        isMobile: true,
        storageState: path.join(__dirname, 'tests/.auth/admin.json'),
      },
    },
    {
      name: 'mobile-small',
      use: {
        ...devices['iPhone SE'],
        viewport: { width: 375, height: 667 },
        hasTouch: true,
        isMobile: true,
        storageState: path.join(__dirname, 'tests/.auth/admin.json'),
      },
    },
    {
      name: 'guest',
      use: {
        ...devices['Desktop Chrome'],
        viewport: { width: 1280, height: 800 },
      },
    },
  ],
});
