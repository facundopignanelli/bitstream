import { test, expect, Page, Browser } from '@playwright/test';
import {
  layoutProblems, misplacedFixedLayers, controlsUnderFixedBars, smallTapTargets, lowContrastText, watchPageHealth, useScheme,
} from './layout-probes';

// A sweep of the pages BitStream draws on, or adds to, at phone, small-phone and desktop sizes, in light
// and dark, for an administrator and a visitor. Each page must load without JavaScript errors or failed
// requests to the site, must not scroll sideways or show broken images, must keep its controls clear of
// the bottom nav, must have tap targets big enough on touch screens, and must keep BitStream's text
// readable on its light and dark surfaces.

const VIEWPORTS = {
  desktop: { viewport: { width: 1280, height: 800 } },
  phone: { viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true },
  'small phone': { viewport: { width: 320, height: 640 }, hasTouch: true, isMobile: true },
};

// Where BitStream draws text. (The theme's own text on a page whose background BitStream changed is
// reported by the UX audit, tests/ux/: it depends on the theme's colours, which BitStream does not set.)
const BITSTREAM_TEXT = ['.bitstream-feed-layout', '.bit-card', '.bitstream-settings', '.bitstream-bottom-nav'];

/** The pages to check, found from the feed itself so the spec works on any test site. */
async function pagesToCheck(browser: Browser, storageState: any) {
  const context = await browser.newContext({ storageState });
  const page = await context.newPage();
  await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
  const id = (await page.locator('.bitstream-feed > .bit-card').first().getAttribute('id'))?.replace('bit-', '');
  const tag = await page.locator('.bitstream-feed .bitstream-hashtag-link').first().getAttribute('href').catch(() => null);
  await context.close();
  const pages: Record<string, string> = { feed: '/bitstream/', 'site home (theme page)': '/' };
  if (id) pages["a bit's page"] = `/?p=${id}`;
  if (tag) pages['hashtag filter'] = new URL(tag, 'http://x').pathname + new URL(tag, 'http://x').search;
  return pages;
}

async function checkPage(page: Page, url: string, touch: boolean, origin: string): Promise<string[]> {
  const health = watchPageHealth(page, origin);
  await page.goto(url, { waitUntil: 'load' });
  await page.waitForTimeout(400);
  const problems = [...await layoutProblems(page), ...await misplacedFixedLayers(page)];
  for (const c of await lowContrastText(page, BITSTREAM_TEXT)) problems.push(`hard to read: ${c}`);
  if (touch) {
    for (const t of await smallTapTargets(page, '.bit-card-footer, .bitstream-bottom-nav, .bitstream-share-popover')) {
      problems.push(`tap target under 24px: ${t}`);
    }
    // Only pages that end (the feed loads more as you scroll).
    if (!(await page.locator('.bitstream-scroll-trigger').count())) {
      for (const c of await controlsUnderFixedBars(page)) problems.push(`hidden under a bar at the end of the page: ${c}`);
    }
  }
  return [...problems, ...health];
}

for (const role of ['administrator', 'visitor'] as const) {
  for (const [size, device] of Object.entries(VIEWPORTS)) {
    test.describe(`${role}, ${size}`, () => {
      test.use({ ...device, ...(role === 'visitor' ? { storageState: { cookies: [], origins: [] } } : {}) });

      test('pages load cleanly, fit the screen and stay readable in light and dark', async ({ browser, page, baseURL }, testInfo) => {
        test.setTimeout(120000);
        const storageState = role === 'visitor' ? { cookies: [], origins: [] } : testInfo.project.use.storageState;
        const pages = await pagesToCheck(browser, storageState);
        const found: string[] = [];
        for (const scheme of ['light', 'dark'] as const) {
          await useScheme(page, scheme);
          for (const [name, url] of Object.entries(pages)) {
            for (const p of await checkPage(page, url, 'hasTouch' in device, new URL(baseURL!).origin)) {
              found.push(`[${scheme}] ${name}: ${p}`);
            }
          }
        }
        expect([...new Set(found)]).toEqual([]);
      });
    });
  }
}
