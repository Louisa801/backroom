// Playwright, Assignment 3 step 6.3: the whole repair flow across BOTH real apps.
// Backroom (php -S) and Orderly Atelier (flask, from the folder in ORDERLY_DIR), each on its own
// TEST database, with made-up test keys (never real ones). Separate from the normal e2e run,
// because it needs Orderly's code on the same machine. Run: see README, "Both apps together".

const { defineConfig } = require('@playwright/test');
const { testDatabaseUrl } = require('./tests/e2e/helpers');
const flow = require('./tests/e2e-flow/flow-helpers');

const orderlyDir = flow.orderlyDir();
const backroomEnv = (atelierUrl) => ({
  ...process.env,
  DATABASE_URL: testDatabaseUrl(),
  ATELIER_URL: atelierUrl,
  ATELIER_KEY: flow.BACKROOM_KEY,            // Backroom's key at the atelier (test value)
  ORDERLY_API_KEY_HASH: flow.sha256(flow.ORDERLY_KEY), // the atelier's key at Backroom (test value)
  PUBLIC_BASE_URL: `http://127.0.0.1:${flow.BACKROOM_PORT}`,
  PHP_CLI_SERVER_WORKERS: '4',              // the apps call each other: one worker could wait on itself
});

module.exports = defineConfig({
  testDir: './tests/e2e-flow',
  workers: 1,
  fullyParallel: false,
  retries: 0,
  timeout: 120_000,
  expect: { timeout: 10_000 },
  reporter: [['list'], ['html', { open: 'never', outputFolder: 'playwright-report-flow' }]],
  use: {
    baseURL: `http://127.0.0.1:${flow.BACKROOM_PORT}`,
    channel: process.platform === 'win32' ? 'msedge' : undefined,
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
  },
  webServer: [{
    // The real Orderly Atelier, with its flow test database.
    command: `"${flow.orderlyPython()}" -m flask --app app run --port ${flow.ORDERLY_PORT}`,
    cwd: orderlyDir,
    url: `http://127.0.0.1:${flow.ORDERLY_PORT}/login`,
    reuseExistingServer: false,
    timeout: 30_000,
    stdout: 'ignore',
    stderr: 'ignore',
    env: {
      ...process.env,
      ORDERLY_DATABASE_URL: flow.orderlyDatabaseUrl(),
      ORDERLY_BACKROOM_URL: `http://127.0.0.1:${flow.BACKROOM_PORT}/api/v1`,
      ORDERLY_BACKROOM_KEY: flow.ORDERLY_KEY,
    },
  }, {
    // Backroom, talking to the real Orderly Atelier.
    command: `php -S 127.0.0.1:${flow.BACKROOM_PORT} -t public public/router.php`,
    url: `http://127.0.0.1:${flow.BACKROOM_PORT}/assets/css/style.css`,
    reuseExistingServer: false,
    timeout: 30_000,
    stdout: 'ignore',
    stderr: 'ignore',
    env: backroomEnv(`http://127.0.0.1:${flow.ORDERLY_PORT}/api/v1`),
  }, {
    // The same Backroom (same database), but its atelier is down: nothing listens on DEAD_PORT.
    command: `php -S 127.0.0.1:${flow.BACKROOM_DOWN_PORT} -t public public/router.php`,
    url: `http://127.0.0.1:${flow.BACKROOM_DOWN_PORT}/assets/css/style.css`,
    reuseExistingServer: false,
    timeout: 30_000,
    stdout: 'ignore',
    stderr: 'ignore',
    env: backroomEnv(`http://127.0.0.1:${flow.DEAD_PORT}/api/v1`),
  }],
});
