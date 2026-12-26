import { test, expect } from '@playwright/test';
import { deleteBit } from './helpers';
import * as path from 'path';

test.describe('Unified Quoting & Editing in Main Composer (v3.4.0)', () => {
  test.beforeEach(async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    await page.waitForSelector('#bitstream-quick-bit-content', { state: 'visible' });
  });

  test('enters Edit Mode in composer, shows banner, updates bit, and exits', async ({ page }) => {
    const card = page.locator('.bit-card').first();
    await expect(card).toBeVisible();

    const editBtn = card.locator('.bit-edit');
    await expect(editBtn).toBeVisible();
    await editBtn.click();

    const editBanner = page.locator('#bitstream-composer-edit-banner');
    await expect(editBanner).toBeVisible({ timeout: 10000 });
    await expect(page.locator('#bitstream-composer-edit-title')).toContainText(/Editing (Bit|Rebit)/i);

    const submitBtn = page.locator('.bitstream-composer-submit');
    await expect(submitBtn).toContainText(/Update (Bit|Rebit)/i);

    const cancelBtn = page.locator('#bitstream-composer-edit-cancel-btn');
    await cancelBtn.click();
    await expect(editBanner).toBeHidden();
    await expect(submitBtn).toContainText(/Post Bit/i);
  });

  test('locks the composer until the bit to edit has loaded, and leaves edit mode if it cannot (v4.0.0)', async ({ page }) => {
    const editor = page.locator('#bitstream-quick-bit-content');
    const submitBtn = page.locator('.bitstream-composer-submit');
    const editBtn = page.locator('.bit-card .bit-edit').first();
    let answer: 'late' | 'error' = 'late';
    await page.route('**/admin-ajax.php', async (route) => {
      if (!(route.request().postData() || '').includes('bitstream_get_post_edit_data')) return route.continue();
      await new Promise((r) => setTimeout(r, 1000));
      return answer === 'late' ? route.continue()
        : route.fulfill({ contentType: 'application/json', body: '{"success":false,"data":"Could not load it."}' });
    });
    await page.waitForLoadState('load');

    // Nothing can be typed or saved over the bit while it loads.
    await editBtn.click();
    await expect(editor).toHaveAttribute('contenteditable', 'false');
    await expect(submitBtn).toBeDisabled();
    await expect(editor).toHaveAttribute('contenteditable', 'plaintext-only', { timeout: 10_000 });
    await expect(submitBtn).toBeEnabled();
    await page.locator('#bitstream-composer-edit-cancel-btn').click();

    // A failed load brings back what was being written, as a new bit.
    await editor.click();
    await page.keyboard.type('A draft');
    answer = 'error';
    await editBtn.click();
    await expect(page.locator('#bitstream-composer-edit-banner')).toBeVisible();
    await expect(page.locator('#bitstream-composer-edit-banner')).toBeHidden({ timeout: 10_000 });
    await expect(submitBtn).toBeEnabled();
    await expect(submitBtn).toContainText('Post Bit');
    await expect(editor).toHaveText('A draft');
    await expect(page.locator('.bitstream-composer').getByText('Could not load it.')).toBeVisible();
    await page.evaluate(() => (window as any).BitStream.Editor.setEditorValue(document.querySelector('#bitstream-quick-bit-content'), ''));
  });

  test('completes a full bit edit round-trip: modifies content, saves, and verifies timeline update', async ({ page }) => {
    const initialText = `Original test bit ${Date.now()}`;
    const updatedText = `Updated bit text ${Date.now()}`;

    // 1. Post a new bit
    const editor = page.locator('#bitstream-quick-bit-content');
    await editor.click();
    await editor.fill('');
    await page.keyboard.type(initialText);
    await page.locator('.bitstream-composer-submit').click();
    await page.waitForURL(/.*highlight_bit=.*/, { timeout: 10000 });

    // 2. Wait for initial card to appear
    const initialCard = page.locator('.bit-card', { hasText: initialText }).first();
    await expect(initialCard).toBeVisible({ timeout: 10000 });

    // 3. Click Edit on this card
    const editBtn = initialCard.locator('.bit-edit');
    await editBtn.click();

    // 4. Verify Edit Mode active
    const editBanner = page.locator('#bitstream-composer-edit-banner');
    await expect(editBanner).toBeVisible({ timeout: 10000 });
    const submitBtn = page.locator('.bitstream-composer-submit');
    await expect(submitBtn).toContainText(/Update Bit/i);

    // 5. Update content, once the bit's text has loaded into the composer
    await expect(editor).toContainText(initialText);
    await editor.click();
    await page.evaluate(() => {
      const ed = document.querySelector('#bitstream-quick-bit-content');
      if (ed && window.BitStream && window.BitStream.Editor) {
        window.BitStream.Editor.setEditorValue(ed, '');
      }
    });
    await page.keyboard.type(updatedText);

    // 6. Submit update
    await submitBtn.click();
    await page.waitForURL(/.*highlight_bit=.*/, { timeout: 10000 });

    // 7. Verify updated text appears on the timeline
    const updatedCard = page.locator('.bit-card', { hasText: updatedText }).first();
    await expect(updatedCard).toBeVisible({ timeout: 10000 });

    // 8. Cleanup: delete test bit
    await deleteBit(page, updatedCard);
  });

  test('keeps "<" and typed tags in a bit as plain text through publish and edit (v4.0.0)', async ({ page }) => {
    const text = `LT${Date.now()} x<y, a <b>bold</b> tag, I <3 it & more`;
    const editor = page.locator('#bitstream-quick-bit-content');
    await editor.click();
    await editor.fill('');
    await page.keyboard.type(text);
    await page.locator('.bitstream-composer-submit').click();
    await page.waitForURL(/.*highlight_bit=.*/, { timeout: 10000 });

    const card = page.locator('.bit-card', { hasText: text.slice(0, 15) }).first();
    await expect(card).toBeVisible({ timeout: 10000 });
    await expect(card.locator('.bit-card-content')).toContainText(text);
    await expect(card.locator('.bit-card-content b')).toHaveCount(0);

    await card.locator('.bit-edit').click();
    await expect(page.locator('#bitstream-composer-edit-banner')).toBeVisible({ timeout: 10000 });
    await expect(editor).toHaveText(text);
    await page.locator('#bitstream-composer-edit-cancel-btn').click();

    // Deleting the bit shown on its own (?highlight_bit=) returns to the feed, not an empty filter.
    await deleteBit(page, card);
    expect(page.url()).not.toContain('highlight_bit=');
    await expect(page.locator('.bit-card').first()).toBeVisible();
  });

  test('completes a full quote bit lifecycle: quotes a bit, writes commentary, posts, and verifies nested quote card', async ({ page }) => {
    const quoteCommentary = `Quoted commentary ${Date.now()}`;
    const cardToQuote = page.locator('.bit-card').first();
    await expect(cardToQuote).toBeVisible();

    const quoteBtn = cardToQuote.locator('.bit-quote');
    if (await quoteBtn.isVisible()) {
      await quoteBtn.click();

      // Verify quote preview appears in composer
      const quotePreview = page.locator('.bitstream-composer-preview-quote');
      await expect(quotePreview).toBeVisible({ timeout: 10000 });

      // Write quote commentary
      const editor = page.locator('#bitstream-quick-bit-content');
      await editor.click();
      await editor.fill('');
      await page.keyboard.type(quoteCommentary);

      // Submit the quote bit
      const submitBtn = page.locator('.bitstream-composer-submit');
      await submitBtn.click();
      await page.waitForURL(/.*highlight_bit=.*/, { timeout: 10000 });

      // Verify new card with quote commentary appears on timeline
      const newCard = page.locator('.bit-card', { hasText: quoteCommentary }).first();
      await expect(newCard).toBeVisible({ timeout: 10000 });

      // Verify nested quoted card is rendered within the new card
      const nestedQuote = newCard.locator('.bit-card-quoted-nested');
      await expect(nestedQuote.first()).toBeVisible({ timeout: 5000 });

      // Cleanup: delete the quote bit
      await deleteBit(page, newCard);
    }
  });

  test('quotes a bit with media, verifies media is center-aligned in quote preview and timeline nested card', async ({ page }) => {
    const photoBitText = `Photo bit for quote test ${Date.now()}`;
    const quoteCommentary = `Quoted bit with photo commentary ${Date.now()}`;
    const testImagePath = path.join(__dirname, '../../assets/images/logo_192.png');

    // 1. Post a new bit with an image
    const fileInput = page.locator('#bitstream-composer-file-input');
    await fileInput.setInputFiles(testImagePath);

    await page.waitForFunction(() => {
      const input = document.querySelector('#bitstream-composer-attachment-id') as HTMLInputElement;
      return input && parseInt(input.value || '0', 10) > 0;
    }, { timeout: 15000 });

    const editor = page.locator('#bitstream-quick-bit-content');
    await editor.click();
    await editor.fill('');
    await page.keyboard.type(photoBitText);

    const submitBtn = page.locator('.bitstream-composer-submit');
    await submitBtn.click();
    await page.waitForURL(/.*highlight_bit=.*/, { timeout: 10000 });

    const photoCard = page.locator('.bit-card', { hasText: photoBitText }).first();
    await expect(photoCard).toBeVisible({ timeout: 10000 });

    // 2. Click Quote on the photo bit
    const quoteBtn = photoCard.locator('.bit-quote');
    await expect(quoteBtn).toBeVisible();
    await quoteBtn.click();

    // 3. Verify quote preview in composer has center-aligned media
    const quotePreview = page.locator('.bitstream-composer-preview-quote');
    await expect(quotePreview).toBeVisible({ timeout: 10000 });

    const previewImg = quotePreview.locator('.bit-card-quoted-nested img, .bitstream-composer-preview-quote-card img').first();
    await expect(previewImg).toBeVisible({ timeout: 5000 });

    const previewImgMargin = await previewImg.evaluate((el) => {
      const style = window.getComputedStyle(el);
      return {
        marginLeft: parseFloat(style.marginLeft),
        marginRight: parseFloat(style.marginRight),
        display: style.display
      };
    });
    expect(previewImgMargin.display).toBe('block');
    expect(Math.abs(previewImgMargin.marginLeft - previewImgMargin.marginRight)).toBeLessThanOrEqual(2);

    // 4. Submit quote bit
    await editor.click();
    await editor.fill('');
    await page.keyboard.type(quoteCommentary);
    await submitBtn.click();
    await page.waitForURL(/.*highlight_bit=.*/, { timeout: 10000 });

    // 5. Verify timeline card with nested quote has center-aligned media
    const quoteCard = page.locator('.bit-card', { hasText: quoteCommentary }).first();
    await expect(quoteCard).toBeVisible({ timeout: 10000 });

    const nestedQuotedImg = quoteCard.locator('.bitstream-quoted-preview img, .bit-card-quoted-nested img').first();
    await expect(nestedQuotedImg).toBeVisible({ timeout: 5000 });

    const nestedImgMargin = await nestedQuotedImg.evaluate((el) => {
      const style = window.getComputedStyle(el);
      return {
        marginLeft: parseFloat(style.marginLeft),
        marginRight: parseFloat(style.marginRight),
        display: style.display
      };
    });
    expect(nestedImgMargin.display).toBe('block');
    expect(nestedImgMargin.marginLeft).toBeGreaterThan(0);
    expect(Math.abs(nestedImgMargin.marginLeft - nestedImgMargin.marginRight)).toBeLessThanOrEqual(2);

    // 6. Cleanup: delete quote card and photo card
    await deleteBit(page, quoteCard);

    await deleteBit(page, photoCard);
  });
});
