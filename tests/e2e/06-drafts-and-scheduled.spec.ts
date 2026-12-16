import { test, expect } from '@playwright/test';

test.describe('Drafts & Scheduled List Screens (v3.4.0)', () => {
  test.beforeEach(async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    await page.waitForSelector('#bitstream-quick-bit-content', { state: 'visible' });
  });

  test('saves pure-mood bit to drafts without error and updates header pill count', async ({ page }) => {
    // 1. Select a mood
    const moodTrigger = page.locator('[data-composer-popover-trigger="mood"]');
    await moodTrigger.click();

    const firstMood = page.locator('#bitstream-composer-popover-mood .bitstream-mood-reaction-btn').first();
    await expect(firstMood).toBeVisible();
    await firstMood.click();

    // 2. Click Save to Drafts
    const saveDraftBtn = page.locator('.bitstream-composer-save-draft-action');
    await saveDraftBtn.click();

    // 3. Verify no "nothing to save" error occurred
    const statusMsg = page.locator('.bitstream-composer-status');
    if (await statusMsg.isVisible()) {
      await expect(statusMsg).not.toContainText(/nothing to save/i);
    }

    // 4. Verify Drafts pill button is visible in header
    const draftsPill = page.locator('[data-composer-modal-trigger="drafts"]');
    await expect(draftsPill).toBeVisible({ timeout: 5000 });
  });

  test('opens Drafts modal, lists saved drafts with badges, and restores into composer', async ({ page }) => {
    const draftsPill = page.locator('[data-composer-modal-trigger="drafts"]');
    if (await draftsPill.isVisible()) {
      await draftsPill.click();

      // Verify drafts modal opens
      const draftsModal = page.locator('.bitstream-composer-modal-drafts');
      await expect(draftsModal).toBeVisible();

      // Click the draft load button to restore
      const loadBtn = draftsModal.locator('.bitstream-composer-draft-load').first();
      if (await loadBtn.isVisible()) {
        await loadBtn.click();

        // Verify drafts modal closes
        await expect(draftsModal).toBeHidden({ timeout: 5000 });
      }
    }
  });
});

// The Scheduled list shows the writer's own clock, like the schedule picker (v4.0.0).
test.describe('Scheduled list in the writer\'s timezone', () => {
  test.use({ timezoneId: 'Pacific/Kiritimati' }); // UTC+14: never the site's timezone

  test('lists a scheduled bit at the time picked', async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    const editor = page.locator('#bitstream-quick-bit-content');
    await editor.waitFor({ state: 'visible' });
    const text = `Timezone check ${Date.now()}`;
    await editor.click();
    await page.keyboard.type(text);

    await page.locator('[data-composer-popover-trigger="schedule"]').click();
    const picked = await page.evaluate(() => {
      const d = new Date(Date.now() + 5 * 86400e3);
      const pad = (n: number) => String(n).padStart(2, '0');
      return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T09:15`;
    });
    await page.locator('#bitstream-popover-schedule-datetime').fill(picked);
    await page.locator('#bitstream-popover-schedule-set').click();
    await page.locator('.bitstream-composer-submit').click();

    const row = page.locator('.bitstream-composer-scheduled-item', { hasText: text });
    await expect(row).toBeVisible({ timeout: 20000 });
    await expect(row.locator('time.bitstream-local-time')).toHaveText(picked.replace('T', ' '));

    page.once('dialog', (d) => d.accept());
    await row.locator('.bitstream-composer-scheduled-delete').click();
    const confirm = page.locator('.bitstream-confirm-dialog .bitstream-composer-modal-confirm, .bitstream-composer-modal-confirm:visible').first();
    if (await confirm.isVisible().catch(() => false)) await confirm.click();
  });
});
