import { test, expect } from '@playwright/test';

test.describe('Settings & ReBit Mappings Hub (v3.4.0)', () => {
  test.beforeEach(async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
  });

  test('opens settings modal, switches to Mappings tab, and tests search filtering', async ({ page }) => {
    // Open settings modal from sidebar or link
    const settingsTrigger = page.locator('[data-composer-modal-trigger="settings"]').first();
    await expect(settingsTrigger).toBeVisible();
    await settingsTrigger.click();

    // Verify settings modal opens
    const settingsModal = page.locator('.bitstream-composer-modal-settings');
    await expect(settingsModal).toBeVisible();

    // Switch to Mappings tab
    const mappingsTab = settingsModal.locator('[data-settings-tab="mappings"]');
    if (await mappingsTab.isVisible()) {
      await mappingsTab.click();

      // Verify mappings panel is active
      const mappingsPanel = page.locator('#bitstream-settings-panel-mappings');
      await expect(mappingsPanel).toBeVisible();

      // Test real-time search filter if input exists
      const searchInput = mappingsPanel.locator('input[type="search"], .bitstream-rebit-search-input').first();
      if (await searchInput.isVisible()) {
        await searchInput.fill('youtube');
        // Verify filtered results
        const cards = mappingsPanel.locator('.bitstream-rebit-mapping-card, .bitstream-rebit-row');
        if (await cards.count() > 0) {
          await expect(cards.first()).toContainText(/youtube/i);
        }
      }
    }

    // Close settings modal
    const closeBtn = settingsModal.locator('.bitstream-composer-modal-close').first();
    await closeBtn.click();
    await expect(settingsModal).toBeHidden();
  });
});
