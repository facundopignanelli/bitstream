import { test, expect } from '@playwright/test';
import { deleteScheduledBit, scheduleBit } from './helpers';

test.describe('Drafts & Scheduled List Screens (v3.4.0)', () => {
  test.beforeEach(async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    await page.waitForSelector('#bitstream-quick-bit-content', { state: 'visible' });
  });

  test('saves a mood on its own as a draft, lists it, opens it again and deletes it', async ({ page }) => {
    await page.locator('[data-composer-popover-trigger="mood"]').click();
    const firstMood = page.locator('#bitstream-composer-popover-mood .bitstream-mood-reaction-btn').first();
    await expect(firstMood).toBeVisible();
    await firstMood.click();
    const emotion = page.locator('#bitstream-composer-mood-emotion');
    await expect(emotion).not.toHaveValue('');
    const picked = await emotion.inputValue();

    // Saving reloads the page with the Drafts list open and the new draft in it.
    // (The page then takes the draft's number out of its address, so read it from the request.)
    const reloaded = page.waitForRequest(/highlight_draft=/, { timeout: 15000 });
    await page.locator('.bitstream-composer-save-draft-action').first().click();
    const id = new URL((await reloaded).url()).searchParams.get('highlight_draft');
    expect(id).toMatch(/^[1-9]\d*$/);
    const drafts = page.locator('.bitstream-composer-modal-drafts');
    await expect(drafts).toBeVisible();
    const load = drafts.locator(`.bitstream-composer-draft-load[data-post-id="${id}"]`).first();
    await expect(load).toBeVisible();

    // Opening it brings the mood back.
    await load.click();
    await expect(drafts).toBeHidden({ timeout: 5000 });
    await expect(emotion).toHaveValue(picked, { timeout: 10000 });
    await expect(page.locator('.bitstream-composer-submit')).toContainText('Publish Draft');

    await page.goto('/bitstream/', { waitUntil: 'load' });
    await page.locator('[data-composer-modal-trigger="drafts"]').filter({ visible: true }).first().click();
    await drafts.locator(`.bitstream-composer-draft-delete[data-post-id="${id}"]`).click();
    await page.locator('.bitstream-composer-modal-confirm.is-delete').click();
    await expect(load).toHaveCount(0, { timeout: 10000 });
  });
});

// The Scheduled list shows the writer's own clock, like the schedule picker (v4.0.0).
test.describe('Scheduled list in the writer\'s timezone', () => {
  test.use({ timezoneId: 'Pacific/Kiritimati' }); // UTC+14: never the site's timezone

  test('lists a scheduled bit at the time picked', async ({ page }) => {
    const text = `Timezone check ${Date.now()}`;
    const { row, picked } = await scheduleBit(page, text);
    await expect(row.locator('time.bitstream-local-time')).toHaveText(picked.replace('T', ' '));
    await deleteScheduledBit(page, text);
  });
});
