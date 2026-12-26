(function () {
    /**
     * The mood popover: preset and custom moods, the mood creator, edit mode (reorder, delete
     * with Undo) and saving custom moods.
     *
     * Part of the composer (assets/js/bitstream-composer.js): run once per composer by
     * BitStream.Composer.init() with the shared context `ctx` (the composer's elements, state
     * and the functions the parts share).
     */
    window.BitStream = window.BitStream || {};
    window.BitStream.ComposerParts = window.BitStream.ComposerParts || {};
    window.BitStream.ComposerParts.moods = function (ctx) {
        const moodEmojiPicker = ctx.makeEmojiPicker();
        const textEmojiPicker = ctx.makeEmojiPicker();

        // Preset moods come from PHP (BitStream_Moods::PRESET_MOODS).
        const PRELOADED_MOODS = (window.bitstream_ajax && Array.isArray(bitstream_ajax.preset_moods)) ? bitstream_ajax.preset_moods : [];

        function getAllMoods() {
            const userCustomMoods = Array.isArray(ctx.customMoods) ? ctx.customMoods : (typeof ctx.customMoods === 'object' && ctx.customMoods ? Object.values(ctx.customMoods) : []);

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
            if (ctx.hMoodEmoji) ctx.hMoodEmoji.value = emoji;
            if (ctx.hMoodEmotion) ctx.hMoodEmotion.value = emotion;
            ctx.setPreviewMoodDisplay(emoji, emotion);
            ctx.syncPreviewArea();
            if (emotion && ctx.previewMood && ctx.previewCarousel && window.BitStream.isMobileLayout()) {
                requestAnimationFrame(() => {
                    ctx.previewCarousel.scrollTo({ left: ctx.previewMood.offsetLeft, behavior: 'smooth' });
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
            if (ctx.moodModal) {
                const reactionsList = ctx.moodModal.querySelector('#bitstream-mood-reactions-list');
                const editBtn = ctx.moodModal.querySelector('#bitstream-mood-edit-trigger');
                const editHint = ctx.moodModal.querySelector('#bitstream-mood-edit-hint');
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

        // renamed: { from, to } — the server also updates the author's earlier bits that used it.
        function saveMoodsToServer(moodsArray, renamed) {
            if (!window.bitstream_ajax || !bitstream_ajax.ajax_url || !ctx.submitNonce) return;
            const moodValue = (mood) => mood.emoji + '|' + mood.emotion;
            const fields = new FormData();
            fields.append('nonce', ctx.submitNonce);
            fields.append('mood_count', moodsArray.length);
            if (renamed) {
                fields.append('old_mood', moodValue(renamed.from));
                fields.append('new_mood', moodValue(renamed.to));
            }
            moodsArray.forEach(mood => fields.append('moods[]', moodValue(mood)));
            window.BitStream.ajax('bitstream_save_custom_moods', fields).catch(err => console.error('BitStream: Error saving moods:', err));
        }

        function renderMoodReactions() {
            if (!ctx.moodModal) return;
            const reactionsBar = ctx.moodModal.querySelector('.bitstream-mood-reactions-bar');
            const reactionsList = ctx.moodModal.querySelector('#bitstream-mood-reactions-list');
            const creator = ctx.moodModal.querySelector('#bitstream-mood-creator');
            const editBtn = ctx.moodModal.querySelector('#bitstream-mood-edit-trigger');
            const editHint = ctx.moodModal.querySelector('#bitstream-mood-edit-hint');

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

            const currentEmoji   = ctx.hMoodEmoji?.value || '';
            const currentEmotion = ctx.hMoodEmotion?.value || '';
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

                btn.innerHTML = `<span class="bitstream-mood-reaction-emoji">${window.BitStream.escapeHtml(mood.emoji)}</span>`;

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
                        ctx.closeAllPopovers();
                    }
                });

                reactionsList.appendChild(btn);
            });

            window.BitStream.parseEmojis(reactionsList);
        }

        function reorderMoods(fromIdx, toIdx) {
            const all = getAllMoodsLive();
            if (fromIdx < 0 || toIdx < 0 || fromIdx >= all.length || toIdx >= all.length) return;
            const moved = all.splice(fromIdx, 1)[0];
            all.splice(toIdx, 0, moved);

            // Split back: customMoods now carries everything
            // Preloaded defaults need to be identified so they can stay in customMoods
            // The simplest model: treat all moods as customMoods after first reorder
            ctx.customMoods = all;
            saveMoodsToServer(ctx.customMoods);
            renderMoodReactions();
        }

        function deleteMood(idx, mood) {
            commitPendingMoodDelete();
            const all = getAllMoodsLive();
            const snapshot = all.slice();
            all.splice(idx, 1);
            ctx.customMoods = all;

            // Clear selection if deleted mood was selected
            if (ctx.hMoodEmoji && ctx.hMoodEmotion && ctx.hMoodEmoji.value === mood.emoji && ctx.hMoodEmotion.value === mood.emotion) {
                applyMoodSelection('', '');
            }

            renderMoodReactions();
            pendingMoodDelete = window.BitStream.undoable(`"${mood.emotion}" removed`, () => {
                pendingMoodDelete = null;
                saveMoodsToServer(ctx.customMoods);
            }, () => {
                pendingMoodDelete = null;
                ctx.customMoods = snapshot;
                renderMoodReactions();
            });
        }

        // Inline Mood Creator Controls
        const addMoodTrigger = ctx.moodModal ? ctx.moodModal.querySelector('#bitstream-mood-add-trigger') : null;
        const editMoodTrigger = ctx.moodModal ? ctx.moodModal.querySelector('#bitstream-mood-edit-trigger') : null;
        const moodCreator = ctx.moodModal ? ctx.moodModal.querySelector('#bitstream-mood-creator') : null;
        const moodReactionsBar = ctx.moodModal ? ctx.moodModal.querySelector('.bitstream-mood-reactions-bar') : null;
        const creatorEmojiTrigger = ctx.moodModal ? ctx.moodModal.querySelector('#bitstream-mood-creator-emoji-trigger') : null;
        window.BitStream.parseEmojis(creatorEmojiTrigger);
        const creatorEmojiInput = ctx.moodModal ? ctx.moodModal.querySelector('#bitstream-mood-custom-emoji') : null;
        const creatorEmotionInput = ctx.moodModal ? ctx.moodModal.querySelector('#bitstream-mood-custom-emotion') : null;
        const creatorConfirmBtn = ctx.moodModal ? ctx.moodModal.querySelector('#bitstream-mood-creator-confirm') : null;
        const creatorBackBtn = ctx.moodModal ? ctx.moodModal.querySelector('#bitstream-mood-creator-back') : null;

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
                creatorEmojiTrigger.innerHTML = `<span class="bs-creator-emoji-val">${window.BitStream.escapeHtml(mood.emoji)}</span>`;
                window.BitStream.parseEmojis(creatorEmojiTrigger);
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
                        window.BitStream.parseEmojis(creatorEmojiTrigger);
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
                    creatorEmojiTrigger.innerHTML = `<span class="bs-creator-emoji-val">${window.BitStream.escapeHtml(emoji)}</span>`;
                    window.BitStream.parseEmojis(creatorEmojiTrigger);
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

            if (!Array.isArray(ctx.customMoods)) ctx.customMoods = [];

            if (moodEditingIndex !== null) {
                // Editing an existing mood in-place
                const all = getAllMoodsLive();
                let renamed = null;
                if (moodEditingIndex >= 0 && moodEditingIndex < all.length) {
                    const oldMood = all[moodEditingIndex];
                    // Update customMoods (which now holds all moods after any prior reorder/delete)
                    ctx.customMoods = all;
                    ctx.customMoods[moodEditingIndex] = { emoji, emotion };
                    if (oldMood.emoji !== emoji || oldMood.emotion !== emotion) {
                        renamed = { from: oldMood, to: { emoji, emotion } };
                    }

                    // Update selection if this mood was selected
                    if (ctx.hMoodEmoji && ctx.hMoodEmotion && ctx.hMoodEmoji.value === oldMood.emoji && ctx.hMoodEmotion.value === oldMood.emotion) {
                        applyMoodSelection(emoji, emotion);
                    }
                }
                moodEditingIndex = null;
                saveMoodsToServer(ctx.customMoods, renamed);
                // Return to reaction bar, stay in edit mode
                showMoodView('reactions');
                renderMoodReactions();
            } else {
                // Adding a new mood
                const exists = ctx.customMoods.some(m => m.emotion.toLowerCase() === emotion.toLowerCase() && m.emoji === emoji);
                if (!exists) {
                    ctx.customMoods.push({ emoji, emotion });
                    saveMoodsToServer(ctx.customMoods);
                }
                applyMoodSelection(emoji, emotion);
                renderMoodReactions();
                ctx.closeAllPopovers();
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
                window.BitStream.Editor.insertAtCaret(inputEl, emoji);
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

        if (ctx.previewMood) {
            const removeBtn = ctx.previewMood.querySelector('.bitstream-composer-preview-remove');

            if (removeBtn) {
                removeBtn.addEventListener('click', (e) => {
                    e.preventDefault();
                    if (ctx.hMoodEmoji) ctx.hMoodEmoji.value = '';
                    if (ctx.hMoodEmotion) ctx.hMoodEmotion.value = '';
                    ctx.setPreviewMoodDisplay('', '');
                    ctx.syncPreviewArea();
                });
            }
        }

        // Shared with the other composer parts.
        Object.assign(ctx, {
            exitMoodEditMode,
            renderMoodReactions,
        });
    };
})();
