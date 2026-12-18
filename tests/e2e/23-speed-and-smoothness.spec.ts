import { test, expect } from '@playwright/test';
import { deleteBit } from './helpers';

// Speed and smoothness (v4.0.0): visitors only download the reading parts, infinite scroll never
// repeats a bit, and a page whose nonces have expired recovers by itself.

test.describe('Visitors (logged out)', () => {
  test.use({ storageState: { cookies: [], origins: [] } });

  test('the feed loads without the composer or settings files', async ({ page }) => {
    const errors: string[] = [];
    page.on('pageerror', (e) => errors.push(e.message));
    const files: string[] = [];
    page.on('request', (r) => { if (r.url().includes('/plugins/bitstream/assets/')) files.push(new URL(r.url()).pathname); });

    await page.goto('/bitstream/', { waitUntil: 'load' });
    await expect(page.locator('.bitstream-feed > .bit-card').first()).toBeVisible();

    // (cropper.css stays: it also styles feed cards.)
    const writerFiles = files.filter((f) => /composer|bitstream-cropper\.js|uploader|bitstream-editor|settings|rebit-mappings|emoji-picker|moods\.css/.test(f));
    expect(writerFiles).toEqual([]);
    expect(files.some((f) => /bitstream-timeline\.js|bitstream-reader\.min\.js/.test(f))).toBe(true);
    // The timeline still works: the share popover opens.
    await page.locator('.bitstream-feed > .bit-card .bit-share').first().click();
    await expect(page.locator('.bitstream-share-popover')).toBeVisible();
    expect(errors).toEqual([]);
  });

  test('infinite scroll loads ahead and never shows a bit twice', async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'load' });
    const feed = page.locator('.bitstream-feed');
    const trigger = page.locator('.bitstream-scroll-trigger');
    test.skip(await trigger.count() === 0, 'needs a feed with infinite scroll and more than one page');

    const first = await feed.locator(':scope > .bit-card').count();
    for (let i = 0; i < 4; i++) {
      await page.mouse.wheel(0, 2500);
      await page.waitForTimeout(600);
    }
    await expect.poll(() => feed.locator(':scope > .bit-card').count()).toBeGreaterThan(first);
    const ids = await feed.locator(':scope > .bit-card').evaluateAll((cards) => cards.map((c) => c.id));
    expect(new Set(ids).size).toBe(ids.length);

    // Cards added by infinite scroll open their comments too (one listener for every card).
    const loaded = feed.locator(':scope > .bit-card').nth(first).locator('.bit-comment-toggle');
    test.skip(await loaded.count() === 0, 'the loaded card has no comments button');
    await loaded.click();
    await expect(feed.locator(':scope > .bit-card').nth(first).locator('.bit-comments')).toHaveClass(/\bopen\b/);
    await loaded.click();
    await expect(feed.locator(':scope > .bit-card').nth(first).locator('.bit-comments')).not.toHaveClass(/\bopen\b/);
  });
});

test.describe('Emoji picker (logged in)', () => {
  test('search lists matches and a picked emoji shows in Recent', async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    await page.evaluate(() => localStorage.removeItem('bitstream_recent_emoji'));
    const trigger = page.locator('.bs-insert-emoji-btn').filter({ visible: true }).first();
    await trigger.click();
    const picker = page.locator('.bs-emoji-picker').filter({ visible: true }).first();
    await expect(picker.locator('.bs-emoji-grid:not([hidden]) .bs-emoji-btn').first()).toBeVisible({ timeout: 10_000 });

    await picker.locator('.bs-emoji-picker-search').fill('pizza');
    const match = picker.locator('.bs-emoji-grid:not([hidden]) .bs-emoji-btn[data-unified="1F355"]');
    await expect(match).toBeVisible();
    await match.click();
    await expect(picker).toBeHidden();

    await trigger.click();
    // With a recent emoji the picker opens on Recent, holding just that one.
    await expect(picker.locator('.bs-emoji-tab[data-category="recent"]')).toHaveClass(/is-active/);
    await expect(picker.locator('.bs-emoji-grid:not([hidden]) .bs-emoji-btn')).toHaveCount(1);
    await expect(picker.locator('.bs-emoji-grid:not([hidden]) .bs-emoji-btn[data-unified="1F355"]')).toBeVisible();
  });
});

test.describe('Expired nonces (logged in)', () => {
  test('a like still works after the page nonces expired', async ({ page }) => {
    const text = `Expired nonce bit ${Date.now()}`;
    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    await page.locator('#bitstream-quick-bit-content').click();
    await page.keyboard.type(text);
    await page.locator('.bitstream-composer-submit').click();
    await page.waitForURL(/highlight_bit=/, { timeout: 10000 });
    const card = page.locator('.bit-card', { hasText: text }).first();
    await expect(card).toBeVisible();

    // As if the page had been open for a day: the nonces it was given no longer verify.
    await page.evaluate(() => { (window as any).bitstream_ajax.like_nonce = 'expired0'; });
    const refreshed = page.waitForRequest((r) => r.method() === 'POST' && (r.postData() || '').includes('bitstream_refresh_nonces'));
    await card.locator('.bit-like').click();
    await refreshed;
    await expect(card.locator('.bit-like')).toHaveClass(/\bliked\b/);
    await expect(card.locator('.bit-like .bit-like-count')).toHaveText('1');
    expect(await page.evaluate(() => (window as any).bitstream_ajax.like_nonce)).not.toBe('expired0');

    await deleteBit(page, card);
  });
});
