/**
 * BitStream Settings - ReBit Mappings Controller
 *
 * Provides real-time AJAX mapping administration, live search filtering,
 * 1-click preset additions, in-place edit drawer, curated icon popover,
 * and 5-second undo toast for deleted mappings.
 *
 * @package BitStream
 */

(function () {
    'use strict';

    window.BitStream = window.BitStream || {};

    /**
     * The Settings screen itself: tab switching, "Force update" and the RSS "Copy" buttons.
     * (The rebit mappings tab is the Settings object below.)
     */
    function initSettingsPanel(settingsRoot) {
        var tabButtons = settingsRoot.querySelectorAll('.bitstream-settings-tab');
        tabButtons.forEach(function (button) {
            button.addEventListener('click', function () {
                if (button.classList.contains('is-active')) return;
                var selectedTab = button.dataset.settingsTab;
                tabButtons.forEach(function (btn) {
                    btn.classList.remove('is-active');
                    btn.setAttribute('aria-selected', 'false');
                });
                button.classList.add('is-active');
                button.setAttribute('aria-selected', 'true');
                settingsRoot.querySelectorAll('.bitstream-settings-panel').forEach(function (panel) {
                    var active = panel.id === 'bitstream-settings-panel-' + selectedTab;
                    panel.classList.toggle('is-active', active);
                    panel.hidden = !active;
                });
                window.BitStream.updateUrlParams({ settings_tab: selectedTab, show_settings: '1' });
            });
        });

        // Force update: drop BitStream's service worker and caches (other apps on this site keep theirs).
        var forceUpdateBtn = settingsRoot.querySelector('#bitstream-force-update-btn');
        if (forceUpdateBtn) {
            forceUpdateBtn.addEventListener('click', async function () {
                window.BitStream.setBusy(forceUpdateBtn, true, 'Updating...');
                try {
                    if ('serviceWorker' in navigator) {
                        var registrations = await navigator.serviceWorker.getRegistrations();
                        for (var registration of registrations) {
                            var worker = registration.active || registration.waiting || registration.installing;
                            if (worker && worker.scriptURL.indexOf('bitstream_sw=') !== -1) {
                                await registration.unregister();
                            }
                        }
                    }
                    if ('caches' in window) {
                        var cacheNames = await caches.keys();
                        for (var name of cacheNames) {
                            if (name.indexOf('bitstream-') === 0) {
                                await caches.delete(name);
                            }
                        }
                    }
                    forceUpdateBtn.innerHTML = '<i class="fa-solid fa-check" aria-hidden="true"></i> Updated! Reloading...';
                    delete forceUpdateBtn.dataset.bitstreamBusy;
                    setTimeout(function () { window.location.reload(); }, 1000);
                } catch (error) {
                    console.error('BitStream PWA force update failed:', error);
                    window.BitStream.setBusy(forceUpdateBtn, false);
                    window.BitStream.notify('Update failed: ' + error.message, { type: 'error' });
                }
            });
        }

        settingsRoot.querySelectorAll('.bitstream-copy-btn').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var text = btn.dataset.copyText;
                if (!text) return;
                window.BitStream.copyText(text).then(function (copied) {
                    if (btn.textContent === 'Copied!') return;
                    if (!copied) {
                        window.BitStream.notify('Could not copy. Please select the text and copy it yourself.', { type: 'error' });
                        return;
                    }
                    var originalText = btn.textContent;
                    btn.textContent = 'Copied!';
                    setTimeout(function () { btn.textContent = originalText; }, 2000);
                });
            });
        });

        // Buttons with data-bitstream-confirm ask first (BitStream.confirm), then submit their form.
        settingsRoot.querySelectorAll('button[data-bitstream-confirm]').forEach(function (btn) {
            btn.addEventListener('click', function (event) {
                if (!btn.form) return;
                event.preventDefault();
                var danger = btn.classList.contains('button-danger');
                window.BitStream.confirm({
                    kind: danger ? 'delete' : 'settings',
                    title: btn.textContent.trim() + '?',
                    message: btn.dataset.bitstreamConfirm,
                    confirmLabel: btn.dataset.bitstreamConfirmLabel || 'Confirm',
                    onConfirm: function () {
                        btn.form.requestSubmit(btn);
                    }
                });
            });
        });
    }

    var Settings = {
        container: null,
        searchInput: null,
        searchClearBtn: null,
        drawer: null,
        drawerForm: null,
        drawerTitle: null,
        drawerClose: null,
        drawerCancel: null,
        drawerSaveBtn: null,
        drawerSaveText: null,
        inputDomain: null,
        inputLabel: null,
        inputIcon: null,
        modeInput: null,
        origDomainInput: null,
        iconPreviewMini: null,
        previewIcon: null,
        previewLabel: null,
        previewDomain: null,
        iconModal: null,
        iconBackdrop: null,
        iconClose: null,
        iconCancel: null,
        iconSearch: null,
        iconSearchClear: null,
        iconGrid: null,
        iconBody: null,
        iconStatus: null,
        // Normalized picker catalogue: { tabs: [{ key, label, classes: ['fa-solid fa-x', …] }], source: '…' }
        iconLibrary: { tabs: [], source: '' },
        iconsLoaded: false,
        iconsLoading: false,
        activeIconCategory: 'all',
        activeIconSearch: '',
        renderedIconCount: 0,
        currentFilteredIcons: [],
        chunkSize: 120,
        presetsPills: null,
        listContainer: null,
        countBadge: null,
        noSearchResults: null,
        pendingUndo: null,
        pendingDeletedRow: null,
        deleting: null, // the running delete request

        init: function () {
            document.querySelectorAll('.bitstream-settings').forEach(initSettingsPanel);

            this.container = document.querySelector('.bitstream-rebit-manager');
            if (!this.container) {
                return;
            }

            // Cache DOM references
            this.searchInput = document.getElementById('bitstream-rebit-search');
            this.searchClearBtn = document.getElementById('bitstream-rebit-search-clear');
            this.drawer = document.getElementById('bitstream-rebit-drawer');
            this.drawerForm = document.getElementById('bitstream-rebit-drawer-form');
            this.drawerTitle = document.getElementById('bitstream-rebit-drawer-title');
            this.drawerClose = document.getElementById('bitstream-rebit-drawer-close');
            this.drawerCancel = document.getElementById('bitstream-rebit-drawer-cancel');
            this.drawerSaveBtn = document.getElementById('bitstream-rebit-drawer-save');
            this.drawerSaveText = document.getElementById('bitstream-rebit-drawer-save-text');
            this.inputDomain = document.getElementById('bitstream-rebit-input-domain');
            this.inputLabel = document.getElementById('bitstream-rebit-input-label');
            this.inputIcon = document.getElementById('bitstream-rebit-input-icon');
            this.modeInput = document.getElementById('bitstream-rebit-mode');
            this.origDomainInput = document.getElementById('bitstream-rebit-orig-domain');
            this.iconPreviewMini = document.getElementById('bitstream-rebit-icon-preview-mini');
            this.previewIcon = document.getElementById('bitstream-rebit-preview-icon');
            this.previewLabel = document.getElementById('bitstream-rebit-preview-label');
            this.previewDomain = document.getElementById('bitstream-rebit-preview-domain');

            // Icon Picker Modal DOM
            this.iconModal = document.getElementById('bitstream-rebit-icon-modal');
            this.iconBackdrop = document.getElementById('bitstream-rebit-icon-backdrop');
            this.iconClose = document.getElementById('bitstream-rebit-icon-close');
            this.iconCancel = document.getElementById('bitstream-rebit-icon-cancel');
            this.iconSearch = document.getElementById('bitstream-rebit-icon-search');
            this.iconSearchClear = document.getElementById('bitstream-rebit-icon-search-clear');
            this.iconGrid = document.getElementById('bitstream-rebit-icon-grid');
            this.iconBody = document.getElementById('bitstream-rebit-icon-body');
            this.iconStatus = document.getElementById('bitstream-icon-picker-status');

            this.drawerPresets = document.getElementById('bitstream-rebit-drawer-presets');
            this.presetsPills = document.getElementById('bitstream-rebit-drawer-presets-pills');
            this.listContainer = document.getElementById('bitstream-rebit-list');
            this.countBadge = document.getElementById('bitstream-rebit-count-badge');
            this.noSearchResults = document.getElementById('bitstream-rebit-no-search-results');

            this.bindEvents();
            this.updatePresetPillsMappedStatus();
        },

        getNonce: function () {
            if (window.bitstream_ajax && window.bitstream_ajax.rebit_mappings_nonce) {
                return window.bitstream_ajax.rebit_mappings_nonce;
            }
            return this.container ? (this.container.getAttribute('data-nonce') || '') : '';
        },

        normalizeDomain: function (domain) {
            if (!domain) return '';
            var d = domain.trim().toLowerCase();
            d = d.replace(/^[a-z]+:\/\//i, '');
            d = d.replace(/[/?#].*$/, '');
            return d.trim();
        },

        bindEvents: function () {
            var self = this;

            // Search filter
            if (this.searchInput) {
                this.searchInput.addEventListener('input', function () {
                    self.filterMappings(this.value);
                });
            }

            if (this.searchClearBtn) {
                this.searchClearBtn.addEventListener('click', function () {
                    if (self.searchInput) {
                        self.searchInput.value = '';
                        self.filterMappings('');
                        self.searchInput.focus();
                    }
                });
            }

            // Top Add button
            var btnAdd = document.getElementById('bitstream-rebit-btn-add');
            if (btnAdd) {
                btnAdd.addEventListener('click', function () {
                    self.openDrawer('add');
                });
            }

            // Top Reset Defaults button
            var btnReset = document.getElementById('bitstream-rebit-btn-reset');
            if (btnReset) {
                btnReset.addEventListener('click', function () {
                    self.resetToDefaults();
                });
            }

            // Empty state import button
            var emptyImport = document.getElementById('bitstream-rebit-btn-empty-import');
            if (emptyImport) {
                emptyImport.addEventListener('click', function () {
                    self.resetToDefaults();
                });
            }

            // Drawer close / cancel buttons
            if (this.drawerClose) {
                this.drawerClose.addEventListener('click', function () {
                    self.closeDrawer();
                });
            }
            if (this.drawerCancel) {
                this.drawerCancel.addEventListener('click', function () {
                    self.closeDrawer();
                });
            }

            // Drawer form submit
            if (this.drawerForm) {
                this.drawerForm.addEventListener('submit', function (e) {
                    e.preventDefault();
                    self.saveMapping();
                });
            }

            // Live preview updates on input typing
            var updatePreview = function () {
                self.updateLivePreview();
            };
            if (this.inputDomain) this.inputDomain.addEventListener('input', updatePreview);
            if (this.inputLabel) this.inputLabel.addEventListener('input', updatePreview);
            if (this.inputIcon) this.inputIcon.addEventListener('input', updatePreview);

            // Icon picker open button
            var btnIconPick = document.getElementById('bitstream-rebit-btn-icon-pick');
            if (btnIconPick) {
                btnIconPick.addEventListener('click', function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    self.openIconPicker();
                });
            }

            // Icon picker modal close buttons
            if (this.iconClose) {
                this.iconClose.addEventListener('click', function (e) {
                    e.preventDefault();
                    self.closeIconPicker();
                });
            }
            if (this.iconCancel) {
                this.iconCancel.addEventListener('click', function (e) {
                    e.preventDefault();
                    self.closeIconPicker();
                });
            }
            if (this.iconBackdrop) {
                this.iconBackdrop.addEventListener('click', function (e) {
                    e.preventDefault();
                    self.closeIconPicker();
                });
            }

            // Icon picker category tabs (rebuilt from the loaded catalogue, so delegate)
            var iconTabsWrap = document.querySelector('.bitstream-icon-picker-tabs');
            if (iconTabsWrap) {
                iconTabsWrap.addEventListener('click', function (e) {
                    var btn = e.target.closest('.bitstream-icon-category');
                    if (!btn) return;
                    e.preventDefault();
                    iconTabsWrap.querySelectorAll('.bitstream-icon-category').forEach(function (b) { b.classList.remove('is-active'); });
                    btn.classList.add('is-active');
                    self.activeIconCategory = btn.getAttribute('data-category') || 'all';
                    self.filterAndRenderIcons();
                });
            }

            // Icon picker search
            if (this.iconSearch) {
                this.iconSearch.addEventListener('input', function () {
                    self.activeIconSearch = this.value.trim().toLowerCase();
                    if (self.iconSearchClear) {
                        self.iconSearchClear.hidden = !self.activeIconSearch;
                    }
                    self.filterAndRenderIcons();
                });
            }

            // Icon picker clear search
            if (this.iconSearchClear) {
                this.iconSearchClear.addEventListener('click', function (e) {
                    e.preventDefault();
                    if (self.iconSearch) {
                        self.iconSearch.value = '';
                        self.activeIconSearch = '';
                        this.hidden = true;
                        self.filterAndRenderIcons();
                        self.iconSearch.focus();
                    }
                });
            }

            // Infinite scroll on icon grid container
            if (this.iconBody) {
                this.iconBody.addEventListener('scroll', function () {
                    if (this.scrollTop + this.clientHeight >= this.scrollHeight - 60) {
                        self.renderNextChunk();
                    }
                });
            }

            // Icon selection delegation
            if (this.iconGrid) {
                this.iconGrid.addEventListener('click', function (e) {
                    var opt = e.target.closest('.bitstream-icon-option');
                    if (opt) {
                        e.preventDefault();
                        var cls = opt.getAttribute('data-class');
                        if (cls && self.inputIcon) {
                            self.inputIcon.value = cls;
                            self.updateLivePreview();
                            self.closeIconPicker();
                        }
                    }
                });
            }

            // Presets delegation inside drawer (1-Click Auto-Fill)
            if (this.presetsPills) {
                this.presetsPills.addEventListener('click', function (e) {
                    var pill = e.target.closest('.bitstream-preset-pill');
                    if (pill) {
                        var domain = pill.getAttribute('data-domain') || '';
                        var label = pill.getAttribute('data-label') || '';
                        var icon = pill.getAttribute('data-icon') || '';
                        self.selectPreset(pill, domain, label, icon);
                    }
                });
            }

            // Mappings list delegation (Edit / Delete)
            if (this.listContainer) {
                this.listContainer.addEventListener('click', function (e) {
                    var editBtn = e.target.closest('.bitstream-rebit-action-edit');
                    if (editBtn) {
                        var row = editBtn.closest('.bitstream-rebit-item');
                        if (row) {
                            self.openDrawer('edit', {
                                domain: row.getAttribute('data-domain'),
                                label: row.getAttribute('data-label'),
                                icon: row.getAttribute('data-icon')
                            });
                        }
                        return;
                    }

                    var deleteBtn = e.target.closest('.bitstream-rebit-action-delete');
                    if (deleteBtn) {
                        var delRow = deleteBtn.closest('.bitstream-rebit-item');
                        if (delRow) {
                            self.stageDelete(delRow);
                        }
                    }
                });
            }
        },

        filterMappings: function (query) {
            var q = (query || '').toLowerCase().trim();
            if (this.searchClearBtn) {
                this.searchClearBtn.hidden = !q;
            }

            var items = this.listContainer ? this.listContainer.querySelectorAll('.bitstream-rebit-item:not(.is-deleting)') : [];
            var matchCount = 0;

            items.forEach(function (item) {
                var domain = (item.getAttribute('data-domain') || '').toLowerCase();
                var label = (item.getAttribute('data-label') || '').toLowerCase();

                if (!q || domain.indexOf(q) !== -1 || label.indexOf(q) !== -1) {
                    item.hidden = false;
                    matchCount++;
                } else {
                    item.hidden = true;
                }
            });

            if (this.noSearchResults) {
                this.noSearchResults.hidden = (items.length === 0 || matchCount > 0);
            }
        },

        openDrawer: function (mode, data) {
            if (!this.drawer) return;

            this.closeIconPicker();
            this.modeInput.value = mode;

            // Clear active preset pill highlight
            if (this.presetsPills) {
                var allPills = this.presetsPills.querySelectorAll('.bitstream-preset-pill');
                allPills.forEach(function (p) {
                    p.classList.remove('is-active');
                });
            }

            if (mode === 'edit' && data) {
                this.drawerTitle.textContent = 'Edit Mapping';
                this.drawerSaveText.textContent = 'Update Mapping';
                this.origDomainInput.value = data.domain || '';
                this.inputDomain.value = data.domain || '';
                this.inputLabel.value = data.label || '';
                this.inputIcon.value = data.icon || 'fa-solid fa-link';
                this.highlightPresetPill(data.domain);
            } else {
                this.drawerTitle.textContent = 'Add New Mapping';
                this.drawerSaveText.textContent = 'Save Mapping';
                this.origDomainInput.value = '';
                this.inputDomain.value = '';
                this.inputLabel.value = '';
                this.inputIcon.value = 'fa-solid fa-link';
            }

            this.updateLivePreview();
            this.drawer.hidden = false;
            this.drawer.classList.add('is-open');

            // Scroll drawer into view smoothly
            this.drawer.scrollIntoView({ behavior: 'smooth', block: 'nearest' });

            setTimeout(() => {
                if (this.inputDomain) {
                    this.inputDomain.focus();
                }
            }, 100);
        },

        closeDrawer: function () {
            if (!this.drawer) return;
            this.drawer.classList.remove('is-open');
            this.drawer.hidden = true;
            this.closeIconPicker();
            if (this.presetsPills) {
                var allPills = this.presetsPills.querySelectorAll('.bitstream-preset-pill');
                allPills.forEach(function (p) {
                    p.classList.remove('is-active');
                });
            }
        },

        selectPreset: function (pill, domain, label, icon) {
            if (this.presetsPills) {
                var allPills = this.presetsPills.querySelectorAll('.bitstream-preset-pill');
                allPills.forEach(function (p) {
                    p.classList.remove('is-active');
                });
            }
            if (pill) {
                pill.classList.add('is-active');
            }

            if (this.inputDomain) {
                this.inputDomain.value = domain || '';
            }
            if (this.inputLabel) {
                this.inputLabel.value = label || '';
            }
            if (this.inputIcon) {
                this.inputIcon.value = icon || 'fa-solid fa-link';
            }

            var norm = this.normalizeDomain(domain);
            var isMapped = this.isDomainMapped(norm);

            if (isMapped) {
                if (this.modeInput) this.modeInput.value = 'edit';
                if (this.origDomainInput) this.origDomainInput.value = norm;
                if (this.drawerTitle) this.drawerTitle.textContent = 'Edit Mapping';
                if (this.drawerSaveText) this.drawerSaveText.textContent = 'Update Mapping';
            } else {
                if (this.modeInput) this.modeInput.value = 'add';
                if (this.origDomainInput) this.origDomainInput.value = '';
                if (this.drawerTitle) this.drawerTitle.textContent = 'Add New Mapping';
                if (this.drawerSaveText) this.drawerSaveText.textContent = 'Save Mapping';
            }

            this.updateLivePreview();

            // Tactile feedback pulse on live preview badge
            var badge = document.getElementById('bitstream-rebit-live-preview');
            if (badge) {
                badge.classList.remove('is-highlighted');
                void badge.offsetWidth;
                badge.classList.add('is-highlighted');
                setTimeout(function () { badge.classList.remove('is-highlighted'); }, 600);
            }
        },

        highlightPresetPill: function (domain) {
            if (!this.presetsPills || !domain) return;
            var norm = this.normalizeDomain(domain);
            var pills = this.presetsPills.querySelectorAll('.bitstream-preset-pill');
            pills.forEach(function (pill) {
                var pDomain = pill.getAttribute('data-domain') || '';
                if (pDomain && pDomain.toLowerCase() === norm) {
                    pill.classList.add('is-active');
                } else {
                    pill.classList.remove('is-active');
                }
            });
        },

        isDomainMapped: function (domain) {
            if (!this.listContainer || !domain) return false;
            var norm = this.normalizeDomain(domain);
            var items = this.listContainer.querySelectorAll('.bitstream-rebit-item:not(.is-deleting)');
            for (var i = 0; i < items.length; i++) {
                var d = this.normalizeDomain(items[i].getAttribute('data-domain'));
                if (d === norm) return true;
            }
            return false;
        },

        updatePresetPillsMappedStatus: function () {
            if (!this.presetsPills) return;
            var self = this;
            var pills = this.presetsPills.querySelectorAll('.bitstream-preset-pill');
            pills.forEach(function (pill) {
                var domain = pill.getAttribute('data-domain') || '';
                var isMapped = self.isDomainMapped(domain);
                pill.setAttribute('data-mapped', isMapped ? '1' : '0');
                if (isMapped) {
                    pill.classList.add('is-mapped');
                    if (!pill.querySelector('.bitstream-preset-pill-status')) {
                        var status = document.createElement('span');
                        status.className = 'bitstream-preset-pill-status';
                        status.title = 'Already in active mappings';
                        status.innerHTML = '<i class="fa-solid fa-check" aria-hidden="true"></i>';
                        pill.appendChild(status);
                    }
                } else {
                    pill.classList.remove('is-mapped');
                    var status = pill.querySelector('.bitstream-preset-pill-status');
                    if (status) {
                        status.remove();
                    }
                }
            });
        },

        updateLivePreview: function () {
            var rawDomain = this.inputDomain ? this.inputDomain.value : '';
            var normDomain = this.normalizeDomain(rawDomain) || 'example.com';
            var label = (this.inputLabel && this.inputLabel.value.trim()) ? this.inputLabel.value.trim() : 'shared a link';
            var icon = (this.inputIcon && this.inputIcon.value.trim()) ? this.inputIcon.value.trim() : 'fa-solid fa-link';

            if (this.previewDomain) this.previewDomain.textContent = normDomain;
            if (this.previewLabel) this.previewLabel.textContent = label;
            if (this.previewIcon) this.previewIcon.className = icon;
            if (this.iconPreviewMini) {
                this.iconPreviewMini.innerHTML = '<i class="' + window.BitStream.escapeHtml(icon) + '" aria-hidden="true"></i>';
            }
        },
    };

    // The icon picker and the mapping list (assets/js/settings/) are methods of the same object.
    Object.assign(Settings, window.BitStream.SettingsParts.iconPicker, window.BitStream.SettingsParts.mappingList);

    window.BitStream.Settings = Settings;
})();
