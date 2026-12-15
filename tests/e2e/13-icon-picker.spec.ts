import { test, expect } from '@playwright/test';

// The ReBit icon picker lists the icons the site can actually render: the site's own
// Font Awesome (incl. Pro styles and Kit icons) when the official plugin is in use,
// otherwise BitStream's bundled Free catalogue.
test.describe('ReBit icon picker catalogue (v4.0.0)', () => {
  test('lists icons from the active Font Awesome with one tab per style', async ({ page }) => {
    const errors: string[] = [];
    page.on('pageerror', (e) => errors.push(e.message));

    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    const fa = await page.evaluate(() => (window as any).bitstream_ajax?.font_awesome || {});

    await page.locator('[data-composer-modal-trigger="settings"]').first().click();
    const settingsModal = page.locator('.bitstream-composer-modal-settings');
    await expect(settingsModal).toBeVisible();
    await settingsModal.locator('[data-settings-tab="mappings"]').click();

    await page.locator('#bitstream-rebit-btn-add').click();
    await page.locator('#bitstream-rebit-btn-icon-pick').click();

    const picker = page.locator('#bitstream-rebit-icon-modal');
    await expect(picker).toBeVisible();
    const status = picker.locator('#bitstream-icon-picker-status');
    await expect(status).toContainText(/Showing [\d,]+ of [\d,]+ icons/, { timeout: 15000 });

    if (fa.source === 'site') {
      await expect(status).toContainText(`Font Awesome ${fa.version}`);
      await expect(status).toContainText('(your site)');
    } else {
      await expect(status).toContainText('Font Awesome Free');
    }

    // Tabs are built from the catalogue: All + at least Brands and Solid, each with a count.
    const tabs = picker.locator('.bitstream-icon-picker-tabs .bitstream-icon-category');
    expect(await tabs.count()).toBeGreaterThanOrEqual(3);
    await expect(tabs.first()).toHaveAttribute('data-category', 'all');
    const labels = (await tabs.allInnerTexts()).join(' | ');
    expect(labels).toMatch(/Brands\s*\([\d,]+\)/);
    expect(labels).toMatch(/Solid\s*\([\d,]+\)/);

    // Switching to Brands only shows brand icons; picking one fills the icon field.
    await tabs.filter({ hasText: 'Brands' }).click();
    await picker.locator('#bitstream-rebit-icon-search').fill('github');
    const first = picker.locator('#bitstream-rebit-icon-grid .bitstream-icon-option[data-class]').first();
    await expect(first).toBeVisible();
    const iconClass = await first.getAttribute('data-class');
    expect(iconClass).toMatch(/^(fa-brands|fab) fa-github$/);
    await first.click();
    await expect(picker).toBeHidden();
    await expect(page.locator('#bitstream-rebit-input-icon').first()).toHaveValue(/fa-github/);

    expect(errors).toEqual([]);
  });
});
