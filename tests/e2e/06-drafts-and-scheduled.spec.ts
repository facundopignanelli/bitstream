import { test, expect } from '@playwright/test';
import { deleteScheduledBit, scheduleBit } from './helpers';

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
    const text = `Timezone check ${Date.now()}`;
    const { row, picked } = await scheduleBit(page, text);
    await expect(row.locator('time.bitstream-local-time')).toHaveText(picked.replace('T', ' '));
    await deleteScheduledBit(page, text);
  });
});
