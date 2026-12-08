// Helpers for the test across both apps (playwright.flow.config.js).
//
// Two made-up keys connect the apps here, exactly as in production but with test values:
//   BACKROOM_KEY: Backroom -> Orderly. Orderly stores only its sha256 (table api_clients).
//   ORDERLY_KEY:  Orderly -> Backroom. Backroom stores only its sha256 (ORDERLY_API_KEY_HASH).
// Both databases are reset before every test; both must have a name ending in "_test".

const { execFileSync } = require('node:child_process');
const crypto = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');

const BACKROOM_PORT = 8110;
const BACKROOM_DOWN_PORT = 8112;
const ORDERLY_PORT = 8111;
const DEAD_PORT = 8119;
const BACKROOM_KEY = 'flow-test-backroom-key-not-a-real-one';
const ORDERLY_KEY = 'flow-test-orderly-key-not-a-real-one';
const BACKROOM_CUSTOMER_ID = 4; // Orderly's demo customer "Backroom"

const sha256 = (text) => crypto.createHash('sha256').update(text).digest('hex');

/** Orderly Atelier's code folder (ORDERLY_DIR), checked. */
function orderlyDir() {
  const dir = process.env.ORDERLY_DIR || '';
  if (dir === '' || !fs.existsSync(path.join(dir, 'app')) || !fs.existsSync(path.join(dir, 'db', 'schema.sql'))) {
    throw new Error('ORDERLY_DIR must be the folder of Orderly Atelier\'s code. See README: "Both apps together".');
  }
  return dir;
}

function orderlyPython() {
  const venv = path.join(orderlyDir(), '.venv', 'bin', 'python');
  return fs.existsSync(venv) ? venv : 'python3';
}

/** Orderly's flow test database (ORDERLY_FLOW_DATABASE_URL), never its real or normal one. */
function orderlyDatabaseUrl() {
  const url = process.env.ORDERLY_FLOW_DATABASE_URL || '';
  if (url === '') throw new Error('ORDERLY_FLOW_DATABASE_URL is not set. See README: "Both apps together".');
  const name = new URL(url).pathname.replace(/^\//, '');
  if (!name.endsWith('_test')) {
    throw new Error(`Refusing to run: Orderly's flow database name must end in "_test" (got "${name}").`);
  }
  return url;
}

/** One value from Orderly's flow database. */
function orderlySql(query) {
  return execFileSync('psql', [orderlyDatabaseUrl(), '-tAc', query], { encoding: 'utf8' }).trim();
}

/** Orderly's demo data without history, plus the client "Backroom" with the test key. */
function resetOrderly() {
  execFileSync(orderlyPython(), ['-m', 'flask', '--app', 'app', 'init-db', '--history', 'none'], {
    cwd: orderlyDir(), stdio: 'pipe', env: { ...process.env, ORDERLY_DATABASE_URL: orderlyDatabaseUrl() },
  });
  orderlySql(`INSERT INTO api_clients (name, key_hash, customer_id) VALUES ('Backroom', '${sha256(BACKROOM_KEY)}', ${BACKROOM_CUSTOMER_ID})`);
}

module.exports = {
  BACKROOM_PORT, BACKROOM_DOWN_PORT, ORDERLY_PORT, DEAD_PORT, BACKROOM_KEY, ORDERLY_KEY,
  sha256, orderlyDir, orderlyPython, orderlyDatabaseUrl, orderlySql, resetOrderly,
};
