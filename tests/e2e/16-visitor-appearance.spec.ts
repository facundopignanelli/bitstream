import { test, expect, Page } from '@playwright/test';

// Visitor light/dark switch in the mobile More sheet (v4.0.0): works logged out, persists on the device,
// and overrides the site-wide Appearance setting.
test.use({ viewport: { width: 390, height: 844 }, storageState: { cookies: [], origins: [] } });

const cardIsDark = (page: Page) => page.evaluate(() => {
  const card = document.querySelector('.bit-card');
  const [r, g, b] = (card ? getComputedStyle(card).backgroundColor : '').match(/\d+/g)?.map(Number) ?? [255, 255, 255];
  return (0.299 * r + 0.587 * g + 0.114 * b) < 128;
});

async function choose(page: Page, scheme: 'auto' | 'light' | 'dark') {
  await page.locator('#bs-nav-more').click();
  const sheet = page.locator('#bs-more-sheet');
  await expect(sheet).toBeVisible();
  const option = sheet.locator(`[data-bitstream-scheme="${scheme}"]`);
  await option.click();
  await expect(option).toHaveAttribute('aria-pressed', 'true');
  await sheet.locator('#bs-more-sheet-close').click();
}

test.describe('Visitor appearance switch (v4.0.0)', () => {
  test('logged-out visitors can switch light/dark from the More menu and it persists', async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    await expect(page.locator('#bs-nav-more')).toBeVisible();
    const siteDefaultDark = await cardIsDark(page);

    await choose(page, 'dark');
    await expect(page.locator('html')).toHaveClass(/bitstream-scheme-dark/);
    expect(await cardIsDark(page)).toBe(true);

    // Saved on the device and applied on the next page load (before paint, via the head script).
    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(page.locator('html')).toHaveClass(/bitstream-scheme-dark/);
    expect(await cardIsDark(page)).toBe(true);

    await choose(page, 'light');
    await expect(page.locator('html')).toHaveClass(/bitstream-scheme-light/);
    expect(await cardIsDark(page)).toBe(false);

    // Auto hands control back to the site's Appearance setting.
    await choose(page, 'auto');
    await expect(page.locator('html')).not.toHaveClass(/bitstream-scheme-/);
    expect(await cardIsDark(page)).toBe(siteDefaultDark);
    expect(await page.evaluate(() => localStorage.getItem('bitstream-color-scheme'))).toBeNull();
  });

  test('desktop visitors get the same switch in the sidebar', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 900 });
    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    const panel = page.locator('.bitstream-appearance-panel');
    await expect(panel).toBeVisible();
    await panel.locator('[data-bitstream-scheme="dark"]').click();
    await expect(page.locator('html')).toHaveClass(/bitstream-scheme-dark/);
    expect(await cardIsDark(page)).toBe(true);
    await panel.locator('[data-bitstream-scheme="light"]').click();
    expect(await cardIsDark(page)).toBe(false);
    await panel.locator('[data-bitstream-scheme="auto"]').click();
    await expect(page.locator('html')).not.toHaveClass(/bitstream-scheme-/);
  });
});

// Admin turns visitor choice off: no switch anywhere, and a choice saved earlier on the device is ignored.
test.describe('Visitor appearance switch disabled by the admin (v4.0.0)', () => {
  test.use({ storageState: 'tests/.auth/admin.json', viewport: { width: 1280, height: 900 } });

  async function setVisitorToggle(page: Page, on: boolean) {
    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    await page.locator('[data-composer-modal-trigger="settings"]').first().click();
    const form = page.locator('form.bitstream-colors-form');
    await expect(form).toBeVisible();
    await form.locator('input[name="bitstream_visitor_scheme_toggle"]').setChecked(on);
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      form.locator('button[name="bitstream_save_accent"]').click(),
    ]);
  }

  test('hides the switch and ignores saved choices', async ({ page, browser }) => {
    await setVisitorToggle(page, false);
    try {
      const visitor = await browser.newContext({ storageState: { cookies: [], origins: [] }, viewport: { width: 390, height: 844 } });
      const v = await visitor.newPage();
      await v.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
      await v.evaluate(() => localStorage.setItem('bitstream-color-scheme', 'dark'));
      await v.reload({ waitUntil: 'domcontentloaded' });
      await expect(v.locator('html')).not.toHaveClass(/bitstream-scheme-/);
      await v.locator('#bs-nav-more').click();
      await expect(v.locator('#bs-more-sheet')).toBeVisible();
      await expect(v.locator('#bs-more-sheet [data-bitstream-scheme]')).toHaveCount(0);
      await v.setViewportSize({ width: 1280, height: 900 });
      await expect(v.locator('.bitstream-appearance-panel')).toHaveCount(0);
      await visitor.close();
    } finally {
      await setVisitorToggle(page, true);
    }
  });
});
