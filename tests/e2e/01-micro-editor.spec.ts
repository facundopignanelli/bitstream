import { test, expect } from '@playwright/test';

test.describe('Contenteditable Micro-Editor & Formatting (v3.4.0)', () => {
  test.beforeEach(async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    await page.waitForSelector('#bitstream-quick-bit-content', { state: 'visible' });
  });

  test('formats live #hashtag styling as user types', async ({ page }) => {
    const editor = page.locator('#bitstream-quick-bit-content');
    await editor.click();
    await editor.fill('');
    await page.keyboard.type('Hello #bitstream testing');

    // Assert that the editor DOM creates a hashtag span
    const hashtagSpan = editor.locator('.bs-editor-hashtag');
    await expect(hashtagSpan).toHaveCount(1);
    await expect(hashtagSpan).toContainText('#bitstream');

    // Verify hidden input holds the complete plain text
    const hiddenValue = page.locator('#bitstream-quick-bit-content-value');
    await expect(hiddenValue).toHaveValue(/Hello #bitstream testing/);
  });

  test('formats live URL link styling as user types', async ({ page }) => {
    const editor = page.locator('#bitstream-quick-bit-content');
    await editor.click();
    await editor.fill('');
    await page.keyboard.type('Check this https://example.com link');

    // Assert that the editor DOM creates a URL styled element/span
    const urlSpan = editor.locator('.bs-editor-url');
    await expect(urlSpan.first()).toContainText('https://example.com');
  });

  test('formats hashtag directly following emoji without space (emoji lookbehind)', async ({ page }) => {
    const editor = page.locator('#bitstream-quick-bit-content');
    await editor.click();
    await editor.fill('');
    await page.keyboard.type('Delicious food! 😋#foodie');

    // Verify hashtag span is generated even without a preceding space
    const hashtagSpan = editor.locator('.bs-editor-hashtag');
    await expect(hashtagSpan).toHaveCount(1);
    await expect(hashtagSpan).toContainText('#foodie');
  });

  test('highlights hashtags that start with an accented letter (v4.0.0)', async ({ page }) => {
    const editor = page.locator('#bitstream-quick-bit-content');
    await editor.click();
    await editor.fill('');
    await page.keyboard.type('Domingo de #ñoquis y #Éxito ');

    const hashtagSpan = editor.locator('.bs-editor-hashtag');
    await expect(hashtagSpan).toHaveCount(2);
    await expect(hashtagSpan.first()).toHaveText('#ñoquis');
    await expect(hashtagSpan.nth(1)).toHaveText('#Éxito');
  });

  test('displays caret-anchored hashtag autocomplete popup and inserts selection', async ({ page }) => {
    const editor = page.locator('#bitstream-quick-bit-content');
    await editor.click();
    await editor.fill('');
    await page.keyboard.type('Tagging #');

    // Autocomplete popup must appear under the caret, list existing hashtags, and insert the chosen one
    const popup = page.locator('.bs-editor-autocomplete-popup');
    await expect(popup).toBeVisible();
    const items = popup.locator('.bs-editor-autocomplete-item');
    await expect(items.first()).toBeVisible();
    const tag = await items.first().getAttribute('data-tag');
    await items.first().click();
    await expect(editor).toContainText('#' + tag);
    await expect(popup).toBeHidden();
  });

  test('sanitizes pasted HTML tags to prevent XSS injection', async ({ page }) => {
    const editor = page.locator('#bitstream-quick-bit-content');
    await editor.click();

    // Inject malicious paste via page.evaluate
    await page.evaluate(() => {
      const el = document.querySelector('#bitstream-quick-bit-content') as HTMLElement;
      const dt = new DataTransfer();
      dt.setData('text/html', '<img src=x onerror="window.__xss_detected=true">Malicious <b>content</b>');
      dt.setData('text/plain', 'Malicious content');
      const pasteEvent = new ClipboardEvent('paste', {
        bubbles: true,
        cancelable: true,
        clipboardData: dt,
      });
      el.dispatchEvent(pasteEvent);
    });

    // Only the plain text arrives, without its tags.
    await expect(editor).toContainText('Malicious content');
    await expect(editor.locator('img, b')).toHaveCount(0);

    // Verify XSS did not execute
    const xssDetected = await page.evaluate(() => (window as any).__xss_detected);
    expect(xssDetected).toBeFalsy();
  });
});
