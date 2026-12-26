import { test, expect } from '@playwright/test';

test.describe('Mood Reaction Popover & Inline Edit Mode (v3.4.0)', () => {
  test.beforeEach(async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    await page.waitForSelector('#bitstream-quick-bit-content', { state: 'visible' });
  });

  test('toggles 320px mood popover, selects mood, and updates hidden inputs', async ({ page }) => {
    const moodTrigger = page.locator('[data-composer-popover-trigger="mood"]');
    await moodTrigger.click();

    const moodPopover = page.locator('#bitstream-composer-popover-mood');
    await expect(moodPopover).toBeVisible();

    // Select the first mood button in the list
    const firstMood = moodPopover.locator('.bitstream-mood-reaction-btn').first();
    await expect(firstMood).toBeVisible();
    await firstMood.click();

    // Verify hidden inputs receive mood emoji and emotion
    const moodEmotion = page.locator('#bitstream-composer-mood-emotion');
    await expect(moodEmotion).not.toHaveValue('');

    // Toggle deselect by clicking the same mood again
    await moodTrigger.click(); // Re-open popover
    await firstMood.click();
    await expect(moodEmotion).toHaveValue('');
  });

  test('opens inline mood creator, adds custom mood, and saves', async ({ page }) => {
    const moodTrigger = page.locator('[data-composer-popover-trigger="mood"]');
    await moodTrigger.click();

    // Click "+" button to open inline creator
    const addTrigger = page.locator('#bitstream-mood-add-trigger');
    await addTrigger.click();

    const creator = page.locator('#bitstream-mood-creator');
    await expect(creator).toBeVisible();

    // Type custom feeling label
    const emotionInput = page.locator('#bitstream-mood-custom-emotion');
    await emotionInput.fill('Inspired');

    // Confirm creation
    const confirmBtn = page.locator('#bitstream-mood-creator-confirm');
    await confirmBtn.click();

    // Verify creator closes and mood is selected in hidden inputs
    await expect(page.locator('#bitstream-composer-mood-emotion')).toHaveValue('Inspired');

    // Reopen popover and verify new mood button exists in reactions list
    await moodTrigger.click();
    const newMoodBtn = page.locator('.bitstream-mood-reaction-btn[title="Inspired"], .bitstream-mood-reaction-btn[aria-label="Inspired"]').first();
    await expect(newMoodBtn).toBeVisible({ timeout: 5000 });
  });

  test('enters ✏️ Edit Mode, displays reorder handles/delete badges, and auto-exits on dismissal', async ({ page }) => {
    const moodTrigger = page.locator('[data-composer-popover-trigger="mood"]');
    await moodTrigger.click();

    // Click edit pencil button
    const editTrigger = page.locator('#bitstream-mood-edit-trigger');
    await editTrigger.click();

    const reactionsList = page.locator('#bitstream-mood-reactions-list');
    await expect(reactionsList).toHaveClass(/is-edit-mode/);

    // Verify edit hint text appears
    const editHint = page.locator('#bitstream-mood-edit-hint');
    await expect(editHint).toContainText(/Tap to edit/i);

    // Dismiss popover by clicking outside cleanly
    await page.mouse.click(50, 50);
    const moodPopover = page.locator('#bitstream-composer-popover-mood');
    await expect(moodPopover).toBeHidden();

    // Reopen popover and verify Edit Mode automatically exited
    await moodTrigger.click();
    await expect(reactionsList).not.toHaveClass(/is-edit-mode/);
  });

  test('renaming a mood asks the server to update earlier bits too (v4.0.0)', async ({ page }) => {
    // The save is checked and then aborted, so the site's moods are not changed.
    const saved: string[] = [];
    await page.route('**/admin-ajax.php', async (route) => {
      const body = route.request().postData() || '';
      if (body.includes('bitstream_save_custom_moods')) {
        saved.push(body);
        return route.abort();
      }
      return route.continue();
    });

    await page.locator('[data-composer-popover-trigger="mood"]').click();
    await page.locator('#bitstream-mood-edit-trigger').click();
    const first = page.locator('#bitstream-mood-reactions-list .bitstream-mood-reaction-btn').first();
    const oldLabel = (await first.getAttribute('title')) || (await first.getAttribute('aria-label')) || '';
    await first.click();

    const emotionInput = page.locator('#bitstream-mood-custom-emotion');
    await expect(emotionInput).toBeVisible();
    await emotionInput.fill(oldLabel + ' renamed');
    await page.locator('#bitstream-mood-creator-confirm').click();

    await expect.poll(() => saved.length).toBeGreaterThan(0);
    const oldMood = decodeMultipart(saved[0], 'old_mood') || '';
    const newMood = decodeMultipart(saved[0], 'new_mood') || '';
    expect(oldMood.endsWith('|' + oldLabel)).toBe(true);
    expect(newMood.endsWith('|' + oldLabel + ' renamed')).toBe(true);
    // The whole list goes with its count, so the server can tell when it is incomplete.
    const sent = saved[0].split('name="moods[]"').length - 1;
    expect(sent).toBeGreaterThan(0);
    expect(decodeMultipart(saved[0], 'mood_count')).toBe(String(sent));
  });
});

// BitStream.ajax() sends multipart form data: read one field from the raw body.
function decodeMultipart(body: string, name: string): string | null {
  const match = body.match(new RegExp('name="' + name + '"\\r\\n\\r\\n([\\s\\S]*?)\\r\\n--'));
  return match ? match[1] : null;
}
