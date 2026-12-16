import { test, expect } from '@playwright/test';

// Cards share one comment form (moved into the bit whose comments are opened). With a form per
// card, element IDs repeated and "Reply" used another bit's form.
test.describe('Comments (v4.0.0)', () => {
  test('commenting and replying target the right bit', async ({ page }) => {
    const text = `Comment target bit ${Date.now()}`;
    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    await page.locator('#bitstream-quick-bit-content').click();
    await page.keyboard.type(text);
    await page.locator('.bitstream-composer-submit').click();
    await page.waitForURL(/highlight_bit=/, { timeout: 10000 });

    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    const card = page.locator('.bit-card', { hasText: text }).first();
    await expect(card).toBeVisible({ timeout: 10000 });
    const postId = (await card.getAttribute('id'))!.replace('bit-', '');

    // Only one comment form on the page.
    await expect(page.locator('[id="respond"]')).toHaveCount(1);

    // Open another bit's comments first, then this one's: the form follows.
    const other = page.locator('.bit-card').filter({ hasNot: page.locator(`#comments-${postId}`) }).filter({ has: page.locator('.bit-comment-toggle') }).first();
    await other.locator('.bit-comment-toggle').click();
    await card.locator('.bit-comment-toggle').click();
    await expect(card.locator('#respond')).toHaveCount(1);
    await expect(page.locator('#comment_post_ID')).toHaveValue(postId);

    const comment = `First comment ${Date.now()}`;
    await card.locator('#comment').fill(comment);
    await card.locator('#respond [type=submit]').click();
    await page.waitForLoadState('domcontentloaded');

    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    const card2 = page.locator('.bit-card', { hasText: text }).first();
    await card2.locator('.bit-comment-toggle').click();
    await expect(card2.locator('.comment-list')).toContainText(comment, { timeout: 10000 });

    // Reply to it: the form moves under the comment with the right bit and parent.
    const commentEl = card2.locator('.comment-list > li').first();
    const commentId = (await commentEl.getAttribute('id'))!.replace('comment-', '');
    await commentEl.locator('.comment-reply-link').click();
    await expect(commentEl.locator('#respond')).toHaveCount(1);
    await expect(page.locator('#comment_post_ID')).toHaveValue(postId);
    await expect(page.locator('#comment_parent')).toHaveValue(commentId);

    // Clean up.
    page.on('dialog', (d) => d.accept());
    await card2.locator('.bit-delete').click();
    const confirm = page.locator('.bitstream-composer-delete-confirm-btn');
    if (await confirm.isVisible().catch(() => false)) {
      await confirm.click();
    }
  });

  // A bit's own page shows its comments open in the card, with the card's form only: the theme's
  // comments area (a second form with the same IDs) is left out.
  test("a bit's page has one comment form, in the card", async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    const card = page.locator('.bit-card').filter({ has: page.locator('.bit-comment-toggle') }).first();
    const postId = (await card.getAttribute('id'))!.replace('bit-', '');
    await page.goto(`/?p=${postId}`, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('body.bitstream-single-bit')).toHaveCount(1);
    await expect(page.locator('[id="respond"]')).toHaveCount(1);
    const own = page.locator(`#bit-${postId} .bit-comments.open #respond`);
    await expect(own).toBeVisible({ timeout: 10000 });
    await expect(page.locator('#comment_post_ID')).toHaveValue(postId);
  });
});
