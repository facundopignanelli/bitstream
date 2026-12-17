import { test, expect } from '@playwright/test';

test.describe('BitStream Dev Stack Connectivity & Auth Smoke Test', () => {
  test('loads /bitstream/ timeline and confirms BitStream assets', async ({ page }) => {
    // Navigate to timeline
    const response = await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    expect(response?.status()).toBe(200);

    // Verify main page title
    await expect(page).toHaveTitle(/BitStream/i);

    // Verify BitStream stylesheet is loaded (the source files, or the release zip's minified bundle)
    const stylesheet = page.locator('link[href*="assets/css/bitstream/base.css"], link[href*="assets/build/bitstream.min.css"]');
    await expect(stylesheet).toBeAttached();

    // Verify window.BitStream namespace is initialized
    const isBitStreamReady = await page.evaluate(() => {
      return typeof (window as any).BitStream !== 'undefined' &&
             typeof (window as any).BitStream.Composer !== 'undefined' &&
             typeof (window as any).BitStream.Timeline !== 'undefined';
    });
    expect(isBitStreamReady).toBe(true);

    // Responsive check: on mobile (<1024px), composer is a full-viewport screen accessed via FAB
    const vp = page.viewportSize();
    if (vp && vp.width < 1024) {
      const fab = page.locator('.bitstream-compose-fab');
      await expect(fab).toBeVisible();
    } else {
      const composer = page.locator('#bitstream-quick-bit-content');
      await expect(composer).toBeVisible();
      const fab = page.locator('.bitstream-compose-fab');
      await expect(fab).toBeHidden();
    }
  });

  test('loads exactly one Font Awesome: the site\'s (official plugin) or the bundled copy', async ({ page }) => {
    const faRequests: string[] = [];
    page.on('request', (req) => {
      if (/font-?awesome|fa-(solid|regular|brands)-\d+\.woff2/i.test(req.url())) faRequests.push(req.url());
    });

    await page.goto('/bitstream/', { waitUntil: 'networkidle' });

    const fa = await page.evaluate(() => (window as any).bitstream_ajax?.font_awesome);
    expect(['site', 'bundled']).toContain(fa?.source);

    const bundledLink = page.locator('link#bitstream-font-awesome-css');
    const bundledRequests = faRequests.filter((u) => u.includes('/plugins/bitstream/assets/vendor/fontawesome/'));

    // BitStream itself never pulls Font Awesome from cdnjs
    expect(faRequests.filter((u) => u.includes('cdnjs.cloudflare.com'))).toEqual([]);

    if (fa.source === 'bundled') {
      // Bundled stylesheet is enqueued under the prefixed handle
      await expect(bundledLink).toBeAttached();
      const href = (await bundledLink.getAttribute('href'))!;
      expect(href).toContain('/plugins/bitstream/assets/vendor/fontawesome/css/all.min.css');

      // Every webfont the bundled stylesheet references ships with the plugin
      const cssUrl = new URL(href, page.url());
      const css = await (await page.request.get(cssUrl.href)).text();
      const fontUrls = [...new Set([...css.matchAll(/url\(([^)]+\.woff2)\)/g)].map((m) => new URL(m[1], cssUrl).href))];
      expect(fontUrls.length).toBeGreaterThan(0);
      for (const url of fontUrls) {
        const res = await page.request.get(url);
        expect(res.status(), url).toBe(200);
      }
    } else {
      // Site provides Font Awesome: BitStream must not load a second copy
      await expect(bundledLink).toHaveCount(0);
      expect(bundledRequests).toEqual([]);
      expect(faRequests.length).toBeGreaterThan(0);
    }

    // A BitStream icon actually renders — as a webfont glyph, or as an inline SVG when the site uses
    // the official plugin's "SVG with JavaScript" technology.
    const rendered = await page.evaluate(async () => {
      await document.fonts.ready;
      if (document.querySelector('svg.svg-inline--fa')) return 'svg';
      const icon = document.querySelector('.fa-solid, .fas');
      return icon ? getComputedStyle(icon).fontFamily : null;
    });
    expect(rendered).toMatch(/^svg$|Font Awesome \d+ (Free|Pro)/);
  });
});
