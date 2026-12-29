(function () {
    /**
     * Saving: the submit and Save Draft buttons, the leave-page auto-save, the initial previews,
     * and keeping the mobile composer above the on-screen keyboard.
     *
     * Part of the composer (assets/js/bitstream-composer.js): run once per composer by
     * BitStream.Composer.init() with the shared context `ctx` (the composer's elements, state
     * and the functions the parts share).
     */
    window.BitStream = window.BitStream || {};
    window.BitStream.ComposerParts = window.BitStream.ComposerParts || {};
    window.BitStream.ComposerParts.submit = function (ctx) {
        ctx.composerFormIsDirty = false;
        if (ctx.textarea) {
            ctx.textarea.addEventListener('input', () => { ctx.composerFormIsDirty = true; });
        }
        window.addEventListener('beforeunload', (event) => {
            if (!ctx.composerFormIsDirty) return;
            if (!window.bitstream_ajax || !bitstream_ajax.ajax_url || !ctx.submitNonce) return;

            // Editing a published or scheduled bit: never auto-save over it (that would
            // unpublish it); ask the browser to confirm leaving instead.
            const editingId = ctx.hEditPostId ? parseInt(ctx.hEditPostId.value || '0', 10) : 0;
            if (editingId > 0 && ctx.form.dataset.editPostStatus !== 'draft') {
                event.preventDefault();
                event.returnValue = '';
                return;
            }

            if (ctx.inlineRebitMeta && !ctx.inlineRebitMeta.hidden && typeof ctx.closeRebitMetaEditor === 'function') {
                ctx.closeRebitMetaEditor(true, true);
            }

            const state = ctx.readComposerState();
            if (!state.content && !state.hasRebit && !state.hasMedia && !state.hasMood && !state.hasQuote) return;

            const fd = ctx.composerRequest(state, ctx.requestType(state));
            fd.append('save_as_draft', '1');
            fd.append('is_auto_draft', '1');

            navigator.sendBeacon(bitstream_ajax.ajax_url, window.BitStream.freshenNonces(fd));
            ctx.composerFormIsDirty = false;
        });

        const initialRebitUrl = ctx.hRebitUrl ? ctx.hRebitUrl.value.trim() : '';
        if (initialRebitUrl) {
            if (ctx.previewRebitCard) {
                ctx.previewRebitCard.replaceChildren(ctx.bsRebitUrlNote(initialRebitUrl));
            }
            if (ctx.previewRebit) ctx.previewRebit.hidden = false;
            ctx.form.dataset.composerType = 'rebit';
            if (ctx.textarea) ctx.textarea.required = false;
            ctx.syncPreviewArea();
        }

        const initialAttachmentId = ctx.hAttachmentId ? ctx.hAttachmentId.value.trim() : '';
        if (initialAttachmentId && initialAttachmentId !== '0') {
            if (ctx.previewMediaThumb) {
                ctx.previewMediaThumb.innerHTML = '<span>Loading preview...</span>';
            }
            if (ctx.previewMedia) ctx.previewMedia.hidden = false;
            ctx.syncPreviewArea();
        }

        const initialEditPostId = ctx.hEditPostId ? parseInt(ctx.hEditPostId.value || '0', 10) : 0;
        if (initialEditPostId > 0) {
            ctx.loadPostIntoComposer(initialEditPostId);
        }

        // ── FORM SUBMIT ──
        ctx.form.addEventListener('submit', (e) => {
            e.preventDefault();
            if (ctx.loading) return;
            if (!window.bitstream_ajax || !ctx.submitNonce) { ctx.setStatus('Submit unavailable.', true); return; }

            if (ctx.inlineRebitMeta && !ctx.inlineRebitMeta.hidden && typeof ctx.closeRebitMetaEditor === 'function') {
                ctx.closeRebitMetaEditor(true, true);
            }

            const state = ctx.readComposerState();
            const { content, hasMedia, hasRebit, hasMood, hasQuote } = state;
            const isUpdate = (ctx.hEditPostId && parseInt(ctx.hEditPostId.value || '0', 10) > 0);

            // A bare URL as the whole text is posted as a rebit of that URL.
            let effectiveType = ctx.requestType(state);
            if (!hasMedia && !hasRebit && !hasQuote && content) {
                try {
                    const u = new URL(content);
                    if (u.protocol === 'http:' || u.protocol === 'https:') effectiveType = 'rebit';
                } catch { }
            }

            if (effectiveType === 'bit' && !content && !hasMedia && !hasMood && !hasQuote && !hasRebit) {
                ctx.setStatus('Write something or attach media.', true);
                return;
            }
            if (effectiveType === 'rebit' && !hasRebit && !content) {
                ctx.setStatus('Enter a link or URL.', true);
                return;
            }

            let statusMsg = 'Posting...';
            if (isUpdate) {
                statusMsg = effectiveType === 'rebit' ? 'Updating Rebit...' : 'Updating Bit...';
            } else if (effectiveType === 'rebit') {
                statusMsg = 'Posting ReBit...';
            }
            ctx.setStatus(statusMsg);
            if (ctx.submitBtn) ctx.submitBtn.disabled = true;

            const fd = ctx.composerRequest(state, effectiveType);
            if (!hasRebit && effectiveType === 'rebit' && content) {
                fd.set('rebit_url', content);
                fd.delete('bit_content');
            }

            window.BitStream.ajax(null, fd)
                .then(data => {
                    if (!data.success) throw new Error(data.data || 'Post failed.');

                    const responseData = data.data || {};
                    ctx.setStatus(responseData.message || 'Posted!');

                    ctx.composerFormIsDirty = false;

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
                    ctx.setStatus(err.message || 'Network error.', true);
                    if (ctx.submitBtn) ctx.submitBtn.disabled = false;
                });
        });

        window.BitStream.Composer.closeModal = ctx.closeModal;
        window.BitStream.Composer.openModal = ctx.openModal;
        window.BitStream.Composer.clear = ctx.clearComposer;
        // Ask before throwing away what is in the composer; onDiscard runs when confirmed.
        window.BitStream.Composer.confirmDiscard = function (onDiscard) {
            const canSaveDraft = ctx.canSaveDraft();
            window.BitStream.Timeline.showDiscardConfirmation(
                canSaveDraft ? 'Are you sure you want to discard your draft?' : 'Are you sure you want to discard your changes?',
                onDiscard,
                canSaveDraft && ctx.composerSaveDraftActionBtn ? () => ctx.composerSaveDraftActionBtn.click() : null
            );
        };
        window.BitStream.Composer.discard = ctx.discardComposer;
        window.BitStream.Composer.openEdit = function (postId, postType) {
            ctx.loadEditPostData(postId, postType);
        };
        window.BitStream.Composer.openQuote = function (postId) {
            ctx.loadQuoteData(postId);
        };
        window.BitStream.Composer.cancelEdit = function () {
            ctx.exitEditMode();
        };

        // Mobile visual viewport and keyboard handling
        function syncVisualViewport() {
            const isMobile = window.BitStream.isMobileLayout();
            const isOpen = !ctx.composerRoot.hidden;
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
                window.scrollTo({ top: 0, behavior: 'instant' });
            }
        }

        // The composer screen keeps the page at the top while it is open (syncVisualViewport()); closing
        // it brings the reader back to where they were in the feed.
        let feedScrollY = null;

        function onComposerVisibilityChange() {
            const isMobile = window.BitStream.isMobileLayout();
            const isOpen = !ctx.composerRoot.hidden;
            if (isOpen && isMobile && feedScrollY === null) {
                feedScrollY = window.scrollY;
            }
            // syncBottomNav() sets body.bitstream-composer-open (used by the mobile CSS only).
            if (typeof window.BitStream.Timeline?.syncBottomNav === 'function') {
                window.BitStream.Timeline?.syncBottomNav();
            }
            if (isOpen && isMobile) {
                const modalBody = ctx.composerRoot.querySelector('.bitstream-composer-modal-body');
                if (modalBody) modalBody.scrollTop = 0;
                syncVisualViewport();
            } else {
                document.documentElement.style.removeProperty('--bs-viewport-height');
                document.documentElement.style.removeProperty('--bs-viewport-top');
            }
            if (!isOpen && feedScrollY !== null) {
                // 'instant': a theme with smooth scrolling would animate the way back.
                window.scrollTo({ top: feedScrollY, behavior: 'instant' });
                feedScrollY = null;
            }
        }

        if (window.visualViewport) {
            window.visualViewport.addEventListener('resize', syncVisualViewport);
            window.visualViewport.addEventListener('scroll', syncVisualViewport);
        }
        window.addEventListener('resize', syncVisualViewport);

        if (ctx.textarea) {
            ctx.textarea.addEventListener('focus', () => {
                const isMobile = window.BitStream.isMobileLayout();
                if (isMobile) {
                    const modalBody = ctx.composerRoot.querySelector('.bitstream-composer-modal-body');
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
            composerObserver.observe(ctx.composerRoot, { attributes: true, attributeFilter: ['hidden'] });
        }
    };
})();
