import { expect, Locator, Page } from '@playwright/test';

/**
 * Deletes a bit from its card (Delete → confirm) and waits for the feed to reload,
 * so test bits do not pile up on the site.
 */
export async function deleteBit(page: Page, card: Locator) {
  // After a save the page has just reloaded: its buttons work once the scripts have run.
  await page.waitForLoadState('load');
  await card.locator('.bit-delete').click();
  const reloaded = page.waitForEvent('load', { timeout: 15000 });
  await page.locator('.bitstream-composer-modal-confirm.is-delete').click();
  await expect(card).toBeHidden({ timeout: 10000 });
  await reloaded;
}

/**
 * Schedules a text bit for 09:15 five days from now (the browser's clock) through the composer. The page
 * reloads with the Scheduled list open. Returns the bit's row in that list and the time picked.
 */
export async function scheduleBit(page: Page, text: string) {
  await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
  const editor = page.locator('#bitstream-quick-bit-content');
  await editor.waitFor({ state: 'visible' });
  await editor.click();
  await page.keyboard.type(text);

  await page.locator('[data-composer-popover-trigger="schedule"]').click();
  const picked = await page.evaluate(() => {
    const d = new Date(Date.now() + 5 * 86400e3);
    const pad = (n: number) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T09:15`;
  });
  await page.locator('#bitstream-popover-schedule-datetime').fill(picked);
  await page.locator('#bitstream-popover-schedule-set').click();
  await page.locator('.bitstream-composer-submit').click();

  const row = scheduledRow(page, text);
  await expect(row).toBeVisible({ timeout: 20000 });
  return { row, picked };
}

function scheduledRow(page: Page, text: string) {
  return page.locator('.bitstream-composer-scheduled-item', { hasText: text });
}

/** Deletes a bit made with scheduleBit() from the Scheduled list, and waits until it is gone. */
export async function deleteScheduledBit(page: Page, text: string) {
  await page.goto('/bitstream/', { waitUntil: 'load' });
  await page.locator('[data-composer-modal-trigger="scheduled-list"]').filter({ visible: true }).first().click();
  const row = scheduledRow(page, text);
  await row.locator('.bitstream-composer-scheduled-delete').click();
  await page.locator('.bitstream-composer-modal-confirm.is-delete').click();
  await expect(row).toBeHidden({ timeout: 10000 });
}
