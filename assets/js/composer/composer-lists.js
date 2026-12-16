(function () {
    /**
     * The Drafts and Scheduled lists (open, delete, local times) and the schedule popover.
     *
     * Part of the composer (assets/js/bitstream-composer.js): run once per composer by
     * BitStream.Composer.init() with the shared context `ctx` (the composer's elements, state
     * and the functions the parts share).
     */
    window.BitStream = window.BitStream || {};
    window.BitStream.ComposerParts = window.BitStream.ComposerParts || {};
    window.BitStream.ComposerParts.lists = function (ctx) {
        function bindPostListModal(modalName, prefix, filterClass, listClass, noun, emptyText) {
            const modal = ctx.composerRoot.querySelector('.bitstream-composer-modal-' + modalName);
            if (!modal) return;
            window.BitStream.Timeline.parseEmojis(modal);
            // Times in the writer's own timezone, as the schedule picker shows them.
            modal.querySelectorAll('time.bitstream-local-time[datetime]').forEach(el => {
                const local = ctx.utcToLocalInput(el.getAttribute('datetime'));
                if (local) el.textContent = local.replace('T', ' ');
            });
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
                        ctx.loadPostIntoComposer(loadBtn.dataset.postId);
                        ctx.closeModal(modalName, true);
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
                            window.BitStream.UI.updateQuickActionCounter(modalName);
                            ctx.setStatus(noun.charAt(0).toUpperCase() + noun.slice(1) + ' deleted.');
                        })
                        .catch(err => { ctx.setStatus(err.message || 'Delete failed.', true); deleteBtn.disabled = false; });
                });
            });
        }
        bindPostListModal('drafts', 'bitstream-composer-draft', 'bitstream-composer-drafts-filter-btn', 'bitstream-composer-drafts-list', 'draft', 'No drafts yet.');
        bindPostListModal('scheduled-list', 'bitstream-composer-scheduled', 'bitstream-composer-scheduled-filter-btn', 'bitstream-composer-scheduled-list', 'scheduled post', 'No scheduled Bits or Rebits yet.');

        // ── SAVE CURRENT BIT TO DRAFTS ACTION BUTTON ──
        if (ctx.composerSaveDraftActionBtn) {
            ctx.composerSaveDraftActionBtn.addEventListener('click', (e) => {
                e.preventDefault();
                if (!window.bitstream_ajax || !ctx.submitNonce) { ctx.setStatus('Cannot save draft.', true); return; }

                if (ctx.inlineRebitMeta && !ctx.inlineRebitMeta.hidden && typeof ctx.closeRebitMetaEditor === 'function') {
                    ctx.closeRebitMetaEditor(true, true);
                }

                const state = ctx.readComposerState();
                if (!state.content && !state.hasRebit && !state.hasMedia && !state.hasMood && !state.hasQuote) { ctx.setStatus('Nothing to save.', true); return; }

                window.BitStream.setBusy(ctx.composerSaveDraftActionBtn, true);
                ctx.setStatus('Saving draft...');

                const fd = ctx.composerRequest(state, ctx.requestType(state));
                fd.append('save_as_draft', '1');

                window.BitStream.ajax(null, fd)
                    .then(data => {
                        if (!data.success) throw new Error(data.data || 'Save failed.');
                        ctx.setStatus(data.data?.message || 'Saved as draft.');

                        ctx.composerFormIsDirty = false;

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
                        ctx.setStatus(err.message || 'Save failed.', true);
                        window.BitStream.setBusy(ctx.composerSaveDraftActionBtn, false);
                    });
            });
        }

        // ── SCHEDULE POPOVER ──
        const schedulePopover = ctx.composerRoot.querySelector('.bitstream-composer-popover-schedule');
        if (schedulePopover) {
            const schedDatetime = schedulePopover.querySelector('.bitstream-composer-schedule-datetime-input');
            const schedSetBtn = schedulePopover.querySelector('#bitstream-popover-schedule-set');
            const schedClearBtn = schedulePopover.querySelector('#bitstream-popover-schedule-clear');

            if (schedSetBtn) {
                schedSetBtn.addEventListener('click', (e) => {
                    e.preventDefault();
                    const dt = schedDatetime ? schedDatetime.value : '';
                    if (!dt) {
                        ctx.setStatus('Pick a date and time.', true);
                        return;
                    }
                    if (ctx.hScheduleEnabled) ctx.hScheduleEnabled.value = '1';
                    ctx.setScheduleDatetime(dt);
                    if (ctx.previewScheduleDate) ctx.previewScheduleDate.textContent = new Date(dt).toLocaleString();
                    if (ctx.previewSchedule) ctx.previewSchedule.hidden = false;
                    ctx.syncPreviewArea();
                    ctx.closeAllPopovers();
                    ctx.setStatus('Schedule set.');
                });
            }

            if (schedClearBtn) {
                schedClearBtn.addEventListener('click', (e) => {
                    e.preventDefault();
                    if (ctx.hScheduleEnabled) ctx.hScheduleEnabled.value = '0';
                    ctx.setScheduleDatetime('');
                    if (schedDatetime) schedDatetime.value = '';
                    if (ctx.previewSchedule) ctx.previewSchedule.hidden = true;
                    ctx.syncPreviewArea();
                    ctx.closeAllPopovers();
                    ctx.setStatus('Schedule cleared.');
                });
            }
        }
    };
})();
