import { test, expect, Page } from '@playwright/test';
import { deleteBit } from './helpers';

// Small ways BitStream could lose what somebody wrote, hide part of a page or change the page around it.

const editor = (page: Page) => page.locator('#bitstream-quick-bit-content');
const saveDraftOffer = (page: Page) => page.locator('.bitstream-confirm-save-draft');
const discard = (page: Page) => page.locator('.bitstream-composer-modal-confirm.is-discard');

test.describe('Editing while another bit is being written', () => {
  test('the bit being edited does not get the new bit\'s schedule, and Cancel brings all of it back', async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'load' });
    await editor(page).click();
    await page.keyboard.type('Planned for later');
    await page.locator('[data-composer-popover-trigger="schedule"]').click();
    await page.locator('#bitstream-popover-schedule-datetime').fill('2099-01-02T09:15');
    await page.locator('#bitstream-popover-schedule-set').click();

    const enabled = page.locator('#bitstream-composer-schedule-enabled');
    const chip = page.locator('.bitstream-composer-preview-schedule');
    await expect(enabled).toHaveValue('1');
    await expect(chip).toBeVisible();

    await page.locator('.bit-card .bit-edit').first().click();
    await expect(page.locator('.bitstream-composer-submit')).toContainText(/Update/);
    await expect(editor(page)).toHaveAttribute('contenteditable', 'plaintext-only', { timeout: 10_000 });
    await expect(enabled).toHaveValue('0');
    await expect(chip).toBeHidden();
    await expect(page.locator('[data-composer-popover-trigger="schedule"]')).toBeDisabled();

    await page.locator('#bitstream-composer-edit-cancel-btn').click();
    await expect(editor(page)).toHaveText('Planned for later');
    await expect(enabled).toHaveValue('1');
    await expect(page.locator('#bitstream-composer-schedule-datetime')).not.toHaveValue('');
    await expect(chip).toBeVisible();
    await expect(page.locator('[data-composer-popover-trigger="schedule"]')).toBeEnabled();
  });
});

test.describe('On a phone', () => {
  test.use({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });

  test('closing the composer offers "Save Draft" for a new bit, not for a published one', async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'load' });
    const close = page.locator('.bitstream-composer-modal-close[data-composer-modal-close="composer"]');

    await page.locator('.bitstream-compose-fab').click();
    await editor(page).click();
    await page.keyboard.type('Not sent');
    await close.click();
    await expect(discard(page)).toBeVisible();
    await expect(saveDraftOffer(page)).toBeVisible();
    await discard(page).click();
    await expect(page.locator('.bitstream-composer')).toBeHidden();

    // As a draft, a published bit would disappear from the feed.
    await page.locator('.bit-card .bit-edit').first().click();
    await expect(editor(page)).toHaveAttribute('contenteditable', 'plaintext-only', { timeout: 10_000 });
    await close.click();
    await expect(discard(page)).toBeVisible();
    await expect(saveDraftOffer(page)).toBeHidden();
    await discard(page).click();
    await expect(page.locator('.bitstream-composer')).toBeHidden();
  });

  test('comments still open after Home has refreshed the feed', async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'load' });
    const card = page.locator('.bitstream-feed > .bit-card').filter({ has: page.locator('.bit-comment-toggle') }).first();
    await card.locator('.bit-comment-toggle').click();
    await expect(card.locator('#respond')).toBeVisible();

    // Marks the cards now on the page, to see that Home replaced them.
    await page.evaluate(() => document.querySelectorAll('.bit-card').forEach((el) => el.setAttribute('data-before', '1')));
    await page.locator('#bs-nav-home').click();
    await expect(page.locator('.bitstream-feed .bit-card[data-before]')).toHaveCount(0, { timeout: 15_000 });
    await expect(page.locator('[id="respond"]')).toHaveCount(1);

    await card.locator('.bit-comment-toggle').click();
    await expect(card.locator('#respond')).toBeVisible();
  });
});

test('a long comment thread is shown to its end', async ({ page }) => {
  await page.goto('/bitstream/', { waitUntil: 'load' });
  const card = page.locator('.bitstream-feed > .bit-card').filter({ has: page.locator('.bit-comment-toggle') }).first();
  await card.locator('.bit-comments').evaluate((el) => {
    const thread = document.createElement('div');
    thread.style.height = '6000px';
    el.prepend(thread);
  });
  await card.locator('.bit-comment-toggle').click();
  await expect(card.locator('#respond')).toBeVisible();
  await expect.poll(() => card.locator('.bit-comments').evaluate((el) => {
    const form = el.querySelector('#respond')!.getBoundingClientRect();
    return el.getBoundingClientRect().bottom - form.bottom;
  })).toBeGreaterThanOrEqual(0);
});

test('players elsewhere on the page keep their own size', async ({ page }) => {
  await page.goto('/bitstream/', { waitUntil: 'load' });
  const sizes = await page.evaluate(() => {
    const make = (tag: string, parent: Element) => {
      const el = document.createElement(tag);
      el.setAttribute('width', '200');
      el.setAttribute('height', '80');
      parent.append(el);
      const s = getComputedStyle(el);
      return `${s.width} ${s.height} ${s.borderRadius}`;
    };
    return ['iframe', 'video', 'object', 'embed'].map((tag) => `${tag} ${make(tag, document.body)}`);
  });
  for (const size of sizes) expect(size).toContain('200px 80px 0px');
});

test('a video address on its own line plays in a box as wide as the bit', async ({ page }) => {
  await page.goto('/bitstream/', { waitUntil: 'load' });
  const content = page.locator('.bitstream-feed > .bit-card .bit-card-content').first();
  await page.route(/youtube\.com/, (route) => route.fulfill({ contentType: 'text/html', body: '' }));
  const box = await content.evaluate((el) => {
    el.innerHTML = '<p><iframe width="500" height="281" src="https://www.youtube.com/embed/x"></iframe></p>';
    const r = el.querySelector('iframe')!.getBoundingClientRect();
    return { width: r.width, height: r.height, room: el.clientWidth };
  });
  expect(box.width).toBeCloseTo(box.room, 0);
  expect(box.width / box.height).toBeCloseTo(16 / 9, 1);
});

test('a message that replaces an Undo message carries out what it was waiting for', async ({ page }) => {
  await page.goto('/bitstream/', { waitUntil: 'load' });
  const calls = await page.evaluate(async () => {
    const { BitStream } = window as any;
    const done: string[] = [];
    BitStream.undoable('Removed one', () => done.push('one deleted'), () => done.push('one restored'), 60_000);
    BitStream.notify('Something else');
    BitStream.undoable('Removed two', () => done.push('two deleted'), () => done.push('two restored'), 60_000);
    [...document.querySelectorAll<HTMLElement>('.bitstream-toast-action')].pop()!.click();
    BitStream.notify('And something else');
    return done;
  });
  expect(calls).toEqual(['one deleted', 'two restored']);
});

test('a bit posted with only "0" keeps it', async ({ page }) => {
  await page.goto('/bitstream/', { waitUntil: 'load' });
  await editor(page).click();
  await page.keyboard.type('0');
  await page.locator('.bitstream-composer-submit').click();
  await page.waitForURL(/highlight_bit=/, { timeout: 15_000 });
  // By its ID: once it is deleted, the feed's first card is another bit.
  const card = page.locator(`#bit-${new URL(page.url()).searchParams.get('highlight_bit')}`);
  await expect(card.locator('.bit-card-content')).toHaveText('0');
  await deleteBit(page, card);
});
