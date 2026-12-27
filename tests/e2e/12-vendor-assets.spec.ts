import { test, expect } from '@playwright/test';

/** Makes WordPress's emoji script believe the browser cannot draw new emoji, as in Firefox on Linux. */
const oldEmojiBrowser = () => sessionStorage.setItem('wpEmojiSettingsSupports', JSON.stringify({
  timestamp: Date.now(), supportTests: { flag: false, emoji: false },
}));

/**
 * Bundled third-party libraries (assets/vendor/, managed by tools/vendor/sync.mjs):
 * scripts, data and the Twemoji font are all served by the plugin.
 */
test.describe('Bundled Vendor Assets (v4.0.0)', () => {
  test('serves the Twemoji font and vendor data locally', async ({ page }) => {
    const cdnCode: string[] = [];
    page.on('request', (req) => {
      const u = req.url();
      if (/cdnjs\.cloudflare\.com|cdn\.jsdelivr\.net|s\.w\.org\/images\/core\/emoji/.test(u)) cdnCode.push(u);
    });

    await page.goto('/bitstream/', { waitUntil: 'networkidle' });

    const info = await page.evaluate(() => ({
      vendor: (window as any).bitstream_ajax?.vendor,
      font: [...document.fonts].filter((f) => f.family.replace(/"/g, '') === 'BitStream Twemoji').length,
    }));

    expect(info.font).toBe(1);
    const font = await page.evaluate(async () => {
      await document.fonts.load('20px "BitStream Twemoji"', '😀');
      return performance.getEntriesByType('resource').map((e) => e.name).filter((n) => n.includes('.woff2') && n.includes('twemoji'));
    });
    expect(font.length).toBe(1);
    expect(font[0]).toContain('/plugins/bitstream/assets/vendor/twemoji/twemoji.woff2?ver=');
    for (const key of ['emoji_data', 'fa_icons', 'html_to_image']) {
      expect(info.vendor[key], key).toContain('/plugins/bitstream/assets/vendor/');
    }

    // No library code or data pulled from a CDN
    expect(cdnCode).toEqual([]);

    // Icon catalogue for the ReBit icon picker is generated and non-empty
    const icons = await (await page.request.get(info.vendor.fa_icons)).json();
    for (const style of ['solid', 'regular', 'brands']) expect(icons[style].length, style).toBeGreaterThan(100);
  });

  test('emoji picker draws every category with the Twemoji font', async ({ page }) => {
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

    // Every glyph of the font is as wide as the text is high. An emoji the font cannot draw falls
    // back to another font or splits into its parts, and is then wider.
    await page.evaluate(() => document.fonts.load('22px "BitStream Twemoji"', '😀'));
    const wrong: string[] = [];
    let total = 0;
    for (let i = 0; i < count; i++) {
      await tabs.nth(i).click();
      await expect(picker.locator('.bs-emoji-grid:not([hidden]) .bs-emoji-btn').first()).toBeVisible();
      const result = await picker.evaluate((root) => {
        const all = [...root.querySelectorAll<HTMLElement>('.bs-emoji-grid:not([hidden]) .bitstream-emoji')];
        const size = parseFloat(getComputedStyle(all[0]).fontSize);
        return { n: all.length, bad: all.filter((el) => Math.abs(el.getBoundingClientRect().width - size) > 0.6).map((el) => el.textContent || '') };
      });
      total += result.n;
      wrong.push(...result.bad);
    }

    expect(total).toBeGreaterThan(1500);
    expect(wrong).toEqual([]);
  });

  test('emoji typed in the composer use the Twemoji font, other text does not', async ({ page }) => {
    // No emoji elsewhere on the page: they use the same file, which would then be loaded already.
    await page.route(/bitstream-emoji\.js/, (route) => route.fulfill({
      contentType: 'text/javascript',
      body: 'window.BitStream = window.BitStream || {}; BitStream.parseEmojis = () => {}; BitStream.emojiSpan = () => document.createElement("span");',
    }));
    await page.goto('/bitstream/', { waitUntil: 'networkidle' });
    const face = () => page.evaluate(() => {
      const font = [...document.fonts].find((f) => f.family.includes('BitStream Twemoji Text'));
      return `${font?.status} ${font?.display}`;
    });
    const editor = page.locator('#bitstream-quick-bit-content');
    // Loaded with the page, before it is needed. "swap": anything else hides all the text while it loads.
    await expect.poll(face).toBe('loaded swap');
    await editor.click();
    await page.keyboard.type('Plain 0123 # * © ™ → ');
    await page.keyboard.insertText('👩🏽‍💻');

    // Drawn as one emoji, as wide as the text is high; the text box holds plain text.
    const drawn = await editor.evaluate((el) => {
      const node = el.lastChild as Text;
      const range = document.createRange();
      range.setStart(node, node.data.indexOf('👩'));
      range.setEnd(node, node.data.length);
      return [range.getBoundingClientRect().width / parseFloat(getComputedStyle(el).fontSize), el.childElementCount];
    });
    expect(drawn[0]).toBeCloseTo(1, 1);
    expect(drawn[1]).toBe(0);
  });

  test('typing emoji keeps the cursor in place where WordPress would swap them for images', async ({ page }) => {
    await page.addInitScript(oldEmojiBrowser);
    await page.goto('/bitstream/', { waitUntil: 'networkidle' });
    const editor = page.locator('#bitstream-quick-bit-content');
    await editor.click();
    // A pause after each step, as WordPress reacts to the change afterwards.
    for (const text of ['Hello 😀 #tag ', 'more ', '🎉', ' end']) {
      await page.keyboard.insertText(text);
      await page.waitForTimeout(150);
    }
    expect(await page.evaluate(() => {
      const el = document.querySelector('#bitstream-quick-bit-content') as HTMLElement;
      return [(window as any).BitStream.Editor.getEditorValue(el).replace(/\u00a0/g, ' '), el.querySelectorAll('img').length];
    })).toEqual(['Hello 😀 #tag more 🎉 end', 0]);
  });
});

test.describe('Emoji for visitors', () => {
  test.use({ storageState: { cookies: [], origins: [] } });

  test('only emoji are wrapped, and WordPress does not turn them into images', async ({ page }) => {
    await page.addInitScript(oldEmojiBrowser);
    await page.goto('/bitstream/', { waitUntil: 'load' });
    // Before WordPress 6.2 its emoji script ignores the marker, so BitStream leaves the script out.
    if (/wp-emoji-(loader|release|settings)/.test(await page.content())) {
      await page.waitForFunction(() => Boolean((window as any).wp?.emoji && (window as any).twemoji));
    }

    const result = await page.evaluate(async () => {
      const box = document.createElement('div');
      box.innerHTML = 'Plain 123 #tag * © ® ™ → ❤\uFE0E, then 😀 ❤️ ☎ 1️⃣ #️⃣ 🇦🇷 🏴󠁧󠁢󠁳󠁣󠁴󠁿 🏳️‍🌈 👩🏽‍💻 👍🏿 <b>🎉</b>'
        + '<div contenteditable="true"><i>😀</i></div>';
      const text = box.textContent;
      const parse = (window as any).BitStream.parseEmojis;
      parse(box);
      parse(box); // a second pass changes nothing
      document.body.appendChild(box);
      await new Promise((r) => setTimeout(r, 500));
      // Images WordPress made first become text again.
      const late = document.createElement('p');
      late.innerHTML = 'x <img class="emoji" alt="🥳" src="data:,">';
      parse(late);
      const out = {
        same: box.firstChild!.textContent === text!.slice(0, box.firstChild!.textContent!.length),
        emoji: [...box.querySelectorAll('.bitstream-emoji')].map((el) => el.textContent),
        images: box.querySelectorAll(':scope > img, b img, .bitstream-emoji img').length,
        late: [late.textContent, late.querySelectorAll('img').length],
        page: document.querySelectorAll('.bit-card img.emoji').length,
      };
      box.remove();
      return out;
    });
    // In a card too, the theme's text font does not win over the emoji font.
    const family = await page.locator('.bit-card').first().evaluate((card) => {
      const text = document.createElement('span');
      text.textContent = 'Hi 😀';
      card.querySelector('.bit-card-content')!.append(text);
      (window as any).BitStream.parseEmojis(text);
      const of = (el: Element) => getComputedStyle(el).fontFamily;
      const found = [of(text), of(text.querySelector('.wp-exclude-emoji')!)];
      text.remove();
      return found;
    });
    expect(family[0]).not.toContain('Twemoji');
    expect(family[1]).toContain('BitStream Twemoji');
    expect(result.emoji).toEqual(['😀', '❤️', '☎', '1️⃣', '#️⃣', '🇦🇷', '🏴󠁧󠁢󠁳󠁣󠁴󠁿', '🏳️‍🌈', '👩🏽‍💻', '👍🏿', '🎉']);
    expect(result).toMatchObject({ same: true, images: 0, late: ['x 🥳', 0], page: 0 });
  });
});
