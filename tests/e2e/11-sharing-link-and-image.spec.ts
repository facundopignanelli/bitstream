import { test, expect } from '@playwright/test';

test.describe('Sharing Bits as Links & Images (v3.4.0)', () => {
  test.use({ permissions: ['clipboard-read', 'clipboard-write'] });

  test.beforeEach(async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
  });

  test('shares bit as link and copies post URL to clipboard with feedback', async ({ page }) => {
    const card = page.locator('.bit-card').first();
    await expect(card).toBeVisible();

    const shareBtn = card.locator('.bit-share');
    await expect(shareBtn).toBeVisible();
    await shareBtn.click();

    // Verify share popover appears
    const popover = page.locator('.bitstream-share-popover');
    await expect(popover).toBeVisible({ timeout: 5000 });

    // Click "Share Link"
    const shareLinkBtn = popover.locator('#bs-share-link-btn');
    await expect(shareLinkBtn).toBeVisible();
    await shareLinkBtn.click();

    // Verify popover is dismissed
    await expect(popover).toBeHidden();

    // Verify clipboard contains bit URL
    await expect.poll(() => page.evaluate(() => navigator.clipboard.readText())).toMatch(/^https?:\/\/.+[?&]highlight_bit=\d+$/);
  });

  test('shares bit as image, generates canvas card, and opens download modal', async ({ page }) => {
    // html-to-image must come from the bundled plugin copy, never a CDN
    const h2iRequests: string[] = [];
    page.on('request', (req) => { if (req.url().includes('html-to-image')) h2iRequests.push(req.url()); });

    const card = page.locator('.bit-card').first();
    await expect(card).toBeVisible();

    // A bit shared before has its picture saved on the server: here it must be made again.
    const shareBtn = card.locator('.bit-share');
    await expect(shareBtn).toBeVisible();
    await shareBtn.evaluate((el) => { delete (el as HTMLElement).dataset.shareImage; });
    await shareBtn.click();

    const popover = page.locator('.bitstream-share-popover');
    await expect(popover).toBeVisible({ timeout: 5000 });

    // Click "Share as Image"
    const shareImageBtn = popover.locator('#bs-share-image-btn');
    await expect(shareImageBtn).toBeVisible();
    await shareImageBtn.click();

    // Verify branded image modal appears
    const imageModal = page.locator('#bitstream-share-image-modal');
    await expect(imageModal).toBeVisible({ timeout: 15000 });

    // Verify image preview element
    const previewImg = imageModal.locator('.bitstream-share-image-preview img');
    await expect(previewImg).toBeVisible({ timeout: 5000 });

    expect(h2iRequests.length).toBeGreaterThan(0);
    for (const url of h2iRequests) {
      expect(url).toContain('/plugins/bitstream/assets/vendor/html-to-image/html-to-image.js');
    }

    // Verify modal actions
    const downloadBtn = imageModal.locator('#bitstream-share-download');
    await expect(downloadBtn).toBeVisible();

    const copyLinkBtn = imageModal.locator('#bitstream-share-copy-link');
    await expect(copyLinkBtn).toBeVisible();

    // Close modal
    const closeBtn = imageModal.locator('.bitstream-composer-modal-close, .bitstream-composer-modal-cancel').first();
    await closeBtn.click();
    await expect(imageModal).toBeHidden({ timeout: 5000 });
  });
});
