(function () {
    // Plain-text "Rebit: <url>" note for the preview card (the URL is never parsed as HTML).
    function bsRebitUrlNote(url) {
        const note = document.createElement('p');
        note.style.fontSize = '0.85rem';
        note.style.color = 'var(--bitstream-text-secondary, #555)';
        note.textContent = 'Rebit: ' + (url || '');
        return note;
    }

    // Export namespace
    window.BitStream = window.BitStream || {};
    window.BitStream.Composer = {
        init: function () {
            document.querySelectorAll('.bitstream-composer').forEach(composerRoot => {
                const form = composerRoot.querySelector('.bitstream-sidebar-composer-form');
                if (!form) return;

                const statusEl = composerRoot.querySelector('.bitstream-sidebar-composer-status');
                const submitBtn = form.querySelector('.bitstream-composer-submit');
                const textarea = form.querySelector('#bitstream-quick-bit-content');
                const submitNonce = composerRoot.dataset.submitNonce || (window.bitstream_ajax && bitstream_ajax.composer_submit_nonce) || '';

                // Mobile only: grow textarea as user types (unconditionally bind, check inside)
                if (textarea) {
                    if (window.BitStream && window.BitStream.Editor) {
                        window.BitStream.Editor.init(textarea);
                    }

                    textarea.addEventListener('input', () => {
                        if (window.BitStream.isMobileLayout()) {
                            if (typeof window.BitStream.UI?.bsMobileAutoResize === 'function') {
                                window.BitStream.UI?.bsMobileAutoResize(textarea);
                            }
                        } else {
                            const flexItem = textarea.closest('.bs-textarea-container') || textarea;
                            flexItem.style.removeProperty('flex-basis');
                        }
                    });
                    
                    if (window.BitStream.isMobileLayout() && (window.BitStream && window.BitStream.Editor ? window.BitStream.Editor.getEditorValue(textarea) : (textarea.value || ''))) {
                        if (typeof window.BitStream.UI?.bsMobileAutoResize === 'function') {
                            window.BitStream.UI?.bsMobileAutoResize(textarea);
                        }
                    }
                }

                // Hidden inputs
                const hAttachmentId = form.querySelector('#bitstream-composer-attachment-id');
                const hAttachmentIds = form.querySelector('#bitstream-composer-attachment-ids');
                const modalAttachmentId = composerRoot.querySelector('#bitstream-composer-modal-media-attachment-id');
                const modalAttachmentIds = composerRoot.querySelector('#bitstream-composer-modal-media-attachment-ids');
                if (hAttachmentId && modalAttachmentId && hAttachmentId.value && !modalAttachmentId.value) {
                    modalAttachmentId.value = hAttachmentId.value;
                }
                if (hAttachmentIds && modalAttachmentIds && hAttachmentIds.value && !modalAttachmentIds.value) {
                    modalAttachmentIds.value = hAttachmentIds.value;
                }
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
                let renderRebitLivePreview, updateModalImagePreview, closeRebitMetaEditor;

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
                        if (previewMoodText) previewMoodText.innerHTML = `feeling <strong>${emotion}</strong>`;
                        if (typeof window.BitStream.Timeline?.parseEmojis === 'function') {
                            if (previewMoodEmoji) window.BitStream.Timeline?.parseEmojis(previewMoodEmoji);
                            if (previewMoodText) window.BitStream.Timeline?.parseEmojis(previewMoodText);
                        }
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
                const moodModal = composerRoot.querySelector('.bitstream-composer-popover-mood, .bitstream-composer-modal-mood');
                let customMoods = (window.bitstream_ajax && bitstream_ajax.custom_moods) || [];
                if (typeof customMoods === 'object' && !Array.isArray(customMoods)) {
                    customMoods = Object.values(customMoods);
                }
                const previewDraft = null;
                const previewDraftLabel = null;

                // Carousel scroll listener reference so we can remove it when re-syncing
                let _carouselScrollHandler = null;

                // Save Draft Button
                const composerSaveDraftBtn = null;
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
                            modalStatusEl.textContent = msg;
                            modalStatusEl.classList.toggle('is-error', isError);
                            modalStatusEl.classList.toggle('is-success', !isError && !!msg);

                            if (!msg) {
                                modalStatusEl.textContent = '';
                                modalStatusEl.className = 'bitstream-modal-status bitstream-composer-status';
                            }
                        }
                    }

                    if (!msg) {
                        document.querySelectorAll('.bitstream-modal-status').forEach(el => {
                            el.textContent = '';
                            el.className = 'bitstream-modal-status bitstream-composer-status';
                        });
                    }
                }

                function syncPreviewArea() {
                    const hasRebit = previewRebit && !previewRebit.hidden;
                    const hasMedia = previewMedia && !previewMedia.hidden;
                    const hasSched = previewSchedule && !previewSchedule.hidden;
                    const hasMood = previewMood && !previewMood.hidden;
                    const hasDraft = previewDraft && !previewDraft.hidden;
                    const hasQuote = previewQuote && !previewQuote.hidden;
                    if (previewArea) previewArea.hidden = !(hasRebit || hasMedia || hasSched || hasDraft || hasMood || hasQuote);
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
                            if (typeof window.BitStream.Timeline?.parseEmojis === 'function') {
                                window.BitStream.Timeline?.parseEmojis(modal);
                            }
                        }

                        if (name === 'settings') {
                            window.BitStream.updateUrlParams({ show_settings: '1' });
                        }

                        if (name === 'media') {
                            const mMediaPreview = modal.querySelector('#bitstream-composer-modal-media-preview');
                            if (mMediaPreview && previewMediaThumb) {
                                const currentAttachments = typeof window.BitStream.Media?.getExistingAttachments === 'function' ? window.BitStream.Media?.getExistingAttachments(previewMediaThumb) : [];
                                if (typeof window.BitStream.Media?.updateAttachmentsList === 'function') {
                                    window.BitStream.Media?.updateAttachmentsList(mMediaPreview, currentAttachments);
                                }
                            }
                        }

                        if (name === 'rebit') {
                            const mRebitUrl = modal.querySelector('#bitstream-composer-modal-rebit-url');
                            const mRebitFetch = modal.querySelector('.bitstream-composer-rebit-fetch');
                            const rebitMetaModal = composerRoot.querySelector('.bitstream-composer-modal-rebit-meta');

                            if (hRebitUrl && mRebitUrl) {
                                mRebitUrl.value = hRebitUrl.value || '';
                            }

                            if (hRebitUrl && hRebitUrl.value) {
                                const mRebitTitle = rebitMetaModal ? rebitMetaModal.querySelector('#bitstream-composer-modal-rebit-og-title') : null;
                                const mRebitDesc = rebitMetaModal ? rebitMetaModal.querySelector('#bitstream-composer-modal-rebit-og-desc') : null;

                                if (mRebitTitle && hRebitOgTitle) {
                                    mRebitTitle.value = hRebitOgTitle.value || '';
                                }
                                if (mRebitDesc && hRebitOgDesc) {
                                    mRebitDesc.value = hRebitOgDesc.value || '';
                                }

                                if (mRebitFetch) {
                                    mRebitFetch.classList.add('is-edit-mode');
                                    mRebitFetch.textContent = 'Edit metadata';
                                }

                                if (renderRebitLivePreview) {
                                    renderRebitLivePreview(hRebitUrl.value);
                                }
                            } else {
                                if (mRebitFetch) {
                                    mRebitFetch.classList.remove('is-edit-mode');
                                    mRebitFetch.textContent = 'Fetch metadata';
                                }
                                const mRebitPreviewRoot = modal.querySelector('.bitstream-composer-rebit-live-preview');
                                const mRebitPreviewCard = modal.querySelector('.bitstream-composer-rebit-live-preview-card');
                                if (mRebitPreviewRoot) mRebitPreviewRoot.hidden = true;
                                if (mRebitPreviewCard) mRebitPreviewCard.innerHTML = '';
                            }
                        }

                        if (name === 'rebit-meta') {
                            if (typeof updateModalImagePreview === 'function') {
                                updateModalImagePreview();
                            }
                        }

                        if (name === 'mood') {
                            renderMoodReactions();
                        }
                    }
                    if (typeof window.BitStream.Timeline?.syncBottomNav === 'function') {
                        window.BitStream.Timeline?.syncBottomNav();
                    }
                }
                let stashedDraft = null;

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

                function enterEditMode(postId, postType = 'bit') {
                    const { content: currentContent, hasMedia, hasMood, hasRebit, hasQuote } = readComposerState();

                    if (!hEditPostId || parseInt(hEditPostId.value || '0', 10) <= 0) {
                        if (currentContent || hasMedia || hasMood || hasRebit || hasQuote) {
                            stashedDraft = {
                                content: currentContent,
                                attachmentId: hAttachmentId ? hAttachmentId.value : '',
                                attachmentIds: hAttachmentIds ? hAttachmentIds.value : '',
                                rebitUrl: hRebitUrl ? hRebitUrl.value : '',
                                rebitOgTitle: hRebitOgTitle ? hRebitOgTitle.value : '',
                                rebitOgDesc: hRebitOgDesc ? hRebitOgDesc.value : '',
                                rebitOgImage: hRebitOgImage ? hRebitOgImage.value : '',
                                rebitOgImageRemoved: hRebitOgImageRemoved ? hRebitOgImageRemoved.value : '0',
                                rebitAttachmentId: hRebitAttachmentId ? hRebitAttachmentId.value : '',
                                moodEmoji: hMoodEmoji ? hMoodEmoji.value : '',
                                moodEmotion: hMoodEmotion ? hMoodEmotion.value : '',
                                quotePostId: hQuotePostId ? hQuotePostId.value : '',
                                previewMediaHtml: previewMediaThumb ? previewMediaThumb.innerHTML : '',
                                previewRebitHtml: previewRebitCard ? previewRebitCard.innerHTML : '',
                                previewQuoteHtml: previewQuoteCard ? previewQuoteCard.innerHTML : '',
                                hasMedia: previewMedia ? !previewMedia.hidden : false,
                                hasRebit: previewRebit ? !previewRebit.hidden : false,
                                hasMood: previewMood ? !previewMood.hidden : false,
                                hasQuote: previewQuote ? !previewQuote.hidden : false,
                                composerType: form.dataset.composerType || 'bit'
                            };
                        }
                    }

                    if (hEditPostId) hEditPostId.value = String(postId);
                    form.dataset.composerType = postType === 'rebit' ? 'rebit' : 'bit';
                    if (postType === 'rebit' && textarea) textarea.required = false;
                    if (editBanner) editBanner.hidden = false;
                    if (editBannerTitle) editBannerTitle.textContent = postType === 'rebit' ? `Editing Rebit #${postId}` : `Editing Bit #${postId}`;
                    if (submitBtn) submitBtn.textContent = postType === 'rebit' ? 'Update Rebit' : 'Update Bit';
                    if (composerSaveDraftActionBtn) composerSaveDraftActionBtn.style.display = 'none';

                    showComposer();
                }

                function exitEditMode() {
                    if (hEditPostId) hEditPostId.value = '0';
                    delete form.dataset.editPostStatus;
                    if (editBanner) editBanner.hidden = true;
                    if (submitBtn) submitBtn.textContent = 'Post Bit';
                    if (composerSaveDraftActionBtn) composerSaveDraftActionBtn.style.display = 'block';
                    if (scheduleBtn) {
                        scheduleBtn.disabled = false;
                        scheduleBtn.classList.remove('is-disabled');
                        scheduleBtn.title = 'Schedule';
                    }

                    if (stashedDraft) {
                        if (textarea) {
                            if (window.BitStream && window.BitStream.Editor) {
                                window.BitStream.Editor.setEditorValue(textarea, stashedDraft.content);
                            } else {
                                textarea.value = stashedDraft.content;
                            }
                        }
                        if (hAttachmentId) hAttachmentId.value = stashedDraft.attachmentId;
                        if (hAttachmentIds) hAttachmentIds.value = stashedDraft.attachmentIds;
                        if (hRebitUrl) hRebitUrl.value = stashedDraft.rebitUrl;
                        if (hRebitOgTitle) hRebitOgTitle.value = stashedDraft.rebitOgTitle;
                        if (hRebitOgDesc) hRebitOgDesc.value = stashedDraft.rebitOgDesc;
                        if (hRebitOgImage) hRebitOgImage.value = stashedDraft.rebitOgImage;
                        if (hRebitOgImageRemoved) hRebitOgImageRemoved.value = stashedDraft.rebitOgImageRemoved || '0';
                        if (hRebitAttachmentId) hRebitAttachmentId.value = stashedDraft.rebitAttachmentId || '';
                        if (hMoodEmoji) hMoodEmoji.value = stashedDraft.moodEmoji;
                        if (hMoodEmotion) hMoodEmotion.value = stashedDraft.moodEmotion;
                        if (hQuotePostId) hQuotePostId.value = stashedDraft.quotePostId;

                        form.dataset.composerType = stashedDraft.composerType || 'bit';
                        if (textarea) textarea.required = (form.dataset.composerType === 'bit');

                        if (previewMediaThumb) previewMediaThumb.innerHTML = stashedDraft.previewMediaHtml;
                        if (previewMedia) previewMedia.hidden = !stashedDraft.hasMedia;
                        if (previewRebitCard) previewRebitCard.innerHTML = stashedDraft.previewRebitHtml;
                        if (previewRebit) previewRebit.hidden = !stashedDraft.hasRebit;
                        if (stashedDraft.hasMood && stashedDraft.moodEmotion) {
                            setPreviewMoodDisplay(stashedDraft.moodEmoji, stashedDraft.moodEmotion);
                        } else {
                            setPreviewMoodDisplay('', '');
                        }
                        if (previewQuoteCard) previewQuoteCard.innerHTML = stashedDraft.previewQuoteHtml;
                        if (previewQuote) previewQuote.hidden = !stashedDraft.hasQuote;

                        stashedDraft = null;
                    } else {
                        clearComposer();
                    }
                    syncPreviewArea();
                }

                // Empty the hidden link-preview (rebit) fields and hide the rebit preview.
                function clearRebitFields() {
                    if (hRebitUrl) hRebitUrl.value = '';
                    if (hRebitOgTitle) hRebitOgTitle.value = '';
                    if (hRebitOgDesc) hRebitOgDesc.value = '';
                    if (hRebitOgImage) hRebitOgImage.value = '';
                    if (hRebitOgImageRemoved) hRebitOgImageRemoved.value = '0';
                    if (hRebitAttachmentId) hRebitAttachmentId.value = '';
                    if (previewRebitCard) previewRebitCard.innerHTML = '';
                    if (previewRebit) previewRebit.hidden = true;
                }

                // What the composer currently holds (used to decide whether there is a draft to keep).
                function readComposerState() {
                    const editor = window.BitStream && window.BitStream.Editor;
                    return {
                        content: textarea ? (editor ? editor.getEditorValue(textarea) : (textarea.value || '')).trim() : '',
                        hasRebit: hRebitUrl ? hRebitUrl.value.trim() : '',
                        hasMedia: !!hAttachmentId && parseInt(hAttachmentId.value || '0', 10) > 0,
                        hasMood: hMoodEmotion ? hMoodEmotion.value.trim() : '',
                        hasQuote: !!hQuotePostId && parseInt(hQuotePostId.value || '0', 10) > 0
                    };
                }

                // Copy the link-preview (rebit) fields into a save request.
                function appendRebitFields(fd, url) {
                    fd.set('rebit_url', url);
                    if (hRebitOgTitle) fd.set('rebit_og_title', hRebitOgTitle.value);
                    if (hRebitOgDesc) fd.set('rebit_og_desc', hRebitOgDesc.value);
                    if (hRebitOgImage) fd.set('rebit_og_image', hRebitOgImage.value);
                    if (hRebitOgImageRemoved) fd.set('rebit_og_image_removed', hRebitOgImageRemoved.value);
                    if (hRebitAttachmentId) fd.set('rebit_attachment_id', hRebitAttachmentId.value);
                }

                // Fill the composer fields from bitstream_get_post_edit_data (shared by editing from
                // the timeline and opening a draft or scheduled bit from its list).
                function applyEditData(d) {
                    if (textarea) {
                        if (window.BitStream && window.BitStream.Editor) {
                            window.BitStream.Editor.setEditorValue(textarea, d.content || '');
                        } else {
                            textarea.value = d.content || '';
                        }
                    }

                    if (hMoodEmoji) hMoodEmoji.value = d.mood_emoji || '';
                    if (hMoodEmotion) hMoodEmotion.value = d.mood_emotion || '';
                    setPreviewMoodDisplay(d.mood_emoji || '', d.mood_emotion || '');

                    if (d.rebit_url) {
                        if (hRebitUrl) hRebitUrl.value = d.rebit_url;
                        if (hRebitOgTitle) hRebitOgTitle.value = d.og_title || '';
                        if (hRebitOgDesc) hRebitOgDesc.value = d.og_desc || '';
                        if (hRebitOgImage) hRebitOgImage.value = d.og_image || '';
                        if (hRebitOgImageRemoved) hRebitOgImageRemoved.value = '0';
                        if (hRebitAttachmentId) hRebitAttachmentId.value = d.rebit_attachment_id ? String(d.rebit_attachment_id) : '0';
                        if (inlineRebitTitle) inlineRebitTitle.value = d.og_title || '';
                        if (inlineRebitDesc) inlineRebitDesc.value = d.og_desc || '';

                        const mRebitUrl = composerRoot.querySelector('#bitstream-composer-modal-rebit-url');
                        const mRebitTitle = composerRoot.querySelector('#bitstream-composer-modal-rebit-og-title');
                        const mRebitDesc = composerRoot.querySelector('#bitstream-composer-modal-rebit-og-desc');
                        const mRebitFetch = composerRoot.querySelector('.bitstream-composer-rebit-fetch');
                        if (mRebitUrl) mRebitUrl.value = d.rebit_url;
                        if (mRebitTitle) mRebitTitle.value = d.og_title || '';
                        if (mRebitDesc) mRebitDesc.value = d.og_desc || '';
                        if (mRebitFetch) {
                            mRebitFetch.classList.add('is-edit-mode');
                            mRebitFetch.textContent = 'Edit metadata';
                        }

                        if (typeof updateModalImagePreview === 'function') updateModalImagePreview();
                        if (previewRebitCard) previewRebitCard.replaceChildren(bsRebitUrlNote(d.rebit_url));
                        if (previewRebit) previewRebit.hidden = false;
                        if (typeof renderRebitLivePreview === 'function') renderRebitLivePreview(d.rebit_url);
                    } else {
                        clearRebitFields();
                    }

                    if (d.quote_post_id > 0 && d.quote_preview_html) {
                        if (hQuotePostId) hQuotePostId.value = String(d.quote_post_id);
                        if (previewQuoteCard) previewQuoteCard.innerHTML = d.quote_preview_html;
                        if (previewQuote) previewQuote.hidden = false;
                    } else {
                        if (hQuotePostId) hQuotePostId.value = '0';
                        if (previewQuoteCard) previewQuoteCard.innerHTML = '';
                        if (previewQuote) previewQuote.hidden = true;
                    }

                    const attachments = Array.isArray(d.attachments) ? d.attachments : [];
                    if (hAttachmentIds) hAttachmentIds.value = attachments.length ? (d.attachment_ids || '') : '';
                    if (hAttachmentId) hAttachmentId.value = attachments.length ? String(d.attachment_id || attachments[0].id) : '';
                    if (typeof window.BitStream.Media?.updateAttachmentsList === 'function' && previewMediaThumb) {
                        window.BitStream.Media?.updateAttachmentsList(previewMediaThumb, attachments);
                    }
                    if (previewMedia) previewMedia.hidden = attachments.length === 0;

                    const isRebit = d.post_type === 'rebit';
                    form.dataset.composerType = isRebit ? 'rebit' : 'bit';
                    if (textarea) textarea.required = !(isRebit || attachments.length || d.mood_emotion || d.quote_post_id > 0);
                }

                function loadEditPostData(postId, postType = 'bit') {
                    enterEditMode(postId, postType);
                    setStatus('Loading post data…');

                    const fd = new FormData();
                    fd.append('action', 'bitstream_get_post_edit_data');
                    fd.append('nonce', submitNonce);
                    fd.append('post_id', postId);

                    window.BitStream.ajax(null, fd)
                        .then(res => {
                            if (!res.success || !res.data) throw new Error(res.data || 'Could not load post data.');
                            if (hEditPostId && hEditPostId.value !== String(postId)) {
                                return;
                            }
                            const data = res.data;
                            form.dataset.editPostStatus = data.post_status || '';

                            const actualPostType = data.post_type || postType;
                            form.dataset.composerType = actualPostType === 'rebit' ? 'rebit' : 'bit';
                            if (actualPostType === 'rebit' && textarea) textarea.required = false;
                            if (editBannerTitle) editBannerTitle.textContent = actualPostType === 'rebit' ? `Editing Rebit #${postId}` : `Editing Bit #${postId}`;
                            if (submitBtn) submitBtn.textContent = actualPostType === 'rebit' ? 'Update Rebit' : 'Update Bit';

                            applyEditData(data);

                            if (data.post_status === 'publish') {
                                if (scheduleBtn) {
                                    scheduleBtn.disabled = true;
                                    scheduleBtn.classList.add('is-disabled');
                                    scheduleBtn.title = 'Scheduling is disabled when editing a published bit';
                                }
                            } else {
                                if (scheduleBtn) {
                                    scheduleBtn.disabled = false;
                                    scheduleBtn.classList.remove('is-disabled');
                                    scheduleBtn.title = 'Schedule';
                                }
                            }

                            setStatus('');
                            syncPreviewArea();
                        })
                        .catch(err => {
                            setStatus(err.message || 'Error loading post.', true);
                        });
                }

                function loadQuoteData(quotePostId) {
                    if (hEditPostId && hEditPostId.value !== '0') {
                        exitEditMode();
                    }
                    if (hEditPostId) hEditPostId.value = '0';
                    if (editBanner) editBanner.hidden = true;
                    form.dataset.composerType = 'bit';
                    if (submitBtn) {
                        const isScheduled = hScheduleEnabled && hScheduleEnabled.value === '1';
                        submitBtn.textContent = isScheduled ? 'Schedule Bit' : 'Post Bit';
                    }
                    if (composerSaveDraftActionBtn) composerSaveDraftActionBtn.style.display = 'block';

                    // Clear any previous Rebit state
                    clearRebitFields();
                    if (inlineRebitMeta) inlineRebitMeta.hidden = true;
                    if (inlineRebitTitle) inlineRebitTitle.value = '';
                    if (inlineRebitDesc) inlineRebitDesc.value = '';

                    if (hQuotePostId) hQuotePostId.value = String(quotePostId);
                    setStatus('Loading quote preview…');

                    // Immediately open / focus composer so user gets instant visual response
                    showComposer();
                    if (textarea) textarea.focus();


                    window.BitStream.ajax('bitstream_get_quote_preview', { nonce: submitNonce, post_id: quotePostId, quote_post_id: quotePostId })
                        .then(res => {
                            if (!res.success || !res.data) throw new Error(res.data || 'Could not load quote preview.');
                            if (hQuotePostId && hQuotePostId.value !== String(quotePostId)) {
                                return;
                            }
                            const responseData = res.data;

                            if (previewQuoteCard) previewQuoteCard.innerHTML = responseData.quote_preview_html || '';
                            if (previewQuote) previewQuote.hidden = false;
                            setStatus('');
                            syncPreviewArea();
                            if (textarea) textarea.focus();
                        })
                        .catch(err => {
                            setStatus(err.message || 'Error loading quote.', true);
                        });
                }

                if (editCancelBtn) {
                    editCancelBtn.addEventListener('click', (e) => {
                        e.preventDefault();
                        exitEditMode();
                    });
                }

                function clearComposer() {
                    if (form) form.reset();
                    if (typeof closeAllBsEmojiPickers === 'function') {
                        closeAllBsEmojiPickers();
                    }
                    if (hAttachmentId) hAttachmentId.value = '';
                    if (hAttachmentIds) hAttachmentIds.value = '';
                    if (previewMediaThumb) previewMediaThumb.innerHTML = '';
                    if (previewMedia) previewMedia.hidden = true;
                    clearRebitFields();
                    if (previewArea) previewArea.hidden = true;
                    if (textarea) {
                        if (window.BitStream && window.BitStream.Editor) {
                            window.BitStream.Editor.setEditorValue(textarea, '');
                        } else {
                            textarea.value = '';
                        }
                    }
                    if (hScheduleEnabled) hScheduleEnabled.value = '0';
                    setScheduleDatetime('');
                    if (previewSchedule) previewSchedule.hidden = true;
                    if (previewDraft) previewDraft.hidden = true;
                    if (hMoodEmoji) hMoodEmoji.value = '';
                    if (hMoodEmotion) hMoodEmotion.value = '';
                    if (previewMood) previewMood.hidden = true;
                    if (hQuotePostId) hQuotePostId.value = '0';
                    if (previewQuoteCard) previewQuoteCard.innerHTML = '';
                    if (previewQuote) previewQuote.hidden = true;
                    if (editBanner) editBanner.hidden = true;
                    if (scheduleBtn) {
                        scheduleBtn.disabled = false;
                        scheduleBtn.classList.remove('is-disabled');
                        scheduleBtn.title = 'Schedule';
                    }
                    const rebitPopover = composerRoot.querySelector('.bitstream-composer-popover-rebit');
                    if (rebitPopover) {
                        const rInput = rebitPopover.querySelector('#bitstream-composer-rebit-popover-input, .bitstream-rebit-popover-input');
                        if (rInput) rInput.value = '';
                        const rStatus = rebitPopover.querySelector('#bitstream-composer-rebit-popover-status');
                        if (rStatus) { rStatus.hidden = true; rStatus.textContent = ''; }
                    }
                    const inlineRebitMeta = form.querySelector('#bitstream-composer-rebit-inline-meta');
                    if (inlineRebitMeta) inlineRebitMeta.hidden = true;
                    if (inlineRebitTitle) inlineRebitTitle.value = '';
                    if (inlineRebitDesc) inlineRebitDesc.value = '';
                    if (typeof updateModalImagePreview === 'function') updateModalImagePreview();
                    const fileInput = form.querySelector('#bitstream-composer-file-input');
                    if (fileInput) fileInput.value = '';
                    if (typeof closeAllPopovers === 'function') closeAllPopovers();
                    if (hEditPostId) hEditPostId.value = '0';
                    form.dataset.composerType = 'bit';
                    if (textarea) textarea.required = true;
                    if (submitBtn) submitBtn.textContent = 'Post Bit';
                    if (composerSaveDraftActionBtn) {
                        composerSaveDraftActionBtn.style.display = 'block';
                    }
                    setStatus('');
                    syncPreviewArea();
                }

                function closeModal(name, keepPosterOpen = false) {
                    setStatus('');
                    if (typeof closeAllBsEmojiPickers === 'function') {
                        closeAllBsEmojiPickers();
                    }
                    if (name === 'composer') {
                        const { content, hasRebit, hasMedia, hasMood, hasQuote } = readComposerState();
                        if (content || hasRebit || hasMedia || hasMood || hasQuote) {
                            if (typeof window.BitStream.Timeline?.showDiscardConfirmation === 'function') {
                                window.BitStream.Timeline?.showDiscardConfirmation('Are you sure you want to discard your draft?', () => {
                                    composerFormIsDirty = false;
                                    composerRoot.hidden = true;
                                    delete composerRoot.dataset.quickActionSource;
                                    composerRoot.querySelectorAll('.bitstream-composer-modal').forEach(m => m.hidden = true);
                                    clearComposer();
                                }, () => {
                                    if (composerSaveDraftActionBtn) {
                                        composerSaveDraftActionBtn.click();
                                    }
                                });
                            }
                            return;
                        }
                        composerRoot.hidden = true;
                        delete composerRoot.dataset.quickActionSource;
                        composerRoot.querySelectorAll('.bitstream-composer-modal').forEach(m => m.hidden = true);
                        if (hEditPostId && hEditPostId.value !== '0') {
                            exitEditMode();
                        } else {
                            clearComposer();
                        }
                    } else {
                        const modal = composerRoot.querySelector('.bitstream-composer-modal-' + name);
                        if (modal) {
                            const isMobile = window.BitStream.isMobileLayout();
                            if (name === 'rebit') {
                                const mRebitUrl = modal.querySelector('#bitstream-composer-modal-rebit-url');
                                const urlVal = mRebitUrl ? mRebitUrl.value.trim() : '';
                                const currentUrl = hRebitUrl ? hRebitUrl.value.trim() : '';
                                if (urlVal && urlVal !== currentUrl) {
                                    if (typeof window.BitStream.Timeline?.showDiscardConfirmation === 'function') {
                                        window.BitStream.Timeline?.showDiscardConfirmation('Are you sure you want to discard this ReBit link?', () => {
                                            modal.hidden = true;
                                            const quickActionSource = composerRoot.dataset.quickActionSource || '';
                                            const shouldCloseComposer = isMobile && !keepPosterOpen && quickActionSource === 'new-rebit';
                                            if (shouldCloseComposer) {
                                                composerRoot.hidden = true;
                                                delete composerRoot.dataset.quickActionSource;
                                            }
                                        });
                                    }
                                    return;
                                }
                            }
                            modal.hidden = true;

                            const quickActionSource = composerRoot.dataset.quickActionSource || '';
                            const shouldCloseComposer = isMobile && !keepPosterOpen && (
                                name === 'settings'
                                || name === 'about'
                                || (name === 'rebit' && quickActionSource === 'new-rebit')
                            );
                            if (shouldCloseComposer) {
                                composerRoot.hidden = true;
                                delete composerRoot.dataset.quickActionSource;
                            }

                            if (name === 'settings') {
                                window.BitStream.removeUrlParams(['show_settings', 'settings_tab']);
                            }
                        }
                    }
                    if (typeof window.BitStream.Timeline?.syncBottomNav === 'function') {
                        window.BitStream.Timeline?.syncBottomNav();
                    }
                }

                // Wire all modal triggers (action buttons, bottom nav items, drawer rows, right rail items)
                document.addEventListener('click', (e) => {
                    const trigger = e.target.closest('[data-composer-modal-trigger], [data-composer-modal]');
                    if (!trigger || trigger.hasAttribute('data-composer-modal-close') || trigger.disabled || trigger.classList.contains('is-disabled')) return;

                    const modalName = trigger.dataset.composerModalTrigger || trigger.dataset.composerModal;
                    if (modalName) {
                        e.preventDefault();
                        if (typeof window.BitStream.Timeline?.closeMore === 'function') {
                            window.BitStream.Timeline?.closeMore();
                        }
                        if (typeof window.BitStream.Timeline?.closeSearch === 'function') {
                            window.BitStream.Timeline?.closeSearch();
                        }
                        openModal(modalName);
                    }
                });

                // Wire all close triggers
                composerRoot.querySelectorAll('[data-composer-modal-close]').forEach(el => {
                    el.addEventListener('click', () => closeModal(el.dataset.composerModalClose));
                });

                // Wire preview edit buttons
                composerRoot.querySelectorAll('.bitstream-composer-preview-edit[data-composer-edit]').forEach(btn => {
                    btn.addEventListener('click', (e) => {
                        e.preventDefault();
                        e.stopPropagation();
                        const editType = btn.dataset.composerEdit;
                        if (editType === 'rebit') {
                            if (typeof openRebitMetaEditor === 'function') {
                                openRebitMetaEditor();
                            }
                        } else if (editType === 'schedule') {
                            const schedBtn = composerRoot.querySelector('[data-composer-popover-trigger="schedule"]');
                            if (typeof togglePopover === 'function') togglePopover('schedule', schedBtn);
                        } else if (editType === 'mood') {
                            const moodBtn = composerRoot.querySelector('[data-composer-popover-trigger="mood"]');
                            if (typeof togglePopover === 'function') togglePopover('mood', moodBtn);
                        } else if (editType === 'media') {
                            const openCropperFn = window.BitStream.Cropper && window.BitStream.Cropper.open;
                            if (openCropperFn) {
                                const attachments = previewMediaThumb && typeof window.BitStream.Media?.getExistingAttachments === 'function' ? window.BitStream.Media?.getExistingAttachments(previewMediaThumb) : [];
                                const targetAttachment = attachments.length > 0 ? attachments[0] : null;
                                const targetId = targetAttachment ? targetAttachment.id : (hAttachmentId ? parseInt(hAttachmentId.value || '0', 10) : 0);
                                // full_web_url is the original for web formats and a JPEG copy for HEIC.
                                const targetUrl = targetAttachment ? (targetAttachment.full_web_url || targetAttachment.preview_url || targetAttachment.url || '') : '';

                                openCropperFn('bitstream-composer-attachment-id', 'bitstream-composer-preview-media-thumb', {
                                    attachmentId: targetId,
                                    url: targetUrl,
                                    originalWidth: targetAttachment ? (targetAttachment.width || 0) : 0,
                                    originalHeight: targetAttachment ? (targetAttachment.height || 0) : 0,
                                    onComplete: (croppedMedia) => {
                                        if (croppedMedia && croppedMedia.id) {
                                            const updated = attachments.length > 0 ? [croppedMedia, ...attachments.slice(1)] : [croppedMedia];
                                            if (typeof window.BitStream.Media?.updateAttachmentsList === 'function' && previewMediaThumb) {
                                                window.BitStream.Media?.updateAttachmentsList(previewMediaThumb, updated);
                                            }
                                            if (hAttachmentId) hAttachmentId.value = String(croppedMedia.id);
                                            if (hAttachmentIds) hAttachmentIds.value = updated.map(a => a.id).join(',');
                                            syncPreviewArea();
                                            if (typeof setStatus === 'function') setStatus('Image cropped.');
                                        }
                                    }
                                });
                            } else if (typeof setStatus === 'function') {
                                setStatus('Image cropper is unavailable.', true);
                            }
                        } else {
                            openModal(editType);
                        }
                    });
                });

                // Wire preview remove buttons
                composerRoot.querySelectorAll('.bitstream-composer-preview-remove[data-composer-remove]').forEach(btn => {
                    btn.addEventListener('click', () => {
                        const type = btn.dataset.composerRemove;
                        if (type === 'rebit') {
                            clearRebitFields();
                            const inlineRebitMeta = form.querySelector('#bitstream-composer-rebit-inline-meta');
                            if (inlineRebitMeta) inlineRebitMeta.hidden = true;
                            const rInput = composerRoot.querySelector('#bitstream-composer-rebit-popover-input, .bitstream-rebit-popover-input');
                            if (rInput) rInput.value = '';
                            form.dataset.composerType = 'bit';
                            if (textarea) textarea.required = true;
                            if (typeof setStatus === 'function') setStatus('');
                        }
                        if (type === 'media') {
                            if (previewMediaThumb) {
                                if (typeof window.BitStream.Media?.updateAttachmentsList === 'function') {
                                    window.BitStream.Media?.updateAttachmentsList(previewMediaThumb, []);
                                }
                            } else {
                                if (hAttachmentId) hAttachmentId.value = '';
                                if (hAttachmentIds) hAttachmentIds.value = '';
                                if (previewMedia) previewMedia.hidden = true;
                            }
                        }
                        if (type === 'schedule') {
                            if (hScheduleEnabled) hScheduleEnabled.value = '0';
                            setScheduleDatetime('');
                            if (previewSchedule) previewSchedule.hidden = true;
                            if (submitBtn) {
                                const isEdit = hEditPostId && hEditPostId.value !== '0';
                                if (isEdit) {
                                    submitBtn.textContent = 'Publish Draft';
                                } else {
                                    const isRebit = form.dataset.composerType === 'rebit';
                                    submitBtn.textContent = isRebit ? 'Publish Rebit' : 'Post Bit';
                                }
                            }
                        }
                        if (type === 'draft') {
                            if (hEditPostId) hEditPostId.value = '0';
                            if (previewDraft) previewDraft.hidden = true;
                            if (composerSaveDraftBtn) composerSaveDraftBtn.style.display = 'none';
                            if (submitBtn) {
                                const isRebit = form.dataset.composerType === 'rebit';
                                submitBtn.textContent = isRebit ? 'Publish Rebit' : 'Post Bit';
                            }
                        }
                        if (type === 'mood') {
                            if (hMoodEmoji) hMoodEmoji.value = '';
                            if (hMoodEmotion) hMoodEmotion.value = '';
                            if (previewMood) previewMood.hidden = true;
                        }
                        if (type === 'quote') {
                            if (hQuotePostId) hQuotePostId.value = '0';
                            if (previewQuote) previewQuote.hidden = true;
                            if (previewQuoteCard) previewQuoteCard.innerHTML = '';
                            const hasRebit = hRebitUrl && hRebitUrl.value.trim();
                            form.dataset.composerType = hasRebit ? 'rebit' : 'bit';
                            if (submitBtn) {
                                const isEdit = hEditPostId && hEditPostId.value !== '0';
                                if (isEdit) {
                                    submitBtn.textContent = hasRebit ? 'Update Rebit' : 'Update Bit';
                                } else {
                                    submitBtn.textContent = hasRebit ? 'Publish Rebit' : 'Post Bit';
                                }
                            }
                        }
                        syncPreviewArea();
                    });
                });

                // Emoji Picker Factory Implementation
                let closeAllBsEmojiPickers = function () {};
                let makeEmojiPicker = null;
                (function () {
                    let _emojiData = null;
                    let _emojiDataPromise = null;
                    const _activePickers = [];

                    closeAllBsEmojiPickers = function () {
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
                            closeAllBsEmojiPickers();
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

                    makeEmojiPicker = createBsEmojiPicker;
                })();

                // Mood Reactions & Emoji Picker Implementation
                const moodEmojiPicker = makeEmojiPicker();
                const textEmojiPicker = makeEmojiPicker();

                // Preset moods come from PHP (BitStream_Ajax_Handlers::PRESET_MOODS).
                const PRELOADED_MOODS = (window.bitstream_ajax && Array.isArray(bitstream_ajax.preset_moods)) ? bitstream_ajax.preset_moods : [];

                function getAllMoods() {
                    const userCustomMoods = Array.isArray(customMoods) ? customMoods : (typeof customMoods === 'object' && customMoods ? Object.values(customMoods) : []);

                    // If customMoods already contains preloaded items (happens after any reorder/delete/full edit),
                    // use it exclusively so the user's ordering is preserved.
                    const hasPreloaded = userCustomMoods.some(cm =>
                        PRELOADED_MOODS.some(pm => pm.emoji === cm.emoji && pm.emotion.toLowerCase() === cm.emotion.toLowerCase())
                    );
                    if (hasPreloaded) {
                        return userCustomMoods.filter(m => m && m.emotion && m.emoji);
                    }

                    // Otherwise merge: preloaded first, then user-only custom moods
                    const list = [...PRELOADED_MOODS];
                    userCustomMoods.forEach(cm => {
                        if (cm && cm.emotion && cm.emoji) {
                            const exists = list.some(m => m.emotion.toLowerCase() === cm.emotion.toLowerCase() && m.emoji === cm.emoji);
                            if (!exists) list.push(cm);
                        }
                    });
                    return list;
                }

                function applyMoodSelection(emoji, emotion) {
                    if (hMoodEmoji) hMoodEmoji.value = emoji;
                    if (hMoodEmotion) hMoodEmotion.value = emotion;
                    setPreviewMoodDisplay(emoji, emotion);
                    syncPreviewArea();
                    if (emotion && previewMood && previewCarousel && window.BitStream.isMobileLayout()) {
                        requestAnimationFrame(() => {
                            previewCarousel.scrollTo({ left: previewMood.offsetLeft, behavior: 'smooth' });
                        });
                    }
                }

                // ── Mood edit mode state ──────────────────────────────────────────────
                let moodEditMode = false;
                let moodEditingIndex = null; // index in getAllMoods() being edited via creator

                // Switch the mood popover between the reactions list and the mood creator.
                function showMoodView(view) {
                    const creator = view === 'creator';
                    if (moodCreator) {
                        moodCreator.hidden = !creator;
                        moodCreator.style.display = creator ? 'flex' : 'none';
                    }
                    if (moodReactionsBar) {
                        moodReactionsBar.hidden = creator;
                        moodReactionsBar.style.display = creator ? 'none' : 'flex';
                    }
                }

                function exitMoodEditMode() {
                    moodEditMode = false;
                    moodEditingIndex = null;
                    commitPendingMoodDelete();
                    showMoodView('reactions');
                    if (moodModal) {
                        const reactionsList = moodModal.querySelector('#bitstream-mood-reactions-list');
                        const editBtn = moodModal.querySelector('#bitstream-mood-edit-trigger');
                        const editHint = moodModal.querySelector('#bitstream-mood-edit-hint');
                        if (reactionsList) reactionsList.classList.remove('is-edit-mode');
                        if (editBtn) editBtn.classList.remove('is-active');
                        if (editHint) editHint.textContent = '';
                    }
                }

                // A deleted mood is saved after the Undo toast closes (BitStream.undoable).
                let pendingMoodDelete = null;
                function commitPendingMoodDelete() {
                    if (pendingMoodDelete) pendingMoodDelete.commit();
                }

                // Drag state
                let dragSrcIndex = null;

                function getAllMoodsLive() {
                    return getAllMoods(); // already defined above
                }

                function saveMoodsToServer(moodsArray) {
                    if (!window.bitstream_ajax || !bitstream_ajax.ajax_url || !submitNonce) return;
                    window.BitStream.ajax('bitstream_save_custom_moods', { nonce: submitNonce, moods: JSON.stringify(moodsArray) }).catch(err => console.error('BitStream: Error saving moods:', err));
                }

                function renderMoodReactions() {
                    if (!moodModal) return;
                    const reactionsBar = moodModal.querySelector('.bitstream-mood-reactions-bar');
                    const reactionsList = moodModal.querySelector('#bitstream-mood-reactions-list');
                    const creator = moodModal.querySelector('#bitstream-mood-creator');
                    const editBtn = moodModal.querySelector('#bitstream-mood-edit-trigger');
                    const editHint = moodModal.querySelector('#bitstream-mood-edit-hint');

                    if (reactionsBar) {
                        reactionsBar.hidden = false;
                        reactionsBar.style.display = 'flex';
                    }
                    if (creator) {
                        creator.hidden = true;
                        creator.style.display = 'none';
                    }
                    moodEditingIndex = null;

                    if (!reactionsList) return;
                    reactionsList.innerHTML = '';

                    if (moodEditMode) {
                        reactionsList.classList.add('is-edit-mode');
                        if (editBtn) editBtn.classList.add('is-active');
                        if (editHint) editHint.textContent = 'Tap to edit · Drag to reorder';
                    } else {
                        reactionsList.classList.remove('is-edit-mode');
                        if (editBtn) editBtn.classList.remove('is-active');
                        if (editHint) editHint.textContent = '';
                    }

                    function triggerHaptic(duration = 60) {
                        try {
                            if (typeof navigator !== 'undefined' && typeof navigator.vibrate === 'function') {
                                const res = navigator.vibrate(duration);
                                if (!res) {
                                    navigator.vibrate([duration]);
                                }
                            }
                        } catch (_) {}
                    }

                    const currentEmoji   = hMoodEmoji?.value || '';
                    const currentEmotion = hMoodEmotion?.value || '';
                    const allMoods = getAllMoodsLive();

                    allMoods.forEach((mood, idx) => {
                        let didDrag = false;
                        const btn = document.createElement('button');
                        btn.type = 'button';
                        btn.className = 'bitstream-mood-reaction-btn';
                        btn.dataset.emoji = mood.emoji;
                        btn.dataset.emotion = mood.emotion;
                        btn.dataset.idx = idx;
                        btn.title = mood.emotion;
                        btn.setAttribute('aria-label', mood.emotion);

                        const isSelected = (currentEmotion && currentEmotion.toLowerCase() === mood.emotion.toLowerCase() && currentEmoji === mood.emoji);
                        if (isSelected && !moodEditMode) btn.classList.add('is-active');

                        btn.innerHTML = `<span class="bitstream-mood-reaction-emoji">${mood.emoji}</span>`;

                        // Delete badge
                        const badge = document.createElement('span');
                        badge.className = 'mood-delete-badge';
                        badge.innerHTML = '<i class="fa-solid fa-xmark" aria-hidden="true"></i>';
                        badge.setAttribute('aria-label', `Remove ${mood.emotion}`);
                        badge.addEventListener('pointerdown', e => e.stopPropagation());
                        badge.addEventListener('click', (e) => {
                            e.preventDefault();
                            e.stopPropagation();
                            deleteMood(idx, mood);
                        });
                        btn.appendChild(badge);

                        // Drag support (desktop: HTML5, mobile: touch long-press)
                        if (moodEditMode) {
                            btn.draggable = true;
                            btn.style.cursor = 'grab';

                            btn.addEventListener('dragstart', (e) => {
                                dragSrcIndex = idx;
                                btn.classList.add('is-dragging');
                                e.dataTransfer.effectAllowed = 'move';
                            });
                            btn.addEventListener('dragend', () => {
                                btn.classList.remove('is-dragging');
                                reactionsList.querySelectorAll('.bitstream-mood-reaction-btn').forEach(b => b.classList.remove('is-drag-over'));
                            });
                            btn.addEventListener('dragover', (e) => {
                                e.preventDefault();
                                e.dataTransfer.dropEffect = 'move';
                                reactionsList.querySelectorAll('.bitstream-mood-reaction-btn').forEach(b => b.classList.remove('is-drag-over'));
                                if (idx !== dragSrcIndex) btn.classList.add('is-drag-over');
                            });
                            btn.addEventListener('drop', (e) => {
                                e.preventDefault();
                                btn.classList.remove('is-drag-over');
                                if (dragSrcIndex === null || dragSrcIndex === idx) return;
                                reorderMoods(dragSrcIndex, idx);
                                dragSrcIndex = null;
                            });

                            // Touch drag reordering (with haptic feedback)
                            let touchDragTimer = null;
                            let touchDragging = false;
                            let startX = 0;
                            let startY = 0;
                            let lastDragOverTarget = null;

                            function startTouchDrag() {
                                if (touchDragging) return;
                                touchDragging = true;
                                didDrag = true;
                                dragSrcIndex = idx;
                                btn.classList.add('is-dragging');
                                triggerHaptic(60);
                            }

                            function getClosestTarget(x, y) {
                                const allBtns = reactionsList.querySelectorAll('.bitstream-mood-reaction-btn');
                                let closest = null;
                                let minDist = 55; // 55px radius threshold around each emoji
                                for (let i = 0; i < allBtns.length; i++) {
                                    const b = allBtns[i];
                                    if (b === btn) continue;
                                    const r = b.getBoundingClientRect();
                                    const cx = r.left + r.width / 2;
                                    const cy = r.top + r.height / 2;
                                    const dist = Math.hypot(x - cx, y - cy);
                                    if (dist < minDist) {
                                        minDist = dist;
                                        closest = b;
                                    }
                                }
                                return closest;
                            }

                            function onDragMove(clientX, clientY) {
                                const dist = Math.hypot(clientX - startX, clientY - startY);
                                if (!touchDragging) {
                                    if (dist > 8) {
                                        clearTimeout(touchDragTimer);
                                        startTouchDrag();
                                    } else {
                                        return;
                                    }
                                }

                                const dx = clientX - startX;
                                const dy = clientY - startY;
                                btn.style.transform = `translate3d(${dx}px, ${dy - 44}px, 0) scale(1.35)`;
                                btn.style.zIndex = '99999';

                                const target = getClosestTarget(clientX, clientY);
                                if (target) {
                                    if (target !== lastDragOverTarget) {
                                        reactionsList.querySelectorAll('.bitstream-mood-reaction-btn').forEach(b => b.classList.remove('is-drag-over'));
                                        target.classList.add('is-drag-over');
                                        lastDragOverTarget = target;
                                        triggerHaptic(60);
                                    }
                                } else {
                                    reactionsList.querySelectorAll('.bitstream-mood-reaction-btn').forEach(b => b.classList.remove('is-drag-over'));
                                    lastDragOverTarget = null;
                                }
                            }

                            function onDragEnd(clientX, clientY) {
                                clearTimeout(touchDragTimer);
                                btn.style.transform = '';
                                btn.style.zIndex = '';
                                const wasDragging = touchDragging;
                                touchDragging = false;
                                btn.classList.remove('is-dragging');
                                reactionsList.querySelectorAll('.bitstream-mood-reaction-btn').forEach(b => b.classList.remove('is-drag-over'));

                                if (wasDragging) {
                                    const target = lastDragOverTarget || getClosestTarget(clientX, clientY);
                                    if (target && target !== btn) {
                                        const targetIdx = parseInt(target.dataset.idx, 10);
                                        if (!isNaN(targetIdx) && targetIdx !== idx) {
                                            triggerHaptic(70);
                                            reorderMoods(idx, targetIdx);
                                        }
                                    }
                                    lastDragOverTarget = null;
                                    dragSrcIndex = null;
                                }
                            }

                            // Prime transient user activation on pointerdown
                            btn.addEventListener('pointerdown', (e) => {
                                if (e.pointerType === 'mouse') return;
                                triggerHaptic(10);
                            });

                            // Touch event cycle with automatic target locking
                            btn.addEventListener('touchstart', (e) => {
                                const touch = e.touches[0];
                                if (!touch) return;
                                startX = touch.clientX;
                                startY = touch.clientY;
                                touchDragging = false;
                                didDrag = false;
                                lastDragOverTarget = null;

                                clearTimeout(touchDragTimer);
                                touchDragTimer = setTimeout(() => {
                                    startTouchDrag();
                                }, 220);
                            }, { passive: false });

                            btn.addEventListener('touchmove', (e) => {
                                const touch = e.touches[0];
                                if (!touch) return;
                                const dist = Math.hypot(touch.clientX - startX, touch.clientY - startY);
                                if (!touchDragging) {
                                    if (dist > 8) {
                                        clearTimeout(touchDragTimer);
                                        startTouchDrag();
                                    } else {
                                        return;
                                    }
                                }
                                if (e.cancelable) e.preventDefault();
                                onDragMove(touch.clientX, touch.clientY);
                            }, { passive: false });

                            btn.addEventListener('touchend', (e) => {
                                const touch = e.changedTouches ? e.changedTouches[0] : null;
                                onDragEnd(touch ? touch.clientX : startX, touch ? touch.clientY : startY);
                            });

                            btn.addEventListener('touchcancel', (e) => {
                                onDragEnd(startX, startY);
                            });
                        }

                        // Click handler: select (normal) or open edit form (edit mode)
                        btn.addEventListener('click', (e) => {
                            e.preventDefault();
                            e.stopPropagation();
                            if (didDrag) {
                                didDrag = false;
                                return;
                            }
                            if (moodEditMode) {
                                openMoodEditorFor(idx, mood);
                            } else {
                                triggerHaptic(15);
                                if (btn.classList.contains('is-active')) {
                                    applyMoodSelection('', '');
                                } else {
                                    applyMoodSelection(mood.emoji, mood.emotion);
                                }
                                if (typeof closeAllPopovers === 'function') closeAllPopovers();
                            }
                        });

                        reactionsList.appendChild(btn);
                    });

                    if (typeof window.BitStream.Timeline?.parseEmojis === 'function') {
                        window.BitStream.Timeline?.parseEmojis(reactionsList);
                    }
                }

                function reorderMoods(fromIdx, toIdx) {
                    const all = getAllMoodsLive();
                    if (fromIdx < 0 || toIdx < 0 || fromIdx >= all.length || toIdx >= all.length) return;
                    const moved = all.splice(fromIdx, 1)[0];
                    all.splice(toIdx, 0, moved);

                    // Split back: customMoods now carries everything
                    // Preloaded defaults need to be identified so they can stay in customMoods
                    // The simplest model: treat all moods as customMoods after first reorder
                    customMoods = all;
                    saveMoodsToServer(customMoods);
                    renderMoodReactions();
                }

                function deleteMood(idx, mood) {
                    commitPendingMoodDelete();
                    const all = getAllMoodsLive();
                    const snapshot = all.slice();
                    all.splice(idx, 1);
                    customMoods = all;

                    // Clear selection if deleted mood was selected
                    if (hMoodEmoji && hMoodEmotion && hMoodEmoji.value === mood.emoji && hMoodEmotion.value === mood.emotion) {
                        applyMoodSelection('', '');
                    }

                    renderMoodReactions();
                    pendingMoodDelete = window.BitStream.undoable(`"${mood.emotion}" removed`, () => {
                        pendingMoodDelete = null;
                        saveMoodsToServer(customMoods);
                    }, () => {
                        pendingMoodDelete = null;
                        customMoods = snapshot;
                        renderMoodReactions();
                    });
                }

                // Inline Mood Creator Controls
                const addMoodTrigger = moodModal ? moodModal.querySelector('#bitstream-mood-add-trigger') : null;
                const editMoodTrigger = moodModal ? moodModal.querySelector('#bitstream-mood-edit-trigger') : null;
                const moodCreator = moodModal ? moodModal.querySelector('#bitstream-mood-creator') : null;
                const moodReactionsBar = moodModal ? moodModal.querySelector('.bitstream-mood-reactions-bar') : null;
                const creatorEmojiTrigger = moodModal ? moodModal.querySelector('#bitstream-mood-creator-emoji-trigger') : null;
                const creatorEmojiInput = moodModal ? moodModal.querySelector('#bitstream-mood-custom-emoji') : null;
                const creatorEmotionInput = moodModal ? moodModal.querySelector('#bitstream-mood-custom-emotion') : null;
                const creatorConfirmBtn = moodModal ? moodModal.querySelector('#bitstream-mood-creator-confirm') : null;
                const creatorBackBtn = moodModal ? moodModal.querySelector('#bitstream-mood-creator-back') : null;

                // Edit mode toggle
                if (editMoodTrigger) {
                    editMoodTrigger.addEventListener('click', (e) => {
                        e.preventDefault();
                        e.stopPropagation();
                        moodEditMode = !moodEditMode;
                        // If exiting edit mode while creator is open, go back to list
                        if (!moodEditMode && moodCreator && !moodCreator.hidden) {
                            showMoodView('reactions');
                        }
                        renderMoodReactions();
                    });
                }

                // Open creator pre-filled for editing an existing mood
                function openMoodEditorFor(idx, mood) {
                    moodEditingIndex = idx;
                    showMoodView('creator');
                    if (creatorEmojiInput) creatorEmojiInput.value = mood.emoji;
                    if (creatorEmojiTrigger) {
                        creatorEmojiTrigger.innerHTML = `<span class="bs-creator-emoji-val">${mood.emoji}</span>`;
                        if (typeof window.BitStream.Timeline?.parseEmojis === 'function') window.BitStream.Timeline?.parseEmojis(creatorEmojiTrigger);
                    }
                    if (creatorEmotionInput) {
                        creatorEmotionInput.value = mood.emotion;
                        updateCreatorInputWidth();
                        creatorEmotionInput.focus();
                    }
                }

                function updateCreatorInputWidth() {
                    if (!creatorEmotionInput) return;
                    const len = creatorEmotionInput.value.length;
                    const targetCh = Math.max(14, Math.min(26, len + 3));
                    creatorEmotionInput.style.width = `${targetCh}ch`;
                }

                if (creatorEmotionInput) {
                    creatorEmotionInput.addEventListener('input', updateCreatorInputWidth);
                }

                if (addMoodTrigger) {
                    addMoodTrigger.addEventListener('click', (e) => {
                        e.preventDefault();
                        e.stopPropagation();
                        moodEditingIndex = null;
                        showMoodView('creator');
                        if (moodCreator) {
                            if (creatorEmotionInput) {
                                creatorEmotionInput.value = '';
                                creatorEmotionInput.style.width = '14ch';
                                creatorEmotionInput.focus();
                            }
                            if (creatorEmojiInput && creatorEmojiTrigger) {
                                creatorEmojiInput.value = '😊';
                                creatorEmojiTrigger.innerHTML = '<span class="bs-creator-emoji-val">😊</span>';
                                if (typeof window.BitStream.Timeline?.parseEmojis === 'function') window.BitStream.Timeline?.parseEmojis(creatorEmojiTrigger);
                            }
                        }
                    });
                }

                if (creatorBackBtn) {
                    creatorBackBtn.addEventListener('click', (e) => {
                        e.preventDefault();
                        e.stopPropagation();
                        moodEditingIndex = null;
                        showMoodView('reactions');
                    });
                }

                if (creatorEmojiTrigger && moodEmojiPicker) {
                    creatorEmojiTrigger.addEventListener('click', (e) => {
                        e.preventDefault();
                        e.stopPropagation();
                        moodEmojiPicker.open(creatorEmojiTrigger, (emoji) => {
                            if (creatorEmojiInput) creatorEmojiInput.value = emoji;
                            creatorEmojiTrigger.innerHTML = `<span class="bs-creator-emoji-val">${emoji}</span>`;
                            if (typeof window.BitStream.Timeline?.parseEmojis === 'function') window.BitStream.Timeline?.parseEmojis(creatorEmojiTrigger);
                        });
                    });
                }

                function handleSaveNewMood() {
                    if (!creatorEmotionInput) return;
                    const emotion = creatorEmotionInput.value.trim();
                    if (!emotion) {
                        creatorEmotionInput.focus();
                        return;
                    }
                    const emoji = (creatorEmojiInput && creatorEmojiInput.value.trim()) || '😊';

                    if (!Array.isArray(customMoods)) customMoods = [];

                    if (moodEditingIndex !== null) {
                        // Editing an existing mood in-place
                        const all = getAllMoodsLive();
                        if (moodEditingIndex >= 0 && moodEditingIndex < all.length) {
                            const oldMood = all[moodEditingIndex];
                            // Update customMoods (which now holds all moods after any prior reorder/delete)
                            customMoods = all;
                            customMoods[moodEditingIndex] = { emoji, emotion };

                            // Update selection if this mood was selected
                            if (hMoodEmoji && hMoodEmotion && hMoodEmoji.value === oldMood.emoji && hMoodEmotion.value === oldMood.emotion) {
                                applyMoodSelection(emoji, emotion);
                            }
                        }
                        moodEditingIndex = null;
                        saveMoodsToServer(customMoods);
                        // Return to reaction bar, stay in edit mode
                        showMoodView('reactions');
                        renderMoodReactions();
                    } else {
                        // Adding a new mood
                        const exists = customMoods.some(m => m.emotion.toLowerCase() === emotion.toLowerCase() && m.emoji === emoji);
                        if (!exists) {
                            customMoods.push({ emoji, emotion });
                            saveMoodsToServer(customMoods);
                        }
                        applyMoodSelection(emoji, emotion);
                        renderMoodReactions();
                        if (typeof closeAllPopovers === 'function') closeAllPopovers();
                    }
                }

                if (creatorConfirmBtn) {
                    creatorConfirmBtn.addEventListener('click', (e) => {
                        e.preventDefault();
                        e.stopPropagation();
                        handleSaveNewMood();
                    });
                }

                if (creatorEmotionInput) {
                    creatorEmotionInput.addEventListener('keydown', (e) => {
                        if (e.key === 'Enter') {
                            e.preventDefault();
                            e.stopPropagation();
                            handleSaveNewMood();
                        }
                    });
                }

                function insertEmojiAtCursor(inputEl, emoji) {
                    if (!inputEl) return;
                    if (inputEl.hasAttribute('contenteditable') || inputEl.getAttribute('role') === 'textbox') {
                        if (window.BitStream && window.BitStream.Editor && typeof window.BitStream.Editor.insertAtCaret === 'function') {
                            window.BitStream.Editor.insertAtCaret(inputEl, emoji);
                        } else {
                            inputEl.focus();
                            document.execCommand('insertText', false, emoji);
                        }
                    } else {
                        const startPos = inputEl.selectionStart || 0;
                        const endPos = inputEl.selectionEnd || 0;
                        const text = inputEl.value || '';
                        const before = text.substring(0, startPos);
                        const after = text.substring(endPos, text.length);
                        inputEl.value = before + emoji + after;
                        inputEl.selectionStart = inputEl.selectionEnd = startPos + emoji.length;
                        inputEl.focus();
                        inputEl.dispatchEvent(new Event('input', { bubbles: true }));
                    }
                }

                // Delegate click handler to document body to handle any present or dynamic .bs-insert-emoji-btn
                const emojiDelegator = (e) => {
                    const btn = e.target.closest('.bs-insert-emoji-btn');
                    if (!btn || !textEmojiPicker) return;
                    e.preventDefault();
                    const targetSelector = btn.getAttribute('data-target-input');
                    const targetInput = document.querySelector(targetSelector);
                    if (targetInput) {
                        textEmojiPicker.open(btn, (emoji) => {
                            insertEmojiAtCursor(targetInput, emoji);
                        });
                    }
                };
                document.body.removeEventListener('click', emojiDelegator);
                document.body.addEventListener('click', emojiDelegator);

                if (previewMood) {
                    const removeBtn = previewMood.querySelector('.bitstream-composer-preview-remove');

                    if (removeBtn) {
                        removeBtn.addEventListener('click', (e) => {
                            e.preventDefault();
                            if (hMoodEmoji) hMoodEmoji.value = '';
                            if (hMoodEmotion) hMoodEmotion.value = '';
                            setPreviewMoodDisplay('', '');
                            syncPreviewArea();
                        });
                    }
                }

                function loadPostIntoComposer(postId) {
                    composerRoot.hidden = false;
                    if (!window.bitstream_ajax) return;
                    delete composerRoot.dataset.quickActionSource;

                    setStatus('Loading post...');
                    if (submitBtn) submitBtn.disabled = true;


                    window.BitStream.ajax('bitstream_get_post_edit_data', { nonce: submitNonce, post_id: String(postId) })
                        .then(data => {
                            if (!data.success) throw new Error(data.data || 'Could not load post data.');
                            const d = data.data || {};
                            form.dataset.editPostStatus = d.post_status || '';

                            if (hEditPostId) hEditPostId.value = String(postId);
                            applyEditData(d);

                            if (d.schedule_enabled === '1' && d.schedule_datetime) {
                                if (hScheduleEnabled) hScheduleEnabled.value = '1';
                                const localSchedule = d.schedule_datetime_utc ? utcToLocalInput(d.schedule_datetime_utc) : d.schedule_datetime;
                                setScheduleDatetime(localSchedule);
                                if (previewScheduleDate) previewScheduleDate.textContent = new Date(localSchedule).toLocaleString();
                                if (previewSchedule) previewSchedule.hidden = false;
                            } else {
                                if (hScheduleEnabled) hScheduleEnabled.value = '0';
                                setScheduleDatetime('');
                                if (previewSchedule) previewSchedule.hidden = true;
                            }

                            const isScheduled = d.schedule_enabled === '1';
                            const isPublished = d.post_status === 'publish';
                            if (previewDraftLabel) {
                                if (isPublished) {
                                    previewDraftLabel.textContent = d.post_type === 'rebit' ? 'Editing Rebit #' + postId : 'Editing Bit #' + postId;
                                } else {
                                    previewDraftLabel.textContent = isScheduled ? 'Editing Scheduled #' + postId : 'Editing Draft #' + postId;
                                }
                            }
                            if (previewDraft) previewDraft.hidden = false;

                            if (submitBtn) {
                                if (isPublished) {
                                    submitBtn.textContent = d.post_type === 'rebit' ? 'Update Rebit' : 'Update Bit';
                                } else {
                                    submitBtn.textContent = isScheduled ? 'Update Scheduled Post' : 'Publish Draft';
                                }
                            }

                            if (composerSaveDraftBtn) {
                                composerSaveDraftBtn.style.display = isScheduled ? 'none' : 'block';
                            }

                            syncPreviewArea();
                            setStatus('Post loaded.');
                        })
                        .catch(err => setStatus(err.message || 'Could not load post.', true))
                        .finally(() => { if (submitBtn) submitBtn.disabled = false; });
                }
                composerRoot.bitstreamLoadPostIntoComposer = loadPostIntoComposer;

                // ── POPOVER MANAGER ──
                function closeAllPopovers() {
                    if (typeof exitMoodEditMode === 'function') exitMoodEditMode();
                    composerRoot.querySelectorAll('.bitstream-composer-popover').forEach(p => p.hidden = true);
                    composerRoot.querySelectorAll('[data-composer-popover-trigger]').forEach(btn => btn.classList.remove('is-active'));
                }

                function positionPopover(popover, triggerBtn) {
                    if (!popover || !triggerBtn) return;
                    popover.style.left = '0px';
                    popover.style.right = 'auto';

                    const calc = () => {
                        const anchorRect = triggerBtn.getBoundingClientRect();
                        const pos = window.BitStream.placePopup(anchorRect, popover.getBoundingClientRect().width, 0, { align: 'start', margin: 16 });
                        popover.style.left = (pos.left - anchorRect.left) + 'px';
                        popover.style.right = 'auto';
                    };

                    calc();
                    requestAnimationFrame(calc);
                }

                function togglePopover(popoverName, triggerBtn) {
                    const popover = composerRoot.querySelector('.bitstream-composer-popover-' + popoverName);
                    if (!popover) return;
                    const isHidden = popover.hidden;
                    closeAllPopovers();
                    if (isHidden) {
                        popover.hidden = false;
                        if (triggerBtn) triggerBtn.classList.add('is-active');
                        if (popoverName === 'rebit') {
                            const rInput = popover.querySelector('#bitstream-composer-rebit-popover-input, .bitstream-rebit-popover-input');
                            if (rInput) {
                                if (!rInput.value && hRebitUrl && hRebitUrl.value) {
                                    rInput.value = hRebitUrl.value;
                                }
                                setTimeout(() => {
                                    rInput.focus();
                                    rInput.select();
                                }, 50);
                            }
                        } else if (popoverName === 'mood') {
                            if (typeof exitMoodEditMode === 'function') exitMoodEditMode();
                            renderMoodReactions();
                        }
                        positionPopover(popover, triggerBtn);
                    }
                }

                window.addEventListener('resize', () => {
                    const openPopover = composerRoot.querySelector('.bitstream-composer-popover:not([hidden])');
                    if (openPopover) {
                        const trigger = openPopover.parentElement.querySelector('[data-composer-popover-trigger]');
                        if (trigger) positionPopover(openPopover, trigger);
                    }
                });

                composerRoot.querySelectorAll('[data-composer-popover-trigger]').forEach(btn => {
                    btn.addEventListener('click', (e) => {
                        e.preventDefault();
                        e.stopPropagation();
                        togglePopover(btn.dataset.composerPopoverTrigger, btn);
                    });
                });

                composerRoot.querySelectorAll('[data-popover-close]').forEach(btn => {
                    btn.addEventListener('click', (e) => {
                        e.preventDefault();
                        closeAllPopovers();
                    });
                });

                document.addEventListener('click', (e) => {
                    if (!e.target.closest('.bitstream-composer-popover-anchor') && !e.target.closest('.bitstream-composer-popover')) {
                        closeAllPopovers();
                    }
                });

                document.addEventListener('keydown', (e) => {
                    if (e.key === 'Escape') {
                        closeAllPopovers();
                    }
                });

                // ── REBIT POPOVER & METADATA EDITING ──
                const rebitPopover = composerRoot.querySelector('.bitstream-composer-popover-rebit');
                const rebitPopoverInput = composerRoot.querySelector('#bitstream-composer-rebit-popover-input, .bitstream-rebit-popover-input');
                const rebitPopoverFetchBtn = composerRoot.querySelector('#bitstream-composer-rebit-popover-fetch');
                const rebitPopoverStatus = composerRoot.querySelector('#bitstream-composer-rebit-popover-status');

                const inlineRebitImgChange = form.querySelector('#bitstream-composer-rebit-img-change');
                const inlineRebitImgCrop = form.querySelector('#bitstream-composer-rebit-img-crop');
                const inlineRebitImgRemove = form.querySelector('#bitstream-composer-rebit-img-remove');
                const inlineRebitImgPreview = form.querySelector('#bitstream-composer-rebit-img-preview');
                const inlineRebitImgEl = form.querySelector('#bitstream-composer-rebit-img-el');
                const inlineRebitImgEmpty = form.querySelector('#bitstream-composer-rebit-img-empty');
                const inlineRebitMetaSave = form.querySelector('#bitstream-composer-rebit-meta-save');
                const inlineRebitMetaClose = form.querySelector('#bitstream-composer-rebit-meta-close');

                let rebitEditBackup = null;

                // Whether the attached link renders as an embed (the server decides: see
                // get_rebit_embed_preview_data). Embeds have no editable title/description/image.
                let rebitIsEmbeddable = false;

                updateRebitEditVisibility = function (url, isEmbeddable = null) {
                    const rebitEditBtn = form.querySelector('.bitstream-composer-preview-rebit .bitstream-composer-preview-edit[data-composer-edit="rebit"]');
                    // null = the server has not answered yet: hide Edit until it does.
                    rebitIsEmbeddable = !!isEmbeddable;
                    const embeddable = isEmbeddable === null ? true : rebitIsEmbeddable;
                    if (rebitEditBtn) {
                        rebitEditBtn.style.display = embeddable ? 'none' : 'inline-flex';
                    }
                    if (rebitIsEmbeddable && inlineRebitMeta && !inlineRebitMeta.hidden) {
                        closeRebitMetaEditor(false);
                    }
                };

                function setRebitStatus(msg, isError = false) {
                    if (!rebitPopoverStatus) return;
                    if (!msg) {
                        rebitPopoverStatus.hidden = true;
                        rebitPopoverStatus.textContent = '';
                        rebitPopoverStatus.classList.remove('is-error');
                        return;
                    }
                    rebitPopoverStatus.hidden = false;
                    window.BitStream.setStatus(rebitPopoverStatus, msg, isError);
                }
                const setInlineRebitStatus = setRebitStatus;

                updateModalImagePreview = function () {
                    const imageUrl = hRebitOgImage ? (hRebitOgImage.value || '').trim() : '';
                    const isRemoved = hRebitOgImageRemoved ? hRebitOgImageRemoved.value === '1' : false;
                    const hasImage = !!(imageUrl && !isRemoved);

                    if (inlineRebitImgEl) {
                        if (hasImage) {
                            inlineRebitImgEl.src = imageUrl;
                            inlineRebitImgEl.hidden = false;
                            inlineRebitImgEl.style.display = 'block';
                        } else {
                            inlineRebitImgEl.removeAttribute('src');
                            inlineRebitImgEl.hidden = true;
                            inlineRebitImgEl.style.display = 'none';
                        }
                    }
                    if (inlineRebitImgEmpty) {
                        inlineRebitImgEmpty.hidden = hasImage;
                        inlineRebitImgEmpty.style.display = hasImage ? 'none' : 'flex';
                    }
                    if (inlineRebitImgCrop) {
                        inlineRebitImgCrop.style.display = hasImage ? 'inline-flex' : 'none';
                    }
                    if (inlineRebitImgRemove) {
                        inlineRebitImgRemove.style.display = hasImage ? 'inline-flex' : 'none';
                    }
                    if (inlineRebitImgChange) {
                        inlineRebitImgChange.innerHTML = hasImage
                            ? '<i class="fa-solid fa-arrow-up-from-bracket" aria-hidden="true"></i> Change'
                            : '<i class="fa-solid fa-plus" aria-hidden="true"></i> Add Image';
                    }
                };

                openRebitMetaEditor = function () {
                    if (!inlineRebitMeta) return;
                    const currentUrl = hRebitUrl ? hRebitUrl.value : '';
                    if (!currentUrl || rebitIsEmbeddable) {
                        return;
                    }
                    rebitEditBackup = {
                        title: hRebitOgTitle ? hRebitOgTitle.value : '',
                        desc: hRebitOgDesc ? hRebitOgDesc.value : '',
                        image: hRebitOgImage ? hRebitOgImage.value : '',
                        imageRemoved: hRebitOgImageRemoved ? hRebitOgImageRemoved.value : '0',
                        attachmentId: hRebitAttachmentId ? hRebitAttachmentId.value : ''
                    };
                    if (inlineRebitTitle) inlineRebitTitle.value = rebitEditBackup.title;
                    if (inlineRebitDesc) inlineRebitDesc.value = rebitEditBackup.desc;
                    updateModalImagePreview();

                    const rebitHeader = form.querySelector('.bitstream-composer-preview-rebit .bitstream-composer-preview-header');
                    if (rebitHeader) rebitHeader.hidden = true;
                    if (previewRebitCard) previewRebitCard.hidden = true;
                    inlineRebitMeta.hidden = false;
                };

                closeRebitMetaEditor = function (save = false, skipPreview = false) {
                    if (!inlineRebitMeta) return;
                    if (save) {
                        if (hRebitOgTitle && inlineRebitTitle) hRebitOgTitle.value = inlineRebitTitle.value.trim();
                        if (hRebitOgDesc && inlineRebitDesc) hRebitOgDesc.value = inlineRebitDesc.value.trim();
                        if (!skipPreview && hRebitUrl && hRebitUrl.value) {
                            renderRebitLivePreview(hRebitUrl.value);
                        }
                        if (!skipPreview) {
                            setStatus('Link preview updated.');
                        }
                    } else if (rebitEditBackup) {
                        if (hRebitOgTitle) hRebitOgTitle.value = rebitEditBackup.title;
                        if (hRebitOgDesc) hRebitOgDesc.value = rebitEditBackup.desc;
                        if (hRebitOgImage) hRebitOgImage.value = rebitEditBackup.image;
                        if (hRebitOgImageRemoved) hRebitOgImageRemoved.value = rebitEditBackup.imageRemoved;
                        if (hRebitAttachmentId) hRebitAttachmentId.value = rebitEditBackup.attachmentId;
                        if (inlineRebitTitle) inlineRebitTitle.value = rebitEditBackup.title;
                        if (inlineRebitDesc) inlineRebitDesc.value = rebitEditBackup.desc;
                        updateModalImagePreview();
                        if (!skipPreview && hRebitUrl && hRebitUrl.value) {
                            renderRebitLivePreview(hRebitUrl.value);
                        }
                    }
                    rebitEditBackup = null;

                    inlineRebitMeta.hidden = true;
                    const rebitHeader = form.querySelector('.bitstream-composer-preview-rebit .bitstream-composer-preview-header');
                    if (rebitHeader) rebitHeader.hidden = false;
                    if (previewRebitCard) previewRebitCard.hidden = false;
                };

                if (inlineRebitMetaSave) {
                    inlineRebitMetaSave.addEventListener('click', (e) => {
                        e.preventDefault();
                        closeRebitMetaEditor(true);
                    });
                }

                if (inlineRebitMetaClose) {
                    inlineRebitMetaClose.addEventListener('click', (e) => {
                        e.preventDefault();
                        closeRebitMetaEditor(false);
                    });
                }

                renderRebitLivePreview = function (url) {
                    if (!url || !window.bitstream_ajax || !bitstream_ajax.og_fetch_nonce) return;
                    updateRebitEditVisibility(url);
                    const fd = new FormData();
                    fd.append('action', 'bitstream_render_rebit_preview');
                    fd.append('nonce', bitstream_ajax.og_fetch_nonce);
                    fd.append('rebit_url', url);
                    fd.append('rebit_commentary', textarea ? (window.BitStream && window.BitStream.Editor ? window.BitStream.Editor.getEditorValue(textarea) : (textarea.value || '')) : '');
                    fd.append('rebit_og_title', (inlineRebitTitle && inlineRebitTitle.value) || (hRebitOgTitle ? hRebitOgTitle.value : ''));
                    fd.append('rebit_og_desc', (inlineRebitDesc && inlineRebitDesc.value) || (hRebitOgDesc ? hRebitOgDesc.value : ''));
                    fd.append('rebit_og_image', hRebitOgImage ? hRebitOgImage.value : '');
                    fd.append('rebit_og_image_removed', hRebitOgImageRemoved ? hRebitOgImageRemoved.value : '0');
                    fd.append('rebit_attachment_id', hRebitAttachmentId ? hRebitAttachmentId.value : '');

                    window.BitStream.ajax(null, fd)
                        .then(data => {
                            if (data.success && data.data && previewRebitCard) {
                                previewRebitCard.innerHTML = data.data.rendered_html || '';
                                updateRebitEditVisibility(url, data.data.is_embeddable);
                                if (previewRebit) previewRebit.hidden = false;
                                syncPreviewArea();
                                const isImageRemoved = hRebitOgImageRemoved && hRebitOgImageRemoved.value === '1';
                                if (data.data.og && hRebitOgImage && !hRebitOgImage.value && !isImageRemoved) {
                                    hRebitOgImage.value = data.data.og.image || '';
                                }
                                updateModalImagePreview();
                            }
                        })
                        .catch(() => {});
                };

                function fetchAndAttachRebit(url) {
                    if (!url) {
                        setRebitStatus('Enter a URL first.', true);
                        return;
                    }
                    if (!window.bitstream_ajax || !bitstream_ajax.og_fetch_nonce) {
                        setRebitStatus('Metadata fetcher unavailable.', true);
                        return;
                    }
                    window.BitStream.setBusy(rebitPopoverFetchBtn, true, 'Attaching...');
                    setRebitStatus('Fetching link preview...');


                    window.BitStream.ajax('bitstream_fetch_og_data', { nonce: bitstream_ajax.og_fetch_nonce, url: url, post_id: '0' })
                        .then(data => {
                            if (!data.success) throw new Error(data.data || 'Fetch failed.');
                            const meta = data.data || {};
                            if (hRebitUrl) hRebitUrl.value = url;
                            if (hRebitOgTitle) hRebitOgTitle.value = meta.title || '';
                            if (hRebitOgDesc) hRebitOgDesc.value = meta.description || '';
                            if (hRebitOgImage) hRebitOgImage.value = meta.image || '';
                            if (hRebitOgImageRemoved) hRebitOgImageRemoved.value = '0';
                            if (inlineRebitTitle) inlineRebitTitle.value = meta.title || '';
                            if (inlineRebitDesc) inlineRebitDesc.value = meta.description || '';

                            const hasQuote = hQuotePostId && parseInt(hQuotePostId.value || '0', 10) > 0;
                            form.dataset.composerType = hasQuote ? 'bit' : 'rebit';
                            if (textarea) textarea.required = false;

                            renderRebitLivePreview(url);
                            updateRebitEditVisibility(url, meta.is_embeddable);
                            if (previewRebit) previewRebit.hidden = false;
                            syncPreviewArea();

                            closeAllPopovers();
                            if (rebitPopoverInput) rebitPopoverInput.value = '';
                            setRebitStatus('');
                            setStatus('Rebit attached.');
                        })
                        .catch(err => {
                            if (hRebitUrl) hRebitUrl.value = url;
                            const hasQuote = hQuotePostId && parseInt(hQuotePostId.value || '0', 10) > 0;
                            form.dataset.composerType = hasQuote ? 'bit' : 'rebit';
                            if (textarea) textarea.required = false;
                            renderRebitLivePreview(url);
                            // No answer from the server: treat it as a plain link card, which can be edited.
                            updateRebitEditVisibility(url, false);
                            if (previewRebit) previewRebit.hidden = false;
                            syncPreviewArea();
                            closeAllPopovers();
                            if (rebitPopoverInput) rebitPopoverInput.value = '';
                            setRebitStatus('');
                            setStatus('Link attached.');
                        })
                        .finally(() => {
                            window.BitStream.setBusy(rebitPopoverFetchBtn, false);
                        });
                }

                if (rebitPopoverFetchBtn) {
                    rebitPopoverFetchBtn.addEventListener('click', (e) => {
                        e.preventDefault();
                        const url = rebitPopoverInput ? rebitPopoverInput.value.trim() : '';
                        fetchAndAttachRebit(url);
                    });
                }

                if (rebitPopoverInput) {
                    rebitPopoverInput.addEventListener('keydown', (e) => {
                        if (e.key === 'Enter') {
                            e.preventDefault();
                            fetchAndAttachRebit(rebitPopoverInput.value.trim());
                        }
                    });
                }

                let inlineRebitMediaFrame;
                if (inlineRebitImgChange) {
                    inlineRebitImgChange.addEventListener('click', (e) => {
                        e.preventDefault();
                        if (inlineRebitMediaFrame) { inlineRebitMediaFrame.open(); return; }
                        inlineRebitMediaFrame = wp.media({ title: 'Select Preview Image', button: { text: 'Use this image' }, multiple: false });
                        inlineRebitMediaFrame.on('select', () => {
                            const attachment = inlineRebitMediaFrame.state().get('selection').first().toJSON();
                            if (hRebitAttachmentId) hRebitAttachmentId.value = attachment.id;
                            if (hRebitOgImage) hRebitOgImage.value = attachment.url;
                            if (hRebitOgImageRemoved) hRebitOgImageRemoved.value = '0';
                            updateModalImagePreview();
                        });
                        inlineRebitMediaFrame.open();
                    });
                }

                if (inlineRebitImgCrop) {
                    inlineRebitImgCrop.addEventListener('click', (e) => {
                        e.preventDefault();
                        const attachmentId = hRebitAttachmentId ? parseInt(hRebitAttachmentId.value || '0', 10) : 0;
                        const imageUrl = hRebitOgImage ? (hRebitOgImage.value || '').trim() : '';

                        if (!imageUrl) {
                            setStatus('No image to crop.', true);
                            return;
                        }

                        const openCropperForRebit = (targetAttachmentId, targetUrl) => {
                            const cropperOpener = window.BitStream.Cropper ? window.BitStream.Cropper.open : null;

                            if (!cropperOpener) {
                                setStatus('Image cropper is unavailable.', true);
                                return;
                            }

                            cropperOpener('', '', {
                                attachmentId: targetAttachmentId,
                                url: targetUrl,
                                onComplete: (croppedMedia, croppedUrl) => {
                                    if (croppedMedia && croppedMedia.id) {
                                        if (hRebitAttachmentId) hRebitAttachmentId.value = croppedMedia.id;
                                    }
                                    if (hRebitOgImage) {
                                        hRebitOgImage.value = croppedUrl || (croppedMedia && croppedMedia.url) || '';
                                    }
                                    if (hRebitOgImageRemoved) {
                                        hRebitOgImageRemoved.value = '0';
                                    }
                                    updateModalImagePreview();
                                    setStatus('Image cropped.');
                                }
                            });
                        };

                        if (attachmentId > 0) {
                            openCropperForRebit(attachmentId, imageUrl);
                        } else {
                            if (!window.bitstream_ajax || !bitstream_ajax.ajax_url || !bitstream_ajax.media_upload_nonce) {
                                setStatus('Image cropper is unavailable.', true);
                                return;
                            }

                            inlineRebitImgCrop.disabled = true;
                            setStatus('Preparing image for crop...');


                            window.BitStream.ajax('bitstream_prepare_rebit_image_for_crop', { nonce: bitstream_ajax.media_upload_nonce, image_url: imageUrl })
                                .then(data => {
                                    if (!data.success) {
                                        throw new Error(data.data || 'Could not prepare image for crop.');
                                    }
                                    const prepared = data.data || {};
                                    if (hRebitAttachmentId) hRebitAttachmentId.value = prepared.id || '';
                                    if (hRebitOgImage) hRebitOgImage.value = prepared.url || imageUrl;
                                    if (hRebitOgImageRemoved) hRebitOgImageRemoved.value = '0';
                                    updateModalImagePreview();
                                    openCropperForRebit(prepared.id || 0, prepared.url || imageUrl);
                                })
                                .catch(err => {
                                    setStatus(err.message || 'Could not prepare image for crop.', true);
                                })
                                .finally(() => {
                                    inlineRebitImgCrop.disabled = false;
                                });
                        }
                    });
                }

                if (inlineRebitImgRemove) {
                    inlineRebitImgRemove.addEventListener('click', (e) => {
                        e.preventDefault();
                        if (hRebitAttachmentId) hRebitAttachmentId.value = '';
                        if (hRebitOgImage) hRebitOgImage.value = '';
                        if (hRebitOgImageRemoved) hRebitOgImageRemoved.value = '1';
                        updateModalImagePreview();
                    });
                }

                // ── MEDIA POPOVER & UPLOAD ──
                const mediaFileInput = form.querySelector('#bitstream-composer-file-input');
                const popoverMediaUploadBtn = form.querySelector('#bitstream-popover-media-upload');
                const popoverMediaLibraryBtn = form.querySelector('#bitstream-popover-media-library');

                if (popoverMediaUploadBtn && mediaFileInput) {
                    popoverMediaUploadBtn.addEventListener('click', (e) => {
                        e.preventDefault();
                        closeAllPopovers();
                        mediaFileInput.click();
                    });
                }

                if (mediaFileInput) {
                    mediaFileInput.addEventListener('change', () => {
                        if (mediaFileInput.files && mediaFileInput.files.length > 0) {
                            handlePastedMedia(mediaFileInput.files);
                        }
                        mediaFileInput.value = '';
                    });
                }

                let composerMediaFrame;
                if (popoverMediaLibraryBtn) {
                    popoverMediaLibraryBtn.addEventListener('click', (e) => {
                        e.preventDefault();
                        closeAllPopovers();
                        if (composerMediaFrame) {
                            composerMediaFrame.open();
                            return;
                        }
                        composerMediaFrame = wp.media({
                            title: 'Select Media',
                            button: { text: 'Use selected media' },
                            multiple: true,
                            library: { type: ['image', 'video'] }
                        });
                        composerMediaFrame.on('select', () => {
                            const selection = composerMediaFrame.state().get('selection');
                            const attachments = selection.map(att => {
                                const json = att.toJSON();
                                return {
                                    id: json.id,
                                    url: json.url,
                                    type: json.type,
                                    mime: json.mime,
                                    filename: json.filename
                                };
                            });
                            if (attachments.length > 0) {
                                if (previewMediaThumb && typeof window.BitStream.Media?.updateAttachmentsList === 'function') {
                                    window.BitStream.Media?.updateAttachmentsList(previewMediaThumb, attachments);
                                } else {
                                    const attachId = attachments[0].id;
                                    const attachIds = attachments.map(item => item.id).join(',');
                                    if (hAttachmentId) hAttachmentId.value = String(attachId);
                                    if (hAttachmentIds) hAttachmentIds.value = attachIds;
                                }
                                if (previewMedia) previewMedia.hidden = false;
                                syncPreviewArea();
                                setStatus('Media attached.');
                            }
                        });
                        composerMediaFrame.open();
                    });
                }

                // ── DRAG & DROP ON COMPOSER ──
                let dragCounter = 0;
                form.classList.remove('bitstream-composer-dragover');

                function isFileDrag(e) {
                    if (!e.dataTransfer || !e.dataTransfer.types) return false;
                    const types = Array.from(e.dataTransfer.types);
                    return types.includes('Files') || types.includes('public.file-url');
                }

                form.addEventListener('dragenter', (e) => {
                    if (!isFileDrag(e)) return;
                    e.preventDefault();
                    e.stopPropagation();
                    dragCounter++;
                    form.classList.add('bitstream-composer-dragover');
                });

                form.addEventListener('dragover', (e) => {
                    if (!isFileDrag(e)) return;
                    e.preventDefault();
                    e.stopPropagation();
                    e.dataTransfer.dropEffect = 'copy';
                    if (!form.classList.contains('bitstream-composer-dragover')) {
                        form.classList.add('bitstream-composer-dragover');
                    }
                });

                form.addEventListener('dragleave', (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    if (e.relatedTarget && form.contains(e.relatedTarget)) {
                        return;
                    }
                    dragCounter--;
                    if (dragCounter <= 0 || !e.relatedTarget || !form.contains(e.relatedTarget)) {
                        dragCounter = 0;
                        form.classList.remove('bitstream-composer-dragover');
                    }
                });

                function onFilesDropped(e) {
                    e.preventDefault();
                    e.stopPropagation();
                    dragCounter = 0;
                    form.classList.remove('bitstream-composer-dragover');

                    const dt = e.dataTransfer;
                    if (!dt) return;

                    let files = dt.files ? Array.from(dt.files) : [];
                    if (files.length === 0 && dt.items && dt.items.length > 0) {
                        for (let i = 0; i < dt.items.length; i++) {
                            if (dt.items[i].kind === 'file') {
                                const f = dt.items[i].getAsFile();
                                if (f) files.push(f);
                            }
                        }
                    }

                    if (files.length > 0) {
                        handlePastedMedia(files);
                    }
                }

                form.addEventListener('drop', onFilesDropped);

                window.addEventListener('dragend', () => {
                    dragCounter = 0;
                    form.classList.remove('bitstream-composer-dragover');
                });

                document.addEventListener('dragleave', (e) => {
                    if (!e.relatedTarget && (e.clientX <= 0 || e.clientY <= 0 || e.clientX >= window.innerWidth || e.clientY >= window.innerHeight)) {
                        dragCounter = 0;
                        form.classList.remove('bitstream-composer-dragover');
                    }
                });

                window.addEventListener('dragover', (e) => {
                    if (e.dataTransfer && e.dataTransfer.types && Array.from(e.dataTransfer.types).includes('Files')) {
                        e.preventDefault();
                    }
                });

                window.addEventListener('drop', (e) => {
                    if (e.dataTransfer && e.dataTransfer.types && Array.from(e.dataTransfer.types).includes('Files')) {
                        if (!e.target.closest('.bitstream-sidebar-composer-form, .bitstream-composer-drop-overlay')) {
                            e.preventDefault();
                        }
                    }
                });

                // ── COMPOSER MEDIA ATTACH HANDLER ──
                function uploadComposerMedia(files, retries = 20) {
                    if (!files || files.length === 0) return;

                    const uploadFn = window.BitStream.Media && window.BitStream.Media.uploadMultipleFiles;
                    const isAjaxReady = window.bitstream_ajax && window.bitstream_ajax.ajax_url && window.bitstream_ajax.media_upload_nonce;

                    if (typeof uploadFn !== 'function' || !isAjaxReady) {
                        if (retries > 0) {
                            setStatus('Preparing media uploader...');
                            setTimeout(() => uploadComposerMedia(files, retries - 1), 200);
                            return;
                        }
                        setStatus('Media uploader is unavailable.', true);
                        return;
                    }

                    setStatus('Uploading media...');

                    uploadFn(files, 'bitstream-composer-attachment-id', previewMediaThumb || 'bitstream-composer-preview-media-thumb', {
                        setStatus: (msg, isError) => setStatus(msg, isError)
                    }).then((resultAttachments) => {
                        const previewEl = previewMediaThumb || document.getElementById('bitstream-composer-preview-media-thumb') || form.querySelector('.bitstream-composer-preview-media-thumb');
                        const attachments = (Array.isArray(resultAttachments) && resultAttachments.length > 0)
                            ? resultAttachments
                            : (previewEl && typeof window.BitStream.Media?.getExistingAttachments === 'function' ? window.BitStream.Media?.getExistingAttachments(previewEl) : []);

                        if (attachments.length > 0) {
                            const attachId = attachments[0].id;
                            const attachIds = attachments.map(item => item.id).join(',');
                            if (hAttachmentId) hAttachmentId.value = String(attachId);
                            if (hAttachmentIds) hAttachmentIds.value = attachIds;
                            if (previewMedia) previewMedia.hidden = false;
                            syncPreviewArea();
                            setStatus('Media attached.');
                        }
                    }).catch(err => {
                        console.error('BitStream: Media upload failed:', err);
                        setStatus(err.message || 'Media upload failed.', true);
                    });
                }
                const handlePastedMedia = uploadComposerMedia;

                composerRoot.addEventListener('bitstream:paste-media', (e) => {
                    const files = e.detail && e.detail.files;
                    if (files && files.length > 0) {
                        handlePastedMedia(files);
                    }
                });

                composerRoot.addEventListener('paste', (e) => {
                    if (e.defaultPrevented) return;
                    const clipboardData = e.clipboardData || window.clipboardData;
                    if (!clipboardData) return;

                    const mediaFiles = (window.BitStream && window.BitStream.Editor && window.BitStream.Editor.getClipboardMedia)
                        ? window.BitStream.Editor.getClipboardMedia(clipboardData)
                        : [];

                    if (mediaFiles.length > 0) {
                        e.preventDefault();
                        handlePastedMedia(mediaFiles);
                    }
                });

                // ── DRAFTS AND SCHEDULED LISTS (same markup: BitStream_Shortcodes::render_post_list_modal) ──
                function bindPostListModal(modalName, prefix, filterClass, listClass, noun, emptyText) {
                    const modal = composerRoot.querySelector('.bitstream-composer-modal-' + modalName);
                    if (!modal) return;
                    if (typeof window.BitStream.Timeline?.parseEmojis === 'function') {
                        window.BitStream.Timeline?.parseEmojis(modal);
                    }
                    const filterBtns = modal.querySelectorAll('.' + filterClass);
                    filterBtns.forEach(btn => {
                        btn.addEventListener('click', () => {
                            const filter = btn.dataset.filter || 'all';
                            filterBtns.forEach(b => b.classList.toggle('is-active', b === btn));
                            modal.querySelectorAll('.' + prefix + '-item').forEach(item => {
                                const type = item.dataset.type || 'bit';
                                item.style.display = (filter === 'all' || filter === type) ? '' : 'none';
                            });
                        });
                    });

                    modal.addEventListener('click', (event) => {
                        const loadBtn = event.target.closest('.' + prefix + '-load');
                        if (loadBtn && modal.contains(loadBtn)) {
                            event.preventDefault();
                            if (loadBtn.dataset.postId) {
                                loadPostIntoComposer(loadBtn.dataset.postId);
                                closeModal(modalName, true);
                            }
                            return;
                        }

                        const deleteBtn = event.target.closest('.' + prefix + '-delete');
                        if (!deleteBtn || !modal.contains(deleteBtn)) return;
                        const postId = deleteBtn.dataset.postId;
                        if (!postId || !window.bitstream_ajax) return;
                        window.BitStream.Timeline?.showDeleteConfirmation('Delete this ' + noun + '?', () => {
                            deleteBtn.disabled = true;
                            window.BitStream.ajax('bitstream_delete_post', { nonce: bitstream_ajax.delete_post_nonce, post_id: postId })
                                .then(data => {
                                    if (!data.success) throw new Error(data.data || 'Delete failed.');
                                    const item = deleteBtn.closest('.' + prefix + '-item');
                                    if (item) item.remove();

                                    const list = modal.querySelector('.' + listClass);
                                    if (list && !list.querySelector('.' + prefix + '-item')) {
                                        list.innerHTML = '<p class="bitstream-composer-scheduled-empty"></p>';
                                        list.firstChild.textContent = emptyText;
                                    }
                                    if (typeof window.BitStream.UI?.updateQuickActionCounter === 'function') {
                                        window.BitStream.UI?.updateQuickActionCounter(modalName);
                                    }
                                    setStatus(noun.charAt(0).toUpperCase() + noun.slice(1) + ' deleted.');
                                })
                                .catch(err => { setStatus(err.message || 'Delete failed.', true); deleteBtn.disabled = false; });
                        });
                    });
                }
                bindPostListModal('drafts', 'bitstream-composer-draft', 'bitstream-composer-drafts-filter-btn', 'bitstream-composer-drafts-list', 'draft', 'No drafts yet.');
                bindPostListModal('scheduled-list', 'bitstream-composer-scheduled', 'bitstream-composer-scheduled-filter-btn', 'bitstream-composer-scheduled-list', 'scheduled post', 'No scheduled Bits or Rebits yet.');

                // ── SAVE CURRENT BIT TO DRAFTS ACTION BUTTON ──
                if (composerSaveDraftActionBtn) {
                    composerSaveDraftActionBtn.addEventListener('click', (e) => {
                        e.preventDefault();
                        if (!window.bitstream_ajax || !submitNonce) { setStatus('Cannot save draft.', true); return; }

                        if (inlineRebitMeta && !inlineRebitMeta.hidden && typeof closeRebitMetaEditor === 'function') {
                            closeRebitMetaEditor(true, true);
                        }

                        const { content, hasRebit, hasMedia, hasMood, hasQuote } = readComposerState();
                        if (!content && !hasRebit && !hasMedia && !hasMood && !hasQuote) { setStatus('Nothing to save.', true); return; }

                        window.BitStream.setBusy(composerSaveDraftActionBtn, true);
                        setStatus('Saving draft...');

                        const effectiveDraftType = hasQuote ? 'bit' : (hasRebit ? 'rebit' : (form.dataset.composerType === 'rebit' ? 'rebit' : 'bit'));
                        const fd = new FormData(form);
                        fd.append('action', 'bitstream_submit_composer');
                        fd.append('nonce', submitNonce);
                        fd.set('composer_type', effectiveDraftType);
                        fd.append('save_as_draft', '1');
                        if (effectiveDraftType === 'bit') {
                            fd.set('bit_content', content);
                        }
                        if (hasRebit) {
                            appendRebitFields(fd, hasRebit);
                        }

                        window.BitStream.ajax(null, fd)
                            .then(data => {
                                if (!data.success) throw new Error(data.data || 'Save failed.');
                                setStatus(data.data?.message || 'Saved as draft.');

                                composerFormIsDirty = false;

                                const feedBaseUrl = (window.bitstream_ajax && bitstream_ajax.feed_url)
                                    ? bitstream_ajax.feed_url
                                    : (window.location.origin + '/bitstream/');
                                const redirectUrl = new URL(feedBaseUrl, window.location.origin);
                                redirectUrl.searchParams.set('show_drafts', '1');
                                const createdPostId = parseInt(data.data?.post_id || '0', 10);
                                if (createdPostId > 0) {
                                    redirectUrl.searchParams.set('highlight_draft', String(createdPostId));
                                }
                                window.location.href = redirectUrl.toString();
                            })
                            .catch(err => {
                                setStatus(err.message || 'Save failed.', true);
                                window.BitStream.setBusy(composerSaveDraftActionBtn, false);
                            });
                    });
                }

                // ── SCHEDULE POPOVER ──
                const schedulePopover = composerRoot.querySelector('.bitstream-composer-popover-schedule');
                if (schedulePopover) {
                    const schedDatetime = schedulePopover.querySelector('.bitstream-composer-schedule-datetime-input');
                    const schedSetBtn = schedulePopover.querySelector('#bitstream-popover-schedule-set');
                    const schedClearBtn = schedulePopover.querySelector('#bitstream-popover-schedule-clear');

                    if (schedSetBtn) {
                        schedSetBtn.addEventListener('click', (e) => {
                            e.preventDefault();
                            const dt = schedDatetime ? schedDatetime.value : '';
                            if (!dt) {
                                setStatus('Pick a date and time.', true);
                                return;
                            }
                            if (hScheduleEnabled) hScheduleEnabled.value = '1';
                            setScheduleDatetime(dt);
                            if (previewScheduleDate) previewScheduleDate.textContent = new Date(dt).toLocaleString();
                            if (previewSchedule) previewSchedule.hidden = false;
                            if (submitBtn) {
                                const isEdit = hEditPostId && hEditPostId.value !== '0';
                                submitBtn.textContent = isEdit ? 'Update Scheduled Post' : 'Schedule Bit';
                            }
                            syncPreviewArea();
                            closeAllPopovers();
                            setStatus('Schedule set.');
                        });
                    }

                    if (schedClearBtn) {
                        schedClearBtn.addEventListener('click', (e) => {
                            e.preventDefault();
                            if (hScheduleEnabled) hScheduleEnabled.value = '0';
                            setScheduleDatetime('');
                            if (schedDatetime) schedDatetime.value = '';
                            if (previewSchedule) previewSchedule.hidden = true;
                            if (submitBtn) {
                                const isEdit = hEditPostId && hEditPostId.value !== '0';
                                submitBtn.textContent = isEdit ? 'Publish Draft' : 'Post Bit';
                            }
                            syncPreviewArea();
                            closeAllPopovers();
                            setStatus('Schedule cleared.');
                        });
                    }
                }

                // Check page load URL parameters to open modals or focus composer elements
                const urlParams = new URLSearchParams(window.location.search);
                if (urlParams.has('show_drafts') || urlParams.get('composer_tab') === 'drafts') {
                    openModal('drafts');
                }
                if (urlParams.has('show_scheduled') || urlParams.get('composer_tab') === 'scheduled') {
                    openModal('scheduled-list');
                }
                if (urlParams.has('show_settings') || urlParams.get('composer_tab') === 'settings') {
                    openModal('settings');
                }
                // Shared content: the server has already read the share (URL parameters or a
                // shared_key hand-off) into the link field and the text box
                // (BitStream_Shortcodes::render_composer_form), so only react to it here.
                const sharedUrlParam = hRebitUrl ? hRebitUrl.value.trim() : '';
                const isShareRequest = ['shared_url', 'url', 'shared_text', 'text', 'shared_title', 'title', 'shared_key', 'media_ids'].some(name => urlParams.has(name));
                const sharedTextParam = isShareRequest && textarea && window.BitStream.Editor ? window.BitStream.Editor.getEditorValue(textarea).trim() : '';
                // Re-apply the prefilled text through the editor so hashtags are highlighted and the
                // hidden field is in sync.
                const applySharedText = () => {
                    if (!sharedTextParam || !textarea) return;
                    window.BitStream.Editor.setEditorValue(textarea, sharedTextParam);
                    textarea.dispatchEvent(new Event('input', { bubbles: true }));
                };

                const hasSharedLink = !!sharedUrlParam;
                const isRebitRequest = hasSharedLink || urlParams.has('show_rebit') || urlParams.get('composer_tab') === 'rebit';

                if (hasSharedLink) {
                    composerRoot.hidden = false;
                    if (typeof openModal === 'function') {
                        openModal('composer');
                    } else if (typeof window.BitStream.Timeline?.syncBottomNav === 'function') {
                        window.BitStream.Timeline?.syncBottomNav();
                    }
                    if (!window.BitStream.isMobileLayout()) {
                        composerRoot.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    }

                    if (hRebitUrl) {
                        hRebitUrl.value = sharedUrlParam;
                    }
                    form.dataset.composerType = 'rebit';
                    if (textarea) textarea.required = false;

                    applySharedText();

                    const mRebitUrl = composerRoot.querySelector('#bitstream-composer-rebit-popover-input, .bitstream-rebit-popover-input');
                    if (mRebitUrl) {
                        mRebitUrl.value = sharedUrlParam;
                    }

                    if (typeof fetchAndAttachRebit === 'function') {
                        fetchAndAttachRebit(sharedUrlParam);
                    } else if (typeof renderRebitLivePreview === 'function') {
                        renderRebitLivePreview(sharedUrlParam);
                        if (previewRebit) previewRebit.hidden = false;
                        syncPreviewArea();
                    }

                    window.BitStream.removeUrlParams(['shared_url', 'url', 'shared_text', 'text', 'shared_title', 'title', 'shared_key', 'composer_tab', 'show_rebit']);
                } else if (isRebitRequest) {
                    composerRoot.hidden = false;
                    if (typeof openModal === 'function') {
                        openModal('composer');
                    } else if (typeof window.BitStream.Timeline?.syncBottomNav === 'function') {
                        window.BitStream.Timeline?.syncBottomNav();
                    }
                    const rebitBtn = composerRoot.querySelector('[data-composer-popover-trigger="rebit"], [data-composer-action="rebit"], [data-composer-modal="rebit"]');
                    if (rebitBtn) {
                        setTimeout(() => {
                            const isMobile = window.BitStream.isMobileLayout();
                            if (isMobile) {
                                composerRoot.dataset.quickActionSource = 'new-rebit';
                            }
                            rebitBtn.click();
                            if (!isMobile) {
                                rebitBtn.scrollIntoView({ behavior: 'smooth', block: 'center' });
                            }
                            const popoverInput = composerRoot.querySelector('#bitstream-composer-rebit-popover-input, .bitstream-rebit-popover-input');
                            if (popoverInput) popoverInput.focus();
                        }, 150);
                    }
                } else if (urlParams.has('focus_composer') || urlParams.get('composer_tab') === 'bit') {
                    composerRoot.hidden = false;
                    if (typeof openModal === 'function') {
                        openModal('composer');
                    } else if (typeof window.BitStream.Timeline?.syncBottomNav === 'function') {
                        window.BitStream.Timeline?.syncBottomNav();
                    }
                    if (textarea) {
                        setTimeout(() => {
                            textarea.focus();
                            if (!window.BitStream.isMobileLayout()) {
                                textarea.scrollIntoView({ behavior: 'smooth', block: 'center' });
                            }
                        }, 100);
                    }
                } else if (sharedTextParam && textarea) {
                    composerRoot.hidden = false;
                    if (typeof openModal === 'function') {
                        openModal('composer');
                    } else if (typeof window.BitStream.Timeline?.syncBottomNav === 'function') {
                        window.BitStream.Timeline?.syncBottomNav();
                    }
                    applySharedText();
                    window.BitStream.removeUrlParams(['shared_text', 'text', 'shared_title', 'title', 'shared_key']);
                }

                const quotePostIdFromUrl = parseInt(urlParams.get('quote_post_id') || '0', 10);
                if (quotePostIdFromUrl > 0) {
                    setTimeout(() => loadQuoteData(quotePostIdFromUrl), 150);
                }

                const editPostIdFromUrl = parseInt(urlParams.get('edit_post_id') || '0', 10);
                if (editPostIdFromUrl > 0) {
                    setTimeout(() => loadEditPostData(editPostIdFromUrl), 150);
                }

                // Handle PWA share target redirection payload
                if (urlParams.has('share_target') && urlParams.has('shared_id')) {
                    const sharedId = urlParams.get('shared_id');
                    const isMobile = window.BitStream.isMobileLayout();
                    if (isMobile) {
                        composerRoot.hidden = false;
                        if (typeof openModal === 'function') {
                            openModal('composer');
                        }
                    }
                    setStatus('Loading shared content...');

                    let isFinished = false;
                    const shareTimeout = setTimeout(() => {
                        if (!isFinished) {
                            console.warn('BitStream: Timed out waiting for shared DB payload');
                            setStatus('Timed out loading shared media. Please try attaching it manually.', true);
                        }
                    }, 8000);

                    const openShareDb = () => {
                        return new Promise((resolve, reject) => {
                            let req;
                            try {
                                req = indexedDB.open('bitstream-pwa-share-db');
                            } catch (err) {
                                reject(err);
                                return;
                            }

                            req.onblocked = () => {
                                console.warn('BitStream: IndexedDB open blocked on composer');
                                reject(new Error('Storage access blocked'));
                            };
                            req.onerror = (e) => reject(e.target.error || req.error);
                            req.onupgradeneeded = (e) => {
                                const db = e.target.result;
                                if (!db.objectStoreNames.contains('shared-payloads')) {
                                    db.createObjectStore('shared-payloads');
                                }
                            };
                            req.onsuccess = (e) => {
                                const db = e.target.result;
                                db.onversionchange = () => { try { db.close(); } catch (_) {} };
                                if (!db.objectStoreNames.contains('shared-payloads')) {
                                    try { db.close(); } catch (_) {}
                                    reject(new Error('shared-payloads store not found'));
                                    return;
                                }
                                resolve(db);
                            };
                        });
                    };

                    openShareDb().then(async (db) => {
                        try {
                            const payload = await new Promise((resolve, reject) => {
                                try {
                                    const tx = db.transaction('shared-payloads', 'readonly');
                                    const store = tx.objectStore('shared-payloads');
                                    const getReq = store.get(sharedId);
                                    getReq.onsuccess = () => resolve(getReq.result);
                                    getReq.onerror = (err) => reject(err.target.error || getReq.error);
                                } catch (txErr) {
                                    reject(txErr);
                                }
                            });

                            isFinished = true;
                            clearTimeout(shareTimeout);

                            if (!payload) {
                                console.warn('BitStream: Shared payload not found for ID:', sharedId);
                                setStatus('Shared media payload not found.', true);
                                try { db.close(); } catch (_) {}
                                return;
                            }

                            // Same rule as BitStream_PWA_Manager::extract_share_url() / clean_share_text():
                            // files shared through the service worker never reach the server as a share.
                            const extractShareUrl = (url, text, title) => {
                                if (url && url.startsWith('http')) return url;
                                if (text && text.startsWith('http')) return text;
                                const allContent = [url, text, title].filter(Boolean).join(' ');
                                const match = allContent.match(/https?:\/\/[^\s]+/);
                                return match ? match[0] : '';
                            };

                            const cleanShareText = (text, finalUrl) => {
                                if (!text) return '';
                                let clean = text;
                                if (finalUrl) {
                                    clean = clean.replace(finalUrl, '');
                                }
                                return clean.replace(/\s+/g, ' ').trim();
                            };

                            const finalUrl = extractShareUrl(payload.url, payload.text, payload.title);
                            const cleanText = cleanShareText(payload.text, finalUrl);

                            if (cleanText && textarea) {
                                if (window.BitStream && window.BitStream.Editor) {
                                    window.BitStream.Editor.setEditorValue(textarea, cleanText);
                                } else {
                                    textarea.value = cleanText;
                                }
                                textarea.dispatchEvent(new Event('input', { bubbles: true }));
                            }

                            if (finalUrl) {
                                if (hRebitUrl) {
                                    hRebitUrl.value = finalUrl;
                                }
                                form.dataset.composerType = 'rebit';
                                if (textarea) textarea.required = false;

                                const mRebitUrl = composerRoot.querySelector('#bitstream-composer-rebit-popover-input, .bitstream-rebit-popover-input');
                                if (mRebitUrl) {
                                    mRebitUrl.value = finalUrl;
                                }

                                if (typeof fetchAndAttachRebit === 'function') {
                                    fetchAndAttachRebit(finalUrl);
                                } else if (typeof renderRebitLivePreview === 'function') {
                                    renderRebitLivePreview(finalUrl);
                                    if (previewRebit) previewRebit.hidden = false;
                                    syncPreviewArea();
                                }
                            }

                            if (payload.mediaFiles && payload.mediaFiles.length > 0) {
                                setStatus('Preparing shared media for upload...');

                                const normalizedFiles = payload.mediaFiles.map((rawItem, idx) => {
                                    let blob = null;
                                    let name = rawItem.name || ('shared-video-' + Date.now() + '.mp4');
                                    let type = rawItem.type || '';
                                    let lastModified = rawItem.lastModified || Date.now();

                                    if (rawItem instanceof Blob || (typeof File !== 'undefined' && rawItem instanceof File)) {
                                        blob = rawItem;
                                        name = rawItem.name || name;
                                        type = rawItem.type || type;
                                    } else if (rawItem && (rawItem.blob instanceof Blob || (typeof File !== 'undefined' && rawItem.blob instanceof File))) {
                                        blob = rawItem.blob;
                                        name = rawItem.name || blob.name || name;
                                        type = rawItem.type || blob.type || type;
                                    } else if (rawItem && rawItem.file && (rawItem.file instanceof Blob || (typeof File !== 'undefined' && rawItem.file instanceof File))) {
                                        blob = rawItem.file;
                                        name = rawItem.name || rawItem.file.name || name;
                                        type = rawItem.type || rawItem.file.type || type;
                                    } else if (rawItem && rawItem.buffer) {
                                        blob = new Blob([rawItem.buffer], { type: rawItem.type || 'video/mp4' });
                                    } else if (rawItem && rawItem.blob && (typeof rawItem.blob.slice === 'function' || typeof rawItem.blob.arrayBuffer === 'function')) {
                                        blob = rawItem.blob;
                                        name = rawItem.name || name;
                                        type = rawItem.type || type;
                                    } else if (rawItem && (typeof rawItem.slice === 'function' || typeof rawItem.arrayBuffer === 'function')) {
                                        blob = rawItem;
                                        name = rawItem.name || name;
                                        type = rawItem.type || type;
                                    }

                                    if (!blob) {
                                        console.warn('BitStream: Could not extract blob from shared item:', rawItem);
                                        return null;
                                    }

                                    // Extract extension
                                    const extMatch = String(name).match(/\.([a-z0-9]+)$/i);
                                    let ext = extMatch ? extMatch[1].toLowerCase() : '';

                                    // Infer mime if generic
                                    if ((!type || type === 'application/octet-stream') && ext) {
                                        if (['mp4', 'm4v'].includes(ext)) type = 'video/mp4';
                                        else if (ext === 'mov') type = 'video/quicktime';
                                        else if (ext === 'webm') type = 'video/webm';
                                        else if (['3gp', '3gpp'].includes(ext)) type = 'video/3gpp';
                                        else if (['jpg', 'jpeg'].includes(ext)) type = 'image/jpeg';
                                        else if (ext === 'png') type = 'image/png';
                                        else if (ext === 'webp') type = 'image/webp';
                                    }

                                    // Ensure proper extension
                                    if (!ext || name === 'blob' || name === 'undefined') {
                                        let defaultExt = 'mp4';
                                        if (type === 'video/quicktime') defaultExt = 'mov';
                                        else if (type === 'video/webm') defaultExt = 'webm';
                                        else if (type === 'video/3gpp' || type === 'video/3gp') defaultExt = '3gp';
                                        else if (type.startsWith('video/')) defaultExt = 'mp4';
                                        else if (type === 'image/png') defaultExt = 'png';
                                        else if (type === 'image/webp') defaultExt = 'webp';
                                        else if (type === 'image/gif') defaultExt = 'gif';
                                        else if (type.startsWith('image/')) defaultExt = 'jpg';

                                        const base = (name && name !== 'blob' && name !== 'undefined') ? name.replace(/\.[^.]+$/, '') : (type.startsWith('image/') ? `shared-image-${Date.now()}-${idx + 1}` : `shared-video-${Date.now()}-${idx + 1}`);
                                        name = `${base}.${defaultExt}`;
                                    }

                                    if (!type) {
                                        type = name.endsWith('.mp4') ? 'video/mp4' : (name.endsWith('.mov') ? 'video/quicktime' : 'video/mp4');
                                    }

                                    // If blob is already a File with matching attributes, return directly
                                    if (typeof File !== 'undefined' && (blob instanceof File) && (!name || blob.name === name) && (!type || blob.type === type)) {
                                        return blob;
                                    }

                                    try {
                                        return new File([blob], name, {
                                            type: type,
                                            lastModified: lastModified
                                        });
                                    } catch (_) {
                                        blob.name = name;
                                        blob.lastModified = lastModified;
                                        return blob;
                                    }
                                }).filter(Boolean);

                                if (normalizedFiles.length > 0) {
                                    console.log('BitStream PWA: Passing shared files to uploadComposerMedia:', normalizedFiles);
                                    uploadComposerMedia(normalizedFiles);
                                } else {
                                    setStatus('Could not read shared video file.', true);
                                }
                            } else {
                                console.warn('BitStream: Shared payload has no mediaFiles:', payload);
                                if (!cleanText && !finalUrl) {
                                    let statusMsg = 'No media was received from the share.';
                                    if (payload && payload.debugInfo) {
                                        const dbg = payload.debugInfo;
                                        const count = dbg.entryCount || 0;
                                        const keys = Array.isArray(dbg.keys) ? dbg.keys.join(',') : '';
                                        const ct = dbg.contentType ? `, ct=${dbg.contentType}` : '';
                                        const cl = dbg.contentLength ? `, cl=${dbg.contentLength}` : '';
                                        const netErr = dbg.netFallbackError ? `, netErr=${dbg.netFallbackError}` : '';
                                        statusMsg += ` (Debug: entries=${count}, keys=[${keys}]${ct}${cl}${netErr})`;
                                    }
                                    setStatus(statusMsg, true);
                                } else {
                                    setStatus('');
                                }
                            }

                            try {
                                const deleteTx = db.transaction('shared-payloads', 'readwrite');
                                deleteTx.objectStore('shared-payloads').delete(sharedId);
                                deleteTx.oncomplete = () => { try { db.close(); } catch (_) {} };
                            } catch (_) {
                                try { db.close(); } catch (_) {}
                            }
                        } catch (err) {
                            console.error('BitStream: Error processing share target:', err);
                            setStatus('Error processing shared file: ' + (err.message || err), true);
                            try { db.close(); } catch (_) {}
                        }

                        window.BitStream.removeUrlParams(['share_target', 'shared_id']);
                    }).catch((err) => {
                        isFinished = true;
                        clearTimeout(shareTimeout);
                        console.error('BitStream: Failed to read share target payload from IndexedDB:', err);
                        setStatus('Failed to read shared media from storage: ' + (err.message || err), true);
                    });
                }

                // Handle PWA share target error redirect
                if (urlParams.has('share_error')) {
                    const err = urlParams.get('share_error');
                    const isMobile = window.BitStream.isMobileLayout();
                    if (isMobile) {
                        composerRoot.hidden = false;
                        if (typeof openModal === 'function') openModal('composer');
                    }
                    if (err === 'post_max_size') {
                        setStatus('The shared video exceeds the server upload limit. Please attach it using the media button.', true);
                    } else {
                        setStatus('Could not process shared file: ' + err, true);
                    }
                    window.BitStream.removeUrlParams(['share_error']);
                }

                // Handle PWA share target server-side upload redirect (media_ids in URL)
                if (urlParams.has('media_ids')) {
                    const rawIds = urlParams.get('media_ids');
                    const mediaIds = rawIds.split(',').map(id => parseInt(id.trim(), 10)).filter(id => id > 0);

                    if (mediaIds.length > 0) {
                        const isMobile = window.BitStream.isMobileLayout();
                        if (isMobile) {
                            composerRoot.hidden = false;
                            if (typeof openModal === 'function') {
                                openModal('composer');
                            }
                        }

                        applySharedText();

                        // Fetch attachment data for each media ID
                        const fetchPromises = mediaIds.map(id => {
                            const fd = new FormData();
                            fd.append('action', 'bitstream_get_attachment_data');
                            fd.append('nonce', bitstream_ajax.media_upload_nonce);
                            fd.append('attachment_id', String(id));
                            return window.BitStream.ajax(null, fd).then(data => data.success ? data.data : null).catch(() => null);
                        });

                        Promise.all(fetchPromises).then(results => {
                            const validAttachments = results.filter(Boolean);
                            if (validAttachments.length > 0) {
                                const previewEl = previewMediaThumb || form.querySelector('.bitstream-media-preview, .bitstream-composer-preview-media-thumb');
                                if (typeof window.BitStream.Media?.updateAttachmentsList === 'function' && previewEl) {
                                    window.BitStream.Media?.updateAttachmentsList(previewEl, validAttachments);
                                }
                                if (hAttachmentId) hAttachmentId.value = String(validAttachments[0].id);
                                if (hAttachmentIds) hAttachmentIds.value = validAttachments.map(a => a.id).join(',');
                                if (previewMedia) previewMedia.hidden = false;
                                syncPreviewArea();
                                setStatus('Media attached.');
                            }
                        });

                        window.BitStream.removeUrlParams(['media_ids', 'shared_text', 'shared_url']);
                    }
                }

                // Auto-save Composer form content
                let composerFormIsDirty = false;
                if (textarea) {
                    textarea.addEventListener('input', () => { composerFormIsDirty = true; });
                }
                window.addEventListener('beforeunload', (event) => {
                    if (!composerFormIsDirty) return;
                    if (!window.bitstream_ajax || !bitstream_ajax.ajax_url || !submitNonce) return;

                    // Editing a published or scheduled bit: never auto-save over it (that would
                    // unpublish it); ask the browser to confirm leaving instead.
                    const editingId = hEditPostId ? parseInt(hEditPostId.value || '0', 10) : 0;
                    if (editingId > 0 && form.dataset.editPostStatus !== 'draft') {
                        event.preventDefault();
                        event.returnValue = '';
                        return;
                    }

                    if (inlineRebitMeta && !inlineRebitMeta.hidden && typeof closeRebitMetaEditor === 'function') {
                        closeRebitMetaEditor(true, true);
                    }

                    const { content, hasRebit, hasMedia, hasMood, hasQuote } = readComposerState();
                    if (!content && !hasRebit && !hasMedia && !hasMood && !hasQuote) return;

                    const effectiveBeaconType = hasQuote ? 'bit' : (hasRebit ? 'rebit' : (form.dataset.composerType === 'rebit' ? 'rebit' : 'bit'));
                    const fd = new FormData(form);
                    fd.append('action', 'bitstream_submit_composer');
                    fd.append('nonce', submitNonce);
                    fd.set('composer_type', effectiveBeaconType);
                    fd.append('save_as_draft', '1');
                    fd.append('is_auto_draft', '1');
                    if (effectiveBeaconType === 'bit') {
                        fd.set('bit_content', content);
                    }
                    if (hasRebit) {
                        appendRebitFields(fd, hasRebit);
                    }

                    navigator.sendBeacon(bitstream_ajax.ajax_url, fd);
                    composerFormIsDirty = false;
                });

                const initialRebitUrl = hRebitUrl ? hRebitUrl.value.trim() : '';
                if (initialRebitUrl) {
                    if (previewRebitCard) {
                        previewRebitCard.replaceChildren(bsRebitUrlNote(initialRebitUrl));
                    }
                    if (previewRebit) previewRebit.hidden = false;
                    form.dataset.composerType = 'rebit';
                    if (textarea) textarea.required = false;
                    syncPreviewArea();
                }

                const initialAttachmentId = hAttachmentId ? hAttachmentId.value.trim() : '';
                if (initialAttachmentId && initialAttachmentId !== '0') {
                    if (previewMediaThumb) {
                        previewMediaThumb.innerHTML = '<span>Loading preview...</span>';
                    }
                    if (previewMedia) previewMedia.hidden = false;
                    syncPreviewArea();
                }

                const initialEditPostId = hEditPostId ? parseInt(hEditPostId.value || '0', 10) : 0;
                if (initialEditPostId > 0) {
                    loadPostIntoComposer(initialEditPostId);
                }

                // ── FORM SUBMIT ──
                form.addEventListener('submit', (e) => {
                    e.preventDefault();
                    if (!window.bitstream_ajax || !submitNonce) { setStatus('Submit unavailable.', true); return; }

                    if (inlineRebitMeta && !inlineRebitMeta.hidden && typeof closeRebitMetaEditor === 'function') {
                        closeRebitMetaEditor(true, true);
                    }

                    const composerType = form.dataset.composerType || 'bit';
                    const { content, hasMedia, hasRebit, hasMood, hasQuote } = readComposerState();
                    const isUpdate = (hEditPostId && parseInt(hEditPostId.value || '0', 10) > 0);

                    let effectiveType = hasQuote ? 'bit' : (hasRebit ? 'rebit' : (composerType === 'rebit' ? 'rebit' : 'bit'));
                    if (!hasMedia && !hasRebit && !hasQuote && content) {
                        try {
                            const u = new URL(content);
                            if (u.protocol === 'http:' || u.protocol === 'https:') effectiveType = 'rebit';
                        } catch { }
                    }

                    if (effectiveType === 'bit' && !content && !hasMedia && !hasMood && !hasQuote && !hasRebit) {
                        setStatus('Write something or attach media.', true);
                        return;
                    }
                    if (effectiveType === 'rebit' && !hasRebit && !content) {
                        setStatus('Enter a link or URL.', true);
                        return;
                    }

                    let statusMsg = 'Posting...';
                    if (isUpdate) {
                        statusMsg = effectiveType === 'rebit' ? 'Updating Rebit...' : 'Updating Bit...';
                    } else if (effectiveType === 'rebit') {
                        statusMsg = 'Posting ReBit...';
                    }
                    setStatus(statusMsg);
                    if (submitBtn) submitBtn.disabled = true;

                    const fd = new FormData(form);
                    fd.append('action', 'bitstream_submit_composer');
                    fd.append('nonce', submitNonce);
                    fd.set('composer_type', effectiveType);

                    if (effectiveType === 'bit') {
                        fd.set('bit_content', content);
                    }

                    if (hasRebit) {
                        appendRebitFields(fd, hasRebit);
                    } else if (effectiveType === 'rebit' && content) {
                        fd.set('rebit_url', content);
                        fd.delete('bit_content');
                    }

                    window.BitStream.ajax(null, fd)
                        .then(data => {
                            if (!data.success) throw new Error(data.data || 'Post failed.');

                            const responseData = data.data || {};
                            setStatus(responseData.message || 'Posted!');

                            composerFormIsDirty = false;

                            const createdPostId = parseInt(responseData.post_id || '0', 10);
                            const isScheduled = !!responseData.is_scheduled;

                            if (isScheduled) {
                                const composerBaseUrl = (window.bitstream_ajax && bitstream_ajax.composer_url)
                                    ? bitstream_ajax.composer_url
                                    : (window.location.origin + '/bitstream/');
                                const redirectUrl = new URL(composerBaseUrl, window.location.origin);
                                redirectUrl.searchParams.set('show_scheduled', '1');
                                if (createdPostId > 0) {
                                    redirectUrl.searchParams.set('highlight_scheduled', String(createdPostId));
                                }
                                window.location.href = redirectUrl.toString();
                                return;
                            }

                            const feedBaseUrl = (window.bitstream_ajax && bitstream_ajax.feed_url)
                                ? bitstream_ajax.feed_url
                                : (window.location.origin + '/bitstream/');
                            const feedUrl = new URL(feedBaseUrl, window.location.origin);
                            if (createdPostId > 0) {
                                feedUrl.searchParams.set('highlight_bit', String(createdPostId));
                            }
                            window.location.href = feedUrl.toString();
                        })
                        .catch(err => {
                            setStatus(err.message || 'Network error.', true);
                            if (submitBtn) submitBtn.disabled = false;
                        });
                });

                window.BitStream.Composer.closeModal = closeModal;
                window.BitStream.Composer.openModal = openModal;
                window.BitStream.Composer.clear = clearComposer;
                window.BitStream.Composer.openEdit = function (postId, postType) {
                    loadEditPostData(postId, postType);
                };
                window.BitStream.Composer.openQuote = function (postId) {
                    loadQuoteData(postId);
                };
                window.BitStream.Composer.cancelEdit = function () {
                    exitEditMode();
                };

                // Mobile visual viewport and keyboard handling
                function syncVisualViewport() {
                    const isMobile = window.BitStream.isMobileLayout();
                    const isOpen = !composerRoot.hidden;
                    if (!isMobile || !isOpen) return;

                    if (window.visualViewport) {
                        const h = Math.round(window.visualViewport.height);
                        const top = Math.round(window.visualViewport.offsetTop || 0);
                        document.documentElement.style.setProperty('--bs-viewport-height', `${h}px`);
                        if (top > 0) {
                            document.documentElement.style.setProperty('--bs-viewport-top', `${top}px`);
                        } else {
                            document.documentElement.style.removeProperty('--bs-viewport-top');
                        }
                    }
                    if (window.scrollY !== 0) {
                        window.scrollTo(0, 0);
                    }
                }

                function onComposerVisibilityChange() {
                    const isMobile = window.BitStream.isMobileLayout();
                    const isOpen = !composerRoot.hidden;
                    document.body.classList.toggle('bitstream-composer-open', !!(isOpen && isMobile));
                    if (typeof window.BitStream.Timeline?.syncBottomNav === 'function') {
                        window.BitStream.Timeline?.syncBottomNav();
                    }
                    if (isOpen && isMobile) {
                        const modalBody = composerRoot.querySelector('.bitstream-composer-modal-body');
                        if (modalBody) modalBody.scrollTop = 0;
                        syncVisualViewport();
                    } else {
                        document.documentElement.style.removeProperty('--bs-viewport-height');
                        document.documentElement.style.removeProperty('--bs-viewport-top');
                    }
                }

                if (window.visualViewport) {
                    window.visualViewport.addEventListener('resize', syncVisualViewport);
                    window.visualViewport.addEventListener('scroll', syncVisualViewport);
                }
                window.addEventListener('resize', syncVisualViewport);

                if (textarea) {
                    textarea.addEventListener('focus', () => {
                        const isMobile = window.BitStream.isMobileLayout();
                        if (isMobile) {
                            const modalBody = composerRoot.querySelector('.bitstream-composer-modal-body');
                            if (modalBody && modalBody.scrollTop > 50) {
                                modalBody.scrollTop = 0;
                            }
                        }
                        setTimeout(syncVisualViewport, 50);
                        setTimeout(syncVisualViewport, 300);
                    });
                }

                if (window.MutationObserver) {
                    const composerObserver = new MutationObserver(onComposerVisibilityChange);
                    composerObserver.observe(composerRoot, { attributes: true, attributeFilter: ['hidden'] });
                }
            });
        }
    };
})();
