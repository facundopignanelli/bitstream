import { test, expect } from '@playwright/test';

// Opening a draft from the Drafts list used a second loader that ignored the quoted bit, so
// saving the draft again silently removed its quote.
test.describe('Drafts that quote a bit (v4.0.0)', () => {
  test('opening a quoting draft from the Drafts list keeps its quote', async ({ page }) => {
    const stamp = Date.now();
    const original = `Quoted original ${stamp}`;
    const draftText = `Quoting draft ${stamp}`;
    page.on('dialog', (d) => d.accept());

    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    const editor = page.locator('#bitstream-quick-bit-content');
    await editor.click();
    await page.keyboard.type(original);
    await page.locator('.bitstream-composer-submit').click();
    await page.waitForURL(/highlight_bit=/, { timeout: 10000 });

    const card = page.locator('.bit-card', { hasText: original }).first();
    await expect(card).toBeVisible({ timeout: 10000 });
    await card.locator('.bit-quote').click();
    await expect(page.locator('.bitstream-composer-preview-quote')).toBeVisible({ timeout: 10000 });

    await editor.click();
    await page.keyboard.type(draftText);
    // Saving a draft reloads the page with the Drafts list open.
    await page.locator('.bitstream-composer-save-draft-action').first().click();
    await page.waitForURL(/show_drafts=1/, { timeout: 10000 });
    const drafts = page.locator('.bitstream-composer-modal-drafts');
    await expect(drafts).toBeVisible();
    const item = drafts.locator('.bitstream-composer-draft-item', { hasText: draftText }).first();
    await expect(item).toBeVisible({ timeout: 10000 });
    await item.locator('.bitstream-composer-draft-load').click();

    await expect(page.locator('.bitstream-composer-preview-quote')).toBeVisible({ timeout: 10000 });
    await expect(page.locator('.bitstream-composer-preview-quote-card')).toContainText(original);
    const quoteId = await page.locator('#bitstream-composer-quote-post-id').inputValue();
    expect(parseInt(quoteId, 10)).toBeGreaterThan(0);

    // Clean up: the draft, then the quoted bit.
    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    await page.locator('[data-composer-modal-trigger="drafts"]').first().click();
    const draftItem = page.locator('.bitstream-composer-modal-drafts .bitstream-composer-draft-item', { hasText: draftText }).first();
    await draftItem.locator('.bitstream-composer-draft-delete').click();
    const confirmDraft = page.locator('.bitstream-composer-delete-confirm-btn');
    if (await confirmDraft.isVisible().catch(() => false)) {
      await confirmDraft.click();
    }
    await expect(draftItem).toBeHidden({ timeout: 10000 });

    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    const originalCard = page.locator('.bit-card', { hasText: original }).first();
    await originalCard.locator('.bit-delete').click();
    const confirm = page.locator('.bitstream-composer-delete-confirm-btn');
    if (await confirm.isVisible().catch(() => false)) {
      await confirm.click();
    }
  });
});
