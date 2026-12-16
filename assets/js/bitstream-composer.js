(function () {
    // Plain-text "Rebit: <url>" note for the preview card (the URL is never parsed as HTML).
    function bsRebitUrlNote(url) {
        const note = document.createElement('p');
        note.className = 'bitstream-composer-rebit-note';
        note.textContent = 'Rebit: ' + (url || '');
        return note;
    }

    // Export namespace
    window.BitStream = window.BitStream || {};
    window.BitStream.Composer = {
        init: function () {
            document.querySelectorAll('.bitstream-composer').forEach(composerRoot => {
                const ctx = {};
                const form = composerRoot.querySelector('.bitstream-sidebar-composer-form');
                if (!form) return;

                const statusEl = composerRoot.querySelector('.bitstream-sidebar-composer-status');
                const submitBtn = form.querySelector('.bitstream-composer-submit');
                const textarea = form.querySelector('#bitstream-quick-bit-content');
                const submitNonce = composerRoot.dataset.submitNonce || (window.bitstream_ajax && bitstream_ajax.composer_submit_nonce) || '';

                // Mobile only: grow textarea as user types (unconditionally bind, check inside)
                if (textarea) {
                    window.BitStream.Editor.init(textarea);

                    textarea.addEventListener('input', () => {
                        if (window.BitStream.isMobileLayout()) {
                            window.BitStream.UI.bsMobileAutoResize(textarea);
                        } else {
                            const flexItem = textarea.closest('.bs-textarea-container') || textarea;
                            flexItem.style.removeProperty('flex-basis');
                        }
                    });
                    
                    if (window.BitStream.isMobileLayout() && window.BitStream.Editor.getEditorValue(textarea)) {
                        window.BitStream.UI.bsMobileAutoResize(textarea);
                    }
                }

                // Hidden inputs
                const hAttachmentId = form.querySelector('#bitstream-composer-attachment-id');
                const hAttachmentIds = form.querySelector('#bitstream-composer-attachment-ids');
                const hRebitUrl = form.querySelector('#bitstream-composer-rebit-url');
                const hRebitOgTitle = form.querySelector('#bitstream-composer-rebit-og-title');
                const hRebitOgDesc = form.querySelector('#bitstream-composer-rebit-og-desc');
                const hRebitOgImage = form.querySelector('#bitstream-composer-rebit-og-image');
                const hRebitOgImageRemoved = form.querySelector('#bitstream-composer-rebit-og-image-removed');
                const hRebitAttachmentId = form.querySelector('#bitstream-composer-rebit-attachment-id');
                const inlineRebitMeta = form.querySelector('#bitstream-composer-rebit-inline-meta');
                const inlineRebitTitle = form.querySelector('#bitstream-composer-rebit-inline-title');
                const inlineRebitDesc = form.querySelector('#bitstream-composer-rebit-inline-desc');
                const hScheduleEnabled = form.querySelector('#bitstream-composer-schedule-enabled');
                const hScheduleDatetime = form.querySelector('#bitstream-composer-schedule-datetime');
                const hScheduleUtc = form.querySelector('#bitstream-composer-schedule-utc');
                // The picker shows the writer's own clock; the server also gets the exact moment in
                // UTC, so a writer in another timezone than the site schedules what they see.
                const setScheduleDatetime = (value) => {
                    if (hScheduleDatetime) hScheduleDatetime.value = value || '';
                    if (hScheduleUtc) {
                        const moment = value ? new Date(value) : null;
                        hScheduleUtc.value = moment && !isNaN(moment.getTime()) ? moment.toISOString() : '';
                    }
                };
                const utcToLocalInput = (iso) => {
                    const t = new Date(iso);
                    if (isNaN(t.getTime())) return '';
                    const pad = n => String(n).padStart(2, '0');
                    return `${t.getFullYear()}-${pad(t.getMonth() + 1)}-${pad(t.getDate())}T${pad(t.getHours())}:${pad(t.getMinutes())}`;
                };
                const hEditPostId = form.querySelector('#bitstream-composer-edit-post-id');
                const hMoodEmoji = form.querySelector('#bitstream-composer-mood-emoji');
                const hMoodEmotion = form.querySelector('#bitstream-composer-mood-emotion');
                const hQuotePostId = form.querySelector('#bitstream-composer-quote-post-id');
                // Set by the link part (composer-link.js): renderRebitLivePreview, updateModalImagePreview,
                // openRebitMetaEditor, closeRebitMetaEditor, updateRebitEditVisibility.
                Object.assign(ctx, { renderRebitLivePreview: null, updateModalImagePreview: null, openRebitMetaEditor: null, closeRebitMetaEditor: null, updateRebitEditVisibility: null });

                // Preview containers
                const previewArea = form.querySelector('.bitstream-composer-preview-area');
                const previewCarousel = form.querySelector('.bitstream-composer-preview-carousel');
                const previewDotsEl = form.querySelector('.bitstream-composer-preview-dots');
                const previewRebit = form.querySelector('.bitstream-composer-preview-rebit');
                const previewRebitCard = form.querySelector('.bitstream-composer-preview-rebit-card');
                const previewMedia = form.querySelector('.bitstream-composer-preview-media');
                const previewMediaThumb = form.querySelector('.bitstream-composer-preview-media-thumb');
                const previewSchedule = form.querySelector('.bitstream-composer-preview-schedule');
                const previewScheduleDate = form.querySelector('.bitstream-composer-preview-schedule-date');
                const previewMood = form.querySelector('.bitstream-composer-preview-mood');
                const previewMoodEmoji = form.querySelector('.bitstream-composer-preview-mood-emoji');
                const previewMoodText = form.querySelector('.bitstream-composer-preview-mood-text');

                function setPreviewMoodDisplay(emoji, emotion) {
                    if (!previewMood) return;
                    if (emotion) {
                        if (previewMoodEmoji) previewMoodEmoji.textContent = emoji || '';
                        if (previewMoodText) previewMoodText.innerHTML = `feeling <strong>${window.BitStream.escapeHtml(emotion)}</strong>`;
                        if (previewMoodEmoji) window.BitStream.Timeline.parseEmojis(previewMoodEmoji);
                        if (previewMoodText) window.BitStream.Timeline.parseEmojis(previewMoodText);
                        previewMood.hidden = false;
                    } else {
                        if (previewMoodEmoji) previewMoodEmoji.textContent = '';
                        if (previewMoodText) previewMoodText.textContent = '';
                        previewMood.hidden = true;
                    }
                }
                const editBanner = form.querySelector('#bitstream-composer-edit-banner');
                const editBannerTitle = form.querySelector('#bitstream-composer-edit-title');
                const editCancelBtn = form.querySelector('#bitstream-composer-edit-cancel-btn');
                const previewQuote = form.querySelector('.bitstream-composer-preview-quote');
                const previewQuoteCard = form.querySelector('.bitstream-composer-preview-quote-card');

                // Mood popover/modal elements
                const moodModal = composerRoot.querySelector('.bitstream-composer-popover-mood');
                ctx.customMoods = (window.bitstream_ajax && bitstream_ajax.custom_moods) || [];
                if (typeof ctx.customMoods === 'object' && !Array.isArray(ctx.customMoods)) {
                    ctx.customMoods = Object.values(ctx.customMoods);
                }

                // Carousel scroll listener reference so we can remove it when re-syncing
                let _carouselScrollHandler = null;

                // Save Draft Button
                const composerSaveDraftActionBtn = form.querySelector('.bitstream-composer-save-draft-action');
                const scheduleBtn = form.querySelector('[data-composer-popover-trigger="schedule"], [data-composer-modal="schedule"]');

                function setStatus(msg, isError = false) {
                    if (!statusEl) return;
                    window.BitStream.setStatus(statusEl, msg, isError);

                    // Locate active open modal
                    const activeModal = document.querySelector('.bitstream-composer-modal:not([hidden]), .bitstream-cropper-modal:not([hidden])');
                    if (activeModal) {
                        const bodyEl = activeModal.querySelector('.bitstream-composer-modal-body, .bitstream-cropper-body');
                        if (bodyEl) {
                            let modalStatusEl = bodyEl.querySelector('.bitstream-modal-status');
                            if (!modalStatusEl) {
                                modalStatusEl = document.createElement('div');
                                modalStatusEl.className = 'bitstream-modal-status bitstream-composer-status';
                                modalStatusEl.setAttribute('aria-live', 'polite');
                                bodyEl.insertBefore(modalStatusEl, bodyEl.firstChild);
                            }
                            window.BitStream.setStatus(modalStatusEl, msg, isError);
                        }
                    }

                    if (!msg) {
                        document.querySelectorAll('.bitstream-modal-status').forEach(el => window.BitStream.setStatus(el, ''));
                    }
                }

                // The submit button's label, from the composer's state (new or edited bit, its status,
                // link, schedule). Called by syncPreviewArea(), which runs after every such change.
                function updateSubmitLabel() {
                    if (!submitBtn || submitBtn.dataset.bitstreamBusy === '1') return;
                    const isEdit = hEditPostId && hEditPostId.value !== '0';
                    const isRebit = form.dataset.composerType === 'rebit';
                    const isScheduled = hScheduleEnabled && hScheduleEnabled.value === '1';
                    const status = form.dataset.editPostStatus || '';
                    let label;
                    if (isEdit && status !== '' && status !== 'publish') {
                        label = isScheduled ? 'Update Scheduled Post' : 'Publish Draft';
                    } else if (isEdit) {
                        label = isRebit ? 'Update Rebit' : 'Update Bit';
                    } else if (isScheduled) {
                        label = 'Schedule Bit';
                    } else {
                        label = isRebit ? 'Publish Rebit' : 'Post Bit';
                    }
                    submitBtn.textContent = label;
                }

                function syncPreviewArea() {
                    updateSubmitLabel();
                    const hasRebit = previewRebit && !previewRebit.hidden;
                    const hasMedia = previewMedia && !previewMedia.hidden;
                    const hasSched = previewSchedule && !previewSchedule.hidden;
                    const hasMood = previewMood && !previewMood.hidden;
                    const hasQuote = previewQuote && !previewQuote.hidden;
                    if (previewArea) previewArea.hidden = !(hasRebit || hasMedia || hasSched || hasMood || hasQuote);
                    if (textarea) textarea.required = !(hasRebit || hasMedia || hasMood || hasQuote);

                    // Carousel dot indicators — only on mobile/tablet (<1024px)
                    if (!previewCarousel || !previewDotsEl) return;

                    // Remove old scroll listener before potentially re-attaching
                    if (_carouselScrollHandler) {
                        previewCarousel.removeEventListener('scroll', _carouselScrollHandler);
                        _carouselScrollHandler = null;
                    }

                    const isMobileCarousel = window.BitStream.isMobileLayout();
                    const activeCards = [];
                    if (hasRebit && previewRebit) activeCards.push({ card: previewRebit, label: 'Rebit' });
                    if (hasMedia && previewMedia) activeCards.push({ card: previewMedia, label: 'Media' });
                    if (hasMood && previewMood) activeCards.push({ card: previewMood, label: 'Mood' });

                    if (!isMobileCarousel || activeCards.length <= 1) {
                        // Desktop or <= 1 card: hide dots, no snap needed
                        previewDotsEl.hidden = true;
                        previewDotsEl.innerHTML = '';
                        return;
                    }

                    // Multiple cards present on mobile/tablet: build dots
                    previewDotsEl.innerHTML = '';
                    previewDotsEl.hidden = false;
                    previewDotsEl.setAttribute('aria-hidden', 'true');

                    activeCards.forEach(function (item, i) {
                        const dot = document.createElement('button');
                        dot.type = 'button';
                        dot.className = 'bitstream-composer-preview-dot' + (i === 0 ? ' is-active' : '');
                        dot.setAttribute('aria-label', 'Go to ' + item.label);
                        dot.addEventListener('click', function () {
                            previewCarousel.scrollTo({ left: item.card.offsetLeft, behavior: 'smooth' });
                        });
                        previewDotsEl.appendChild(dot);
                    });

                    // Keep active dot in sync as user swipes
                    const dots = previewDotsEl.querySelectorAll('.bitstream-composer-preview-dot');
                    let _rafId = null;
                    _carouselScrollHandler = function () {
                        if (_rafId) return;
                        _rafId = requestAnimationFrame(function () {
                            _rafId = null;
                            const scrollLeft = previewCarousel.scrollLeft;
                            const width = previewCarousel.offsetWidth;
                            const activeIndex = width > 0 ? Math.round(scrollLeft / width) : 0;
                            dots.forEach(function (d, i) {
                                d.classList.toggle('is-active', i === activeIndex);
                            });
                        });
                    };
                    previewCarousel.addEventListener('scroll', _carouselScrollHandler, { passive: true });
                }

                // Modal open/close helpers
                function openModal(name) {
                    setStatus('');
                    if (name === 'composer') {
                        composerRoot.hidden = false;
                        if (typeof window.BitStream.Timeline?.syncBottomNav === 'function') {
                            window.BitStream.Timeline?.syncBottomNav();
                        }
                        const modalBody = composerRoot.querySelector('.bitstream-composer-modal-body');
                        if (modalBody) modalBody.scrollTop = 0;
                        const isMobile = window.BitStream.isMobileLayout();
                        setTimeout(() => {
                            if (textarea) textarea.focus({ preventScroll: true });
                        }, isMobile ? 300 : 50);
                        return;
                    }
                    const modal = composerRoot.querySelector('.bitstream-composer-modal-' + name);
                    if (modal) {
                        modal.hidden = false;
                        const isMobile = window.BitStream.isMobileLayout();
                        if (isMobile) {
                            composerRoot.hidden = false;
                        }

                        if (name === 'drafts' || name === 'scheduled-list') {
                            window.BitStream.Timeline.parseEmojis(modal);
                        }

                        if (name === 'settings') {
                            window.BitStream.updateUrlParams({ show_settings: '1' });
                        }

                    }
                    if (typeof window.BitStream.Timeline?.syncBottomNav === 'function') {
                        window.BitStream.Timeline?.syncBottomNav();
                    }
                }
                ctx.stashedDraft = null;

                // Bring the composer into view: highlight it on desktop, open its screen on mobile.
                function showComposer() {
                    if (!window.BitStream.isMobileLayout()) {
                        composerRoot.scrollIntoView({ behavior: 'smooth', block: 'center' });
                        composerRoot.classList.remove('pulse-highlight');
                        void composerRoot.offsetWidth;
                        composerRoot.classList.add('pulse-highlight');
                        setTimeout(() => composerRoot.classList.remove('pulse-highlight'), 1000);
                    } else {
                        openModal('composer');
                    }
                }

                // Shared with the other composer parts.
                Object.assign(ctx, {
                    bsRebitUrlNote,
                    composerRoot,
                    setPreviewMoodDisplay,
                    setStatus,
                    updateSubmitLabel,
                    syncPreviewArea,
                    openModal,
                    showComposer,
                    form,
                    submitBtn,
                    textarea,
                    submitNonce,
                    hAttachmentId,
                    hAttachmentIds,
                    hRebitUrl,
                    hRebitOgTitle,
                    hRebitOgDesc,
                    hRebitOgImage,
                    hRebitOgImageRemoved,
                    hRebitAttachmentId,
                    inlineRebitMeta,
                    inlineRebitTitle,
                    inlineRebitDesc,
                    hScheduleEnabled,
                    hScheduleDatetime,
                    setScheduleDatetime,
                    utcToLocalInput,
                    hEditPostId,
                    hMoodEmoji,
                    hMoodEmotion,
                    hQuotePostId,
                    previewArea,
                    previewCarousel,
                    previewRebit,
                    previewRebitCard,
                    previewMedia,
                    previewMediaThumb,
                    previewSchedule,
                    previewScheduleDate,
                    previewMood,
                    editBanner,
                    editBannerTitle,
                    editCancelBtn,
                    previewQuote,
                    previewQuoteCard,
                    moodModal,
                    composerSaveDraftActionBtn,
                    scheduleBtn,
                });

                // The rest of the composer, in this order (assets/js/composer/).
                ['edit', 'emojiPicker', 'moods', 'link', 'media', 'lists', 'share', 'submit'].forEach((part) => window.BitStream.ComposerParts[part](ctx));
            });
        }
    };
})();
