// Assignment 3: repairs by Orderly Atelier, against the fake atelier (tests/support/FakeOrderly.php).
// Flow 6: send an item (R3), see it on the Atelier tab (R4), approve extra work (R5),
// receive it back (R6). Flow 7: a sleeping atelier wakes up. Flow 8: cancelled, and the check (R7).

const { test, expect, logInAsStaff, sql, atelier } = require('./helpers');

/** The first seed item in the archive: { id, title, shelf }. */
function archiveItem() {
  const [id, title, shelf] = sql("SELECT id || '|' || title || '|' || shelf_code FROM items WHERE status = 'in_archive' ORDER BY id LIMIT 1").split('|');
  return { id, title, shelf };
}

test('send to atelier, approve extra work, receive it back', async ({ page }) => {
  const item = archiveItem();
  await logInAsStaff(page);

  // R3: from the item page (staff see the link) to the form.
  await page.goto(`/item.php?id=${item.id}`);
  await page.getByRole('link', { name: 'Send to atelier' }).click();
  await expect(page.getByRole('heading', { name: 'Send to atelier' })).toBeVisible();
  await expect(page.locator('[data-estimate]')).toHaveText('Assessment + quote to follow.');
  await page.getByLabel(/Replace zip/).check();
  await expect(page.locator('[data-estimate]')).toContainText('Estimate €18.00 excl. VAT · margin');
  await page.getByLabel('What is wrong?').fill('Zip broken at the bottom');
  await page.getByRole('button', { name: 'Send to atelier' }).click();

  // R4: on the Atelier tab, waiting.
  await expect(page).toHaveURL(/\/staff\/atelier\.php$/);
  await expect(page.locator('#staff-flash')).toContainText(`${item.title} is on its way to the atelier (WO-2001). Take it from shelf ${item.shelf}.`);
  const card = page.locator('article.repair-card', { hasText: item.title });
  await expect(card).toContainText('Waiting at the atelier');
  expect(sql(`SELECT status FROM items WHERE id = ${item.id}`)).toBe('in_repair');

  // R5: the tailor asks for extra work; the tab shows it by itself within 15 seconds.
  await atelier('orders/WO-2001', {
    status: 'in_progress',
    approval: { id: '7', description: 'Replace lining', qty: '1', unit: 'piece', cents: 1500, note: 'Torn inside' },
  });
  await expect(card).toContainText('Being repaired', { timeout: 20_000 });
  await expect(card).toContainText('Replace lining €15.00 → margin from');
  await card.getByRole('button', { name: 'Approve: Replace lining' }).click();
  await expect(page.locator('#staff-flash')).toHaveText(`Approved the extra work on ${item.title}. The atelier knows.`);

  // R6: invoiced -> receive it back; the repair cost is stored once.
  await atelier('orders/WO-2001', { status: 'invoiced', invoice_cents: 3300 });
  await page.reload();
  await expect(card).toContainText('Ready to collect');
  await expect(card).toContainText('Repair cost €33.00 excl. VAT');
  await card.getByRole('button', { name: `Receive from atelier: ${item.title}` }).click();
  await expect(page.locator('#staff-flash')).toHaveText(
    `${item.title} is back in the archive. Put it on shelf ${item.shelf}. Repair cost €33.00 excl. VAT.`);
  await expect(page.locator('article.repair-card')).toHaveCount(0);
  expect(sql(`SELECT status FROM items WHERE id = ${item.id}`)).toBe('in_archive');
  expect(sql("SELECT repair_cost FROM repair_orders WHERE orderly_number = 'WO-2001'")).toBe('33.00');
});

test('a sleeping atelier wakes up, then the form appears', async ({ page }) => {
  const item = archiveItem();
  await logInAsStaff(page);
  await atelier('sleep', { seconds: 8 });

  await page.goto(`/staff/atelier_send.php?item=${item.id}`);
  await expect(page.getByText('The atelier is waking up (up to a minute).')).toBeVisible();
  // atelier-send.js asks every 5 seconds and reloads once it is awake.
  await expect(page.getByLabel(/Replace zip/)).toBeVisible({ timeout: 30_000 });
  expect(sql(`SELECT status FROM items WHERE id = ${item.id}`)).toBe('in_archive');
});

test('a cancelled order goes back to the archive; the check shows differences', async ({ page }) => {
  const item = archiveItem();
  await logInAsStaff(page);
  await page.goto(`/staff/atelier_send.php?item=${item.id}`);
  await page.getByLabel('What is wrong?').fill('Strange stain');
  await page.getByRole('button', { name: 'Send to atelier' }).click();
  await expect(page.locator('#staff-flash')).toContainText('(WO-2001)');

  await atelier('orders/WO-2001', { status: 'cancelled', cancel_reason: 'The fabric is too thin to repair.' });
  await page.getByRole('button', { name: 'Check with atelier' }).click();
  await expect(page.getByRole('region', { name: 'Check with atelier' }))
    .toContainText(`${item.title}: the atelier cancelled WO-2001. Put it back in the archive.`);

  const card = page.locator('article.repair-card', { hasText: item.title });
  await expect(card).toContainText('Cancelled by the atelier');
  await expect(card).toContainText('Reason: The fabric is too thin to repair.');
  await card.getByRole('button', { name: `Back to archive: ${item.title}` }).click();
  await expect(page.locator('#staff-flash')).toHaveText(`${item.title} is back in the archive. Put it on shelf ${item.shelf}.`);
  expect(sql(`SELECT repair_cost FROM repair_orders WHERE orderly_number = 'WO-2001'`)).toBe('0.00');

  await page.getByRole('button', { name: 'Check with atelier' }).click();
  await expect(page.getByRole('region', { name: 'Check with atelier' })).toContainText('Everything matches');
});

test('when the atelier is unreachable, nothing is half saved', async ({ page }) => {
  const item = archiveItem();
  await logInAsStaff(page);
  await page.goto(`/staff/atelier_send.php?item=${item.id}`);
  await page.getByLabel('What is wrong?').fill('Torn seam');
  await atelier('sleep', { seconds: 60 });            // it falls asleep while the form is open
  await page.getByRole('button', { name: 'Send to atelier' }).click();

  await expect(page.getByRole('alert')).toContainText('The atelier cannot be reached right now. Nothing was changed.');
  expect(sql(`SELECT status FROM items WHERE id = ${item.id}`)).toBe('in_archive');
  expect(sql(`SELECT count(*) FROM repair_orders WHERE item_id = ${item.id}`)).toBe('0');
});
