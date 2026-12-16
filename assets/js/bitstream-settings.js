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
                window.BitStream.copyText(text).then(function () {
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
        presetsShelf: null,
        presetsPills: null,
        listContainer: null,
        countBadge: null,
        noSearchResults: null,
        pendingUndo: null,
        pendingDeletedRow: null,
        pendingDeletedData: null,

        // Fallback icon list in case network fetch fails
        getFallbackIcons: function () {
            return {
                brands: [
                    'fab fa-twitter', 'fab fa-x-twitter', 'fab fa-youtube', 'fab fa-github', 'fab fa-linkedin',
                    'fab fa-facebook', 'fab fa-instagram', 'fab fa-tiktok', 'fab fa-reddit', 'fab fa-spotify',
                    'fab fa-twitch', 'fab fa-discord', 'fab fa-medium', 'fab fa-dev', 'fab fa-hacker-news',
                    'fab fa-stack-overflow', 'fab fa-wikipedia-w', 'fab fa-pinterest', 'fab fa-threads',
                    'fab fa-mastodon', 'fab fa-bluesky', 'fab fa-telegram', 'fab fa-whatsapp', 'fab fa-soundcloud',
                    'fab fa-vimeo-v', 'fab fa-patreon', 'fab fa-steam', 'fab fa-gitlab', 'fab fa-codepen',
                    'fab fa-dribbble', 'fab fa-behance', 'fab fa-apple', 'fab fa-google', 'fab fa-amazon',
                    'fab fa-slack', 'fab fa-dropbox', 'fab fa-trello', 'fab fa-figma', 'fab fa-wordpress'
                ],
                solid: [
                    'fas fa-link', 'fas fa-globe', 'fas fa-video', 'fas fa-play', 'fas fa-film',
                    'fas fa-music', 'fas fa-headphones', 'fas fa-camera', 'fas fa-image', 'fas fa-newspaper',
                    'fas fa-book-open', 'fas fa-file-lines', 'fas fa-code', 'fas fa-bookmark', 'fas fa-share-nodes',
                    'fas fa-fire', 'fas fa-bolt', 'fas fa-star', 'fas fa-heart', 'fas fa-cart-shopping',
                    'fas fa-shield-halved', 'fas fa-tv', 'fas fa-radio', 'fas fa-microphone', 'fas fa-podcast',
                    'fas fa-rss', 'fas fa-comments', 'fas fa-bell', 'fas fa-envelope', 'fas fa-location-dot',
                    'fas fa-circle-play', 'fas fa-magnifying-glass', 'fas fa-circle-check', 'fas fa-cloud'
                ],
                regular: [
                    'far fa-bookmark', 'far fa-heart', 'far fa-star', 'far fa-comment', 'far fa-comments',
                    'far fa-newspaper', 'far fa-image', 'far fa-file-lines', 'far fa-bell', 'far fa-envelope',
                    'far fa-circle-play', 'far fa-compass', 'far fa-clock', 'far fa-calendar', 'far fa-eye'
                ]
            };
        },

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
            this.presetsPills = document.getElementById('bitstream-rebit-drawer-presets-pills') || document.getElementById('bitstream-rebit-presets-pills');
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

        getAjaxUrl: function () {
            if (window.bitstream_ajax && window.bitstream_ajax.ajax_url) {
                return window.bitstream_ajax.ajax_url;
            }
            return '/wp-admin/admin-ajax.php';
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

            // Icon picker toggle button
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

            var items = this.listContainer ? this.listContainer.querySelectorAll('.bitstream-rebit-item') : [];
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
            var items = this.listContainer.querySelectorAll('.bitstream-rebit-item');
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

        openIconPicker: function () {
            if (!this.iconModal) return;
            window.BitStream.modal(this.iconModal, { closeSelector: null }).open();

            if (this.iconSearch) {
                this.iconSearch.value = '';
                this.activeIconSearch = '';
                if (this.iconSearchClear) this.iconSearchClear.hidden = true;
            }

            var activeTab = document.querySelector('.bitstream-icon-category.is-active');
            this.activeIconCategory = activeTab ? (activeTab.getAttribute('data-category') || 'all') : 'all';

            var self = this;
            if (!this.iconsLoaded) {
                this.loadFontAwesomeIcons().then(function () {
                    self.filterAndRenderIcons();
                    if (self.iconSearch) self.iconSearch.focus();
                });
            } else {
                this.filterAndRenderIcons();
                setTimeout(function () {
                    if (self.iconSearch) self.iconSearch.focus();
                }, 50);
            }
        },

        closeIconPicker: function () {
            if (!this.iconModal) return;
            window.BitStream.modal(this.iconModal, { closeSelector: null }).close();
        },

        loadFontAwesomeIcons: function () {
            var self = this;
            if (this.iconsLoaded) return Promise.resolve();

            if (this.iconGrid) {
                this.iconGrid.innerHTML =
                    '<div class="bitstream-icon-loading">' +
                    '<div class="bitstream-icon-spinner"></div>' +
                    '<span>Loading Font Awesome icons…</span>' +
                    '</div>';
            }

            var fa = (window.bitstream_ajax && window.bitstream_ajax.font_awesome) || {};
            var siteFirst = fa.source === 'site'
                ? this.fetchSiteIconCatalogue().catch(function (err) {
                    console.warn('BitStream: site Font Awesome catalogue unavailable, using bundled list:', err);
                    return null;
                })
                : Promise.resolve(null);

            return siteFirst
                .then(function (catalogue) {
                    if (catalogue) {
                        self.iconLibrary = self.normalizeSiteCatalogue(catalogue);
                        return;
                    }
                    return fetch(self.getBundledIconCatalogueUrl())
                        .then(function (res) {
                            if (!res.ok) throw new Error('HTTP ' + res.status);
                            return res.json();
                        })
                        .then(function (data) {
                            self.iconLibrary = self.normalizeBundledCatalogue(data);
                        });
                })
                .catch(function (err) {
                    console.warn('Could not load Font Awesome JSON, using fallback icon set:', err);
                    self.iconLibrary = self.normalizeBundledCatalogue(self.getFallbackIcons());
                })
                .then(function () {
                    self.iconsLoaded = true;
                    self.updateCategoryCounts();
                });
        },

        getBundledIconCatalogueUrl: function () {
            if (this.container && this.container.getAttribute('data-json-url')) {
                return this.container.getAttribute('data-json-url');
            }
            if (window.bitstream_ajax && window.bitstream_ajax.vendor && window.bitstream_ajax.vendor.fa_icons) {
                return window.bitstream_ajax.vendor.fa_icons;
            }
            return '/wp-content/plugins/bitstream/assets/vendor/fontawesome/icons.json';
        },

        /**
         * Icon catalogue of the site's own Font Awesome (official plugin): exact version, Pro styles and
         * Kit icons, built server-side by BitStream_Font_Awesome::site_catalogue().
         */
        fetchSiteIconCatalogue: function () {
            return window.BitStream.ajax('bitstream_fa_icon_catalogue', { nonce: this.getNonce() })
                .then(function (json) {
                    if (!json || !json.success || !json.data || !Array.isArray(json.data.icons)) {
                        throw new Error((json && json.data && json.data.message) || 'Invalid catalogue response');
                    }
                    return json.data;
                });
        },

        /** { styles: [[key, label, prefix]], icons: [[name, [styleIndex…]]], kit: [name…] } → tabs */
        normalizeSiteCatalogue: function (cat) {
            var tabs = (cat.styles || []).map(function (st) {
                return { key: st[0], label: st[1], prefix: st[2], classes: [] };
            });
            (cat.icons || []).forEach(function (icon) {
                (icon[1] || []).forEach(function (idx) {
                    if (tabs[idx]) tabs[idx].classes.push(tabs[idx].prefix + ' fa-' + icon[0]);
                });
            });
            if (cat.kit && cat.kit.length) {
                tabs.push({
                    key: 'kit',
                    label: 'Kit',
                    classes: cat.kit.map(function (name) { return 'fa-kit fa-' + name; })
                });
            }
            tabs = tabs.filter(function (t) { return t.classes.length; });
            var source = 'Font Awesome ' + (cat.version || '') + (cat.pro ? ' Pro' : '') + ' (your site)';
            if (cat.kit && cat.kit.length) source += ' + ' + cat.kit.length + ' Kit icons';
            return { tabs: tabs, source: source };
        },

        /** Bundled icons.json ({ brands, solid, regular, added }) or the hardcoded fallback → tabs */
        normalizeBundledCatalogue: function (data) {
            // When the site's own Font Awesome is in use but its catalogue is unavailable, hide icons newer than its version.
            var keep = this.iconAvailabilityFilter((data && data.added) || {});
            var fa = (window.bitstream_ajax && window.bitstream_ajax.font_awesome) || {};
            var tabs = [
                { key: 'brands', label: 'Brands' },
                { key: 'solid', label: 'Solid' },
                { key: 'regular', label: 'Regular' }
            ].map(function (t) {
                t.classes = (Array.isArray(data && data[t.key]) ? data[t.key] : []).filter(keep);
                return t;
            });
            return {
                tabs: tabs,
                source: 'Font Awesome Free' + (fa.version ? ' ' + fa.version : '') + (fa.source === 'site' ? ' (your site)' : '')
            };
        },

        /**
         * Returns a filter that keeps only icons available in the site's Font Awesome version.
         * Bundled Font Awesome (or an unknown version) keeps everything. "6.x"-style kit ranges count as the latest 6.
         */
        iconAvailabilityFilter: function (added) {
            var fa = (window.bitstream_ajax && window.bitstream_ajax.font_awesome) || {};
            var parse = function (v) {
                var m = String(v || '').match(/^(\d+)\.(x|\d+)(?:\.(\d+))?/i);
                if (!m) return null;
                return m[2].toLowerCase() === 'x' ? [+m[1], 9999, 9999] : [+m[1], +m[2], +(m[3] || 0)];
            };
            var site = fa.source === 'site' ? parse(fa.version) : null;
            if (!site) return function () { return true; };
            return function (cls) {
                var name = String(cls).split(/\s+/).pop();
                var since = parse(added[name]);
                if (!since) return true;
                for (var i = 0; i < 3; i++) {
                    if (since[i] !== site[i]) return since[i] < site[i];
                }
                return true;
            };
        },

        /** Rebuilds the category tabs (All + one per style/Kit) with icon counts. */
        updateCategoryCounts: function () {
            var wrap = document.querySelector('.bitstream-icon-picker-tabs');
            if (!wrap) return;
            var self = this;
            var tabs = (this.iconLibrary && this.iconLibrary.tabs) || [];
            var total = tabs.reduce(function (n, t) { return n + t.classes.length; }, 0);
            var active = this.activeIconCategory || 'all';
            if (active !== 'all' && !tabs.some(function (t) { return t.key === active; })) active = this.activeIconCategory = 'all';

            var html = [{ key: 'all', label: 'All', count: total }].concat(tabs.map(function (t) {
                return { key: t.key, label: t.label, count: t.classes.length };
            })).map(function (t) {
                return '<button type="button" class="bitstream-icon-category' + (t.key === active ? ' is-active' : '') +
                    '" data-category="' + window.BitStream.escapeHtml(t.key) + '">' + window.BitStream.escapeHtml(t.label) +
                    ' <span class="bitstream-icon-cat-count">(' + t.count.toLocaleString() + ')</span></button>';
            }).join('');
            wrap.innerHTML = html;
        },

        filterAndRenderIcons: function () {
            if (!this.iconsLoaded || !this.iconGrid) return;

            var cat = this.activeIconCategory || 'all';
            var q = (this.activeIconSearch || '').toLowerCase().trim();

            var sourceList = [];
            (this.iconLibrary.tabs || []).forEach(function (t) {
                if (cat === 'all' || t.key === cat) sourceList = sourceList.concat(t.classes);
            });

            if (!q) {
                this.currentFilteredIcons = sourceList;
            } else {
                this.currentFilteredIcons = sourceList.filter(function (cls) {
                    return cls.toLowerCase().indexOf(q) !== -1;
                });
            }

            this.renderedIconCount = 0;
            this.iconGrid.innerHTML = '';
            if (this.iconBody) this.iconBody.scrollTop = 0;

            if (this.currentFilteredIcons.length === 0) {
                this.iconGrid.innerHTML =
                    '<div class="bitstream-icon-empty">' +
                    '<i class="fa-solid fa-face-meh" style="font-size: 2rem; color: var(--bitstream-text-subtle, #94a3b8);"></i>' +
                    '<span>No icons found matching "' + window.BitStream.escapeHtml(q) + '". You can type any Font Awesome class directly in the input.</span>' +
                    '</div>';
                if (this.iconStatus) this.iconStatus.textContent = '0 icons found';
                return;
            }

            this.renderNextChunk();
        },

        renderNextChunk: function () {
            if (!this.iconGrid || !this.currentFilteredIcons || this.renderedIconCount >= this.currentFilteredIcons.length) {
                return;
            }

            var nextIndex = Math.min(this.renderedIconCount + this.chunkSize, this.currentFilteredIcons.length);
            var chunk = this.currentFilteredIcons.slice(this.renderedIconCount, nextIndex);
            var currentVal = this.inputIcon ? this.inputIcon.value.trim() : '';

            var html = '';
            var self = this;
            for (var i = 0; i < chunk.length; i++) {
                var cls = chunk[i];
                var name = String(cls).split(/\s+/).pop().replace(/^fa-/, '').replace(/-/g, ' ');
                var isSelected = (cls === currentVal) ? ' is-selected' : '';
                html +=
                    '<button type="button" class="bitstream-icon-option' + isSelected + '" data-class="' + window.BitStream.escapeHtml(cls) + '" title="' + window.BitStream.escapeHtml(cls) + '">' +
                    '<i class="' + window.BitStream.escapeHtml(cls) + '" aria-hidden="true"></i>' +
                    '<small>' + window.BitStream.escapeHtml(name) + '</small>' +
                    '</button>';
            }

            this.iconGrid.insertAdjacentHTML('beforeend', html);
            this.renderedIconCount = nextIndex;

            if (this.iconStatus) {
                this.iconStatus.textContent = 'Showing ' + this.renderedIconCount.toLocaleString() + ' of ' + this.currentFilteredIcons.length.toLocaleString() + ' icons' +
                    (this.iconLibrary.source ? ' · ' + this.iconLibrary.source : '');
            }
        },

        saveMapping: function () {
            var self = this;
            var mode = this.modeInput ? this.modeInput.value : 'add';
            var rawDomain = this.inputDomain ? this.inputDomain.value : '';
            var domain = this.normalizeDomain(rawDomain);
            var label = this.inputLabel ? this.inputLabel.value.trim() : '';
            var icon = this.inputIcon ? this.inputIcon.value.trim() : '';
            var origDomain = this.origDomainInput ? this.origDomainInput.value.trim() : '';

            if (!domain) {
                window.BitStream.notify('Please enter a valid domain name (e.g. example.com).', { type: 'error' });
                if (this.inputDomain) this.inputDomain.focus();
                return;
            }

            if (!label) {
                window.BitStream.notify('Please enter an action label (e.g. shared a link).', { type: 'error' });
                if (this.inputLabel) this.inputLabel.focus();
                return;
            }

            if (!icon) {
                window.BitStream.notify('Please choose or enter an icon class.', { type: 'error' });
                if (this.inputIcon) this.inputIcon.focus();
                return;
            }

            // Disable button during AJAX
            if (this.drawerSaveBtn) {
                this.drawerSaveBtn.disabled = true;
                if (this.drawerSaveText) this.drawerSaveText.textContent = 'Saving…';
            }

            var formData = new FormData();
            formData.append('action', 'bitstream_save_rebit_mapping');
            formData.append('nonce', this.getNonce());
            formData.append('mode', mode);
            formData.append('domain', domain);
            formData.append('label', label);
            formData.append('icon', icon);
            formData.append('original_domain', origDomain);

            window.BitStream.ajax(null, formData)
                .then(function (data) {
                    if (self.drawerSaveBtn) {
                        self.drawerSaveBtn.disabled = false;
                        if (self.drawerSaveText) {
                            self.drawerSaveText.textContent = (mode === 'edit' ? 'Update Mapping' : 'Save Mapping');
                        }
                    }

                    if (!data || !data.success) {
                        window.BitStream.notify(data && data.data && data.data.message ? data.data.message : 'Error saving mapping.', { type: 'error' });
                        return;
                    }

                    var mapping = data.data.mapping;
                    if (mode === 'edit') {
                        self.updateRowInList(origDomain, mapping);
                    } else {
                        self.appendRowToList(mapping, true);
                    }
                    self.updatePresetPillsMappedStatus();

                    self.closeDrawer();
                    window.BitStream.notify(data.data.message || 'Mapping saved successfully!');
                })
                .catch(function (err) {
                    console.error('Error saving mapping:', err);
                    if (self.drawerSaveBtn) {
                        self.drawerSaveBtn.disabled = false;
                        if (self.drawerSaveText) {
                            self.drawerSaveText.textContent = (mode === 'edit' ? 'Update Mapping' : 'Save Mapping');
                        }
                    }
                    window.BitStream.notify('Network error while saving mapping.', { type: 'error' });
                });
        },

        addPreset: function (presetKey, pillElement) {
            var self = this;
            if (pillElement) {
                pillElement.disabled = true;
                pillElement.classList.add('is-loading');
            }


            window.BitStream.ajax('bitstream_add_rebit_preset', { nonce: this.getNonce(), preset_key: presetKey })
                .then(function (data) {
                    if (!data || !data.success) {
                        if (pillElement) {
                            pillElement.disabled = false;
                            pillElement.classList.remove('is-loading');
                        }
                        window.BitStream.notify(data && data.data && data.data.message ? data.data.message : 'Error adding preset.', { type: 'error' });
                        return;
                    }

                    // Animate removing pill from shelf
                    if (pillElement) {
                        pillElement.style.opacity = '0';
                        pillElement.style.transform = 'scale(0.8)';
                        setTimeout(function () {
                            pillElement.remove();
                            self.checkPresetsShelf();
                        }, 200);
                    }

                    var mapping = data.data.mapping;
                    self.appendRowToList(mapping, true);
                    window.BitStream.notify(data.data.message || 'Preset added successfully!');
                })
                .catch(function (err) {
                    console.error('Error adding preset:', err);
                    if (pillElement) {
                        pillElement.disabled = false;
                        pillElement.classList.remove('is-loading');
                    }
                    window.BitStream.notify('Network error while adding preset.', { type: 'error' });
                });
        },

        stageDelete: function (row) {
            var self = this;

            // If another delete is pending, commit it immediately first
            if (this.pendingUndo) {
                this.pendingUndo.commit();
            }

            var domain = row.getAttribute('data-domain');
            var label = row.getAttribute('data-label');
            var icon = row.getAttribute('data-icon');

            this.pendingDeletedRow = row;
            this.pendingDeletedData = { domain: domain, label: label, icon: icon };

            // Hide the row visually with animation
            row.style.transition = 'all 0.25s ease';
            row.style.opacity = '0';
            row.style.transform = 'translateX(-16px)';
            setTimeout(function () {
                row.hidden = true;
                self.updateCount();
                self.updatePresetPillsMappedStatus();
            }, 250);

            // Deleted for good when the Undo toast closes.
            this.pendingUndo = window.BitStream.undoable('Removed ' + domain + ' mapping', function () {
                self.commitDelete(domain);
            }, function () {
                self.cancelPendingDelete();
            });
        },

        cancelPendingDelete: function () {
            this.pendingUndo = null;

            if (this.pendingDeletedRow) {
                this.pendingDeletedRow.hidden = false;
                var row = this.pendingDeletedRow;
                setTimeout(function () {
                    row.style.opacity = '1';
                    row.style.transform = 'translateX(0)';
                }, 10);
                this.updateCount();
                this.updatePresetPillsMappedStatus();
            }

            this.pendingDeletedRow = null;
            this.pendingDeletedData = null;
        },

        commitDelete: function (domain) {
            var self = this;
            this.pendingUndo = null;

            var dataToDelete = this.pendingDeletedData;
            var rowToDelete = this.pendingDeletedRow;

            this.pendingDeletedRow = null;
            this.pendingDeletedData = null;

            if (rowToDelete) {
                rowToDelete.remove();
                this.updateCount();
                this.updatePresetPillsMappedStatus();
            }

            var formData = new FormData();
            formData.append('action', 'bitstream_delete_rebit_mapping');
            formData.append('nonce', this.getNonce());
            formData.append('domain', domain);

            window.BitStream.ajax(null, formData)
                .then(function (resData) {
                    if (!resData || !resData.success) {
                        console.warn('Failed to delete mapping on server:', resData);
                    }
                })
                .catch(function (err) {
                    console.error('Error committing delete mapping:', err);
                });
        },

        resetToDefaults: function () {
            var self = this;
            window.BitStream.confirm({
                kind: 'reset',
                title: 'Reset mappings?',
                confirmLabel: 'Reset',
                message: 'Reset all ReBit mappings to factory defaults? Any custom domains will be replaced.',
                onConfirm: function () {
                    self.performReset();
                }
            });
        },

        performReset: function () {
            var self = this;

            window.BitStream.ajax('bitstream_reset_rebit_mappings', { nonce: this.getNonce() })
                .then(function (data) {
                    if (!data || !data.success) {
                        window.BitStream.notify(data && data.data && data.data.message ? data.data.message : 'Error resetting mappings.', { type: 'error' });
                        return;
                    }

                    // Rebuild rows from server list
                    if (self.listContainer) {
                        self.listContainer.innerHTML = '';
                        var mappings = data.data.mappings || [];
                        mappings.forEach(function (m) {
                            self.appendRowToList(m, false);
                        });
                        self.updateCount();
                        self.updatePresetPillsMappedStatus();
                    }

                    window.BitStream.notify('ReBit mappings reset to factory defaults.');
                })
                .catch(function (err) {
                    console.error('Error resetting mappings:', err);
                    window.BitStream.notify('Network error while resetting mappings.', { type: 'error' });
                });
        },

        appendRowToList: function (mapping, highlight) {
            if (!this.listContainer) return;

            // Remove empty placeholder if present
            var empty = document.getElementById('bitstream-rebit-empty');
            if (empty) empty.remove();

            var row = document.createElement('div');
            row.className = 'bitstream-rebit-item';
            row.setAttribute('data-domain', mapping.domain);
            row.setAttribute('data-label', mapping.label);
            row.setAttribute('data-icon', mapping.icon);

            row.innerHTML =
                '<div class="bitstream-rebit-item-badge">' +
                '<i class="' + window.BitStream.escapeHtml(mapping.icon) + '" aria-hidden="true"></i>' +
                '</div>' +
                '<div class="bitstream-rebit-item-details">' +
                '<span class="bitstream-rebit-item-label">' + window.BitStream.escapeHtml(mapping.label) + '</span>' +
                '<span class="bitstream-rebit-item-domain">' + window.BitStream.escapeHtml(mapping.domain) + '</span>' +
                '</div>' +
                '<div class="bitstream-rebit-item-actions">' +
                '<button type="button" class="bitstream-rebit-action-btn bitstream-rebit-action-edit" title="Edit mapping" aria-label="Edit">' +
                '<i class="fa-solid fa-pencil" aria-hidden="true"></i>' +
                '</button>' +
                '<button type="button" class="bitstream-rebit-action-btn bitstream-rebit-action-delete" title="Delete mapping" aria-label="Delete">' +
                '<i class="fa-solid fa-trash-can" aria-hidden="true"></i>' +
                '</button>' +
                '</div>';

            if (highlight) {
                row.style.opacity = '0';
                row.style.transform = 'translateY(10px)';
                this.listContainer.insertBefore(row, this.listContainer.firstChild);
                setTimeout(function () {
                    row.style.transition = 'all 0.3s cubic-bezier(0.16, 1, 0.3, 1)';
                    row.style.opacity = '1';
                    row.style.transform = 'translateY(0)';
                    row.classList.add('is-highlighted');
                    setTimeout(function () { row.classList.remove('is-highlighted'); }, 1200);
                }, 20);
            } else {
                this.listContainer.appendChild(row);
            }

            this.updateCount();
        },

        updateRowInList: function (origDomain, newMapping) {
            if (!this.listContainer) return;
            var rows = this.listContainer.querySelectorAll('.bitstream-rebit-item');
            var targetRow = null;

            rows.forEach(function (r) {
                if (r.getAttribute('data-domain') === origDomain) {
                    targetRow = r;
                }
            });

            if (targetRow) {
                targetRow.setAttribute('data-domain', newMapping.domain);
                targetRow.setAttribute('data-label', newMapping.label);
                targetRow.setAttribute('data-icon', newMapping.icon);

                // <i> with webfont Font Awesome, <svg.svg-inline--fa> with the official plugin's SVG mode
                var badge = targetRow.querySelector('.bitstream-rebit-item-badge i, .bitstream-rebit-item-badge svg.svg-inline--fa');
                var label = targetRow.querySelector('.bitstream-rebit-item-label');
                var domain = targetRow.querySelector('.bitstream-rebit-item-domain');

                if (badge) {
                    var freshIcon = document.createElement('i');
                    freshIcon.className = newMapping.icon;
                    freshIcon.setAttribute('aria-hidden', 'true');
                    badge.replaceWith(freshIcon);
                }
                if (label) label.textContent = newMapping.label;
                if (domain) domain.textContent = newMapping.domain;

                targetRow.classList.add('is-highlighted');
                setTimeout(function () { targetRow.classList.remove('is-highlighted'); }, 1200);
            }
        },

        removePresetPillByDomain: function (domain) {
            if (!this.presetsPills) return;
            var pills = this.presetsPills.querySelectorAll('.bitstream-preset-pill');
            var norm = this.normalizeDomain(domain);
            pills.forEach(function (pill) {
                var pDomain = pill.getAttribute('data-domain');
                if (pDomain && pDomain.toLowerCase() === norm) {
                    pill.remove();
                }
            });
            this.checkPresetsShelf();
        },

        checkPresetsShelf: function () {
            if (!this.presetsShelf || !this.presetsPills) return;
            var remaining = this.presetsPills.querySelectorAll('.bitstream-preset-pill');
            this.presetsShelf.hidden = (remaining.length === 0);
        },

        updateCount: function () {
            var items = this.listContainer ? this.listContainer.querySelectorAll('.bitstream-rebit-item:not([hidden])') : [];
            var totalItems = this.listContainer ? this.listContainer.querySelectorAll('.bitstream-rebit-item') : [];
            if (this.countBadge) {
                this.countBadge.textContent = totalItems.length;
            }

            if (totalItems.length === 0 && !document.getElementById('bitstream-rebit-empty')) {
                var empty = document.createElement('div');
                empty.className = 'bitstream-rebit-empty';
                empty.id = 'bitstream-rebit-empty';
                empty.innerHTML =
                    '<div class="bitstream-rebit-empty-icon"><i class="fa-solid fa-sitemap" aria-hidden="true"></i></div>' +
                    '<h4>No mappings configured yet</h4>' +
                    '<p>Add your favorite sites or import defaults to show branded icons when sharing links.</p>' +
                    '<button type="button" class="bitstream-rebit-btn-import-defaults" id="bitstream-rebit-btn-empty-import">' +
                    '<i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i>' +
                    '<span>Import Default Mappings</span>' +
                    '</button>';
                this.listContainer.appendChild(empty);

                var emptyBtn = document.getElementById('bitstream-rebit-btn-empty-import');
                var self = this;
                if (emptyBtn) {
                    emptyBtn.addEventListener('click', function () {
                        self.resetToDefaults();
                    });
                }
            }
        },

    };

    window.BitStream.Settings = Settings;
})();
