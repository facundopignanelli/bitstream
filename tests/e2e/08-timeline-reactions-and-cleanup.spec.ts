import { test, expect } from '@playwright/test';
import { deleteBit } from './helpers';

test.describe('Timeline Reactions, Sharing & Deletion (v3.4.0)', () => {
  test.beforeEach(async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
  });

  test('toggles like/unlike on timeline card with count updates', async ({ page }) => {
    const card = page.locator('.bit-card').first();
    await expect(card).toBeVisible();

    const likeBtn = card.locator('.bit-like');
    await expect(likeBtn).toBeVisible();

    const countEl = likeBtn.locator('.bit-like-count');
    const count = async () => parseInt((await countEl.textContent())?.trim() || '0', 10);
    const isLiked = async () => /\bliked\b/.test((await likeBtn.getAttribute('class')) || '');
    const click = async () => {
      const saved = page.waitForResponse((r) => (r.request().postData() || '').includes('bitstream_like'));
      await likeBtn.click();
      expect((await saved).ok()).toBe(true);
    };
    await page.waitForLoadState('load');
    const before = await count();
    const liked = await isLiked();

    await click();
    await expect.poll(count).toBe(before + (liked ? -1 : 1));
    expect(await isLiked()).toBe(!liked);

    // And back, on the server too.
    await click();
    await expect.poll(count).toBe(before);
    expect(await isLiked()).toBe(liked);
    await page.reload({ waitUntil: 'load' });
    await expect.poll(count).toBe(before);
  });

  test('opens anchored share options popover and auto-dismisses on page scroll', async ({ page }) => {
    const card = page.locator('.bit-card').first();
    const shareBtn = card.locator('.bit-share');
    await shareBtn.click();

    // Verify anchored share popover opens
    const sharePopover = page.locator('.bitstream-share-popover');
    await expect(sharePopover).toBeVisible({ timeout: 5000 });

    // Verify popover auto-dismissed on scroll
    await page.evaluate(() => window.scrollBy(0, 200));
    await expect(sharePopover).toBeHidden({ timeout: 5000 });
  });

  test('creates a test bit, verifies rendering, and deletes cleanly', async ({ page }) => {
    const uniqueText = `Deletable test bit ${Date.now()}`;

    // 1. Post a bit
    const editor = page.locator('#bitstream-quick-bit-content');
    await editor.click();
    await page.keyboard.type(uniqueText);
    await page.locator('.bitstream-composer-submit').click();
    await page.waitForURL(/.*highlight_bit=.*/, { timeout: 10000 });

    // 2. Wait for card to appear on timeline
    const card = page.locator('.bit-card', { hasText: uniqueText }).first();
    await expect(card).toBeVisible({ timeout: 10000 });

    // 3. Click delete action
    await deleteBit(page, card);
  });
});
