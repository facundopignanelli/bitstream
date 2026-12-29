import { test, expect } from '@playwright/test';
import { deleteBit } from './helpers';

test.describe('Mobile Viewport & Sticky Bottom Bar (v3.4.0)', () => {
  test.use({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });

  test.beforeEach(async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
  });

  test('displays mobile bottom nav bar (3-button layout) and floating compose FAB', async ({ page }) => {
    // Check mobile bottom nav
    const bottomNav = page.locator('.bitstream-bottom-nav');
    await expect(bottomNav).toBeVisible();

    // Check compose FAB
    const fab = page.locator('.bitstream-compose-fab');
    await expect(fab).toBeVisible();
  });

  test('the More menu shows the Notifications heading only with its button', async ({ page }) => {
    const heading = page.locator('#bs-more-sheet .bs-more-section-title', { hasText: 'Notifications' });
    test.skip(!(await heading.count()), 'Push notifications are off on this site.');
    await page.locator('#bs-nav-more').click();
    await expect(heading).toBeVisible();
    await expect(page.locator('#bs-more-sheet .bitstream-push-subscribe-btn')).toBeVisible();

    // A browser without push support, such as Safari on an iPhone before the app is installed.
    await page.addInitScript(() => { delete (window as any).PushManager; });
    await page.reload({ waitUntil: 'load' });
    await page.locator('#bs-nav-more').click();
    await expect(page.locator('#bs-more-sheet .bs-more-section-title', { hasText: 'RSS Feeds' })).toBeVisible();
    await expect(page.locator('#bs-more-sheet .bitstream-push-subscribe-btn')).toBeHidden();
    await expect(heading).toBeHidden();
  });

  test('opens composer via FAB, inserts tall content, and verifies sticky bottom bar remains pinned', async ({ page }) => {
    // Click mobile compose FAB to open composer screen
    const fab = page.locator('.bitstream-compose-fab');
    await fab.click();

    const composer = page.locator('.bitstream-composer');
    await expect(composer).toBeVisible();

    // Type content into micro-editor
    const editor = page.locator('#bitstream-quick-bit-content');
    await expect(editor).toBeVisible();
    await editor.click();
    const text = `Mobile sticky bottom bar test ${Date.now()}`;
    await page.keyboard.type(text);

    // Simulate tall overflowing content in composer
    await page.evaluate(() => {
      const previewArea = document.querySelector('.bitstream-composer-preview-area') as HTMLElement;
      if (previewArea) {
        previewArea.removeAttribute('hidden');
        previewArea.style.display = 'block';
        previewArea.style.minHeight = '600px'; // Overflow viewport
      }
    });

    // Check position of the sticky bottom bar
    const bottomBar = page.locator('.bitstream-composer-bottom-bar');
    await expect(bottomBar).toBeVisible();

    const submitBtn = page.locator('.bitstream-composer-submit');
    await expect(submitBtn).toBeVisible();

    // Assert that bottom bar is positioned at the bottom of the viewport
    const isStickyVisible = await page.evaluate(() => {
      const bar = document.querySelector('.bitstream-composer-bottom-bar');
      const submit = document.querySelector('.bitstream-composer-submit');
      if (!bar || !submit) return false;

      const barRect = bar.getBoundingClientRect();
      const submitRect = submit.getBoundingClientRect();

      // Submit button must be within the viewport
      const inViewport = submitRect.top >= 0 && submitRect.bottom <= window.innerHeight + 5;
      return inViewport;
    });

    expect(isStickyVisible).toBe(true);

    // The button also works there: the bit is published.
    await submitBtn.click();
    await page.waitForURL(/highlight_bit=/, { timeout: 15000 });
    const card = page.locator('.bit-card', { hasText: text }).first();
    await expect(card).toBeVisible({ timeout: 10000 });
    await deleteBit(page, card);
  });
});
