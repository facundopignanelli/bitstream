(function () {
    /**
     * Composer state: edit and quote modes, reading the composer for a save, loading a bit into it,
     * clearing it, and the modal/preview buttons.
     *
     * Part of the composer (assets/js/bitstream-composer.js): run once per composer by
     * BitStream.Composer.init() with the shared context `ctx` (the composer's elements, state
     * and the functions the parts share).
     */
    window.BitStream = window.BitStream || {};
    window.BitStream.ComposerParts = window.BitStream.ComposerParts || {};
    window.BitStream.ComposerParts.edit = function (ctx) {
        function enterEditMode(postId, postType = 'bit') {
            const { content: currentContent, hasMedia, hasMood, hasRebit, hasQuote } = readComposerState();

            if (!ctx.hEditPostId || parseInt(ctx.hEditPostId.value || '0', 10) <= 0) {
                if (currentContent || hasMedia || hasMood || hasRebit || hasQuote) {
                    ctx.stashedDraft = {
                        content: currentContent,
                        rebitUrl: ctx.hRebitUrl ? ctx.hRebitUrl.value : '',
                        rebitOgTitle: ctx.hRebitOgTitle ? ctx.hRebitOgTitle.value : '',
                        rebitOgDesc: ctx.hRebitOgDesc ? ctx.hRebitOgDesc.value : '',
                        rebitOgImage: ctx.hRebitOgImage ? ctx.hRebitOgImage.value : '',
                        rebitOgImageRemoved: ctx.hRebitOgImageRemoved ? ctx.hRebitOgImageRemoved.value : '0',
                        rebitAttachmentId: ctx.hRebitAttachmentId ? ctx.hRebitAttachmentId.value : '',
                        moodEmoji: ctx.hMoodEmoji ? ctx.hMoodEmoji.value : '',
                        moodEmotion: ctx.hMoodEmotion ? ctx.hMoodEmotion.value : '',
                        quotePostId: ctx.hQuotePostId ? ctx.hQuotePostId.value : '',
                        attachments: ctx.previewMediaThumb ? window.BitStream.Media.getExistingAttachments(ctx.previewMediaThumb) : [],
                        previewRebitHtml: ctx.previewRebitCard ? ctx.previewRebitCard.innerHTML : '',
                        previewQuoteHtml: ctx.previewQuoteCard ? ctx.previewQuoteCard.innerHTML : '',
                        schedule: ctx.hScheduleEnabled && ctx.hScheduleEnabled.value === '1' && ctx.hScheduleDatetime ? ctx.hScheduleDatetime.value : '',
                        hasRebit: ctx.previewRebit ? !ctx.previewRebit.hidden : false,
                        hasMood: ctx.previewMood ? !ctx.previewMood.hidden : false,
                        hasQuote: ctx.previewQuote ? !ctx.previewQuote.hidden : false,
                        composerType: ctx.form.dataset.composerType || 'bit'
                    };
                }
            }

            if (ctx.hEditPostId) ctx.hEditPostId.value = String(postId);
            delete ctx.form.dataset.editPostStatus; // known once the bit's data has loaded
            ctx.form.dataset.composerType = postType === 'rebit' ? 'rebit' : 'bit';
            if (postType === 'rebit' && ctx.textarea) ctx.textarea.required = false;
            if (ctx.editBanner) ctx.editBanner.hidden = false;
            if (ctx.editBannerTitle) ctx.editBannerTitle.textContent = postType === 'rebit' ? `Editing Rebit #${postId}` : `Editing Bit #${postId}`;
            ctx.updateSubmitLabel();
            if (ctx.composerSaveDraftActionBtn) ctx.composerSaveDraftActionBtn.style.display = 'none';

            ctx.showComposer();
        }

        // While a bit loads into the composer, its text box and submit button are locked: typing would be
        // overwritten, and saving would replace the bit with whatever is in the box. endLoading() returns
        // false when another load (or leaving edit mode) has taken over; without a token it always unlocks.
        function setLocked(locked) {
            if (ctx.textarea) {
                ctx.textarea.setAttribute('contenteditable', locked ? 'false' : 'plaintext-only');
                ctx.textarea.toggleAttribute('aria-busy', locked);
            }
            if (ctx.submitBtn) ctx.submitBtn.disabled = locked;
        }

        function startLoading() {
            ctx.loading = {};
            setLocked(true);
            return ctx.loading;
        }

        function endLoading(token) {
            if (token && ctx.loading !== token) return false;
            if (ctx.loading) setLocked(false);
            ctx.loading = null;
            return true;
        }

        function exitEditMode() {
            endLoading();
            if (ctx.hEditPostId) ctx.hEditPostId.value = '0';
            delete ctx.form.dataset.editPostStatus;
            if (ctx.editBanner) ctx.editBanner.hidden = true;
            ctx.updateSubmitLabel();
            if (ctx.composerSaveDraftActionBtn) ctx.composerSaveDraftActionBtn.style.display = '';
            allowScheduling(true);

            if (ctx.stashedDraft) {
                if (ctx.textarea) {
                    window.BitStream.Editor.setEditorValue(ctx.textarea, ctx.stashedDraft.content);
                }
                if (ctx.hRebitUrl) ctx.hRebitUrl.value = ctx.stashedDraft.rebitUrl;
                if (ctx.hRebitOgTitle) ctx.hRebitOgTitle.value = ctx.stashedDraft.rebitOgTitle;
                if (ctx.hRebitOgDesc) ctx.hRebitOgDesc.value = ctx.stashedDraft.rebitOgDesc;
                if (ctx.hRebitOgImage) ctx.hRebitOgImage.value = ctx.stashedDraft.rebitOgImage;
                if (ctx.hRebitOgImageRemoved) ctx.hRebitOgImageRemoved.value = ctx.stashedDraft.rebitOgImageRemoved || '0';
                if (ctx.hRebitAttachmentId) ctx.hRebitAttachmentId.value = ctx.stashedDraft.rebitAttachmentId || '';
                if (ctx.hMoodEmoji) ctx.hMoodEmoji.value = ctx.stashedDraft.moodEmoji;
                if (ctx.hMoodEmotion) ctx.hMoodEmotion.value = ctx.stashedDraft.moodEmotion;
                if (ctx.hQuotePostId) ctx.hQuotePostId.value = ctx.stashedDraft.quotePostId;

                ctx.form.dataset.composerType = ctx.stashedDraft.composerType || 'bit';
                if (ctx.textarea) ctx.textarea.required = (ctx.form.dataset.composerType === 'bit');

                window.BitStream.Media.updateAttachmentsList(ctx.previewMediaThumb, ctx.stashedDraft.attachments);
                setSchedule(ctx.stashedDraft.schedule);
                if (ctx.previewRebitCard) ctx.previewRebitCard.innerHTML = ctx.stashedDraft.previewRebitHtml;
                if (ctx.previewRebit) ctx.previewRebit.hidden = !ctx.stashedDraft.hasRebit;
                if (ctx.stashedDraft.hasMood && ctx.stashedDraft.moodEmotion) {
                    ctx.setPreviewMoodDisplay(ctx.stashedDraft.moodEmoji, ctx.stashedDraft.moodEmotion);
                } else {
                    ctx.setPreviewMoodDisplay('', '');
                }
                if (ctx.previewQuoteCard) ctx.previewQuoteCard.innerHTML = ctx.stashedDraft.previewQuoteHtml;
                if (ctx.previewQuote) ctx.previewQuote.hidden = !ctx.stashedDraft.hasQuote;

                ctx.stashedDraft = null;
            } else {
                clearComposer();
            }
            ctx.syncPreviewArea();
        }

        // The bit's planned date (as the picker shows it), or '' for none.
        function setSchedule(localDatetime) {
            if (ctx.hScheduleEnabled) ctx.hScheduleEnabled.value = localDatetime ? '1' : '0';
            ctx.setScheduleDatetime(localDatetime || '');
            if (ctx.previewScheduleDate && localDatetime) ctx.previewScheduleDate.textContent = new Date(localDatetime).toLocaleString();
            if (ctx.previewSchedule) ctx.previewSchedule.hidden = !localDatetime;
        }

        function allowScheduling(allowed) {
            if (!ctx.scheduleBtn) return;
            ctx.scheduleBtn.disabled = !allowed;
            ctx.scheduleBtn.classList.toggle('is-disabled', !allowed);
            ctx.scheduleBtn.title = allowed ? 'Schedule' : 'Scheduling is disabled when editing a published bit';
        }

        // Whether the composer's content can be saved as a draft: a bit that is already public (or
        // private) would be taken offline. The status is unknown until the bit has loaded.
        function canSaveDraft() {
            if (!ctx.hEditPostId || parseInt(ctx.hEditPostId.value || '0', 10) <= 0) return true;
            return ['draft', 'pending', 'future'].includes(ctx.form.dataset.editPostStatus);
        }

        // Throw away what is in the composer. Leaving an edit brings back the new bit that was being
        // written before it, if any.
        function discardComposer() {
            const keepsDraft = !!ctx.stashedDraft;
            if (ctx.hEditPostId && parseInt(ctx.hEditPostId.value || '0', 10) > 0) {
                exitEditMode();
                ctx.composerFormIsDirty = keepsDraft;
            } else {
                ctx.composerFormIsDirty = false;
                clearComposer();
            }
        }

        // Empty the hidden link-preview (rebit) fields and hide the rebit preview.
        function clearRebitFields() {
            if (ctx.hRebitUrl) ctx.hRebitUrl.value = '';
            if (ctx.hRebitOgTitle) ctx.hRebitOgTitle.value = '';
            if (ctx.hRebitOgDesc) ctx.hRebitOgDesc.value = '';
            if (ctx.hRebitOgImage) ctx.hRebitOgImage.value = '';
            if (ctx.hRebitOgImageRemoved) ctx.hRebitOgImageRemoved.value = '0';
            if (ctx.hRebitAttachmentId) ctx.hRebitAttachmentId.value = '';
            if (ctx.previewRebitCard) ctx.previewRebitCard.innerHTML = '';
            if (ctx.previewRebit) ctx.previewRebit.hidden = true;
        }

        // What the composer currently holds (used to decide whether there is a draft to keep).
        function readComposerState() {
            return {
                content: ctx.textarea ? window.BitStream.Editor.getEditorValue(ctx.textarea).trim() : '',
                hasRebit: ctx.hRebitUrl ? ctx.hRebitUrl.value.trim() : '',
                hasMedia: !!ctx.hAttachmentId && parseInt(ctx.hAttachmentId.value || '0', 10) > 0,
                hasMood: ctx.hMoodEmotion ? ctx.hMoodEmotion.value.trim() : '',
                hasQuote: !!ctx.hQuotePostId && parseInt(ctx.hQuotePostId.value || '0', 10) > 0
            };
        }

        // What a save sends as composer_type: a quote is always a bit; otherwise a link makes a rebit.
        function requestType(state) {
            if (state.hasQuote) return 'bit';
            return state.hasRebit || ctx.form.dataset.composerType === 'rebit' ? 'rebit' : 'bit';
        }

        // The save request (publish, draft and leave-page auto-save) for the composer's state.
        function composerRequest(state, type) {
            const fd = new FormData(ctx.form);
            fd.append('action', 'bitstream_submit_composer');
            fd.append('nonce', ctx.submitNonce);
            fd.set('composer_type', type);
            if (type === 'bit') {
                fd.set('bit_content', state.content);
            }
            if (state.hasRebit) {
                appendRebitFields(fd, state.hasRebit);
            }
            return fd;
        }

        // Copy the link-preview (rebit) fields into a save request.
        function appendRebitFields(fd, url) {
            fd.set('rebit_url', url);
            if (ctx.hRebitOgTitle) fd.set('rebit_og_title', ctx.hRebitOgTitle.value);
            if (ctx.hRebitOgDesc) fd.set('rebit_og_desc', ctx.hRebitOgDesc.value);
            if (ctx.hRebitOgImage) fd.set('rebit_og_image', ctx.hRebitOgImage.value);
            if (ctx.hRebitOgImageRemoved) fd.set('rebit_og_image_removed', ctx.hRebitOgImageRemoved.value);
            if (ctx.hRebitAttachmentId) fd.set('rebit_attachment_id', ctx.hRebitAttachmentId.value);
        }

        // Fill the composer fields from bitstream_get_post_edit_data (shared by editing from
        // the timeline and opening a draft or scheduled bit from its list).
        function applyEditData(d) {
            if (ctx.textarea) {
                window.BitStream.Editor.setEditorValue(ctx.textarea, d.content || '');
            }

            if (ctx.hMoodEmoji) ctx.hMoodEmoji.value = d.mood_emoji || '';
            if (ctx.hMoodEmotion) ctx.hMoodEmotion.value = d.mood_emotion || '';
            ctx.setPreviewMoodDisplay(d.mood_emoji || '', d.mood_emotion || '');

            if (d.rebit_url) {
                if (ctx.hRebitUrl) ctx.hRebitUrl.value = d.rebit_url;
                if (ctx.hRebitOgTitle) ctx.hRebitOgTitle.value = d.og_title || '';
                if (ctx.hRebitOgDesc) ctx.hRebitOgDesc.value = d.og_desc || '';
                if (ctx.hRebitOgImage) ctx.hRebitOgImage.value = d.og_image || '';
                if (ctx.hRebitOgImageRemoved) ctx.hRebitOgImageRemoved.value = '0';
                if (ctx.hRebitAttachmentId) ctx.hRebitAttachmentId.value = d.rebit_attachment_id ? String(d.rebit_attachment_id) : '0';
                if (ctx.inlineRebitTitle) ctx.inlineRebitTitle.value = d.og_title || '';
                if (ctx.inlineRebitDesc) ctx.inlineRebitDesc.value = d.og_desc || '';

                if (typeof ctx.updateModalImagePreview === 'function') ctx.updateModalImagePreview();
                if (ctx.previewRebitCard) ctx.previewRebitCard.replaceChildren(ctx.bsRebitUrlNote(d.rebit_url));
                if (ctx.previewRebit) ctx.previewRebit.hidden = false;
                if (typeof ctx.renderRebitLivePreview === 'function') ctx.renderRebitLivePreview(d.rebit_url);
            } else {
                clearRebitFields();
            }

            if (d.quote_post_id > 0 && d.quote_preview_html) {
                if (ctx.hQuotePostId) ctx.hQuotePostId.value = String(d.quote_post_id);
                if (ctx.previewQuoteCard) ctx.previewQuoteCard.innerHTML = d.quote_preview_html;
                if (ctx.previewQuote) ctx.previewQuote.hidden = false;
            } else {
                if (ctx.hQuotePostId) ctx.hQuotePostId.value = '0';
                if (ctx.previewQuoteCard) ctx.previewQuoteCard.innerHTML = '';
                if (ctx.previewQuote) ctx.previewQuote.hidden = true;
            }

            const scheduled = d.schedule_enabled === '1' && d.schedule_datetime;
            setSchedule(scheduled ? (d.schedule_datetime_utc ? ctx.utcToLocalInput(d.schedule_datetime_utc) : d.schedule_datetime) : '');

            const attachments = Array.isArray(d.attachments) ? d.attachments : [];
            if (ctx.hAttachmentIds) ctx.hAttachmentIds.value = attachments.length ? (d.attachment_ids || '') : '';
            if (ctx.hAttachmentId) ctx.hAttachmentId.value = attachments.length ? String(d.attachment_id || attachments[0].id) : '';
            if (ctx.previewMediaThumb) {
                window.BitStream.Media.updateAttachmentsList(ctx.previewMediaThumb, attachments);
            }
            if (ctx.previewMedia) ctx.previewMedia.hidden = attachments.length === 0;

            const isRebit = d.post_type === 'rebit';
            ctx.form.dataset.composerType = isRebit ? 'rebit' : 'bit';
            if (ctx.textarea) ctx.textarea.required = !(isRebit || attachments.length || d.mood_emotion || d.quote_post_id > 0);
        }

        function loadEditPostData(postId, postType = 'bit') {
            enterEditMode(postId, postType);
            const loading = startLoading();
            ctx.setStatus('Loading post data…');

            const fd = new FormData();
            fd.append('action', 'bitstream_get_post_edit_data');
            fd.append('nonce', ctx.submitNonce);
            fd.append('post_id', postId);

            window.BitStream.ajax(null, fd)
                .then(res => {
                    if (!res.success || !res.data) throw new Error(res.data || 'Could not load post data.');
                    if (!endLoading(loading)) return;
                    const data = res.data;
                    ctx.form.dataset.editPostStatus = data.post_status || '';

                    const actualPostType = data.post_type || postType;
                    ctx.form.dataset.composerType = actualPostType === 'rebit' ? 'rebit' : 'bit';
                    if (actualPostType === 'rebit' && ctx.textarea) ctx.textarea.required = false;
                    if (ctx.editBannerTitle) ctx.editBannerTitle.textContent = actualPostType === 'rebit' ? `Editing Rebit #${postId}` : `Editing Bit #${postId}`;

                    applyEditData(data);

                    allowScheduling(data.post_status !== 'publish');

                    ctx.setStatus('');
                    ctx.syncPreviewArea();
                })
                .catch(err => {
                    // Not in edit mode without the bit's content: saving would overwrite it.
                    if (ctx.loading === loading) exitEditMode();
                    ctx.setStatus(err.message || 'Error loading post.', true);
                });
        }

        function loadQuoteData(quotePostId) {
            if (ctx.hEditPostId && ctx.hEditPostId.value !== '0') {
                exitEditMode();
            }
            if (ctx.hEditPostId) ctx.hEditPostId.value = '0';
            if (ctx.editBanner) ctx.editBanner.hidden = true;
            ctx.form.dataset.composerType = 'bit';
            ctx.updateSubmitLabel();
            if (ctx.composerSaveDraftActionBtn) ctx.composerSaveDraftActionBtn.style.display = '';

            // Clear any previous Rebit state
            clearRebitFields();
            if (ctx.inlineRebitMeta) ctx.inlineRebitMeta.hidden = true;
            if (ctx.inlineRebitTitle) ctx.inlineRebitTitle.value = '';
            if (ctx.inlineRebitDesc) ctx.inlineRebitDesc.value = '';

            if (ctx.hQuotePostId) ctx.hQuotePostId.value = String(quotePostId);
            ctx.setStatus('Loading quote preview…');

            // Immediately open / focus composer so user gets instant visual response
            ctx.showComposer();
            if (ctx.textarea) ctx.textarea.focus();

            window.BitStream.ajax('bitstream_get_quote_preview', { nonce: ctx.submitNonce, post_id: quotePostId, quote_post_id: quotePostId })
                .then(res => {
                    if (!res.success || !res.data) throw new Error(res.data || 'Could not load quote preview.');
                    if (ctx.hQuotePostId && ctx.hQuotePostId.value !== String(quotePostId)) {
                        return;
                    }
                    const responseData = res.data;

                    if (ctx.previewQuoteCard) ctx.previewQuoteCard.innerHTML = responseData.quote_preview_html || '';
                    if (ctx.previewQuote) ctx.previewQuote.hidden = false;
                    ctx.setStatus('');
                    ctx.syncPreviewArea();
                    if (ctx.textarea) ctx.textarea.focus();
                })
                .catch(err => {
                    ctx.setStatus(err.message || 'Error loading quote.', true);
                });
        }

        if (ctx.editCancelBtn) {
            ctx.editCancelBtn.addEventListener('click', (e) => {
                e.preventDefault();
                exitEditMode();
            });
        }

        function clearComposer() {
            endLoading();
            ctx.stashedDraft = null;
            delete ctx.form.dataset.editPostStatus;
            ctx.form.reset();
            ctx.closeAllBsEmojiPickers();
            // Also empties the thumbnail's own list, or these files would come back with the next upload.
            window.BitStream.Media.updateAttachmentsList(ctx.previewMediaThumb, []);
            clearRebitFields();
            if (ctx.previewArea) ctx.previewArea.hidden = true;
            if (ctx.textarea) {
                window.BitStream.Editor.setEditorValue(ctx.textarea, '');
            }
            setSchedule('');
            if (ctx.hMoodEmoji) ctx.hMoodEmoji.value = '';
            if (ctx.hMoodEmotion) ctx.hMoodEmotion.value = '';
            if (ctx.previewMood) ctx.previewMood.hidden = true;
            if (ctx.hQuotePostId) ctx.hQuotePostId.value = '0';
            if (ctx.previewQuoteCard) ctx.previewQuoteCard.innerHTML = '';
            if (ctx.previewQuote) ctx.previewQuote.hidden = true;
            if (ctx.editBanner) ctx.editBanner.hidden = true;
            allowScheduling(true);
            const rebitPopover = ctx.composerRoot.querySelector('.bitstream-composer-popover-rebit');
            if (rebitPopover) {
                const rInput = rebitPopover.querySelector('#bitstream-composer-rebit-popover-input, .bitstream-rebit-popover-input');
                if (rInput) rInput.value = '';
                const rStatus = rebitPopover.querySelector('#bitstream-composer-rebit-popover-status');
                if (rStatus) { rStatus.hidden = true; rStatus.textContent = ''; }
            }
            const inlineRebitMeta = ctx.form.querySelector('#bitstream-composer-rebit-inline-meta');
            if (inlineRebitMeta) inlineRebitMeta.hidden = true;
            if (ctx.inlineRebitTitle) ctx.inlineRebitTitle.value = '';
            if (ctx.inlineRebitDesc) ctx.inlineRebitDesc.value = '';
            if (typeof ctx.updateModalImagePreview === 'function') ctx.updateModalImagePreview();
            const fileInput = ctx.form.querySelector('#bitstream-composer-file-input');
            if (fileInput) fileInput.value = '';
            ctx.closeAllPopovers();
            if (ctx.hEditPostId) ctx.hEditPostId.value = '0';
            ctx.form.dataset.composerType = 'bit';
            if (ctx.textarea) ctx.textarea.required = true;
            ctx.updateSubmitLabel();
            if (ctx.composerSaveDraftActionBtn) ctx.composerSaveDraftActionBtn.style.display = '';
            ctx.setStatus('');
            ctx.syncPreviewArea();
        }

        function closeModal(name, keepPosterOpen = false) {
            ctx.setStatus('');
            ctx.closeAllBsEmojiPickers();
            if (name === 'composer') {
                const { content, hasRebit, hasMedia, hasMood, hasQuote } = readComposerState();
                if (content || hasRebit || hasMedia || hasMood || hasQuote) {
                    window.BitStream.Composer.confirmDiscard(() => {
                        ctx.composerRoot.hidden = true;
                        delete ctx.composerRoot.dataset.quickActionSource;
                        ctx.composerRoot.querySelectorAll('.bitstream-composer-modal').forEach(m => m.hidden = true);
                        discardComposer();
                        window.BitStream.Timeline?.syncBottomNav?.();
                    });
                    return;
                }
                ctx.composerRoot.hidden = true;
                delete ctx.composerRoot.dataset.quickActionSource;
                ctx.composerRoot.querySelectorAll('.bitstream-composer-modal').forEach(m => m.hidden = true);
                if (ctx.hEditPostId && ctx.hEditPostId.value !== '0') {
                    exitEditMode();
                } else {
                    clearComposer();
                }
            } else {
                const modal = ctx.composerRoot.querySelector('.bitstream-composer-modal-' + name);
                if (modal) {
                    const isMobile = window.BitStream.isMobileLayout();
                    modal.hidden = true;

                    const quickActionSource = ctx.composerRoot.dataset.quickActionSource || '';
                    const shouldCloseComposer = isMobile && !keepPosterOpen && (
                        name === 'settings'
                        || name === 'about'
                    );
                    if (shouldCloseComposer) {
                        ctx.composerRoot.hidden = true;
                        delete ctx.composerRoot.dataset.quickActionSource;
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
                ctx.openModal(modalName);
            }
        });

        // Wire all close triggers
        ctx.composerRoot.querySelectorAll('[data-composer-modal-close]').forEach(el => {
            el.addEventListener('click', () => closeModal(el.dataset.composerModalClose));
        });

        // Escape closes the dialog on top (Drafts, Scheduled, Settings…) and, on mobile, the composer
        // screen, exactly as its close button does. Smaller layers above them close first and keep
        // the press to themselves: BitStream.modal() dialogs, the lightbox and the hashtag suggestions
        // call BitStream.takeKey(); the popovers, the emoji picker and the cropper are still open here.
        document.addEventListener('keydown', (e) => {
            if (e.key !== 'Escape' || window.BitStream.keyTaken(e)) return;
            if (document.querySelector('.bitstream-composer-popover:not([hidden]), .bs-emoji-picker:not([hidden]), .bitstream-cropper-modal:not([hidden])')) return;
            const openDialogs = ctx.composerRoot.querySelectorAll('.bitstream-composer-modal:not([hidden])');
            const topDialog = openDialogs[openDialogs.length - 1];
            let closer = topDialog ? topDialog.querySelector('.bitstream-composer-modal-close') : null;
            if (!closer && !ctx.composerRoot.hidden && window.BitStream.isMobileLayout()) {
                closer = ctx.composerRoot.querySelector(':scope > .bitstream-composer-modal-dialog > .bitstream-composer-modal-header .bitstream-composer-modal-close');
            }
            if (closer) {
                window.BitStream.takeKey(e);
                closer.click();
            }
        });

        // Wire preview edit buttons
        ctx.composerRoot.querySelectorAll('.bitstream-composer-preview-edit[data-composer-edit]').forEach(btn => {
            btn.addEventListener('click', (e) => {
                e.preventDefault();
                e.stopPropagation();
                const editType = btn.dataset.composerEdit;
                if (editType === 'rebit') {
                    if (typeof ctx.openRebitMetaEditor === 'function') {
                        ctx.openRebitMetaEditor();
                    }
                } else if (editType === 'schedule') {
                    const schedBtn = ctx.composerRoot.querySelector('[data-composer-popover-trigger="schedule"]');
                    ctx.togglePopover('schedule', schedBtn);
                } else if (editType === 'mood') {
                    const moodBtn = ctx.composerRoot.querySelector('[data-composer-popover-trigger="mood"]');
                    ctx.togglePopover('mood', moodBtn);
                } else if (editType === 'media') {
                    const attachments = ctx.previewMediaThumb ? window.BitStream.Media.getExistingAttachments(ctx.previewMediaThumb) : [];
                    const targetAttachment = attachments.length > 0 ? attachments[0] : null;
                    const targetId = targetAttachment ? targetAttachment.id : (ctx.hAttachmentId ? parseInt(ctx.hAttachmentId.value || '0', 10) : 0);
                    // full_web_url is the original for web formats and a JPEG copy for HEIC.
                    const targetUrl = targetAttachment ? (targetAttachment.full_web_url || targetAttachment.preview_url || targetAttachment.url || '') : '';

                    window.BitStream.Cropper.open('bitstream-composer-attachment-id', 'bitstream-composer-preview-media-thumb', {
                        attachmentId: targetId,
                        url: targetUrl,
                        originalWidth: targetAttachment ? (targetAttachment.width || 0) : 0,
                        originalHeight: targetAttachment ? (targetAttachment.height || 0) : 0,
                        onComplete: (croppedMedia) => {
                            if (croppedMedia && croppedMedia.id) {
                                const updated = attachments.length > 0 ? [croppedMedia, ...attachments.slice(1)] : [croppedMedia];
                                if (ctx.previewMediaThumb) {
                                    window.BitStream.Media.updateAttachmentsList(ctx.previewMediaThumb, updated);
                                }
                                if (ctx.hAttachmentId) ctx.hAttachmentId.value = String(croppedMedia.id);
                                if (ctx.hAttachmentIds) ctx.hAttachmentIds.value = updated.map(a => a.id).join(',');
                                ctx.syncPreviewArea();
                                ctx.setStatus('Image cropped.');
                            }
                        }
                    });
                } else {
                    ctx.openModal(editType);
                }
            });
        });

        // Wire preview remove buttons
        ctx.composerRoot.querySelectorAll('.bitstream-composer-preview-remove[data-composer-remove]').forEach(btn => {
            btn.addEventListener('click', () => {
                const type = btn.dataset.composerRemove;
                if (type === 'rebit') {
                    clearRebitFields();
                    const inlineRebitMeta = ctx.form.querySelector('#bitstream-composer-rebit-inline-meta');
                    if (inlineRebitMeta) inlineRebitMeta.hidden = true;
                    const rInput = ctx.composerRoot.querySelector('#bitstream-composer-rebit-popover-input, .bitstream-rebit-popover-input');
                    if (rInput) rInput.value = '';
                    ctx.form.dataset.composerType = 'bit';
                    if (ctx.textarea) ctx.textarea.required = true;
                    ctx.setStatus('');
                }
                if (type === 'media') {
                    if (ctx.previewMediaThumb) {
                        window.BitStream.Media.updateAttachmentsList(ctx.previewMediaThumb, []);
                    } else {
                        if (ctx.hAttachmentId) ctx.hAttachmentId.value = '';
                        if (ctx.hAttachmentIds) ctx.hAttachmentIds.value = '';
                        if (ctx.previewMedia) ctx.previewMedia.hidden = true;
                    }
                }
                if (type === 'schedule') {
                    setSchedule('');
                }
                if (type === 'draft') {
                    if (ctx.hEditPostId) ctx.hEditPostId.value = '0';
                }
                if (type === 'mood') {
                    if (ctx.hMoodEmoji) ctx.hMoodEmoji.value = '';
                    if (ctx.hMoodEmotion) ctx.hMoodEmotion.value = '';
                    if (ctx.previewMood) ctx.previewMood.hidden = true;
                }
                if (type === 'quote') {
                    if (ctx.hQuotePostId) ctx.hQuotePostId.value = '0';
                    if (ctx.previewQuote) ctx.previewQuote.hidden = true;
                    if (ctx.previewQuoteCard) ctx.previewQuoteCard.innerHTML = '';
                    const hasRebit = ctx.hRebitUrl && ctx.hRebitUrl.value.trim();
                    ctx.form.dataset.composerType = hasRebit ? 'rebit' : 'bit';
                }
                ctx.syncPreviewArea();
            });
        });

        // Shared with the other composer parts.
        Object.assign(ctx, {
            startLoading,
            endLoading,
            exitEditMode,
            readComposerState,
            requestType,
            composerRequest,
            applyEditData,
            setSchedule,
            allowScheduling,
            canSaveDraft,
            discardComposer,
            loadEditPostData,
            loadQuoteData,
            clearComposer,
            closeModal,
        });
    };
})();
