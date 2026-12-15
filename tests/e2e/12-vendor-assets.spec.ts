import { test, expect } from '@playwright/test';

/**
 * Bundled third-party libraries (assets/vendor/, managed by tools/vendor/sync.mjs):
 * scripts/data are served by the plugin, only Twemoji *images* come from the pinned jsDelivr release.
 */
test.describe('Bundled Vendor Assets (v4.0.0)', () => {
  test('serves Twemoji script and vendor data locally with a pinned image release', async ({ page }) => {
    const cdnCode: string[] = [];
    page.on('request', (req) => {
      const u = req.url();
      if (/cdnjs\.cloudflare\.com|cdn\.jsdelivr\.net\/npm\//.test(u)) cdnCode.push(u);
    });

    await page.goto('/bitstream/', { waitUntil: 'networkidle' });

    const info = await page.evaluate(() => ({
      vendor: (window as any).bitstream_ajax?.vendor,
      twemojiScripts: [...document.scripts].map((s) => s.src).filter((s) => /twemoji/i.test(s)),
    }));

    expect(info.twemojiScripts.length).toBe(1);
    expect(info.twemojiScripts[0]).toContain('/plugins/bitstream/assets/vendor/twemoji/twemoji.min.js');

    // Image base is pinned to an exact Twemoji release, never @latest
    expect(info.vendor.twemoji_base).toMatch(/^https:\/\/cdn\.jsdelivr\.net\/gh\/jdecked\/twemoji@v\d+\.\d+\.\d+\/assets\/$/);
    for (const key of ['emoji_data', 'fa_icons', 'html_to_image']) {
      expect(info.vendor[key], key).toContain('/plugins/bitstream/assets/vendor/');
    }

    // No library code or data pulled from a CDN
    expect(cdnCode).toEqual([]);

    // Icon catalogue for the ReBit icon picker is generated and non-empty
    const icons = await (await page.request.get(info.vendor.fa_icons)).json();
    for (const style of ['solid', 'regular', 'brands']) expect(icons[style].length, style).toBeGreaterThan(100);
  });

  test('emoji picker renders every category without broken Twemoji images', async ({ page }) => {
    test.setTimeout(120_000);
    await page.goto('/bitstream/', { waitUntil: 'networkidle' });

    const trigger = page.locator('.bs-insert-emoji-btn').filter({ visible: true }).first();
    await expect(trigger).toBeVisible();
    await trigger.click();

    // Two picker instances exist (mood + text); work inside the one that opened
    const picker = page.locator('.bs-emoji-picker').filter({ visible: true }).first();
    await expect(picker).toBeVisible({ timeout: 10_000 });
    const tabs = picker.locator('.bs-emoji-tab:not([data-category="recent"])');
    await expect(tabs.first()).toBeVisible({ timeout: 10_000 });
    const count = await tabs.count();
    expect(count).toBeGreaterThan(5);

    const broken: string[] = [];
    let total = 0;
    for (let i = 0; i < count; i++) {
      await tabs.nth(i).click();
      // Wait for this category's images to settle (loaded or failed)
      const grid = await picker.elementHandle();
      await page.waitForFunction((root) => {
        const imgs = [...root!.querySelectorAll<HTMLImageElement>('.bs-emoji-btn img')].filter((img) => img.offsetParent !== null);
        return imgs.length > 0 && imgs.every((img) => img.complete);
      }, grid, { timeout: 30_000 });
      const result = await picker.evaluate((root) => {
        const imgs = [...root.querySelectorAll<HTMLImageElement>('.bs-emoji-btn img')].filter((img) => img.offsetParent !== null);
        return { n: imgs.length, bad: imgs.filter((img) => img.naturalWidth === 0).map((img) => img.src) };
      });
      total += result.n;
      broken.push(...result.bad);
    }

    expect(total).toBeGreaterThan(1500);
    expect(broken).toEqual([]);
  });
});
