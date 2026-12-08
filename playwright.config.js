// Playwright: end-to-end tests of the critical flows (tests/e2e/).
// Run: npx playwright test   (see README, "End-to-end tests")

const { defineConfig } = require('@playwright/test');
const { testDatabaseUrl } = require('./tests/e2e/helpers');

const os = require('node:os');
const path = require('node:path');

const PORT = 8100; // not 8000, so it never clashes with your own `php -S localhost:8000`
const ATELIER_PORT = 8101; // the fake Orderly Atelier (tests/support/fake_orderly.php), Assignment 3
const FAKE_STATE = path.join(os.tmpdir(), 'backroom-e2e-fake-orderly.json');

module.exports = defineConfig({
  testDir: './tests/e2e',
  // The tests share one test database, which is reset before each test: one at a time.
  workers: 1,
  fullyParallel: false,
  retries: 0,
  timeout: 60_000,
  expect: { timeout: 10_000 },
  reporter: [['list'], ['html', { open: 'never' }]],
  use: {
    baseURL: `http://127.0.0.1:${PORT}`,
    // Windows: the Edge that is already installed (no browser download). macOS and Linux:
    // Playwright's own Chromium (once: `npx playwright install chromium`).
    channel: process.platform === 'win32' ? 'msedge' : undefined,
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
  },
  // Playwright starts its own PHP servers: the fake atelier, and Backroom with the TEST database.
  webServer: [{
    command: `php -S 127.0.0.1:${ATELIER_PORT} tests/support/fake_orderly.php`,
    url: `http://127.0.0.1:${ATELIER_PORT}/fake-ready`,
    reuseExistingServer: false,
    timeout: 30_000,
    stdout: 'ignore',
    stderr: 'ignore',
    env: { ...process.env, FAKE_ORDERLY_STATE: FAKE_STATE },
  }, {
    command: `php -S 127.0.0.1:${PORT} -t public public/router.php`,
    // A static file: the server is "up" even before the first test has reset the (empty) test database.
    url: `http://127.0.0.1:${PORT}/assets/css/style.css`,
    reuseExistingServer: false,
    timeout: 30_000,
    stdout: 'ignore',
    stderr: 'ignore',             // php -S logs every request; failures are in the trace and screenshots
    env: {
      ...process.env,
      DATABASE_URL: testDatabaseUrl(),
      ATELIER_URL: `http://127.0.0.1:${ATELIER_PORT}/api/v1`,
      ATELIER_KEY: 'e2e-fake-atelier-key', // the fake's key (tests/support/FakeOrderly.php), not a real one
    },
  }],
});
