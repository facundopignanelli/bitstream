import { expect, Locator, Page } from '@playwright/test';

/**
 * Deletes a bit from its card (Delete → confirm) and waits for the feed to reload,
 * so test bits do not pile up on the site.
 */
export async function deleteBit(page: Page, card: Locator) {
  await card.locator('.bit-delete').click();
  const reloaded = page.waitForEvent('load', { timeout: 15000 });
  await page.locator('.bitstream-composer-modal-confirm.is-delete').click();
  await expect(card).toBeHidden({ timeout: 10000 });
  await reloaded;
}
