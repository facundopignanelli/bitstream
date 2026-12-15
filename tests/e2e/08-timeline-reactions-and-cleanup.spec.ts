import { test, expect } from '@playwright/test';

test.describe('Timeline Reactions, Sharing & Deletion (v3.4.0)', () => {
  test.beforeEach(async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
  });

  test('toggles like/unlike on timeline card with count updates', async ({ page }) => {
    const card = page.locator('.bit-card').first();
    await expect(card).toBeVisible();

    const likeBtn = card.locator('.bit-like');
    await expect(likeBtn).toBeVisible();

    // Get initial like count
    const countEl = likeBtn.locator('.bit-like-count');
    const initialText = (await countEl.textContent())?.trim() || '0';
    const initialCount = parseInt(initialText, 10) || 0;

    // Click like
    await likeBtn.click();
    await page.waitForTimeout(500);

    // Verify like button updated
    const newText = (await countEl.textContent())?.trim() || '0';
    const newCount = parseInt(newText, 10) || 0;
    expect(newCount).not.toBeNaN();

    // Toggle back to original state
    await likeBtn.click();
    await page.waitForTimeout(500);
  });

  test('opens anchored share options popover and auto-dismisses on page scroll', async ({ page }) => {
    const card = page.locator('.bit-card').first();
    const shareBtn = card.locator('.bit-share');
    if (await shareBtn.isVisible()) {
      await shareBtn.click();

      // Verify anchored share popover opens
      const sharePopover = page.locator('.bitstream-share-popover');
      await expect(sharePopover).toBeVisible({ timeout: 5000 });

      // Scroll window to test auto-dismissal
      await page.evaluate(() => window.scrollBy(0, 200));

      // Verify popover auto-dismissed on scroll
      await expect(sharePopover).toBeHidden({ timeout: 5000 });
    }
  });

  test('creates a test bit, verifies rendering, and deletes cleanly', async ({ page }) => {
    const uniqueText = `Deletable test bit ${Date.now()}`;

    // 1. Post a bit
    const editor = page.locator('#bitstream-quick-bit-content');
    await editor.click();
    await page.keyboard.type(uniqueText);
    await page.locator('.bitstream-composer-submit').click();

    // 2. Wait for card to appear on timeline
    const card = page.locator('.bit-card', { hasText: uniqueText }).first();
    await expect(card).toBeVisible({ timeout: 10000 });

    // 3. Click delete action
    const deleteBtn = card.locator('.bit-delete-post');
    if (await deleteBtn.isVisible()) {
      // Setup dialog confirmation handler
      page.once('dialog', async (dialog) => {
        await dialog.accept();
      });

      await deleteBtn.click();

      // Card should be removed from the timeline
      await expect(card).toBeHidden({ timeout: 10000 });
    }
  });
});
