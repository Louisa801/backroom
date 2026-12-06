# Test report

## Baseline (before Assignment 3)

Measured on 2026-12-06 at commit `94f908a` (the Assignment 2 version), on a Mac (PHP 8.3.37, PostgreSQL 17, Node 26), before any Assignment 3 change.

| Suite | Command | Result | Time |
|---|---|---|---|
| Unit and database tests (PHPUnit) | `vendor/bin/phpunit` | 260 tests, 889 assertions, all pass | 6.3 s |
| Database constraint tests | `psql "$DATABASE_URL" -v ON_ERROR_STOP=1 -q -f tests/db/rejections.sql` | 21 PASS, "All constraint tests passed." | < 1 s |
| End-to-end tests (Playwright) | `npx playwright test` | 9 tests, all pass | 21.7 s |

How it was run:

- `DATABASE_URL` pointed at a local `backroom_test` database, freshly reset with `sql/schema.sql` + `sql/seed.sql` (40 items).
- Playwright used `TEST_DATABASE_URL` (the same local `backroom_test`) and **Chromium** instead of Edge, because Edge is not installed on the Mac. For this baseline the browser was switched with a temporary config outside the repository; `playwright.config.js` itself is unchanged. Switching the config to Chromium is a separate Assignment 3 step.
- The site itself (`php -S localhost:8000 -t public` on a local `backroom` database) served the archive, and `/staff` redirected to the login page.
