import { test, expect, Page, Locator } from '@playwright/test';
import { deleteScheduledBit, scheduleBit } from './helpers';
import { overlayLeaks, misplacedFixedLayers } from './layout-probes';

// Layers on top of the page — the theme's own menu and every BitStream screen, sheet, dialog and popover —
// must cover what is under them, close with Escape, keep the page behind them still and leave the page as
// it was when they close. overlayLeaks() looks at what is actually on screen, so it also catches layers of
// the theme and of BitStream fighting each other (e.g. the bottom nav showing over the theme's menu).

// The theme's menu button: the Navigation block (block themes) or the usual classic-theme toggles.
const THEME_MENU_OPEN = '.wp-block-navigation__responsive-container-open, button.menu-toggle, .menu-toggle button';

async function expectNoLeaks(page: Page, what: string) {
  const report = await overlayLeaks(page, ['.bitstream-toast']);
  expect(report.overlay, `${what}: no layer covers the page`).not.toBeNull();
  expect(report.leaks, `${what}: other elements show through ${report.overlay}`).toEqual({});
  expect(await misplacedFixedLayers(page), `${what}: a layer is moved (theme margins?)`).toEqual([]);
}

/** The page behind an open layer must not scroll when the reader scrolls over it. */
async function expectPageStill(page: Page, what: string) {
  const before = await page.evaluate(() => window.scrollY);
  await page.mouse.move(20, 20);
  await page.mouse.wheel(0, 900);
  await page.waitForTimeout(250);
  expect(await page.evaluate(() => window.scrollY), `${what}: the page behind scrolled`).toBe(before);
}

async function scrollFeed(page: Page, y = 700) {
  await page.evaluate((y) => window.scrollTo(0, y), y);
  await page.waitForTimeout(150);
  return page.evaluate(() => Math.round(window.scrollY));
}

/** Closes the layer with Escape and checks the page is back to normal. */
async function escapeAndCheck(page: Page, layer: Locator, scrollY: number, what: string) {
  await page.keyboard.press('Escape');
  await expect(layer, `${what}: Escape does not close it`).toBeHidden();
  expect(await page.evaluate(() => getComputedStyle(document.body).overflow), `${what}: page still locked`).not.toBe('hidden');
  expect(await page.evaluate(() => Math.round(window.scrollY)), `${what}: reading position lost`).toBe(scrollY);
}

test.describe('Mobile: theme menu and BitStream layers', () => {
  test.use({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });

  for (const role of ['admin', 'guest'] as const) {
    test.describe(role === 'guest' ? 'visitor' : 'administrator', () => {
      if (role === 'guest') test.use({ storageState: { cookies: [], origins: [] } });

      test('the theme menu covers the bottom nav and the compose button', async ({ page }) => {
        await page.goto('/bitstream/', { waitUntil: 'load' });
        const toggle = page.locator(THEME_MENU_OPEN).filter({ visible: true }).first();
        test.skip(await toggle.count() === 0, 'the theme has no mobile menu button');
        await expect(page.locator('.bitstream-bottom-nav')).toBeVisible();

        await toggle.click();
        await page.waitForTimeout(400); // the theme's opening animation
        await expectNoLeaks(page, 'theme menu');

        await page.keyboard.press('Escape');
        await expect(page.locator('.bitstream-bottom-nav'), 'the bottom nav comes back after the menu closes').toBeVisible();
      });

      test('More sheet and Search screen: on top, page still, Escape closes, position kept', async ({ page }) => {
        await page.goto('/bitstream/', { waitUntil: 'load' });
        for (const [button, layer, name] of [
          ['#bs-nav-more', '#bs-more-sheet', 'More sheet'],
          ['#bs-nav-search', '#bs-search-screen', 'Search screen'],
        ] as const) {
          const y = await scrollFeed(page);
          await page.locator(button).click();
          const el = page.locator(layer);
          await expect(el).toBeVisible();
          await page.waitForTimeout(350); // slide-up animation
          await expect(page.locator('.bitstream-compose-fab')).toBeHidden();
          if (name === 'Search screen') await expectNoLeaks(page, name);
          expect(await misplacedFixedLayers(page), `${name}: a layer is moved (theme margins?)`).toEqual([]);
          await expectPageStill(page, name);
          await escapeAndCheck(page, el, y, name);
          await expect(page.locator('.bitstream-bottom-nav')).toBeVisible();
        }
      });

      test('the share popover stays inside the screen and closes with Escape', async ({ page }) => {
        await page.goto('/bitstream/', { waitUntil: 'load' });
        const card = page.locator('.bitstream-feed > .bit-card').first();
        await card.locator('.bit-share').click();
        const popover = page.locator('.bitstream-share-popover');
        await expect(popover).toBeVisible();
        const box = await popover.boundingBox();
        expect(box!.x).toBeGreaterThanOrEqual(0);
        expect(box!.x + box!.width).toBeLessThanOrEqual(390);
        // Nothing fixed (the bottom nav, the FAB) sits over the popover's options.
        const covered = await popover.locator('button, a').evaluateAll((items) => items.filter((i) => {
          const r = i.getBoundingClientRect();
          const hit = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);
          return !hit || !i.contains(hit);
        }).map((i) => (i.textContent || '').trim()));
        expect(covered, 'share options hidden under something').toEqual([]);
        await page.keyboard.press('Escape');
        await expect(popover).toBeHidden();
      });
    });
  }

  test('composer screen: covers everything, Escape closes it, the feed position comes back', async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'load' });
    const y = await scrollFeed(page, 900);
    await page.locator('.bitstream-compose-fab').click();
    const composer = page.locator('.bitstream-composer');
    await expect(composer).toBeVisible();
    await page.waitForTimeout(350); // slide-up animation
    await expectNoLeaks(page, 'composer screen');
    await expect(page.locator('.bitstream-bottom-nav')).toBeHidden();
    await escapeAndCheck(page, composer, y, 'composer screen');
    await expect(page.locator('.bitstream-bottom-nav')).toBeVisible();
    await expect(page.locator('.bitstream-compose-fab')).toBeVisible();
  });

  test('the theme menu opened from a bit\'s page is not covered either', async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'load' });
    const id = (await page.locator('.bitstream-feed > .bit-card').first().getAttribute('id'))!.replace('bit-', '');
    await page.goto(`/?p=${id}`, { waitUntil: 'load' });
    const toggle = page.locator(THEME_MENU_OPEN).filter({ visible: true }).first();
    test.skip(await toggle.count() === 0, 'the theme has no mobile menu button');
    await toggle.click();
    await page.waitForTimeout(400);
    await expectNoLeaks(page, 'theme menu on a bit page');
  });

  test('About dialog from the More sheet: on top, Escape closes it', async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'load' });
    await page.locator('#bs-nav-more').click();
    const trigger = page.locator('#bs-more-about-trigger');
    test.skip(await trigger.count() === 0, 'no About entry');
    await trigger.click();
    const about = page.locator('#bs-about-modal');
    await expect(about).toBeVisible();
    await page.waitForTimeout(300);
    await expectNoLeaks(page, 'About dialog');
    await page.keyboard.press('Escape');
    await expect(about).toBeHidden();
  });
});

test.describe('Mobile: dialogs over the bottom nav', () => {
  test.use({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });

  test('delete confirmation covers the bottom nav; Escape closes only the confirmation', async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'load' });
    const card = page.locator('.bitstream-feed > .bit-card').filter({ has: page.locator('.bit-delete') }).first();
    await card.locator('.bit-delete').click();
    const confirm = page.locator('.bitstream-composer-modal-confirm.is-delete');
    await expect(confirm).toBeVisible();
    await page.waitForTimeout(300);
    await expectNoLeaks(page, 'delete confirmation');
    await page.keyboard.press('Escape');
    await expect(confirm).toBeHidden();
    await expect(card).toBeVisible();
    await expect(page.locator('.bitstream-bottom-nav')).toBeVisible();
  });
});

test.describe('Desktop: dialogs over the theme and the admin bar', () => {
  test.use({ viewport: { width: 1280, height: 800 } });

  async function checkListDialog(page: Page, name: 'drafts' | 'scheduled-list') {
    await page.goto('/bitstream/', { waitUntil: 'load' });
    const trigger = page.locator(`[data-composer-modal-trigger="${name}"]`).filter({ visible: true }).first();
    if (name === 'drafts') test.skip(await trigger.count() === 0, 'no drafts on this site');
    const y = await scrollFeed(page, 300);
    await trigger.click();
    const dialog = page.locator(`.bitstream-composer-modal-${name}`);
    await expect(dialog).toBeVisible();
    await page.waitForTimeout(300);
    await expectNoLeaks(page, `${name} dialog`);
    await expectPageStill(page, `${name} dialog`);
    await escapeAndCheck(page, dialog, y, `${name} dialog`);
  }

  test('drafts dialog: covers the admin bar and the theme header, page still, Escape closes', async ({ page }) => {
    await checkListDialog(page, 'drafts');
  });

  test('scheduled-list dialog: covers the admin bar and the theme header, page still, Escape closes', async ({ page }) => {
    // The button only shows when there are scheduled bits.
    const text = `Scheduled dialog check ${Date.now()}`;
    await scheduleBit(page, text);
    try {
      await checkListDialog(page, 'scheduled-list');
    } finally {
      await deleteScheduledBit(page, text);
    }
  });

  test('delete confirmation: Escape closes only the confirmation, not the page under it', async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'load' });
    const card = page.locator('.bitstream-feed > .bit-card').filter({ has: page.locator('.bit-delete') }).first();
    test.skip(await card.count() === 0, 'no bit to delete');
    await card.locator('.bit-delete').click();
    const confirm = page.locator('.bitstream-composer-modal-confirm.is-delete');
    await expect(confirm).toBeVisible();
    await page.waitForTimeout(300);
    await expectNoLeaks(page, 'delete confirmation');
    await page.keyboard.press('Escape');
    await expect(confirm).toBeHidden();
    await expect(card, 'Escape must not delete the bit').toBeVisible();
  });

  test('Settings dialog from the composer: Escape closes it and the page scrolls again', async ({ page }) => {
    await page.goto('/bitstream/?show_settings=1', { waitUntil: 'load' });
    const dialog = page.locator('.bitstream-composer-modal-settings');
    test.skip(!(await dialog.isVisible()), 'no Settings dialog on this feed');
    await expectNoLeaks(page, 'Settings dialog');
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    expect(await page.evaluate(() => getComputedStyle(document.body).overflow)).not.toBe('hidden');
  });
});
