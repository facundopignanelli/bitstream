(function () {
    /**
     * The emoji picker used by the mood creator and the text box (search, categories, recents).
     *
     * Part of the composer (assets/js/bitstream-composer.js): run once per composer by
     * BitStream.Composer.init() with the shared context `ctx` (the composer's elements, state
     * and the functions the parts share).
     */
    window.BitStream = window.BitStream || {};
    window.BitStream.ComposerParts = window.BitStream.ComposerParts || {};
    window.BitStream.ComposerParts.emojiPicker = function (ctx) {
        ctx.closeAllBsEmojiPickers = function () {};
        ctx.makeEmojiPicker = null;
        (function () {
            let _emojiData = null;
            let _emojiDataPromise = null;
            const _activePickers = [];

            ctx.closeAllBsEmojiPickers = function () {
                _activePickers.forEach(p => p.close());
            };

            const CATEGORY_ORDER = [
                'Smileys & Emotion',
                'People & Body',
                'Animals & Nature',
                'Food & Drink',
                'Travel & Places',
                'Activities',
                'Objects',
                'Symbols',
                'Flags',
            ];

            const CATEGORY_ICONS = {
                'Smileys & Emotion':  '1F600',
                'People & Body':      '1F44B',
                'Animals & Nature':   '1F436',
                'Food & Drink':       '1F355',
                'Travel & Places':    '2708-FE0F',
                'Activities':         '26BD',
                'Objects':            '1F4A1',
                'Symbols':            '267E-FE0F',
                'Flags':              '1F3C1',
            };

            const TONE_COLORS = [
                { tone: '',      color: '#FFCC22', label: 'Default' },
                { tone: '1F3FB', color: '#FFDBB4', label: 'Light' },
                { tone: '1F3FC', color: '#C68642', label: 'Medium-Light' },
                { tone: '1F3FD', color: '#8D5524', label: 'Medium' },
                { tone: '1F3FE', color: '#5C3317', label: 'Medium-Dark' },
                { tone: '1F3FF', color: '#2C1810', label: 'Dark' },
            ];

            function unifiedToChar(unified) {
                return String.fromCodePoint(...unified.split('-').map(cp => parseInt(cp, 16)));
            }

            // Pinned Twemoji image release (vendor-manifest).
            const TWEMOJI_BASE = window.BitStream.twemojiBase() + 'svg/';

            // Twemoji's file-name rule: no leading zeros; U+FE0F dropped unless the sequence has a ZWJ (200D).
            // Keep in sync with twemojiFileName() in tools/vendor/sync.mjs.
            function twemojiFileName(unified) {
                let cps = unified.toLowerCase().split('-').map(c => c.replace(/^0+(?=.)/, ''));
                if (!cps.includes('200d')) cps = cps.filter(c => c !== 'fe0f');
                return cps.join('-');
            }

            function unifiedToTwemojiUrl(unified) {
                return TWEMOJI_BASE + twemojiFileName(unified) + '.svg';
            }

            function createEmojiImg(unified, char) {
                const img = document.createElement('img');
                img.className = 'emoji';
                img.draggable = false;
                img.alt = char;
                img.style.opacity = '0';
                img.src = unifiedToTwemojiUrl(unified);
                img.loading = 'lazy';
                img.addEventListener('load', () => { img.style.opacity = ''; });
                window.BitStream.emojiFallback(img);
                return img;
            }

            function getBsRecentEmoji() {
                try { return JSON.parse(localStorage.getItem('bitstream_recent_emoji') || '[]'); }
                catch { return []; }
            }

            function addBsRecentEmoji(emoji) {
                let arr = getBsRecentEmoji().filter(e => e !== emoji);
                arr.unshift(emoji);
                localStorage.setItem('bitstream_recent_emoji', JSON.stringify(arr.slice(0, 24)));
            }

            function getBsEmojiTone() {
                return localStorage.getItem('bitstream_emoji_tone') || '';
            }

            function setBsEmojiTone(tone) {
                localStorage.setItem('bitstream_emoji_tone', tone);
            }

            function loadBsEmojiData() {
                if (_emojiData) return Promise.resolve(_emojiData);
                if (_emojiDataPromise) return _emojiDataPromise;

                // Bundled, trimmed emoji-datasource build (assets/vendor/emoji-data) containing only emoji
                // that have an image in the pinned Twemoji release, so picker and images never drift apart.
                const dataUrl = (window.bitstream_ajax && bitstream_ajax.vendor && bitstream_ajax.vendor.emoji_data)
                    || ((window.bitstream_ajax && bitstream_ajax.plugin_url ? bitstream_ajax.plugin_url : '/wp-content/plugins/bitstream/') + 'assets/vendor/emoji-data/emoji.json');

                const processRawData = (raw) => {
                    const categories = {};
                    const map = {};
                    raw.sort((a, b) => a.sort_order - b.sort_order);
                    for (const entry of raw) {
                        if (entry.category === 'Component') continue;
                        if (!categories[entry.category]) categories[entry.category] = [];
                        categories[entry.category].push(entry);
                        map[entry.unified] = entry;
                    }
                    _emojiData = { categories, map, all: raw.filter(e => e.category !== 'Component') };
                    return _emojiData;
                };

                _emojiDataPromise = fetch(dataUrl)
                    .then(r => {
                        if (!r.ok) throw new Error('Emoji data request failed (HTTP ' + r.status + ')');
                        return r.json();
                    })
                    .then(processRawData)
                    .catch(err => {
                        _emojiDataPromise = null; // allow retry
                        return Promise.reject(err);
                    });
                return _emojiDataPromise;
            }

            function createBsEmojiPicker() {
                const tabsHtml = [
                    `<button type="button" class="bs-emoji-tab" data-category="recent" title="Recently used"><i class="fa-solid fa-clock-rotate-left"></i></button>`,
                    ...CATEGORY_ORDER.map(cat =>
                        `<button type="button" class="bs-emoji-tab" data-category="${cat}" title="${cat}"><img class="emoji" draggable="false" alt="${unifiedToChar(CATEGORY_ICONS[cat])}" src="${unifiedToTwemojiUrl(CATEGORY_ICONS[cat])}" loading="lazy"></button>`
                    )
                ].join('');

                const tonesHtml = TONE_COLORS.map(t =>
                    `<button type="button" class="bs-tone-swatch" data-tone="${t.tone}" style="background:${t.color};" title="${t.label}"></button>`
                ).join('');

                const pickerEl = document.createElement('div');
                pickerEl.className = 'bs-emoji-picker';
                pickerEl.setAttribute('hidden', '');
                pickerEl.setAttribute('role', 'dialog');
                pickerEl.setAttribute('aria-label', 'Emoji picker');
                pickerEl.innerHTML = `
                    <div class="bs-emoji-picker-top">
                        <input type="text" class="bs-emoji-picker-search" placeholder="Search emoji\u2026" autocomplete="off" autocorrect="off" autocapitalize="off" spellcheck="false">
                        <button type="button" class="bs-emoji-tone-toggle" title="Skin tone" aria-label="Change skin tone"></button>
                    </div>
                    <div class="bs-emoji-tone-row" hidden>${tonesHtml}</div>
                    <div class="bs-emoji-picker-tabs">${tabsHtml}</div>
                    <div class="bs-emoji-picker-body">
                        <div class="bs-emoji-picker-status bs-emoji-picker-empty" hidden>No emoji found</div>
                        <div class="bs-emoji-picker-status bs-emoji-picker-error" hidden>
                            <p>Couldn\u2019t load emoji data.</p>
                            <button type="button" class="bs-emoji-retry-btn">Try again</button>
                        </div>
                        <div class="bs-emoji-picker-status bs-emoji-picker-loading" hidden>
                            <i class="fa-solid fa-spinner fa-spin"></i> Loading\u2026
                        </div>
                    </div>
                `;
                document.body.appendChild(pickerEl);

                const searchInput = pickerEl.querySelector('.bs-emoji-picker-search');
                const toneToggle  = pickerEl.querySelector('.bs-emoji-tone-toggle');
                const toneRow     = pickerEl.querySelector('.bs-emoji-tone-row');
                const toneSwatches = pickerEl.querySelectorAll('.bs-tone-swatch');
                const tabEls      = pickerEl.querySelectorAll('.bs-emoji-tab');
                const emptyEl     = pickerEl.querySelector('.bs-emoji-picker-empty');
                const errorEl     = pickerEl.querySelector('.bs-emoji-picker-error');
                const loadingEl   = pickerEl.querySelector('.bs-emoji-picker-loading');
                const retryBtn    = pickerEl.querySelector('.bs-emoji-retry-btn');
                const bodyContainer = pickerEl.querySelector('.bs-emoji-picker-body');

                const categoryGrids = {}; // Cache map: categoryName -> DOMElement

                const searchGrid = document.createElement('div');
                searchGrid.className = 'bs-emoji-grid';
                searchGrid.hidden = true;
                bodyContainer.appendChild(searchGrid);

                let activeCategory = 'Smileys & Emotion';
                let isOpen = false;
                let _onSelect = null;
                let _stopDismiss = null;
                let _searchTimeout = null;

                // Tab icons are rendered as direct <img> tags, no twemoji parse needed

                function updateToneToggle() {
                    const tone = getBsEmojiTone();
                    const found = TONE_COLORS.find(t => t.tone === tone) || TONE_COLORS[0];
                    toneToggle.style.background = found.color;
                    toneSwatches.forEach(s => s.classList.toggle('is-active', s.dataset.tone === tone));
                }
                updateToneToggle();

                function clearCachedGrids() {
                    Object.keys(categoryGrids).forEach(key => {
                        categoryGrids[key].remove();
                        delete categoryGrids[key];
                    });
                }

                function setState(state) {
                    emptyEl.hidden   = state !== 'empty';
                    errorEl.hidden   = state !== 'error';
                    loadingEl.hidden = state !== 'loading';

                    if (state !== 'grid') {
                        searchGrid.hidden = true;
                        Object.values(categoryGrids).forEach(g => g.hidden = true);
                    }
                }

                function createGridElement(entries) {
                    const gridEl = document.createElement('div');
                    gridEl.className = 'bs-emoji-grid';
                    gridEl.hidden = true;

                    entries.forEach(entry => gridEl.appendChild(makeEmojiButton(entry)));

                    return gridEl;
                }

                function makeEmojiButton(entry) {
                    const char = unifiedToChar(entry.unified);
                    const btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'bs-emoji-btn';
                    btn.dataset.unified = entry.unified;
                    btn.dataset.emoji = char;
                    btn.title = entry.short_name.replace(/_/g, ' ');
                    if (entry.skin_variations && Object.keys(entry.skin_variations).length) {
                        btn.dataset.hasTones = '1';
                    }
                    btn.appendChild(createEmojiImg(entry.unified, char));
                    return btn;
                }

                function renderCategory(category) {
                    if (!_emojiData) return;

                    bodyContainer.scrollTop = 0;
                    searchGrid.hidden = true;
                    Object.keys(categoryGrids).forEach(key => {
                        categoryGrids[key].hidden = true;
                    });

                    if (category === 'recent') {
                        if (categoryGrids.recent) {
                            categoryGrids.recent.remove();
                        }
                        const recent = getBsRecentEmoji();
                        if (!recent.length) {
                            setState('empty');
                            return;
                        }
                        const entries = recent.flatMap(char => {
                            const cleanChar = char.replace(/\uFE0F/g, '');
                            const entry = Object.values(_emojiData.map).find(e => unifiedToChar(e.unified).replace(/\uFE0F/g, '') === cleanChar);
                            return entry ? [entry] : [];
                        });
                        const recentGrid = createGridElement(entries);
                        bodyContainer.appendChild(recentGrid);
                        categoryGrids.recent = recentGrid;

                        const visibleCount = recentGrid.querySelectorAll('.bs-emoji-btn:not([style*="display: none"])').length;
                        if (visibleCount === 0) {
                            setState('empty');
                        } else {
                            recentGrid.hidden = false;
                            setState('grid');
                        }
                        return;
                    }

                    if (!categoryGrids[category]) {
                        const entries = _emojiData.categories[category] || [];
                        if (!entries.length) {
                            setState('empty');
                            return;
                        }
                        const newGrid = createGridElement(entries);
                        bodyContainer.appendChild(newGrid);
                        categoryGrids[category] = newGrid;
                    }

                    const activeGrid = categoryGrids[category];
                    const visibleCount = activeGrid.querySelectorAll('.bs-emoji-btn:not([style*="display: none"])').length;
                    if (visibleCount === 0) {
                        setState('empty');
                    } else {
                        activeGrid.hidden = false;
                        setState('grid');
                    }
                }

                function renderSearch(query) {
                    if (!_emojiData) return;

                    bodyContainer.scrollTop = 0;
                    Object.keys(categoryGrids).forEach(key => {
                        categoryGrids[key].hidden = true;
                    });

                    const q = query.toLowerCase().trim();
                    const qUnderscore = q.replace(/\s+/g, '_');
                    const results = _emojiData.all.filter(e => {
                        const name = (e.name || '').toLowerCase();
                        return e.short_names.some(n => n.includes(qUnderscore)) || name.includes(q);
                    });

                    searchGrid.innerHTML = '';
                    results.forEach(entry => searchGrid.appendChild(makeEmojiButton(entry)));

                    const visibleCount = searchGrid.querySelectorAll('.bs-emoji-btn:not([style*="display: none"])').length;
                    if (visibleCount === 0) {
                        setState('empty');
                    } else {
                        searchGrid.hidden = false;
                        setState('grid');
                    }
                }

                function setActiveTab(category) {
                    activeCategory = category;
                    tabEls.forEach(t => t.classList.toggle('is-active', t.dataset.category === category));
                }

                function positionPicker(triggerEl) {
                    const margin = 12;
                    const pickerW = Math.min(320, window.innerWidth - (margin * 2));
                    const pos = window.BitStream.placePopup(triggerEl.getBoundingClientRect(), pickerW, 360, { margin: margin });
                    pickerEl.style.width = pickerW + 'px';
                    pickerEl.style.borderRadius = '16px';
                    pickerEl.style.top = pos.top + 'px';
                    pickerEl.style.left = pos.left + 'px';
                }

                bodyContainer.addEventListener('click', e => {
                    const btn = e.target.closest('.bs-emoji-btn');
                    if (!btn) return;
                    let emoji = btn.dataset.emoji;
                    const tone = getBsEmojiTone();
                    if (btn.dataset.hasTones && tone && _emojiData) {
                        const entry = _emojiData.map[btn.dataset.unified];
                        if (entry && entry.skin_variations && entry.skin_variations[tone]) {
                            emoji = unifiedToChar(entry.skin_variations[tone].unified);
                        }
                    }
                    addBsRecentEmoji(emoji);
                    if (_onSelect) _onSelect(emoji);
                    close();
                });

                tabEls.forEach(tab => {
                    tab.addEventListener('click', () => {
                        searchInput.value = '';
                        setActiveTab(tab.dataset.category);
                        renderCategory(activeCategory);
                    });
                });

                searchInput.addEventListener('input', () => {
                    clearTimeout(_searchTimeout);
                    _searchTimeout = setTimeout(() => {
                        const q = searchInput.value.trim();
                        if (!q) {
                            setActiveTab(activeCategory);
                            renderCategory(activeCategory);
                        } else {
                            tabEls.forEach(t => t.classList.remove('is-active'));
                            renderSearch(q);
                        }
                    }, 180);
                });

                toneToggle.addEventListener('click', e => {
                    e.stopPropagation();
                    toneRow.hidden = !toneRow.hidden;
                });

                toneSwatches.forEach(swatch => {
                    swatch.addEventListener('click', e => {
                        e.stopPropagation();
                        setBsEmojiTone(swatch.dataset.tone);
                        updateToneToggle();
                        toneRow.hidden = true;
                        clearCachedGrids();
                        const q = searchInput.value.trim();
                        if (q) renderSearch(q); else renderCategory(activeCategory);
                    });
                });

                retryBtn.addEventListener('click', () => {
                    setState('loading');
                    loadBsEmojiData()
                        .then(() => renderCategory(activeCategory))
                        .catch(() => setState('error'));
                });

                function open(triggerEl, onSelectCallback) {
                    if (isOpen) { close(); return; }
                    ctx.closeAllBsEmojiPickers();
                    _onSelect = onSelectCallback;
                    isOpen = true;
                    pickerEl.removeAttribute('hidden');
                    positionPicker(triggerEl);

                    const initialTab = getBsRecentEmoji().length > 0 ? 'recent' : 'Smileys & Emotion';
                    setActiveTab(initialTab);
                    setState('loading');
                    searchInput.value = '';

                    loadBsEmojiData()
                        .then(() => renderCategory(activeCategory))
                        .catch(() => setState('error'));

                    _stopDismiss = window.BitStream.onDismiss(pickerEl, close);
                }

                function close() {
                    if (!isOpen) return;
                    isOpen = false;
                    _onSelect = null;
                    pickerEl.setAttribute('hidden', '');
                    toneRow.hidden = true;
                    if (_stopDismiss) {
                        _stopDismiss();
                        _stopDismiss = null;
                    }
                }

                const pickerInst = { open, close };
                _activePickers.push(pickerInst);
                return pickerInst;
            }

            ctx.makeEmojiPicker = createBsEmojiPicker;
        })();
    };
})();
