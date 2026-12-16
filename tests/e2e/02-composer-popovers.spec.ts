import { test, expect } from '@playwright/test';

test.describe('Composer Inline Popovers (v3.4.0)', () => {
  test.beforeEach(async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    await page.waitForSelector('#bitstream-quick-bit-content', { state: 'visible' });
  });

  test('toggles Link/Rebit popover, fetches metadata, and renders preview card', async ({ page }) => {
    const rebitTrigger = page.locator('[data-composer-popover-trigger="rebit"]');
    await rebitTrigger.click();

    const rebitPopover = page.locator('#bitstream-composer-popover-rebit');
    await expect(rebitPopover).toBeVisible();

    const urlInput = page.locator('#bitstream-composer-rebit-popover-input');
    await expect(urlInput).toBeFocused();

    // Input target URL
    await urlInput.fill('https://github.com');

    // Click Attach Link
    const attachBtn = page.locator('#bitstream-composer-rebit-popover-fetch');
    await attachBtn.click();

    // Verify popover closes and preview carousel shows Rebit card
    await expect(rebitPopover).toBeHidden();
    const previewArea = page.locator('.bitstream-composer-preview-area');
    await expect(previewArea).toBeVisible();
    const previewRebit = page.locator('.bitstream-composer-preview-rebit');
    await expect(previewRebit).toBeVisible();
  });

  test('toggles Media popover and presents device upload and media library options', async ({ page }) => {
    const mediaTrigger = page.locator('[data-composer-popover-trigger="media"]');
    await mediaTrigger.click();

    const mediaPopover = page.locator('#bitstream-composer-popover-media');
    await expect(mediaPopover).toBeVisible();

    await expect(page.locator('#bitstream-popover-media-upload')).toBeVisible();
    await expect(page.locator('#bitstream-popover-media-library')).toBeVisible();

    // Click editor or outside to close popover
    await page.locator('#bitstream-quick-bit-content').click();
    await expect(mediaPopover).toBeHidden();
  });

  test('toggles Schedule popover, sets future datetime, and displays schedule badge', async ({ page }) => {
    const scheduleTrigger = page.locator('[data-composer-popover-trigger="schedule"]');
    await scheduleTrigger.click();

    const schedulePopover = page.locator('#bitstream-composer-popover-schedule');
    await expect(schedulePopover).toBeVisible();

    const dateInput = page.locator('#bitstream-popover-schedule-datetime');
    await expect(dateInput).toBeVisible();

    // Set a date 2 days into the future
    const futureDate = new Date(Date.now() + 48 * 3600 * 1000);
    const dateString = futureDate.toISOString().slice(0, 16);
    await dateInput.fill(dateString);

    // Click Set Schedule
    const setBtn = page.locator('#bitstream-popover-schedule-set');
    await setBtn.click();

    // Verify popover hides and preview schedule badge appears
    await expect(schedulePopover).toBeHidden();
    const scheduleBadge = page.locator('.bitstream-composer-preview-schedule');
    await expect(scheduleBadge).toBeVisible();

    // The exact moment is also sent in UTC, from the browser's own timezone.
    const expectedUtc = await page.evaluate((v) => new Date(v).toISOString(), dateString);
    await expect(page.locator('#bitstream-composer-schedule-utc')).toHaveValue(expectedUtc);

    // Reopen popover and clear schedule
    await scheduleTrigger.click();
    await expect(schedulePopover).toBeVisible();
    await page.locator('#bitstream-popover-schedule-clear').click();
    await expect(scheduleBadge).toBeHidden();
  });

  // One status helper for every status line: an empty message clears it (boxed statuses hide).
  test('clearing a status message hides its box (v4.0.0)', async ({ page }) => {
    const shown = await page.evaluate(() => {
      const el = document.createElement('div');
      el.className = 'bitstream-modal-status bitstream-composer-status';
      document.body.appendChild(el);
      const display = () => getComputedStyle(el).display;
      (window as any).BitStream.setStatus(el, 'Saved', false);
      const ok = display();
      (window as any).BitStream.setStatus(el, '', false);
      const cleared = display();
      (window as any).BitStream.setStatus(el, 'Failed', true);
      const failed = el.className;
      el.remove();
      return { ok, cleared, failed };
    });
    expect(shown.ok).toBe('block');
    expect(shown.cleared).toBe('none');
    expect(shown.failed).toContain('is-error');
    expect(shown.failed).not.toContain('is-success');
  });
});
