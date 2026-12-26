import { test, expect, Browser, BrowserContext, Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import * as path from 'path';
import * as report from './report';
import { overlayLeaks, layoutProblems, misplacedFixedLayers, watchPageHealth, lowContrastText } from '../e2e/layout-probes';
import { deleteBit } from '../e2e/helpers';

// The UX audit (npm run audit:ux; see tests/ux/playwright.config.ts and CONTRIBUTING.md). Each test adds
// findings, measurements and screenshots to the report; the last test fails if there are errors.

const budgets = require('./budgets.json');
const ADMIN = path.join(__dirname, '../.auth/admin.json');
const GUEST = { cookies: [], origins: [] };

const DEVICES = {
  desktop: { viewport: { width: 1280, height: 800 } },
  tablet: { viewport: { width: 820, height: 1180 }, hasTouch: true, isMobile: true },
  phone: { viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true },
  'small phone': { viewport: { width: 320, height: 640 }, hasTouch: true, isMobile: true },
} as const;
type DeviceName = keyof typeof DEVICES;
type Role = 'administrator' | 'visitor';

test.describe.configure({ mode: 'serial' });

let pages: Record<string, string> = {};

async function open(browser: Browser, role: Role, device: DeviceName, scheme: 'light' | 'dark' = 'light'): Promise<{ context: BrowserContext; page: Page }> {
  const context = await browser.newContext({ ...DEVICES[device], storageState: role === 'administrator' ? ADMIN : GUEST });
  await context.addInitScript((s) => {
    try { localStorage.setItem('bitstream-color-scheme', s); } catch (e) { /* storage unavailable */ }
    // Page metrics, read by pageMetrics().
    const w = window as any;
    w.__ux = { cls: 0, lcp: 0, longTasks: 0 };
    try {
      new PerformanceObserver((l) => { for (const e of l.getEntries() as any[]) if (!e.hadRecentInput) w.__ux.cls += e.value; }).observe({ type: 'layout-shift', buffered: true });
      new PerformanceObserver((l) => { for (const e of l.getEntries()) w.__ux.lcp = e.startTime; }).observe({ type: 'largest-contentful-paint', buffered: true });
      new PerformanceObserver((l) => { for (const e of l.getEntries()) w.__ux.longTasks += e.duration; }).observe({ type: 'longtask', buffered: true });
    } catch (e) { /* older browser */ }
  }, scheme);
  return { context, page: await context.newPage() };
}

async function pageMetrics(page: Page) {
  return page.evaluate(() => {
    const w = window as any;
    const nav = performance.getEntriesByType('navigation')[0] as PerformanceNavigationTiming;
    const resources = performance.getEntriesByType('resource') as PerformanceResourceTiming[];
    return {
      ttfb: nav ? nav.responseStart : 0,
      lcp: w.__ux.lcp,
      cls: w.__ux.cls,
      longTasks: w.__ux.longTasks,
      requests: resources.length + 1,
      kilobytes: (resources.reduce((a, r) => a + (r.decodedBodySize || 0), 0) + (nav ? nav.decodedBodySize : 0)) / 1024,
      domNodes: document.getElementsByTagName('*').length,
    };
  });
}

/**
 * Runs one audit step; if it breaks, the failure goes into the report as an error and the audit carries
 * on with the next step (the steps share one report, so they run serially and must not stop each other).
 */
function step(title: string, body: (args: { browser: Browser; baseURL?: string }) => Promise<void>) {
  test(title, async ({ browser, baseURL }) => {
    try {
      await body({ browser, baseURL });
    } catch (e) {
      report.finding('error', 'audit', title, `the step stopped: ${(e as Error).message.split('\n')[0]}`);
    }
  });
}

/** Times an action until a condition holds (ms). */
async function timed(action: () => Promise<unknown>, until: () => Promise<unknown>) {
  const start = Date.now();
  await action();
  await until();
  return Date.now() - start;
}

test.beforeAll(async ({ browser }) => {
  report.reset();
  const { context, page } = await open(browser, 'administrator', 'desktop');
  await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
  const id = (await page.locator('.bitstream-feed > .bit-card').first().getAttribute('id'))?.replace('bit-', '');
  const tag = await page.locator('.bitstream-feed .bitstream-hashtag-link').first().getAttribute('href').catch(() => null);
  await context.close();
  pages = { feed: '/bitstream/', 'site home': '/', 'feed with Settings open': '/bitstream/?show_settings=1' };
  if (id) pages["a bit's page"] = `/?p=${id}`;
  if (tag) { const u = new URL(tag, 'http://x'); pages['hashtag filter'] = u.pathname + u.search; }
});

test.afterAll(() => {
  report.write();
  console.log(`\nUX audit report: ${path.join(report.reportDir, 'report.md')} (screenshots: index.html)`);
});

step('every page, size and scheme: screenshot, speed, errors, layout', async ({ browser, baseURL }) => {
  const origin = new URL(baseURL!).origin;
  for (const role of ['administrator', 'visitor'] as Role[]) {
    for (const device of Object.keys(DEVICES) as DeviceName[]) {
      for (const scheme of ['light', 'dark'] as const) {
        for (const [name, url] of Object.entries(pages)) {
          if (role === 'visitor' && name === 'feed with Settings open') continue;
          const { context, page } = await open(browser, role, device, scheme);
          const health = watchPageHealth(page, origin);
          const where = `${name} — ${role}, ${device}, ${scheme}`;
          await page.goto(url, { waitUntil: 'load' });
          await page.waitForTimeout(800);
          await page.screenshot({ path: report.shotPath(`${role} ${device}`, `${name} ${scheme}`, `${name}, ${scheme}`) });
          for (const p of await layoutProblems(page)) report.finding('error', 'layout', where, p);
          for (const p of health) report.finding('error', 'errors', where, p);
          // Speed: once per page and role, on a phone in light (a fresh browser: empty cache).
          if (device === 'phone' && scheme === 'light') {
            const m = await pageMetrics(page);
            const b = budgets.page;
            report.measure('page speed', `${name} (${role}) LCP`, m.lcp, 'ms', b.lcp);
            report.measure('page speed', `${name} (${role}) layout shift`, m.cls, '', b.cls);
            report.measure('page speed', `${name} (${role}) long tasks`, m.longTasks, 'ms', b.longTasks);
            report.measure('page speed', `${name} (${role}) server response`, m.ttfb, 'ms');
            report.measure('page weight', `${name} (${role}) requests`, m.requests, '', b.requests[role]);
            report.measure('page weight', `${name} (${role}) size`, m.kilobytes, ' KB', b.kilobytes[role]);
            report.measure('page weight', `${name} (${role}) DOM elements`, m.domNodes, '', b.domNodes[role]);
          }
          await context.close();
        }
      }
    }
  }
});

step('layers: theme menu, sheets, screens and dialogs on every size', async ({ browser }) => {
  const themeMenu = '.wp-block-navigation__responsive-container-open, button.menu-toggle';
  const states: { name: string; mobileOnly?: boolean; desktopOnly?: boolean; present?: string; open: (p: Page) => Promise<void> }[] = [
    { name: 'theme menu', mobileOnly: true, present: themeMenu, open: async (p) => p.locator(themeMenu).filter({ visible: true }).first().click() },
    { name: 'More sheet', mobileOnly: true, open: async (p) => p.locator('#bs-nav-more').click() },
    { name: 'Search screen', mobileOnly: true, open: async (p) => p.locator('#bs-nav-search').click() },
    { name: 'composer', mobileOnly: true, open: async (p) => p.locator('.bitstream-compose-fab').click() },
    { name: 'About dialog', mobileOnly: true, open: async (p) => { await p.locator('#bs-nav-more').click(); await p.locator('#bs-more-about-trigger').click(); } },
    { name: 'Drafts', desktopOnly: true, open: async (p) => p.locator('[data-composer-modal-trigger="drafts"]').filter({ visible: true }).first().click() },
    { name: 'share popover', open: async (p) => p.locator('.bitstream-feed > .bit-card .bit-share').first().click() },
    { name: 'delete confirmation', open: async (p) => p.locator('.bitstream-feed > .bit-card .bit-delete').first().click() },
    { name: 'mood popover', desktopOnly: true, open: async (p) => p.locator('[data-composer-popover-trigger="mood"]').filter({ visible: true }).first().click() },
    { name: 'emoji picker', desktopOnly: true, open: async (p) => p.locator('.bs-insert-emoji-btn').filter({ visible: true }).first().click() },
  ];
  for (const device of Object.keys(DEVICES) as DeviceName[]) {
    const mobile = device !== 'desktop';
    for (const state of states) {
      if ((state.mobileOnly && !mobile) || (state.desktopOnly && mobile)) continue;
      const { context, page } = await open(browser, 'administrator', device);
      const where = `${state.name} — ${device}`;
      await page.goto('/bitstream/', { waitUntil: 'load' });
      // Not every layer exists at every size (e.g. the theme shows its full menu on a tablet).
      if (state.present && !(await page.locator(state.present).filter({ visible: true }).count())) {
        await context.close();
        continue;
      }
      try {
        await state.open(page);
      } catch (e) {
        report.finding('warn', 'layers', where, `could not open it: ${(e as Error).message.split('\n')[0]}`);
        await context.close();
        continue;
      }
      await page.waitForTimeout(500);
      await page.screenshot({ path: report.shotPath(`layers ${device}`, state.name, state.name) });
      const r = await overlayLeaks(page, ['.bitstream-toast']);
      if (r.overlay && Object.keys(r.leaks).length) {
        report.finding('error', 'layers', where, `shows through ${r.overlay}: ${JSON.stringify(r.leaks)}`);
      }
      for (const p of await layoutProblems(page)) report.finding('error', 'layout', where, p);
      for (const p of await misplacedFixedLayers(page)) report.finding('error', 'layers', where, p);
      // Every layer closes with Escape.
      const before = await page.screenshot();
      await page.keyboard.press('Escape');
      await page.waitForTimeout(400);
      if (Buffer.compare(before, await page.screenshot()) === 0) report.finding('warn', 'keyboard', where, 'Escape does not close it');
      await context.close();
    }
  }
});

step('journeys: how long common actions take', async ({ browser }) => {
  const j = budgets.journey;
  for (const device of ['desktop', 'phone'] as DeviceName[]) {
    const mobile = device === 'phone';
    const { context, page } = await open(browser, 'administrator', device);
    await page.goto('/bitstream/', { waitUntil: 'load' });
    const card = page.locator('.bitstream-feed > .bit-card').first();
    const editor = page.locator('#bitstream-quick-bit-content');

    if (mobile) {
      report.measure('journeys', `open composer (${device})`, await timed(
        () => page.locator('.bitstream-compose-fab').click(),
        () => expect(editor).toBeVisible()), 'ms', j['open composer']);
      await page.keyboard.press('Escape');
      await expect(editor).toBeHidden();
    }

    report.measure('journeys', `open share popover (${device})`, await timed(
      () => card.locator('.bit-share').click(),
      () => expect(page.locator('.bitstream-share-popover')).toBeVisible()), 'ms', j['open share popover']);
    await page.keyboard.press('Escape');

    if (await card.locator('.bit-comment-toggle').count()) {
      report.measure('journeys', `open comments (${device})`, await timed(
        () => card.locator('.bit-comment-toggle').click(),
        () => expect(card.locator('.bit-comments')).toHaveClass(/\bopen\b/)), 'ms', j['open comments']);
      await card.locator('.bit-comment-toggle').click();
    }

    const like = card.locator('.bit-like');
    const liked = /\bliked\b/.test((await like.getAttribute('class')) || '');
    report.measure('journeys', `like (${device})`, await timed(
      () => like.click(),
      () => page.waitForResponse((r) => r.url().includes('admin-ajax.php'))), 'ms', j['like']);
    if (!liked) await like.click(); // put it back
    await page.waitForTimeout(500);

    const media = page.locator('.bitstream-feed .bit-card-content img:not(.emoji), .bitstream-feed .bit-card-media-gallery img').first();
    if (await media.count()) {
      await media.scrollIntoViewIfNeeded();
      report.measure('journeys', `open lightbox (${device})`, await timed(
        () => media.click(),
        () => expect(page.locator('.bitstream-lightbox')).toBeVisible()), 'ms', j['open lightbox']);
      await page.keyboard.press('Escape');
    }

    const trigger = page.locator('.bitstream-scroll-trigger');
    if (await trigger.count()) {
      const before = await page.locator('.bitstream-feed > .bit-card').count();
      report.measure('journeys', `load next page (${device})`, await timed(
        async () => { await trigger.scrollIntoViewIfNeeded(); },
        () => expect.poll(() => page.locator('.bitstream-feed > .bit-card').count(), { timeout: 15000 }).toBeGreaterThan(before)), 'ms', j['load next page']);
    }

    // Search: a word from the first bit.
    await page.goto('/bitstream/', { waitUntil: 'load' });
    const word = ((await card.locator('.bit-card-content').innerText()).match(/[A-Za-z]{5,}/) || ['bit'])[0];
    if (mobile) await page.locator('#bs-nav-search').click();
    const box = page.locator('input[name="bitstream_search"]').filter({ visible: true }).first();
    await box.fill(word);
    report.measure('journeys', `search (${device})`, await timed(
      () => box.press('Enter'),
      () => page.waitForLoadState('load')), 'ms', j['search']);

    // Publish a bit, then delete it.
    await page.goto('/bitstream/', { waitUntil: 'load' });
    if (mobile) await page.locator('.bitstream-compose-fab').click();
    const text = `UX audit ${device} ${Date.now()}`;
    await editor.click();
    await page.keyboard.type(text);
    report.measure('journeys', `publish a bit (${device})`, await timed(
      () => page.locator('.bitstream-composer-submit').click(),
      () => expect(page.locator('.bit-card', { hasText: text })).toBeVisible({ timeout: 20000 })), 'ms', j['publish a bit']);
    await deleteBit(page, page.locator('.bit-card', { hasText: text }).first());
    await context.close();
  }
});

step('accessibility (axe-core, WCAG 2.2 AA) and the theme\'s text on BitStream pages', async ({ browser }) => {
  for (const role of ['administrator', 'visitor'] as Role[]) {
    for (const scheme of ['light', 'dark'] as const) {
      for (const [name, url] of Object.entries(pages)) {
        if (role === 'visitor' && name === 'feed with Settings open') continue;
        const { context, page } = await open(browser, role, 'phone', scheme);
        await page.goto(url, { waitUntil: 'load' });
        await page.waitForTimeout(400);
        const where = `${name} — ${role}, ${scheme}`;
        const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
        for (const v of result.violations) {
          // Text contrast is reported below, with the accent left out.
          if (v.id === 'color-contrast') continue;
          const targets = v.nodes.slice(0, 4).map((n) => n.target.join(' ')).join('; ');
          report.finding('warn', 'accessibility', where, `${v.id} (${v.impact}, ${v.nodes.length}×): ${v.help} — ${targets}`);
        }
        // Everything on the page, theme included: BitStream may have changed the page's background.
        for (const c of await lowContrastText(page, ['body'])) report.finding('warn', 'readability', where, c);
        await context.close();
      }
    }
  }
});

step('awkward content: long words, links, hashtags, right-to-left text, emoji', async ({ browser }) => {
  const { context, page } = await open(browser, 'administrator', 'desktop');
  await page.goto('/bitstream/', { waitUntil: 'load' });
  const marker = `UXSTRESS${Date.now()}`;
  const text = `${marker} Supercalifragilisticexpialidocious_${'a'.repeat(80)} https://example.com/${'very/long/path/'.repeat(8)}end `
    + `#averyveryveryveryverylonghashtagwithoutanybreaks مرحبا بالعالم هذا نص عربي طويل ${'🎉'.repeat(30)}`;
  await page.locator('#bitstream-quick-bit-content').click();
  await page.keyboard.type(text);
  await page.locator('.bitstream-composer-submit').click();
  await page.waitForURL(/highlight_bit=/, { timeout: 20000 });
  await context.close();

  for (const device of Object.keys(DEVICES) as DeviceName[]) {
    for (const scheme of ['light', 'dark'] as const) {
      const v = await open(browser, 'administrator', device, scheme);
      await v.page.goto('/bitstream/', { waitUntil: 'load' });
      const card = v.page.locator('.bit-card', { hasText: marker }).first();
      await expect(card).toBeVisible();
      await card.scrollIntoViewIfNeeded();
      await card.screenshot({ path: report.shotPath('awkward content', `${device} ${scheme}`, `${device}, ${scheme}`) });
      const sticking = await card.evaluate((c) => {
        const cr = c.getBoundingClientRect();
        return Array.from(c.querySelectorAll('*')).filter((e) => {
          const r = e.getBoundingClientRect();
          return r.width > 0 && (r.right > cr.right + 1 || r.left < cr.left - 1);
        }).map((e) => `${e.tagName.toLowerCase()}.${String((e as HTMLElement).className).split(' ')[0]}`);
      });
      if (sticking.length) report.finding('error', 'awkward content', `${device}, ${scheme}`, `sticks out of the card: ${[...new Set(sticking)].join(', ')}`);
      for (const p of await layoutProblems(v.page)) report.finding('error', 'awkward content', `${device}, ${scheme}`, p);
      await v.context.close();
    }
  }
  const cleanup = await open(browser, 'administrator', 'desktop');
  await cleanup.page.goto('/bitstream/', { waitUntil: 'load' });
  await deleteBit(cleanup.page, cleanup.page.locator('.bit-card', { hasText: marker }).first());
  await cleanup.context.close();
});

step('slow phone: 4× slower CPU on a fast 3G connection', async ({ browser }) => {
  for (const role of ['administrator', 'visitor'] as Role[]) {
    const { context, page } = await open(browser, role, 'phone');
    const cdp = await context.newCDPSession(page);
    await cdp.send('Emulation.setCPUThrottlingRate', { rate: 4 });
    await cdp.send('Network.enable');
    await cdp.send('Network.emulateNetworkConditions', {
      offline: false, latency: 150, downloadThroughput: 1.6 * 1024 * 1024 / 8, uploadThroughput: 750 * 1024 / 8,
    });
    const start = Date.now();
    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded', timeout: 120000 });
    // Usable: the first card is there and the bottom nav answers.
    await expect(page.locator('.bitstream-feed > .bit-card').first()).toBeVisible({ timeout: 60000 });
    await page.locator('#bs-nav-more').click({ timeout: 60000 });
    await expect(page.locator('#bs-more-sheet')).toBeVisible({ timeout: 60000 });
    const usable = Date.now() - start;
    await page.waitForLoadState('load', { timeout: 120000 });
    const m = await pageMetrics(page);
    report.measure('slow phone', `feed (${role}) LCP`, m.lcp, 'ms', budgets.slowPhone.lcp, true);
    report.measure('slow phone', `feed (${role}) usable after`, usable, 'ms', budgets.slowPhone.feedUsable, true);
    await context.close();
  }
});

test('no errors in the report', () => {
  const errors = report.errors();
  expect(errors.map((e) => `${e.area} | ${e.where} | ${e.message}`)).toEqual([]);
});
