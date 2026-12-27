import { test, expect, Page } from '@playwright/test';

// The feed inside other themes: narrow page columns, themes that style every button, and themes that
// give everything placed directly in the page a width. The theme rules are added to the page here, so
// this runs with any theme.

const box = (page: Page, selector: string) => page.locator(selector).first().evaluate(el => {
  const r = el.getBoundingClientRect();
  return { x: r.x, width: r.width, height: r.height };
});

test.describe('Desktop', () => {
  test.use({ viewport: { width: 1440, height: 900 } });

  test('a wide page shows three columns and no sidebar button', async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'load' });
    const layout = page.locator('.bitstream-feed-layout');
    await expect(layout).toHaveClass(/alignwide/);
    test.skip(await layout.evaluate(el => el.clientWidth < 860), 'the theme has no wide width');
    await expect(layout).not.toHaveClass(/is-narrow/);
    await expect(page.locator('.bitstream-sidebar-toggle')).toBeHidden();
    await expect(page.locator('.bitstream-feed-sidebar-column')).toBeVisible();
    await expect(page.locator('.bitstream-feed-sidebar-right')).toBeVisible();
  });

  test('a narrow page column gives the bits its full width, with the sidebars behind a button', async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'load' });
    await page.addStyleTag({ content: '.bitstream-feed-layout { max-width: 610px !important; }' });
    const layout = page.locator('.bitstream-feed-layout');
    await expect(layout).toHaveClass(/is-narrow/);

    const width = (await box(page, '.bitstream-feed-layout')).width;
    for (const part of ['.bitstream-feed-main', '.bitstream-composer', '.bit-card']) {
      expect((await box(page, part)).width, part).toBeCloseTo(width, 0);
    }

    const toggle = page.locator('.bitstream-sidebar-toggle');
    const settings = page.locator('.bitstream-feed-sidebar-right [data-composer-modal-trigger="settings"]');
    await expect(settings).toBeHidden();
    await toggle.click();
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
    await expect(page.locator('.bitstream-feed-sidebar-column')).toBeVisible();
    await settings.click(); // fails if a card covers it
    await expect(page.locator('form.bitstream-colors-form')).toBeVisible();
    await page.keyboard.press('Escape');
    await toggle.click();
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    await expect(settings).toBeHidden();
  });

  test('a theme that shrinks the base font size does not shrink BitStream', async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'load' });
    const sizes = () => page.evaluate(() => ['.bit-card-content', '.bitstream-composer-submit', '.bitstream-filter-link', '.bit-card'].map(sel => {
      const s = getComputedStyle(document.querySelector('.bitstream-feed-layout ' + sel)!);
      return `${sel} ${s.fontSize} ${s.padding}`;
    }));
    await page.addStyleTag({ content: 'html { font-size: 16px !important; } .bit-card { font-size: 16px; }' });
    const before = await sizes();
    await page.addStyleTag({ content: 'html { font-size: 62.5% !important; }' });
    expect(await sizes()).toEqual(before);
  });

  test('Escape closes a dialog when the theme cancels every Escape press', async ({ page }) => {
    // Twenty Twenty does this for its own menus.
    await page.addInitScript(() => document.addEventListener('keydown', e => { if (e.key === 'Escape') e.preventDefault(); }));
    await page.goto('/bitstream/', { waitUntil: 'load' });
    await page.locator('.bitstream-composer-container [data-composer-modal-trigger="settings"], .bitstream-feed-sidebar-right [data-composer-modal-trigger="settings"]').filter({ visible: true }).first().click();
    const form = page.locator('form.bitstream-colors-form');
    await expect(form).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(form).toBeHidden();
  });

  test("a theme's button style does not change BitStream's buttons", async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'load' });
    const styles = () => page.evaluate(() => [...document.querySelectorAll('.bitstream-feed-layout button')].map(el => {
      const s = getComputedStyle(el);
      return [el.classList[0], s.padding, s.fontSize, s.fontWeight, s.lineHeight, s.letterSpacing, s.textTransform].join(' | ');
    }));
    const before = await styles();
    expect(before.length).toBeGreaterThan(20);
    await page.addStyleTag({ content: 'button { padding: 15px 30px; font-size: 20px; font-weight: 700; line-height: 1.5; letter-spacing: 2px; text-transform: uppercase; }' });
    expect(await styles()).toEqual(before);
  });
});

test.describe('Phone', () => {
  test.use({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });

  test('a theme that sets the width of page content does not reshape the bottom bar or the compose button', async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'load' });
    await page.addStyleTag({ content: ':has(> .bitstream-feed-layout) > * { width: 300px !important; max-width: 300px !important; }' });
    expect((await box(page, '.bitstream-bottom-nav')).width).toBe(390);
    const compose = await box(page, '.bitstream-compose-fab');
    expect(compose.width).toBeCloseTo(compose.height, 0);
  });
});
