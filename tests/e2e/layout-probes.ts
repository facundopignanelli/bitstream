import { Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

/**
 * Generic checks for visual glitches, shared by the site-integration and layout specs (24, 25) and the
 * UX audit (tests/ux/). They look at what is on screen, not at BitStream's own markup, so they also catch
 * problems between BitStream and the theme (a BitStream bar on top of the theme's menu, the theme's text
 * unreadable on BitStream's dark page…).
 */

/** Short CSS-like name for an element in failure messages (tag#id.class1.class2), as page-side source. */
const DESCRIBE = `(el) => {
  if (!el) return 'null';
  let s = el.tagName.toLowerCase();
  if (el.id) s += '#' + el.id;
  const cls = (typeof el.className === 'string' ? el.className : '').trim().split(/\\s+/).filter(Boolean).slice(0, 2);
  if (cls.length) s += '.' + cls.join('.');
  return s;
}`;

export type OverlayReport = { overlay: string | null; leaks: Record<string, number> };

/**
 * Finds the layer on top of the page (a fixed element covering at least 40% of the viewport that is hit
 * at its own centre) and samples a grid of points inside it, a little in from its edges (rounded corners).
 * Every point must hit the layer itself: anything else that shows through (the bottom nav over the
 * theme's menu, the admin bar over a dialog, a FAB over a sheet…) is reported in `leaks`, by the fixed
 * or sticky element it belongs to, with the number of points it covered.
 * `allow` lists selectors that may legitimately sit on top (e.g. a toast).
 */
export async function overlayLeaks(page: Page, allow: string[] = []): Promise<OverlayReport> {
  return page.evaluate(({ allow, describeSrc }) => {
    const describe = eval(describeSrc) as (el: Element | null) => string;
    const vw = innerWidth, vh = innerHeight;
    const candidates: { el: Element; r: DOMRect }[] = [];
    for (const el of Array.from(document.querySelectorAll('body *'))) {
      const cs = getComputedStyle(el);
      if (cs.position !== 'fixed' || cs.display === 'none' || cs.visibility === 'hidden' || +cs.opacity === 0) continue;
      const r = el.getBoundingClientRect();
      const w = Math.max(0, Math.min(r.right, vw) - Math.max(r.left, 0));
      const h = Math.max(0, Math.min(r.bottom, vh) - Math.max(r.top, 0));
      if (w * h >= 0.4 * vw * vh) candidates.push({ el, r });
    }
    let top: { el: Element; r: DOMRect } | null = null;
    for (const c of candidates) {
      const cx = (Math.max(c.r.left, 0) + Math.min(c.r.right, vw)) / 2;
      const cy = (Math.max(c.r.top, 0) + Math.min(c.r.bottom, vh)) / 2;
      const hit = document.elementFromPoint(cx, cy);
      if (hit && c.el.contains(hit) && (!top || c.el.contains(top.el) === false)) top = c;
    }
    if (!top) return { overlay: null, leaks: {} };
    // A grid inside the layer, plus lines 2px in from each edge (a strip of the page showing along an
    // edge), keeping 24px away from the corners, which may be rounded.
    const inset = 24;
    const L = Math.max(top.r.left, 0), R = Math.min(top.r.right, vw), T = Math.max(top.r.top, 0), B = Math.min(top.r.bottom, vh);
    const points: [number, number][] = [];
    for (let i = 0; i <= 12; i++) {
      const x = L + inset + (R - L - 2 * inset) * i / 12;
      points.push([x, T + 2], [x, B - 2]);
      for (let j = 0; j <= 24; j++) points.push([x, T + inset + (B - T - 2 * inset) * j / 24]);
    }
    for (let j = 0; j <= 24; j++) {
      const y = T + inset + (B - T - 2 * inset) * j / 24;
      points.push([L + 2, y], [R - 2, y]);
    }
    const leaks: Record<string, number> = {};
    for (const [x, y] of points) {
      const hit = document.elementFromPoint(x, y);
      if (!hit || top.el.contains(hit) || allow.some((s) => hit.closest(s))) continue;
      let owner: Element | null = hit;
      while (owner && owner !== document.body) {
        const pos = getComputedStyle(owner).position;
        if (pos === 'fixed' || pos === 'sticky') break;
        owner = owner.parentElement;
      }
      const name = describe(owner && owner !== document.body ? owner : hit);
      leaks[name] = (leaks[name] || 0) + 1;
    }
    return { overlay: describe(top.el), leaks };
  }, { allow, describeSrc: DESCRIBE });
}

/**
 * BitStream's visible fixed layers (bottom nav, compose button, screens, sheets, dialogs) that are not where
 * their own top/bottom put them — typically moved by a margin from the theme's layout rules, which leaves a
 * strip of the page showing at the edge of a full-screen layer. Call it once animations have finished.
 */
export async function misplacedFixedLayers(page: Page): Promise<string[]> {
  return page.evaluate((describeSrc) => {
    const describe = eval(describeSrc) as (el: Element | null) => string;
    const out: string[] = [];
    for (const el of Array.from(document.querySelectorAll('[class*="bitstream"], [id^="bs-"]'))) {
      const cs = getComputedStyle(el);
      if (cs.position !== 'fixed' || cs.display === 'none' || cs.visibility === 'hidden' || cs.transform !== 'none') continue;
      const r = el.getBoundingClientRect();
      if (!r.width || !r.height) continue;
      const off: string[] = [];
      if (cs.top !== 'auto' && Math.abs(r.top - parseFloat(cs.top)) > 1) off.push(`top ${Math.round(r.top - parseFloat(cs.top))}px`);
      if (cs.bottom !== 'auto' && Math.abs((innerHeight - r.bottom) - parseFloat(cs.bottom)) > 1) off.push(`bottom ${Math.round(parseFloat(cs.bottom) - (innerHeight - r.bottom))}px`);
      if (off.length) out.push(`${describe(el)} is off its position (${off.join(', ')}; margin ${cs.margin})`);
    }
    return out;
  }, DESCRIBE);
}

/** Horizontal overflow, elements sticking out of the viewport, and images that failed to load. */
export async function layoutProblems(page: Page): Promise<string[]> {
  return page.evaluate((describeSrc) => {
    const describe = eval(describeSrc) as (el: Element | null) => string;
    const problems: string[] = [];
    const vw = document.documentElement.clientWidth;
    const overflow = document.documentElement.scrollWidth - vw;
    if (overflow > 1) {
      const wide: string[] = [];
      for (const el of Array.from(document.querySelectorAll('body *'))) {
        const r = el.getBoundingClientRect();
        if (!r.width || !r.height || (r.right <= vw + 1 && r.left >= -1)) continue;
        let clipped = false;
        for (let p = el.parentElement; p && p !== document.body; p = p.parentElement) {
          if (getComputedStyle(p).overflowX !== 'visible') { clipped = true; break; }
        }
        if (!clipped) wide.push(`${describe(el)} [${Math.round(r.left)}…${Math.round(r.right)}]`);
      }
      problems.push(`page scrolls sideways by ${overflow}px: ${wide.slice(0, 5).join(', ')}`);
    }
    for (const img of Array.from(document.images)) {
      // Images without a source yet (placeholders the scripts fill in) do not count.
      if (!img.getAttribute('src') || img.hidden || !img.complete || img.naturalWidth > 0) continue;
      if (getComputedStyle(img).display === 'none') continue;
      problems.push(`broken image ${img.currentSrc || img.src} in ${describe(img.parentElement)}`);
    }
    return problems;
  }, DESCRIBE);
}

/**
 * Links, buttons and fields that sit under BitStream's fixed bars (bottom nav, compose button) once the
 * page is scrolled to its end, where nothing should be hidden any more.
 */
export async function controlsUnderFixedBars(page: Page): Promise<string[]> {
  await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
  await page.waitForTimeout(300);
  return page.evaluate((describeSrc) => {
    const describe = eval(describeSrc) as (el: Element | null) => string;
    const bars = Array.from(document.querySelectorAll('.bitstream-bottom-nav, .bitstream-compose-fab'))
      .filter((b) => getComputedStyle(b).display !== 'none');
    const out: string[] = [];
    for (const el of Array.from(document.querySelectorAll('a[href], button, input, textarea, select'))) {
      if (bars.some((b) => b.contains(el))) continue;
      const r = el.getBoundingClientRect();
      if (!r.width || !r.height || getComputedStyle(el).visibility === 'hidden') continue;
      const x = r.left + r.width / 2, y = r.top + r.height / 2;
      if (x < 0 || y < 0 || x > innerWidth || y > innerHeight) continue;
      const hit = document.elementFromPoint(x, y);
      const bar = bars.find((b) => b.contains(hit));
      if (bar) out.push(`${describe(el)} "${(el.textContent || '').trim().slice(0, 30)}" is under ${describe(bar)}`);
    }
    return out;
  }, DESCRIBE);
}

/**
 * On touch screens every control in the given scope must answer a tap within 12px above and below its
 * centre (a 24px target, WCAG 2.2 "Target Size (Minimum)"), whether it is that big or its tap area is
 * extended (e.g. with a pseudo-element).
 */
export async function smallTapTargets(page: Page, scope: string): Promise<string[]> {
  return page.evaluate(({ scope, describeSrc }) => {
    const describe = eval(describeSrc) as (el: Element | null) => string;
    const out = new Set<string>();
    for (const root of Array.from(document.querySelectorAll(scope))) {
      for (const el of Array.from(root.querySelectorAll('a[href], button, [role="button"]'))) {
        const r = el.getBoundingClientRect();
        if (!r.width || !r.height || getComputedStyle(el).visibility === 'hidden') continue;
        // Away from the screen's edges, where fixed headers and the bottom nav may cover the probes.
        if (r.top < 80 || r.bottom > innerHeight - 80) continue;
        // Links inside running text are exempt (WCAG "inline" exception).
        if (el.tagName === 'A' && el.closest('p, li') && !el.closest('[class*="footer"], [class*="actions"]')) continue;
        const cx = r.left + r.width / 2, cy = r.top + r.height / 2;
        // Scrolled under something fixed (the bottom nav, a header): not this control's problem.
        const centre = document.elementFromPoint(cx, cy);
        if (!centre || !(el === centre || el.contains(centre))) continue;
        const ok = [[cx, cy - 11], [cx, cy + 11]].every(([x, y]) => {
          const hit = document.elementFromPoint(x, y);
          return !!hit && (el === hit || el.contains(hit));
        }) && r.width + 8 >= 24;
        if (!ok) out.add(`${describe(el)} ${Math.round(r.width)}×${Math.round(r.height)}`);
      }
    }
    return Array.from(out);
  }, { scope, describeSrc: DESCRIBE });
}

/**
 * Text with too little contrast (axe-core), inside the given selectors. Text drawn in the site's accent
 * colour is left out: the accent is the site owner's choice (the theme or Settings → Colours), not
 * something BitStream can get wrong. Everything else — BitStream's own text, and the theme's text on a
 * page whose background BitStream changed — must be readable.
 */
export async function lowContrastText(page: Page, include: string[]): Promise<string[]> {
  const accent = await page.evaluate(() => {
    const probe = document.createElement('span');
    probe.style.color = 'var(--bitstream-accent)';
    document.body.appendChild(probe);
    const c = getComputedStyle(probe).color;
    probe.remove();
    const m = c.match(/\d+/g) || [];
    return '#' + m.slice(0, 3).map((n) => (+n).toString(16).padStart(2, '0')).join('');
  });
  let builder = new AxeBuilder({ page }).withRules(['color-contrast']);
  const present: string[] = [];
  for (const sel of include) if (await page.locator(sel).count()) present.push(sel);
  if (!present.length) return [];
  for (const sel of present) builder = builder.include(sel);
  const result = await builder.analyze();
  const out: string[] = [];
  for (const v of result.violations) {
    for (const node of v.nodes) {
      const data = (node.any[0]?.data || {}) as { fgColor?: string; bgColor?: string; contrastRatio?: number };
      if ((data.fgColor || '').toLowerCase() === accent.toLowerCase()) continue;
      out.push(`${node.target.join(' ')}: ${data.fgColor} on ${data.bgColor} (${data.contrastRatio}:1)`);
    }
  }
  return out;
}

/**
 * Collects JavaScript errors and failed requests to the site itself while a test runs. Third-party
 * requests (embeds, avatars from other sites) are left out: their failures are not the site's.
 */
export function watchPageHealth(page: Page, origin: string) {
  const problems: string[] = [];
  page.on('pageerror', (e) => problems.push(`JS error: ${e.message}`));
  page.on('console', (m) => {
    // Older WordPress versions' own scripts (jQuery, TinyMCE) still use the retired "unload" event.
    if (/unload is not allowed/.test(m.text()) && !m.location().url.includes('/plugins/bitstream/')) return;
    if (m.type() === 'error' && !/Failed to load resource/.test(m.text())) problems.push(`console error: ${m.text().slice(0, 200)}`);
  });
  page.on('response', (r) => {
    if (r.status() >= 400 && r.url().startsWith(origin)) problems.push(`HTTP ${r.status()} ${r.url()}`);
  });
  page.on('requestfailed', (r) => {
    const reason = r.failure()?.errorText || '';
    if (r.url().startsWith(origin) && !/ERR_ABORTED/.test(reason)) problems.push(`request failed ${r.url()} ${reason}`);
  });
  return problems;
}

/** Visitor light/dark choice, applied before the page's first paint (see BitStream_Colors). */
export async function useScheme(page: Page, scheme: 'light' | 'dark') {
  await page.addInitScript((s) => {
    try { localStorage.setItem('bitstream-color-scheme', s); } catch (e) { /* storage unavailable */ }
  }, scheme);
}
