import { test, expect, Page, Locator } from '@playwright/test';

// Accent colour: theme palette by default, with a custom colour in Settings → Personalisation (v4.0.0).
async function openPersonalisation(page: Page) {
  await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
  await page.locator('[data-composer-modal-trigger="settings"]').first().click();
  const modal = page.locator('.bitstream-composer-modal-settings');
  await expect(modal).toBeVisible();
  const tab = modal.locator('[data-settings-tab="personalisation"]');
  if (await tab.isVisible()) {
    await tab.click();
  }
  const form = page.locator('#bitstream-settings-panel-personalisation form.bitstream-colors-form');
  await expect(form).toBeVisible();
  return form;
}

// Radios are visually hidden behind swatches / segmented buttons: pick them the way a user does, via their label.
async function pick(form: Locator, name: string, value: string) {
  await form.locator(`label:has(> input[name="${name}"][value="${value}"])`).click();
  await expect(form.locator(`input[name="${name}"][value="${value}"]`)).toBeChecked();
}

async function saveAccent(page: Page, source: string, color: string, scheme?: string) {
  const form = await openPersonalisation(page);
  if (scheme) {
    await pick(form, 'bitstream_color_scheme', scheme);
  }
  await form.locator('input[name="bitstream_accent_color"]').fill(color);
  if (source !== 'custom') {
    await pick(form, 'bitstream_accent_source', source);
  }
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
    form.locator('button[name="bitstream_save_accent"]').click(),
  ]);
}

const rootVar = (page: Page, name: string) =>
  page.evaluate((n) => getComputedStyle(document.documentElement).getPropertyValue(n).trim(), name);

test.describe('Accent colour (v4.0.0)', () => {
  test('lists theme palette swatches and applies a custom accent everywhere', async ({ page }) => {
    const form = await openPersonalisation(page);
    await expect(form.locator('input[name="bitstream_accent_source"][value=""]')).toHaveCount(1);
    await expect(form.locator('input[name="bitstream_accent_source"][value="custom"]')).toHaveCount(1);

    const originalSource = await form.locator('input[name="bitstream_accent_source"]:checked').getAttribute('value');
    const originalColor = await form.locator('input[name="bitstream_accent_color"]').inputValue();
    const originalScheme = (await form.locator('input[name="bitstream_color_scheme"]:checked').getAttribute('value')) ?? 'theme';

    try {
      // Light appearance, so the raw accent is used (dark mode lightens accents for readability).
      // A light custom accent: tokens update and text on accent fills switches to dark for contrast.
      await saveAccent(page, 'custom', '#ffd54f', 'light');
      expect(await rootVar(page, '--bitstream-accent')).toBe('#ffd54f');
      expect(await rootVar(page, '--bitstream-accent-contrast')).toBe('#111');

      // A dark custom accent reaches real UI elements (the composer submit button).
      await saveAccent(page, 'custom', '#8e24aa');
      expect(await rootVar(page, '--bitstream-accent')).toBe('#8e24aa');
      const submitBg = await page.evaluate(() => {
        const el = document.querySelector('.bitstream-composer-submit, .bitstream-composer-modal-confirm');
        return el ? getComputedStyle(el).backgroundColor : '';
      });
      if (submitBg) {
        expect(submitBg).toBe('rgb(142, 36, 170)');
      }
    } finally {
      await saveAccent(page, originalSource ?? '', originalColor || '#2c6e49', originalScheme);
    }
  });

  test('Appearance switches BitStream between light and dark', async ({ page }) => {
    const form = await openPersonalisation(page);
    await expect(form.locator('input[name="bitstream_color_scheme"]')).toHaveCount(4);
    const source = (await form.locator('input[name="bitstream_accent_source"]:checked').getAttribute('value')) ?? '';
    const color = await form.locator('input[name="bitstream_accent_color"]').inputValue();
    const scheme = (await form.locator('input[name="bitstream_color_scheme"]:checked').getAttribute('value')) ?? 'theme';

    const cardColors = () => page.evaluate(() => {
      const card = document.querySelector('.bit-card') as HTMLElement | null;
      const cs = card ? getComputedStyle(card) : null;
      return { scheme: getComputedStyle(document.documentElement).colorScheme, bg: cs?.backgroundColor ?? '', fg: cs?.color ?? '', page: getComputedStyle(document.body).backgroundColor };
    });
    const isDark = (rgb: string) => {
      const [r, g, b] = (rgb.match(/\d+/g) ?? ['255', '255', '255']).map(Number);
      return (0.299 * r + 0.587 * g + 0.114 * b) < 128;
    };

    try {
      await saveAccent(page, source, color, 'dark');
      let c = await cardColors();
      expect(c.scheme).toBe('dark');
      expect(isDark(c.bg)).toBe(true);
      expect(isDark(c.fg)).toBe(false);
      // An explicit Dark choice also darkens the page behind BitStream (the dev theme is light).
      expect(isDark(c.page)).toBe(true);

      await saveAccent(page, source, color, 'device');
      await page.emulateMedia({ colorScheme: 'light' });
      c = await cardColors();
      expect(isDark(c.bg)).toBe(false);
      expect(isDark(c.page)).toBe(false);
      await page.emulateMedia({ colorScheme: 'dark' });
      c = await cardColors();
      expect(isDark(c.bg)).toBe(true);
      expect(isDark(c.fg)).toBe(false);
      expect(isDark(c.page)).toBe(true);
      await page.emulateMedia({ colorScheme: null });

      await saveAccent(page, source, color, 'light');
      await page.emulateMedia({ colorScheme: 'dark' });
      c = await cardColors();
      expect(c.bg).toBe('rgb(255, 255, 255)');
      expect(isDark(c.page)).toBe(false);
      await page.emulateMedia({ colorScheme: null });
    } finally {
      await saveAccent(page, source, color || '#2c6e49', scheme);
    }
  });

  test('custom colour accepts hex and RGB and stays in sync with the picker', async ({ page }) => {
    const form = await openPersonalisation(page);
    const source = (await form.locator('input[name="bitstream_accent_source"]:checked').getAttribute('value')) ?? '';
    const color = await form.locator('input[name="bitstream_accent_color"]').inputValue();
    const field = form.locator('input[name="bitstream_accent_color"]');
    const picker = form.locator('.bitstream-custom-color-picker');

    // Typing selects "Custom", updates the round swatch/picker, and flags unreadable values.
    await field.fill('rgb(142, 36, 170)');
    await expect(form.locator('input[name="bitstream_accent_source"][value="custom"]')).toBeChecked();
    await expect(picker).toHaveValue('#8e24aa');
    await expect(form.locator('.bitstream-custom-color')).toHaveClass(/is-selected/);
    await field.fill('not a colour');
    await expect(field).toHaveAttribute('aria-invalid', 'true');
    await field.fill('1e88e5');
    await expect(field).not.toHaveAttribute('aria-invalid', 'true');
    await expect(picker).toHaveValue('#1e88e5');

    // Swatches are a compact grid, not a full-width list, on this viewport too.
    const first = await form.locator('.bitstream-swatch').nth(0).boundingBox();
    const second = await form.locator('.bitstream-swatch').nth(1).boundingBox();
    expect(first && second && Math.abs(first.y - second.y) < 2).toBe(true);

    try {
      await field.fill('rgb(30, 136, 229)');
      await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
        form.locator('button[name="bitstream_save_accent"]').click(),
      ]);
      // Saved like the other Settings forms: redirected back (a reload repeats nothing), with the notice.
      expect(page.url()).toContain('settings_tab=personalisation');
      await expect(page.locator('.bitstream-settings-notice', { hasText: 'Colours updated.' })).toHaveCount(1);
      const after = await openPersonalisation(page);
      await expect(after.locator('input[name="bitstream_accent_color"]')).toHaveValue('#1E88E5');
      await expect(after.locator('input[name="bitstream_accent_source"][value="custom"]')).toBeChecked();
    } finally {
      await saveAccent(page, source, color || '#2c6e49');
    }
  });

  test('hard-to-read accents get a readable shade for text, which the admin can override', async ({ page }) => {
    let form = await openPersonalisation(page);
    const source = (await form.locator('input[name="bitstream_accent_source"]:checked').getAttribute('value')) ?? '';
    const color = await form.locator('input[name="bitstream_accent_color"]').inputValue();
    const scheme = (await form.locator('input[name="bitstream_color_scheme"]:checked').getAttribute('value')) ?? 'theme';
    const shade = (f: Locator, key: string) => f.locator(`input[name="bitstream_accent_shades[${key}]"]`);
    const keys = ['light', 'dark', 'light_2', 'dark_2'];
    const before: string[] = [];
    for (const key of keys) before.push(await shade(form, key).inputValue());

    const save = async (f: Locator) => {
      await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
        f.locator('button[name="bitstream_save_accent"]').click(),
      ]);
    };
    const openShades = async (f: Locator) => {
      const details = f.locator('.bitstream-text-shades');
      if (!(await details.evaluate((d: HTMLDetailsElement) => d.open))) await details.locator('summary').click();
      await expect(shade(f, 'light')).toBeVisible();
    };
    const colours = () => page.evaluate(() => ({
      name: getComputedStyle(document.querySelector('.bit-author-line')!).color,
      button: getComputedStyle(document.querySelector('.bitstream-composer-submit')!).backgroundColor,
    }));

    try {
      await openShades(form);
      for (const key of keys) await shade(form, key).fill('');
      await pick(form, 'bitstream_color_scheme', 'light');
      // The automatic shades follow the accent before it is saved.
      await form.locator('input[name="bitstream_accent_color"]').fill('#ffee58');
      await expect(shade(form, 'light')).toHaveAttribute('placeholder', 'Auto #756D28');
      await expect(shade(form, 'dark')).toHaveAttribute('placeholder', 'Auto #FFEE58');
      await save(form);
      expect(await colours()).toEqual({ name: 'rgb(117, 109, 40)', button: 'rgb(255, 238, 88)' });

      // An own shade wins; an unreadable one is not saved.
      form = await openPersonalisation(page);
      await openShades(form);
      await shade(form, 'light').fill('nope');
      await expect(shade(form, 'light')).toHaveAttribute('aria-invalid', 'true');
      await form.locator('button[name="bitstream_save_accent"]').click();
      await expect(shade(form, 'light')).toBeFocused();
      await shade(form, 'light').fill('rgb(120, 60, 0)');
      await save(form);
      expect(await colours()).toEqual({ name: 'rgb(120, 60, 0)', button: 'rgb(255, 238, 88)' });
      form = await openPersonalisation(page);
      await expect(shade(form, 'light')).toHaveValue('#783C00');
      await expect(shade(form, 'light')).toBeVisible(); // open when an own shade is set
    } finally {
      form = await openPersonalisation(page);
      await openShades(form);
      for (const [i, key] of keys.entries()) await shade(form, key).fill(before[i]);
      await save(form);
      await saveAccent(page, source, color || '#2c6e49', scheme);
    }
  });
});
