import { test, expect } from '@playwright/test';

// Leaving the page while editing a published bit must not auto-save over it (it used to turn the
// bit back into a draft with the unfinished text).
test.describe('Edit leave guard (v4.0.0)', () => {
  test('leaving mid-edit keeps the published bit unchanged', async ({ page }) => {
    const original = `Leave guard bit ${Date.now()}`;
    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    const editor = page.locator('#bitstream-quick-bit-content');
    await editor.click();
    await page.keyboard.type(original);
    await page.locator('.bitstream-composer-submit').click();
    await page.waitForURL(/highlight_bit=/, { timeout: 10000 });

    const card = page.locator('.bit-card', { hasText: original }).first();
    await expect(card).toBeVisible({ timeout: 10000 });
    await card.locator('.bit-edit').click();
    await expect(page.locator('#bitstream-composer-edit-banner')).toBeVisible({ timeout: 10000 });
    await expect(page.locator('.bitstream-composer-submit')).toContainText(/Update Bit/i);

    await editor.click();
    await page.keyboard.press('End');
    await page.keyboard.type(' UNSAVED');

    // The browser asks before leaving; accept and leave.
    let asked = false;
    page.on('dialog', async (dialog) => {
      asked = dialog.type() === 'beforeunload' || asked;
      await dialog.accept();
    });
    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    expect(asked).toBe(true);

    await page.waitForTimeout(1000);
    await page.reload({ waitUntil: 'domcontentloaded' });
    const after = page.locator('.bit-card', { hasText: original }).first();
    await expect(after).toBeVisible({ timeout: 10000 });
    await expect(after).not.toContainText('UNSAVED');

    // Clean up.
    page.removeAllListeners('dialog');
    page.on('dialog', (d) => d.accept());
    await after.locator('.bit-delete').click();
    const confirm = page.locator('.bitstream-composer-delete-confirm-btn');
    if (await confirm.isVisible().catch(() => false)) {
      await confirm.click();
    }
  });

  // A new bit left unsent is kept as a draft (the request is checked and aborted: nothing is saved).
  test('leaving with an unsent new bit sends it as an auto-draft', async ({ page }) => {
    const text = `Leave auto draft ${Date.now()} #autodraft`;
    let sent: string | null = null;
    await page.route(/admin-ajax\.php/, async (route) => {
      const body = route.request().postDataBuffer()?.toString('latin1') || '';
      if (body.includes('is_auto_draft')) {
        sent = body;
        return route.abort();
      }
      return route.continue();
    });
    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    await page.locator('#bitstream-quick-bit-content').click();
    await page.keyboard.type(text);
    await page.goto('/bitstream/?left=1', { waitUntil: 'domcontentloaded' });

    await expect.poll(() => sent, { timeout: 5000 }).not.toBeNull();
    const field = (name: string) => new RegExp(`name="${name}"\\r\\n\\r\\n([^\\r]*)`).exec(sent!)?.[1];
    expect(field('action')).toBe('bitstream_submit_composer');
    expect(field('composer_type')).toBe('bit');
    expect(field('save_as_draft')).toBe('1');
    expect(field('bit_content')).toBe(text);
  });
});
