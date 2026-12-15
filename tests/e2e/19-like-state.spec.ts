import { test, expect } from '@playwright/test';

// A signed-in user's like is stored on the server, so it shows on any device (it used to live
// only in the browser's localStorage).
test.describe('Like state (v4.0.0)', () => {
  test('a signed-in like survives clearing browser storage', async ({ page }) => {
    const text = `Like state bit ${Date.now()}`;
    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    await page.locator('#bitstream-quick-bit-content').click();
    await page.keyboard.type(text);
    await page.locator('.bitstream-composer-submit').click();
    await page.waitForURL(/highlight_bit=/, { timeout: 10000 });

    const card = () => page.locator('.bit-card', { hasText: text }).first();
    await expect(card()).toBeVisible({ timeout: 10000 });
    const like = card().locator('.bit-like');
    await expect(like).not.toHaveClass(/\bliked\b/);
    await like.click();
    await expect(like).toHaveClass(/\bliked\b/, { timeout: 10000 });
    await expect(like.locator('.bit-like-count')).toHaveText('1');

    // Another device: no localStorage, same account.
    await page.evaluate(() => localStorage.clear());
    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(card().locator('.bit-like')).toHaveClass(/\bliked\b/, { timeout: 10000 });

    // Unlike works from the server state too.
    await card().locator('.bit-like').click();
    await expect(card().locator('.bit-like')).not.toHaveClass(/\bliked\b/, { timeout: 10000 });
    await expect(card().locator('.bit-like .bit-like-count')).toHaveText('0');

    // Clean up.
    page.on('dialog', (d) => d.accept());
    await card().locator('.bit-delete').click();
    const confirm = page.locator('.bitstream-composer-delete-confirm-btn');
    if (await confirm.isVisible().catch(() => false)) {
      await confirm.click();
    }
  });
});
