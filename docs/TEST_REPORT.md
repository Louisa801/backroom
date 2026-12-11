# Test report

## Summary (after phase 7, 2026-12-08)

| Suite | Baseline (A2) | Now |
|---|---|---|
| PHPUnit (`vendor/bin/phpunit`) | 260 tests | **460 tests**, all pass |
| Database rules (`tests/db/rejections.sql`) | 21 PASS | **36 PASS** |
| Migration check (`tests/db/check_migration.sh`) | – | PASS: an A2 database, migrated twice, equals `sql/schema.sql` |
| Playwright, Backroom with the fake atelier (`npx playwright test`) | 9 tests | **13 tests**, all pass |
| Playwright, both real apps (`npx playwright test -c playwright.flow.config.js`) | – | **4 tests**, all pass |
| Deliberately broken lines noticed (phase 7.2) | – | 4 of 4 on this side (the other 4 are the atelier's rules) |
| `composer audit` | – | no advisories |

No tests were removed. Line coverage is not measured here: no coverage driver (Xdebug or PCOV) is
installed, and adding one was not part of the plan.

Per risk of the assignment:

| Risk | How it is tested | Where |
|---|---|---|
| The apps disagree on the API | The shared contract (1.1.0, same sha256 as the atelier's copy); Backroom's answers and requests validated against its schemas; the fake atelier keeps the contract too | `ContractTest`; both apps together |
| Someone without the key reads items | Only the sha256 of the atelier's key is configured; 6 wrong forms of the header; no key configured means everything 401 | `ApiItemsTest`; break 3 |
| The same item sent twice | A double click or a retry returns the same order; across both apps, a lost answer then sending again gives one order | `RepairDeskSendTest`; phase 7.1; break 1 |
| The atelier slow, asleep or down | 3 s budget, retries only when useful, breaker in the database, waking screen; over real HTTP against the fake; with the real atelier switched off | `AtelierClientTest`, `AtelierFaultTest`, two-app test 2; breaks 4 and 5 |
| Half-saved data | The atelier first, then one transaction; refusals change nothing | `RepairDeskSendTest`, `atelier.spec.js` |
| Data out of step | Cancelled, unknown, vanished, in repair without an order: each named by "Check with atelier" | `AtelierTabTest`; phase 7.1 |
| Wrong margin | Repair cost in the gross margin, "Repaired items sold", label | `DashboardTest`, `RepairedLabelTest` |
| Bad data in the database | 15 new database rules, each with a rejection test | `tests/db/rejections.sql` 22-36 |

Not yet measured: Apache's rewrite rule in Docker, the live smoke test and cold start (phase 8), and
Louisa's hand checks (`tests/MANUAL_CHECKLIST.md`) and the hand test round R02 (phase 9).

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

## Phase 5: Backroom side of Assignment 3 (2026-12-08)

Measured on branch `assignment-3` on a Mac (PHP 8.3.37, PostgreSQL 17, Node 26, Chromium), with `DATABASE_URL` on a local `backroom_a3` and `TEST_DATABASE_URL` on a local `backroom_a3_test` (both freshly reset).

| Suite | Command | Result |
|---|---|---|
| Unit, database and HTTP tests (PHPUnit) | `vendor/bin/phpunit` | 456 tests, all pass (baseline 260) |
| Database constraint tests | `psql "$DATABASE_URL" -v ON_ERROR_STOP=1 -q -f tests/db/rejections.sql` | 36 PASS (baseline 21) |
| Migration check | `bash tests/db/check_migration.sh` | PASS: an Assignment 2 database (40 items), migrated twice, equals `sql/schema.sql` |
| End-to-end tests (Playwright) | `npx playwright test` | 13 tests, all pass (baseline 9) |

What the new tests cover:

| Test file | What |
|---|---|
| `ApiV1Test`, `ApiRouterTest` | The API's front controller (health, 404/405/500 as Problem Details, request id) and the router over real HTTP: no redirect, old files still work, no CORS. |
| `ApiItemsTest` | R1: exactly the contract's fields, never a price or shelf code, every status, absolute photo URL, the key (6 wrong forms, 401 before 404, two active keys), the key never logged, settings from the environment. |
| `RepairsTest` | R2: send from the archive or a fitting room (counts as returned, the request closes), same order twice, refusals per status, receive once, the status copy. |
| `AtelierClientTest`, `AtelierFormatTest`, `AtelierTransportTest` | The client with a scripted transport: retries only after a time-out, 503 or 429; the breaker (3 failures, 30 s, one trial call, only one page gets it); the price-list cache; answers checked against the contract; money in cents without floats. The real curl transport over HTTP: 3 s time-out, no redirect, 256 KB limit, no proxy, only http(s). |
| `RepairDeskSendTest`, `AtelierTabTest` | R3-R7: the atelier first, then the database; nothing half saved; refusals as clear messages; margins with and without extra work; take back invoiced and cancelled orders; every difference in the check. |
| `RepairedLabelTest`, `DashboardTest` | R8: repair costs in the gross margin, "Repaired items sold", the label on the card and item page. |
| `ContractTest` | The contract file is version 1.1.0 with the agreed hash; Backroom's answers and requests match its schemas (opis/json-schema); the contract's own examples are understood; the fake atelier keeps the contract. |
| `AtelierFaultTest` | Over real HTTP against the fake atelier: asleep (breaker opens after 3 calls, health closes it), too slow (gives up after 3 x 3 s), a wrong key. |
| `atelier.spec.js` | 4 end-to-end flows in the browser against the fake atelier (see README). |

Not tested here: Apache's rewrite rule in Docker (no Docker on this Mac; checked on Render after deploying), and the real Orderly Atelier (see phase 6 below).

One unrelated PHPUnit run failed once during this phase and passed in the 14 runs after it; the failing test was not captured. Watch for it.

## Phase 6: both real apps together (2026-12-08)

`npx playwright test -c playwright.flow.config.js` (README, "Both apps together") starts the real Orderly Atelier (flask, its own `orderly_atelier_flow_test` database, `--history none`) and Backroom twice (php -S, 4 workers): once connected to the atelier, once to a port where nothing listens. Made-up test keys connect the two; only their sha256 is stored, as in production.

| Test | What it shows | Result |
|---|---|---|
| the demo: one repair through both apps | The manager's dashboard lists the wool overshirt (74 days) among the slow movers -> Send to atelier; Backroom sends (task list from the real price list) -> front desk receives the item and assigns Jan -> Jan starts, ticks "Replace zip", asks approval for "Replace lining" -> Backroom approves on the Atelier tab -> Jan ticks it and finishes -> front desk converts to invoice -> Backroom sees "Ready to collect, repair cost EUR 57.00" and receives the item; the atelier marks it collected. | pass |
| the atelier is down | Backroom shows the error notice and the last known status; sending waits ("waking up"); nothing changes in either database; the rest of the staff screen works. | pass |

2 tests, all pass, in about 7 seconds (run three times in a row). The traces of a passing run are kept outside the repo, with the assignment files (`bewijs/`), as evidence; open one with `npx playwright show-trace <file>`.

Demo data (step 6.2): `sql/seed.sql` now has a 41st item, "Wool overshirt, 90s" (buy-in 9, 74 days ago, cash EUR 14.00), the slow mover of the demo script. Every suite was run again after the change: PHPUnit 460 pass, 36 DB rules pass, migration check PASS, Playwright 13 pass.

## Phase 7.1: inconsistent data, end to end (2026-12-08)

Two more tests in `tests/e2e-flow/atelier-flow.spec.js`, against both real apps:

| Situation | What the test does | What it shows |
|---|---|---|
| Time-out after the atelier saved the order | POST /repair-orders straight to the atelier twice (Backroom's lost first try and its retry), then the staff member sends the item again from the screen | 201 then 200 with the same number; Backroom records that number; the atelier has exactly one order for the item |
| Order cancelled in the atelier | The front desk cancels with a reason | Backroom shows "Cancelled by the atelier", the reason, and "Back to archive" (repair cost 0.00) |
| Item vanished in Backroom | The item and its repair order are deleted from Backroom's test database | The atelier's order page shows its own copy with "Details from Backroom unavailable"; Backroom's check names the order it has no record of |
| Data pulled out of step on purpose | One more item set to in_repair without an order | "Check with atelier" names each difference: cancelled, unknown at Backroom, in repair without an order |

The unit and integration tests for the same cases stay where they were (Backroom: `AtelierTabTest`, `RepairDeskSendTest`; Orderly Atelier: `test_create_repair_order.py`, `test_partner_item_screens.py`). Result: 4 tests in the two-app run, all pass, three runs in a row (about 12 seconds each).

## Phase 7.2: do the tests notice broken code? (2026-12-08)

The step plan's deliberate breaks that exist on Backroom's side. Each time one line was changed,
`vendor/bin/phpunit` ran, the failing tests were noted, and the file was put back with
`git checkout -- <file>` (by a script; never committed; the working tree was clean afterwards).
Without a break: 460 tests pass.

| # | Break | Line changed | Tests that fail | Which |
|---|-------|--------------|-----------------|-------|
| 1 | idempotency off (double click, retry) | `src/RepairDesk.php`: `if ($item['open_order'] !== null)` → `if (false)` | 1 | RepairDeskSendTest::testSendingAgainGivesTheSameOrder |
| 3 | key check always true | `src/ApiV1.php`: `hasValidKey` ends in `return true;` | 3 | ApiItemsTest::testWithoutAConfiguredKeyEverythingIs401, testWithoutTheRightKeyIs401 (2 cases) |
| 4 | time-out removed | `src/AtelierTransport.php`: `CURLOPT_TIMEOUT_MS => 0` (no limit) | 2 | AtelierTransportTest::testAnAnswerAfterThreeSecondsIsATimeout, AtelierFaultTest::testATooSlowAtelierGivesUpAfterThreeTries |
| 5 | breaker threshold 1000 | `src/AtelierClient.php`: `FAILURES_TO_OPEN = 1000` | 4 | AtelierClientTest (3 breaker tests), AtelierFaultTest::testASleepingAtelierOpensTheBreakerAfterThreeCalls |

Breaks 2 (BOLA), 6 (409 on another decision), 7 (collection without an invoice) and 8 (photo host)
are rules of the atelier; they are in Orderly Atelier's TEST_REPORT.md. There, break 7 went
unnoticed at first and got a sharper test.
