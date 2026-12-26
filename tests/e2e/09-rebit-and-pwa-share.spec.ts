import { test, expect } from '@playwright/test';
import { deleteBit } from './helpers';
import * as fs from 'fs';
import * as path from 'path';

test.describe('ReBit Publishing, Metadata Editing & PWA Share Target (v3.4.0)', () => {
  test.beforeEach(async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    await page.waitForSelector('#bitstream-quick-bit-content', { state: 'visible' });
  });

  test('edits ReBit OpenGraph metadata in-place before posting', async ({ page }) => {
    const rebitTrigger = page.locator('[data-composer-popover-trigger="rebit"]');
    await rebitTrigger.click();

    const urlInput = page.locator('#bitstream-composer-rebit-popover-input');
    await urlInput.fill('https://wordpress.org');

    const attachBtn = page.locator('#bitstream-composer-rebit-popover-fetch');
    await attachBtn.click();

    // Verify preview card appears
    const previewRebit = page.locator('.bitstream-composer-preview-rebit');
    await expect(previewRebit).toBeVisible({ timeout: 10000 });

    // Click edit metadata button on preview card
    const editMetaBtn = previewRebit.locator('.bitstream-composer-preview-edit[data-composer-edit="rebit"]');
    await expect(editMetaBtn).toBeVisible();
    await editMetaBtn.click();

    // Inline metadata editor should appear
    const inlineMeta = page.locator('#bitstream-composer-rebit-inline-meta');
    await expect(inlineMeta).toBeVisible({ timeout: 5000 });

    // Modify title & description
    const customTitle = `Custom WP Title ${Date.now()}`;
    const titleInput = page.locator('#bitstream-composer-rebit-inline-title');
    await expect(titleInput).toBeVisible({ timeout: 5000 });
    await titleInput.fill(customTitle);

    const descInput = page.locator('#bitstream-composer-rebit-inline-desc');
    await descInput.fill('Custom metadata description from test');

    // Save metadata
    const saveMetaBtn = page.locator('#bitstream-composer-rebit-meta-save');
    await saveMetaBtn.click();

    // Verify inline meta editor is dismissed
    await expect(inlineMeta).toBeHidden();

    // Verify preview card now reflects the custom title
    await expect(previewRebit).toContainText(customTitle);
  });

  test('completes full ReBit publishing lifecycle and verifies rendered timeline card', async ({ page }) => {
    const uniqueCommentary = `Check out WordPress ${Date.now()}`;

    // 1. Attach link via ReBit popover
    const rebitTrigger = page.locator('[data-composer-popover-trigger="rebit"]');
    await rebitTrigger.click();

    const urlInput = page.locator('#bitstream-composer-rebit-popover-input');
    await urlInput.fill('https://wordpress.org');

    const attachBtn = page.locator('#bitstream-composer-rebit-popover-fetch');
    await attachBtn.click();

    const previewRebit = page.locator('.bitstream-composer-preview-rebit');
    await expect(previewRebit).toBeVisible({ timeout: 10000 });

    // 2. Type commentary
    const editor = page.locator('#bitstream-quick-bit-content');
    await editor.click();
    await editor.fill('');
    await page.keyboard.type(uniqueCommentary);

    // 3. Submit ReBit
    const submitBtn = page.locator('.bitstream-composer-submit');
    await submitBtn.click();
    await page.waitForURL(/.*highlight_bit=.*/, { timeout: 10000 });

    // 4. Verify card on timeline
    const rebitCard = page.locator('.bit-card', { hasText: uniqueCommentary }).first();
    await expect(rebitCard).toBeVisible({ timeout: 10000 });

    // Verify the card includes the ReBit link section
    const rebitSection = rebitCard.locator('.bit-rebit-section, .bit-rebit-preview, a[href*="wordpress.org"]');
    await expect(rebitSection.first()).toBeVisible({ timeout: 5000 });

    // 5. Cleanup: delete the test ReBit
    await deleteBit(page, rebitCard);
  });

  test('handles PWA Web Share Target redirect with shared text', async ({ page }) => {
    const sharedText = `PWA Share Target ${Date.now()}`;
    await page.goto(`/bitstream/?share_target=1&shared_text=${encodeURIComponent(sharedText)}`, { waitUntil: 'domcontentloaded' });

    // Verify PWA toast notification appears
    const toast = page.locator('text=Content shared to BitStream!');
    await expect(toast).toBeVisible({ timeout: 5000 });

    // Verify editor is populated with the shared text
    const editor = page.locator('#bitstream-quick-bit-content');
    await expect(editor).toContainText(sharedText);
  });

  test('a link inside shared text becomes the link, and the text keeps the rest (v4.0.0)', async ({ page }) => {
    const words = `Look at this ${Date.now()} 50% off`;
    await page.goto(`/bitstream/?shared_text=${encodeURIComponent(words + ' https://wordpress.org/')}`, { waitUntil: 'domcontentloaded' });

    await expect(page.locator('.bitstream-composer')).toBeVisible();
    await expect(page.locator('#bitstream-composer-rebit-url')).toHaveValue('https://wordpress.org/');
    const editor = page.locator('#bitstream-quick-bit-content');
    await expect(editor).toContainText(words);
    await expect(editor).not.toContainText('https://wordpress.org');
  });

  test('a shared link keeps its own %-escapes', async ({ page }) => {
    const link = 'https://wordpress.org/?s=a%26b';
    await page.goto(`/bitstream/?shared_url=${encodeURIComponent(link)}`, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('#bitstream-composer-rebit-url')).toHaveValue(link);
  });

  test('shared text keeps its line breaks', async ({ page }) => {
    const stamp = Date.now();
    const text = `First line ${stamp}\nsecond   line\n\n\n\nafter gap https://wordpress.org/`;
    await page.goto(`/bitstream/?shared_text=${encodeURIComponent(text)}`, { waitUntil: 'domcontentloaded' });

    await expect(page.locator('#bitstream-composer-rebit-url')).toHaveValue('https://wordpress.org/');
    await expect(page.locator('#bitstream-quick-bit-content-value')).toHaveValue(`First line ${stamp}\nsecond line\n\nafter gap`);
  });

  test('a photo shared from the phone menu is uploaded and opened in the composer (v4.0.0)', async ({ page }) => {
    // The same form post the share menu makes ("Sec-Fetch-Site: none"), without following its redirect.
    const image = path.join(__dirname, '../../assets/images/logo_192.png');
    const send = (site: string) => page.request.post('/bitstream/new-bit', {
      headers: { 'Sec-Fetch-Site': site },
      multipart: { title: '', text: 'Shared photo', url: '', media: { name: 'shared photo.png', mimeType: 'image/png', buffer: fs.readFileSync(image) } },
      maxRedirects: 0,
    });
    expect((await send('cross-site')).status(), 'another website cannot post a share').toBe(403);

    const reply = await send('none');
    expect(reply.status()).toBe(302);
    const target = new URL(reply.headers()['location'], page.url());
    expect(target.searchParams.get('shared_text')).toBe('Shared photo');
    const id = target.searchParams.get('media_ids') || '';
    expect(id).toMatch(/^[1-9]\d*$/);

    const headers = { 'X-WP-Nonce': await (await page.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text() };
    const removed = await page.request.delete(`/wp-json/wp/v2/media/${id}?force=true`, { headers });
    expect(removed.ok()).toBe(true);
  });

  test('the service worker starts and answers with BitStream\'s settings and worker file', async ({ page }) => {
    const script = await page.evaluate(async () => {
      const registration = await navigator.serviceWorker.ready;
      const worker = registration.active!;
      if (worker.state !== 'activated') {
        await new Promise((done) => worker.addEventListener('statechange', () => worker.state === 'activated' && done(null)));
      }
      return worker.scriptURL;
    });
    const source = await (await page.request.get(script)).text();
    expect(source).toContain('const BITSTREAM_CACHE_VERSION');
    const file = source.match(/importScripts\((".*?")\);/);
    expect(file).not.toBeNull();
    expect((await page.request.get(JSON.parse(file![1]))).headers()['content-type']).toContain('javascript');
    // The worker file ran: it filled the offline cache.
    await expect.poll(() => page.evaluate(async () => (await caches.keys()).some((name) => name.startsWith('bitstream-')))).toBe(true);
  });

  test('handles PWA Web Share Target redirect with shared URL', async ({ page }) => {
    await page.goto('/bitstream/?url=https%3A%2F%2Fwordpress.org', { waitUntil: 'domcontentloaded' });

    // Verify PWA toast notification appears
    const toast = page.locator('text=Content shared to BitStream!');
    await expect(toast).toBeVisible({ timeout: 5000 });

    // Verify composer unhides and ReBit preview or input is populated
    const composer = page.locator('.bitstream-composer');
    await expect(composer).toBeVisible();

    const rebitPreview = page.locator('.bitstream-composer-preview-rebit');
    const rebitInput = page.locator('#bitstream-composer-rebit-popover-input');
    const hasRebitIndicator = (await rebitPreview.isVisible({ timeout: 5000 }).catch(() => false)) ||
                              (await rebitInput.isVisible({ timeout: 5000 }).catch(() => false));
    expect(hasRebitIndicator).toBe(true);
  });

  test('renders an Instagram post as a unified embed card in the composer preview', async ({ page }) => {
    await page.locator('[data-composer-popover-trigger="rebit"]').click();
    await page.locator('#bitstream-composer-rebit-popover-input').fill('https://www.instagram.com/p/DUtJS9QEt0z/');
    await page.locator('#bitstream-composer-rebit-popover-fetch').click();

    const previewRebit = page.locator('.bitstream-composer-preview-rebit');
    await expect(previewRebit).toBeVisible({ timeout: 15000 });

    const card = previewRebit.locator('.bs-embed--instagram');
    await expect(card).toBeVisible({ timeout: 20000 });
    // Data from the embed fixers: author, caption and every carousel image. If both fixers
    // are down the official widget placeholder is shown instead.
    if (await card.locator('.bs-embed-post').count()) {
      await expect(card.locator('.bs-embed-handle')).toHaveText('@nasa');
      await expect(card.locator('.bs-embed-text')).toContainText('Crew-12');
      await expect(card.locator('.bs-embed-media-item')).toHaveCount(3);
    } else {
      await expect(card.locator('.bs-embed-widget-load')).toBeVisible();
    }
  });
});

