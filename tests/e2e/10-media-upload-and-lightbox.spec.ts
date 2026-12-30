import { test, expect } from '@playwright/test';
import { deleteBit } from './helpers';
import * as crypto from 'crypto';
import * as path from 'path';

test.describe('Media Upload, Cropping & Lightbox (v3.4.0)', () => {
  test.beforeEach(async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    await page.waitForSelector('#bitstream-quick-bit-content', { state: 'visible' });
  });

  test('a video over 5 MB is sent in parts and arrives unchanged', async ({ page }) => {
    // The smallest thing recognised as an MP4: a file type box, then filler. (Photos are made smaller in
    // the browser first, so they rarely need parts.)
    const type = Buffer.concat([Buffer.from([0, 0, 0, 24]), Buffer.from('ftypisom'), Buffer.from([0, 0, 2, 0]), Buffer.from('isommp42')]);
    const filler = crypto.randomBytes(6 * 1024 * 1024);
    filler.writeUInt32BE(filler.length, 0);
    filler.write('free', 4);
    const video = Buffer.concat([type, filler]);

    // The server answers "partial" to every part but the last.
    let partial = 0;
    page.on('response', async (res) => {
      if (res.url().includes('admin-ajax.php') && (await res.text().catch(() => '')).includes('"partial":true')) partial++;
    });
    await page.locator('#bitstream-composer-file-input').setInputFiles({ name: `parts-${Date.now()}.mp4`, mimeType: 'video/mp4', buffer: video });

    const id = page.locator('#bitstream-composer-attachment-id');
    await expect(id).toHaveValue(/^[1-9]\d*$/, { timeout: 30000 });
    const part = await page.evaluate(() => (window as any).bitstream_ajax.upload_part_bytes);
    expect(partial, 'every part but the last').toBe(Math.ceil(video.length / part) - 1);

    const headers = { 'X-WP-Nonce': await (await page.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text() };
    const url = `/wp-json/wp/v2/media/${await id.inputValue()}`;
    const media = await (await page.request.get(url, { headers })).json();
    const saved = await (await page.request.get(media.source_url)).body();
    expect((await page.request.delete(`${url}?force=true`, { headers })).ok()).toBe(true);
    expect(saved.equals(video), 'the joined file is the one sent').toBe(true);
  });

  test('uploads media file via composer, publishes bit, verifies card media, and opens lightbox', async ({ page }) => {
    const uniqueText = `Bit with photo upload ${Date.now()}`;
    const testImagePath = path.join(__dirname, '../../assets/images/logo_192.png');

    // 1. Upload media file via native input
    const fileInput = page.locator('#bitstream-composer-file-input');
    await fileInput.setInputFiles(testImagePath);

    // 2. Wait for upload to complete and attachment ID to be set
    await page.waitForFunction(() => {
      const input = document.querySelector('#bitstream-composer-attachment-id') as HTMLInputElement;
      return input && parseInt(input.value || '0', 10) > 0;
    }, { timeout: 15000 });

    const previewThumb = page.locator('.bitstream-composer-preview-media-thumb img');
    await expect(previewThumb).toBeVisible({ timeout: 5000 });

    // The composer preview opens the lightbox too (the uploader hands the click to it).
    await page.locator('.bitstream-media-preview-item img').first().click();
    await expect(page.locator('.bitstream-lightbox')).toBeVisible({ timeout: 5000 });
    await page.locator('.bitstream-lightbox-close').click();
    await expect(page.locator('.bitstream-lightbox')).toBeHidden({ timeout: 5000 });

    // 3. Type text into micro-editor
    const editor = page.locator('#bitstream-quick-bit-content');
    await editor.click();
    await editor.fill('');
    await page.keyboard.type(uniqueText);

    // 4. Submit bit with attachment
    const submitBtn = page.locator('.bitstream-composer-submit');
    await submitBtn.click();
    await page.waitForURL(/.*highlight_bit=.*/, { timeout: 10000 });

    // 5. Verify published card on timeline contains the image
    const card = page.locator('.bit-card', { hasText: uniqueText }).first();
    await expect(card).toBeVisible({ timeout: 10000 });

    const cardImg = card.locator('.bit-card-content img, .bit-image-container img, .bit-card-media-gallery img').first();
    await expect(cardImg).toBeVisible({ timeout: 5000 });

    // 6. Click image to test Lightbox opening
    await cardImg.click();

    const lightbox = page.locator('.bitstream-lightbox');
    await expect(lightbox).toBeVisible({ timeout: 5000 });

    const lightboxImg = page.locator('.bitstream-lightbox-media, .bitstream-lightbox-stage img');
    await expect(lightboxImg).toBeVisible();
    const imgSrc = await lightboxImg.getAttribute('src');
    expect(imgSrc).toBeTruthy();

    // 7. Close Lightbox via close button or Escape
    const closeBtn = page.locator('.bitstream-lightbox-close');
    if (await closeBtn.isVisible()) {
      await closeBtn.click();
    } else {
      await page.keyboard.press('Escape');
    }
    await expect(lightbox).toBeHidden({ timeout: 5000 });

    // 8. Cleanup: delete the test bit
    await deleteBit(page, card);
  });

  test('opens image cropper modal, inspects crop controls, and applies crop', async ({ page }) => {
    const testImagePath = path.join(__dirname, '../../assets/images/logo_192.png');

    // 1. Upload media file
    const fileInput = page.locator('#bitstream-composer-file-input');
    await fileInput.setInputFiles(testImagePath);

    // 2. Wait for upload to complete
    await page.waitForFunction(() => {
      const input = document.querySelector('#bitstream-composer-attachment-id') as HTMLInputElement;
      return input && parseInt(input.value || '0', 10) > 0;
    }, { timeout: 15000 });

    const previewThumb = page.locator('.bitstream-composer-preview-media-thumb img');
    await expect(previewThumb).toBeVisible({ timeout: 5000 });

    // 3. Click crop button
    const cropBtn = page.locator('.bitstream-composer-preview-edit[data-composer-edit="media"], .bitstream-media-preview-crop-item').first();
    await expect(cropBtn).toBeVisible({ timeout: 5000 });
    await cropBtn.click();

    // 4. Verify cropper modal opens
    const cropperModal = page.locator('.bitstream-cropper-modal');
    await expect(cropperModal).toBeVisible({ timeout: 10000 });

    const cropperImg = cropperModal.locator('.bitstream-cropper-image');
    await expect(cropperImg).toBeVisible();

    const cropperSelection = cropperModal.locator('.bitstream-cropper-selection');
    await expect(cropperSelection).toBeVisible();

    const cropperSize = cropperModal.locator('.bitstream-cropper-size');
    await expect(cropperSize).toBeVisible();

    // 5. Click "Crop & Use Image" apply button
    const applyBtn = cropperModal.locator('.bitstream-cropper-apply');
    await expect(applyBtn).toBeVisible();
    await applyBtn.click();

    // 6. Verify cropper modal is dismissed
    await expect(cropperModal).toBeHidden({ timeout: 10000 });

    // 7. Clear composer
    await page.evaluate(() => {
      if (window.BitStream.Composer && typeof window.BitStream.Composer.clear === 'function') {
        window.BitStream.Composer.clear();
      }
    });
  });
});
