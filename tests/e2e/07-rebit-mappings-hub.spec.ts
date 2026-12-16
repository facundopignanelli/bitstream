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

  test('adds a mapping with an icon from the picker, then deletes it', async ({ page }) => {
    const domain = `bs-e2e-${Date.now()}.example`;
    const openMappings = async () => {
      await page.locator('[data-composer-modal-trigger="settings"]').first().click();
      await page.locator('.bitstream-composer-modal-settings [data-settings-tab="mappings"]').click();
      await expect(page.locator('#bitstream-settings-panel-mappings')).toBeVisible();
    };
    const row = page.locator(`.bitstream-rebit-item[data-domain="${domain}"]`);

    await openMappings();
    await page.locator('#bitstream-rebit-btn-add').click();
    await expect(page.locator('#bitstream-rebit-drawer')).toBeVisible();
    await page.locator('#bitstream-rebit-input-domain').fill(domain);
    await page.locator('#bitstream-rebit-input-label').fill('E2E Site');

    // The icon picker loads the catalogue and fills the icon field.
    await page.locator('#bitstream-rebit-btn-icon-pick').click();
    await expect(page.locator('#bitstream-rebit-icon-modal')).toBeVisible();
    await page.locator('#bitstream-rebit-icon-search').fill('rocket');
    const option = page.locator('#bitstream-rebit-icon-grid .bitstream-icon-option').first();
    await expect(option).toBeVisible();
    const iconClass = await option.getAttribute('data-class');
    await option.click();
    await expect(page.locator('#bitstream-rebit-icon-modal')).toBeHidden();
    await expect(page.locator('#bitstream-rebit-input-icon')).toHaveValue(iconClass || '');

    await page.locator('#bitstream-rebit-drawer-save').click();
    await expect(row).toHaveCount(1);
    await expect(row).toHaveAttribute('data-icon', iconClass || '');

    // Saved on the server, then deleted once the Undo window has passed.
    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    await openMappings();
    await expect(row).toHaveCount(1);
    await row.locator('.bitstream-rebit-action-delete').click();
    await expect(page.locator('.bitstream-toast', { hasText: `Removed ${domain} mapping` })).toBeVisible();
    await expect(page.locator('.bitstream-toast', { hasText: `Removed ${domain} mapping` })).toBeHidden({ timeout: 10000 });
    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    await expect(row).toHaveCount(0);
  });
});
