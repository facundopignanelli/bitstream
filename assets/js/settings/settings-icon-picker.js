(function () {
    'use strict';

    /**
     * The ReBit icon picker: the Font Awesome catalogue (the site's own through the official plugin,
     * or the bundled icons.json), category tabs, search and progressive rendering.
     *
     * Methods of BitStream.Settings (assets/js/bitstream-settings.js), merged into it when that
     * script loads: `this` is the Settings object, which holds the elements and the state.
     */
    window.BitStream = window.BitStream || {};
    window.BitStream.SettingsParts = window.BitStream.SettingsParts || {};
    window.BitStream.SettingsParts.iconPicker = {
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
                    '<i class="fa-solid fa-face-meh" aria-hidden="true"></i>' +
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
    };
})();
