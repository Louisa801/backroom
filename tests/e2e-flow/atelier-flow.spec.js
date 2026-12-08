// Assignment 3 step 6.3: one repair, start to finish, through the screens of BOTH real apps.
// Backroom sends an item (R3); the atelier's front desk assigns a tailor; the tailor starts,
// asks approval for extra work; Backroom approves (R5); the tailor finishes; the front desk
// invoices; Backroom receives the item back with the real repair cost (R6).
// Second test: the atelier is down. Backroom keeps working and shows the last known status.
// Step 7.1: a lost answer (time-out) gives one order; cancelled, unknown and vanished orders.

const base = require('@playwright/test');
const { expect } = base;
const { resetDatabase, sql, logIn } = require('../e2e/helpers');
const flow = require('./flow-helpers');

const ORDERLY = `http://127.0.0.1:${flow.ORDERLY_PORT}`;
const DOWN = `http://127.0.0.1:${flow.BACKROOM_DOWN_PORT}`;

const test = base.test.extend({
  freshDatabases: [async ({}, use) => {
    resetDatabase();
    flow.resetOrderly();
    await use();
  }, { auto: true }],
});

function archiveItem() {
  const [id, title, shelf] = sql("SELECT id || '|' || title || '|' || shelf_code FROM items WHERE status = 'in_archive' ORDER BY id LIMIT 1").split('|');
  return { id, title, shelf };
}

/** A page of Orderly Atelier, logged in as this demo user (own browser context = own session). */
async function orderlyAs(browser, username) {
  const context = await browser.newContext({ baseURL: ORDERLY });
  const page = await context.newPage();
  await page.goto('/login');
  await page.getByLabel('Username').fill(username);
  await page.getByLabel('Password').fill('orderly');
  await page.getByRole('button', { name: 'Log in' }).click();
  await expect(page).not.toHaveURL(/\/login/);
  return page;
}

/** Send the item to the atelier from Backroom, with one task (its label); returns the order number. */
async function sendFromBackroom(page, item, task, { open = true } = {}) {
  if (open) await page.goto(`/staff/atelier_send.php?item=${item.id}`);
  await page.getByRole('checkbox', { name: task }).check();
  await page.getByLabel('What is wrong?').fill('Zip broken at the bottom');
  await page.getByRole('button', { name: 'Send to atelier' }).click();
  await expect(page).toHaveURL(/\/staff\/atelier\.php$/);
  await expect(page.locator('#staff-flash')).toContainText(`${item.title} is on its way to the atelier`);
  return sql(`SELECT orderly_number FROM repair_orders WHERE item_id = ${item.id}`);
}

async function logInBackroom(page) {
  await page.goto('/staff/login.php');
  await logIn(page);
  await expect(page).toHaveURL(/\/staff\/$/);
}

test('the demo: one repair through both apps, send, approve extra work, invoice, receive', async ({ page, browser }) => {
  // The demo item (plan, chapter 10): the wool overshirt, 74 days in the archive.
  const [id, shelf] = sql("SELECT id || '|' || shelf_code FROM items WHERE title = 'Wool overshirt, 90s'").split('|');
  const item = { id, title: 'Wool overshirt, 90s', shelf };
  await logInBackroom(page);

  // Backroom: the manager's dashboard lists it among the slow movers, with a Send to atelier link.
  await page.goto('/manager/');
  await expect(page.locator('.slow-table tr', { hasText: item.title })).toContainText('74');
  await page.getByRole('link', { name: `Send to atelier: ${item.title}` }).click();
  await expect(page.getByRole('heading', { name: 'Send to atelier' })).toBeVisible();

  // Backroom (R3): the task list comes from the real atelier's price list.
  const number = await sendFromBackroom(page, item, /^Replace zip · €12.00/, { open: false });
  expect(number).toMatch(/^WO-\d+$/);
  expect(sql(`SELECT status FROM items WHERE id = ${item.id}`)).toBe('in_repair');
  const orderId = flow.orderlySql(`SELECT id FROM work_orders WHERE number = '${number}'`);
  expect(flow.orderlySql(`SELECT c.name FROM work_orders w JOIN vehicles v ON v.id = w.vehicle_id JOIN customers c ON c.id = v.customer_id WHERE w.id = ${orderId}`)).toBe('Backroom');

  // Orderly, front desk: the order shows Backroom's item; receive it and assign tailor Jan.
  const desk = await orderlyAs(browser, 'emma');
  await desk.goto(`/orders/${orderId}`);
  await expect(desk.getByText(item.title).first()).toBeVisible();
  await desk.getByRole('button', { name: 'Item received' }).click();
  await desk.getByLabel('Tailor').selectOption({ label: 'Jan' });
  await desk.getByRole('button', { name: 'Assign' }).click();
  await expect(desk.getByText('Not here yet')).toHaveCount(0);

  // Orderly, tailor: start, do the zip, ask approval for a new lining.
  const tailor = await orderlyAs(browser, 'jan');
  await tailor.goto(`/queue/${orderId}`);
  await tailor.getByRole('button', { name: 'Start job' }).click();
  await tailor.locator('form.work-line', { hasText: 'Replace zip' }).getByRole('checkbox').check();
  await expect(tailor.locator('form.work-line', { hasText: 'Replace zip' }).getByRole('checkbox')).toBeChecked();
  await tailor.getByText("Ask the customer's approval").click();
  const ask = tailor.locator('details#approvals');
  await ask.getByRole('textbox', { name: 'Search a task' }).fill('lining');
  await ask.getByRole('option', { name: /^Replace lining/ }).click();
  await ask.getByLabel('Note for front desk').fill('Lining torn inside');
  await ask.getByRole('button', { name: 'Ask approval' }).click();
  await expect(tailor.getByRole('button', { name: 'Finish job' })).toBeDisabled();

  // Backroom (R5): the question arrives on the Atelier tab; approve it.
  await page.goto('/staff/atelier.php');
  const card = page.locator('article.repair-card', { hasText: item.title });
  await expect(card).toContainText('Being repaired');
  await card.getByRole('button', { name: 'Approve: Replace lining' }).click();
  await expect(page.locator('#staff-flash')).toHaveText(`Approved the extra work on ${item.title}. The atelier knows.`);

  // Orderly, tailor: the lining is now a task; do it and finish.
  await tailor.reload();
  const lining = tailor.locator('form.work-line', { hasText: 'Replace lining' });
  await lining.getByRole('checkbox').check();
  await expect(lining.getByRole('checkbox')).toBeChecked();
  await tailor.getByRole('button', { name: 'Finish job' }).click();

  // Orderly, front desk: invoice it.
  await desk.goto(`/orders/${orderId}`);
  await desk.getByRole('button', { name: 'Convert to invoice' }).click();
  expect(flow.orderlySql(`SELECT status FROM work_orders WHERE id = ${orderId}`)).toBe('invoiced');

  // Backroom (R6): ready to collect, with the invoice total; take it back.
  await page.reload();
  await expect(card).toContainText('Ready to collect');
  await expect(card).toContainText('Repair cost €57.00 excl. VAT');
  await card.getByRole('button', { name: `Receive from atelier: ${item.title}` }).click();
  await expect(page.locator('#staff-flash')).toHaveText(
    `${item.title} is back in the archive. Put it on shelf ${item.shelf}. Repair cost €57.00 excl. VAT.`);
  expect(sql(`SELECT status FROM items WHERE id = ${item.id}`)).toBe('in_archive');
  expect(sql(`SELECT repair_cost FROM repair_orders WHERE orderly_number = '${number}'`)).toBe('57.00');
  // ... and the atelier knows it was collected.
  expect(flow.orderlySql(`SELECT picked_up_at IS NOT NULL FROM work_orders WHERE id = ${orderId}`)).toBe('t');
});

test('the atelier is down: Backroom keeps working with the last known status', async ({ page }) => {
  const item = archiveItem();
  await logInBackroom(page);
  const number = await sendFromBackroom(page, item, /^Replace zip · €12.00/);

  // The same Backroom, but its atelier does not answer. Cookies do not depend on the port,
  // so the staff member is still logged in there.
  await page.goto(`${DOWN}/staff/atelier.php`);
  await expect(page.locator('.atelier-board .notice--error')).toBeVisible();
  const card = page.locator('article.repair-card', { hasText: item.title });
  await expect(card).toContainText('Last known status');

  // Sending another item waits for the atelier; nothing changes in either database.
  const other = sql(`SELECT id FROM items WHERE status = 'in_archive' ORDER BY id LIMIT 1`);
  await page.goto(`${DOWN}/staff/atelier_send.php?item=${other}`);
  await expect(page.getByText('The atelier is waking up (up to a minute).')).toBeVisible();
  expect(sql(`SELECT status FROM items WHERE id = ${other}`)).toBe('in_archive');
  expect(flow.orderlySql('SELECT count(*) FROM work_orders w JOIN external_items e ON e.vehicle_id = w.vehicle_id')).toBe('1');
  expect(number).toMatch(/^WO-\d+$/);

  // The rest of Backroom works as usual.
  await page.goto(`${DOWN}/staff/`);
  await expect(page).toHaveURL(/\/staff\/$/);
});

// ---------------- step 7.1: inconsistent data, end to end ----------------

/** Two archive items that were never in a fitting room (so the test may delete one). */
function quietItems() {
  return sql(`SELECT id || '|' || title || '|' || shelf_code FROM items i WHERE status = 'in_archive'
              AND NOT EXISTS (SELECT 1 FROM request_items r WHERE r.item_id = i.id) ORDER BY id LIMIT 3`)
    .split('\n').map((row) => { const [id, title, shelf] = row.split('|'); return { id, title, shelf }; });
}

/** POST /repair-orders straight to the atelier, as Backroom's client does. */
async function postRepairOrder(item) {
  const response = await fetch(`${ORDERLY}/api/v1/repair-orders`, {
    method: 'POST',
    headers: { Authorization: `Bearer ${flow.BACKROOM_KEY}`, 'Content-Type': 'application/json' },
    body: JSON.stringify({ item_id: item.id, title: item.title, size: 'M', task_ids: [], defect_note: 'Torn seam' }),
  });
  return { status: response.status, body: await response.json() };
}

test('a time-out after the atelier saved the order: sending again gives one order', async ({ page }) => {
  const [item] = quietItems();
  // Backroom's first try reached the atelier, but the answer was lost (time-out): the atelier
  // has the order, Backroom does not. The client's retry sends the same request again.
  const first = await postRepairOrder(item);
  const retry = await postRepairOrder(item);
  expect([first.status, retry.status]).toEqual([201, 200]);
  expect(retry.body.number).toBe(first.body.number);
  expect(sql(`SELECT count(*) FROM repair_orders WHERE item_id = ${item.id}`)).toBe('0');

  // The staff member tries again from the screen: Backroom records the order the atelier already has.
  await logInBackroom(page);
  await page.goto(`/staff/atelier_send.php?item=${item.id}`);
  await page.getByLabel('What is wrong?').fill('Torn seam');
  await page.getByRole('button', { name: 'Send to atelier' }).click();
  await expect(page.locator('#staff-flash')).toContainText(`(${first.body.number})`);
  expect(sql(`SELECT orderly_number FROM repair_orders WHERE item_id = ${item.id}`)).toBe(first.body.number);
  expect(flow.orderlySql(`SELECT count(*) FROM work_orders w JOIN external_items e ON e.vehicle_id = w.vehicle_id
                          WHERE e.external_id = '${item.id}'`)).toBe('1');
});

test('inconsistent data: cancelled, unknown and vanished orders, and the check shows each difference', async ({ page, browser }) => {
  const [a, b, c] = quietItems();
  await logInBackroom(page);
  const numberA = await sendFromBackroom(page, a, /^Replace zip · €12.00/);
  const numberB = await sendFromBackroom(page, b, /^Replace zip · €12.00/);
  const idA = flow.orderlySql(`SELECT id FROM work_orders WHERE number = '${numberA}'`);
  const idB = flow.orderlySql(`SELECT id FROM work_orders WHERE number = '${numberB}'`);

  // The atelier cancels A (front desk, with a reason).
  const desk = await orderlyAs(browser, 'emma');
  await desk.goto(`/orders/${idA}/cancel`);
  await desk.getByLabel('Reason').fill('The fabric is too thin to repair.');
  await desk.getByRole('button', { name: 'Cancel work order' }).click();
  expect(flow.orderlySql(`SELECT status FROM work_orders WHERE id = ${idA}`)).toBe('cancelled');

  // Backroom's data is pulled out of step on purpose: B disappears from Backroom altogether,
  // and C is "in repair" without an order.
  sql(`DELETE FROM repair_orders WHERE item_id = ${b.id}; DELETE FROM items WHERE id = ${b.id}`);
  sql(`UPDATE items SET status = 'in_repair' WHERE id = ${c.id}`);

  // Backroom: "Check with atelier" names every difference.
  await page.goto('/staff/atelier.php');
  await page.getByRole('button', { name: 'Check with atelier' }).click();
  const check = page.getByRole('region', { name: 'Check with atelier' });
  await expect(check).toContainText(`${a.title}: the atelier cancelled ${numberA}. Put it back in the archive.`);
  await expect(check).toContainText(`${numberB} (${b.id}) is open at the atelier, but Backroom has no record of it.`);
  await expect(check).toContainText(`${c.title} is in repair in Backroom, but has no repair order.`);

  // The cancelled item goes back to the archive, at no cost.
  const card = page.locator('article.repair-card', { hasText: a.title });
  await expect(card).toContainText('Cancelled by the atelier');
  await expect(card).toContainText('Reason: The fabric is too thin to repair.');
  await card.getByRole('button', { name: `Back to archive: ${a.title}` }).click();
  await expect(page.locator('#staff-flash')).toHaveText(`${a.title} is back in the archive. Put it on shelf ${a.shelf}.`);
  expect(sql(`SELECT repair_cost FROM repair_orders WHERE orderly_number = '${numberA}'`)).toBe('0.00');

  // Orderly: Backroom no longer knows item B, so the order shows the copy made when it arrived.
  await desk.goto(`/orders/${idB}`);
  await expect(desk.getByText('Details from Backroom unavailable (showing the copy from')).toBeVisible();
  await expect(desk.getByText(b.title).first()).toBeVisible();
});
