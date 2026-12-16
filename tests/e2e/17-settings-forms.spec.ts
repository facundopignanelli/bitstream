import { test, expect } from '@playwright/test';

// Settings forms post to admin-post.php and come back to the same tab (post/redirect/get).
test.describe('Settings forms (v4.0.0)', () => {
  test('saves the feed intro, returns to the open Settings tab, and a reload does not resubmit', async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    await page.locator('[data-composer-modal-trigger="settings"]').first().click();

    const modal = page.locator('.bitstream-composer-modal-settings');
    await expect(modal).toBeVisible();
    const panel = page.locator('#bitstream-settings-panel-personalisation');
    const titleInput = panel.locator('#bitstream-feed-intro-title');
    await expect(titleInput).toBeVisible();
    const original = await titleInput.inputValue();
    const marker = `About BitStream e2e ${Date.now()}`;

    await titleInput.fill(marker);
    await Promise.all([
      page.waitForURL(/settings_tab=personalisation/),
      panel.locator('button[name="bitstream_save_feed_intro"], input[name="bitstream_save_feed_intro"]').first().click(),
    ]);

    await expect(modal).toBeVisible();
    await expect(panel.locator('.bitstream-settings-notice')).toContainText('Intro text updated.');
    await expect(panel.locator('#bitstream-feed-intro-title')).toHaveValue(marker);

    // The notice is shown once; reloading is a plain GET.
    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(page.locator('#bitstream-settings-panel-personalisation .bitstream-settings-notice')).toHaveCount(0);

    // Restore the original title.
    const restoreInput = page.locator('#bitstream-feed-intro-title');
    if (!(await restoreInput.isVisible())) {
      await page.locator('[data-composer-modal-trigger="settings"]').first().click();
    }
    await restoreInput.fill(original);
    await Promise.all([
      page.waitForURL(/settings_tab=personalisation/),
      page.locator('#bitstream-settings-panel-personalisation').locator('button[name="bitstream_save_feed_intro"], input[name="bitstream_save_feed_intro"]').first().click(),
    ]);
    await expect(page.locator('#bitstream-feed-intro-title')).toHaveValue(original);
  });

  test('asks with the BitStream dialog before a destructive action', async ({ page }) => {
    // Nothing here may reach the server: settings posts are aborted, and the button is renamed
    // and its form pointed at a dummy URL before it is clicked.
    let posted = false;
    await page.route(/admin-post\.php|bitstream-e2e-dummy/, (route) => { posted = true; return route.abort(); });
    await page.goto('/bitstream/?show_settings=1&settings_tab=advanced', { waitUntil: 'domcontentloaded' });
    const panel = page.locator('#bitstream-settings-panel-advanced');
    await expect(panel).toBeVisible();
    await page.evaluate(() => {
      const btn = document.querySelector('button[name="bitstream_media_delete"]') as HTMLButtonElement;
      btn.form!.action = '/bitstream-e2e-dummy';
      btn.name = 'bitstream_e2e_dummy';
    });

    await panel.locator('button[name="bitstream_e2e_dummy"]').click();
    const confirm = page.locator('.bitstream-composer-modal-delete-confirm');
    await expect(confirm).toBeVisible();
    await expect(confirm).toContainText('cannot be undone');
    await page.keyboard.press('Escape');
    await expect(confirm).toBeHidden();
    await expect(panel).toBeVisible();
    expect(posted).toBe(false);
  });
});
