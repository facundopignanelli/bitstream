(function () {
    /**
     * Popovers (link, media, schedule, mood) and the link (rebit) preview: fetching a link,
     * editing its card (title, description, image) and loading a bit for editing.
     *
     * Part of the composer (assets/js/bitstream-composer.js): run once per composer by
     * BitStream.Composer.init() with the shared context `ctx` (the composer's elements, state
     * and the functions the parts share).
     */
    window.BitStream = window.BitStream || {};
    window.BitStream.ComposerParts = window.BitStream.ComposerParts || {};
    window.BitStream.ComposerParts.link = function (ctx) {
        function loadPostIntoComposer(postId) {
            ctx.composerRoot.hidden = false;
            if (!window.bitstream_ajax) return;
            delete ctx.composerRoot.dataset.quickActionSource;

            const loading = ctx.startLoading();
            ctx.setStatus('Loading post...');

            window.BitStream.ajax('bitstream_get_post_edit_data', { nonce: ctx.submitNonce, post_id: String(postId) })
                .then(data => {
                    if (!data.success) throw new Error(data.data || 'Could not load post data.');
                    if (!ctx.endLoading(loading)) return;
                    const d = data.data || {};
                    ctx.form.dataset.editPostStatus = d.post_status || '';

                    if (ctx.hEditPostId) ctx.hEditPostId.value = String(postId);
                    ctx.applyEditData(d);

                    if (d.schedule_enabled === '1' && d.schedule_datetime) {
                        if (ctx.hScheduleEnabled) ctx.hScheduleEnabled.value = '1';
                        const localSchedule = d.schedule_datetime_utc ? ctx.utcToLocalInput(d.schedule_datetime_utc) : d.schedule_datetime;
                        ctx.setScheduleDatetime(localSchedule);
                        if (ctx.previewScheduleDate) ctx.previewScheduleDate.textContent = new Date(localSchedule).toLocaleString();
                        if (ctx.previewSchedule) ctx.previewSchedule.hidden = false;
                    } else {
                        if (ctx.hScheduleEnabled) ctx.hScheduleEnabled.value = '0';
                        ctx.setScheduleDatetime('');
                        if (ctx.previewSchedule) ctx.previewSchedule.hidden = true;
                    }

                    ctx.updateSubmitLabel();


                    ctx.syncPreviewArea();
                    ctx.setStatus('Post loaded.');
                })
                .catch(err => {
                    ctx.endLoading(loading);
                    ctx.setStatus(err.message || 'Could not load post.', true);
                });
        }
        ctx.composerRoot.bitstreamLoadPostIntoComposer = loadPostIntoComposer;

        // ── POPOVER MANAGER ──
        function closeAllPopovers() {
            ctx.exitMoodEditMode();
            ctx.composerRoot.querySelectorAll('.bitstream-composer-popover').forEach(p => p.hidden = true);
            ctx.composerRoot.querySelectorAll('[data-composer-popover-trigger]').forEach(btn => btn.classList.remove('is-active'));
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
            const popover = ctx.composerRoot.querySelector('.bitstream-composer-popover-' + popoverName);
            if (!popover) return;
            const isHidden = popover.hidden;
            closeAllPopovers();
            if (isHidden) {
                popover.hidden = false;
                if (triggerBtn) triggerBtn.classList.add('is-active');
                if (popoverName === 'rebit') {
                    const rInput = popover.querySelector('#bitstream-composer-rebit-popover-input, .bitstream-rebit-popover-input');
                    if (rInput) {
                        if (!rInput.value && ctx.hRebitUrl && ctx.hRebitUrl.value) {
                            rInput.value = ctx.hRebitUrl.value;
                        }
                        setTimeout(() => {
                            rInput.focus();
                            rInput.select();
                        }, 50);
                    }
                } else if (popoverName === 'mood') {
                    ctx.exitMoodEditMode();
                    ctx.renderMoodReactions();
                } else if (popoverName === 'schedule') {
                    // Start from the bit's current schedule (not a value left from another bit).
                    const dtInput = popover.querySelector('.bitstream-composer-schedule-datetime-input');
                    if (dtInput) {
                        const scheduled = ctx.hScheduleEnabled && ctx.hScheduleEnabled.value === '1' && ctx.hScheduleDatetime ? ctx.hScheduleDatetime.value : '';
                        dtInput.value = scheduled;
                        dtInput.min = ctx.utcToLocalInput(new Date().toISOString());
                    }
                }
                positionPopover(popover, triggerBtn);
            }
        }

        window.addEventListener('resize', () => {
            const openPopover = ctx.composerRoot.querySelector('.bitstream-composer-popover:not([hidden])');
            if (openPopover) {
                const trigger = openPopover.parentElement.querySelector('[data-composer-popover-trigger]');
                if (trigger) positionPopover(openPopover, trigger);
            }
        });

        ctx.composerRoot.querySelectorAll('[data-composer-popover-trigger]').forEach(btn => {
            btn.addEventListener('click', (e) => {
                e.preventDefault();
                e.stopPropagation();
                togglePopover(btn.dataset.composerPopoverTrigger, btn);
            });
        });

        ctx.composerRoot.querySelectorAll('[data-popover-close]').forEach(btn => {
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
        const rebitPopover = ctx.composerRoot.querySelector('.bitstream-composer-popover-rebit');
        const rebitPopoverInput = ctx.composerRoot.querySelector('#bitstream-composer-rebit-popover-input, .bitstream-rebit-popover-input');
        const rebitPopoverFetchBtn = ctx.composerRoot.querySelector('#bitstream-composer-rebit-popover-fetch');
        const rebitPopoverStatus = ctx.composerRoot.querySelector('#bitstream-composer-rebit-popover-status');

        const inlineRebitImgChange = ctx.form.querySelector('#bitstream-composer-rebit-img-change');
        const inlineRebitImgCrop = ctx.form.querySelector('#bitstream-composer-rebit-img-crop');
        const inlineRebitImgRemove = ctx.form.querySelector('#bitstream-composer-rebit-img-remove');
        const inlineRebitImgEl = ctx.form.querySelector('#bitstream-composer-rebit-img-el');
        const inlineRebitImgEmpty = ctx.form.querySelector('#bitstream-composer-rebit-img-empty');
        const inlineRebitMetaSave = ctx.form.querySelector('#bitstream-composer-rebit-meta-save');
        const inlineRebitMetaClose = ctx.form.querySelector('#bitstream-composer-rebit-meta-close');

        let rebitEditBackup = null;

        // Whether the attached link renders as an embed (the server decides: see
        // get_rebit_embed_preview_data). Embeds have no editable title/description/image.
        let rebitIsEmbeddable = false;

        ctx.updateRebitEditVisibility = function (url, isEmbeddable = null) {
            const rebitEditBtn = ctx.form.querySelector('.bitstream-composer-preview-rebit .bitstream-composer-preview-edit[data-composer-edit="rebit"]');
            // null = the server has not answered yet: hide Edit until it does.
            rebitIsEmbeddable = !!isEmbeddable;
            const embeddable = isEmbeddable === null ? true : rebitIsEmbeddable;
            if (rebitEditBtn) {
                rebitEditBtn.style.display = embeddable ? 'none' : 'inline-flex';
            }
            if (rebitIsEmbeddable && ctx.inlineRebitMeta && !ctx.inlineRebitMeta.hidden) {
                ctx.closeRebitMetaEditor(false);
            }
        };

        function setRebitStatus(msg, isError = false) {
            if (!rebitPopoverStatus) return;
            rebitPopoverStatus.hidden = !msg;
            window.BitStream.setStatus(rebitPopoverStatus, msg, isError);
        }

        ctx.updateModalImagePreview = function () {
            const imageUrl = ctx.hRebitOgImage ? (ctx.hRebitOgImage.value || '').trim() : '';
            const isRemoved = ctx.hRebitOgImageRemoved ? ctx.hRebitOgImageRemoved.value === '1' : false;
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

        ctx.openRebitMetaEditor = function () {
            if (!ctx.inlineRebitMeta) return;
            const currentUrl = ctx.hRebitUrl ? ctx.hRebitUrl.value : '';
            if (!currentUrl || rebitIsEmbeddable) {
                return;
            }
            rebitEditBackup = {
                title: ctx.hRebitOgTitle ? ctx.hRebitOgTitle.value : '',
                desc: ctx.hRebitOgDesc ? ctx.hRebitOgDesc.value : '',
                image: ctx.hRebitOgImage ? ctx.hRebitOgImage.value : '',
                imageRemoved: ctx.hRebitOgImageRemoved ? ctx.hRebitOgImageRemoved.value : '0',
                attachmentId: ctx.hRebitAttachmentId ? ctx.hRebitAttachmentId.value : ''
            };
            if (ctx.inlineRebitTitle) ctx.inlineRebitTitle.value = rebitEditBackup.title;
            if (ctx.inlineRebitDesc) ctx.inlineRebitDesc.value = rebitEditBackup.desc;
            ctx.updateModalImagePreview();

            const rebitHeader = ctx.form.querySelector('.bitstream-composer-preview-rebit .bitstream-composer-preview-header');
            if (rebitHeader) rebitHeader.hidden = true;
            if (ctx.previewRebitCard) ctx.previewRebitCard.hidden = true;
            ctx.inlineRebitMeta.hidden = false;
        };

        ctx.closeRebitMetaEditor = function (save = false, skipPreview = false) {
            if (!ctx.inlineRebitMeta) return;
            if (save) {
                if (ctx.hRebitOgTitle && ctx.inlineRebitTitle) ctx.hRebitOgTitle.value = ctx.inlineRebitTitle.value.trim();
                if (ctx.hRebitOgDesc && ctx.inlineRebitDesc) ctx.hRebitOgDesc.value = ctx.inlineRebitDesc.value.trim();
                if (!skipPreview && ctx.hRebitUrl && ctx.hRebitUrl.value) {
                    ctx.renderRebitLivePreview(ctx.hRebitUrl.value);
                }
                if (!skipPreview) {
                    ctx.setStatus('Link preview updated.');
                }
            } else if (rebitEditBackup) {
                if (ctx.hRebitOgTitle) ctx.hRebitOgTitle.value = rebitEditBackup.title;
                if (ctx.hRebitOgDesc) ctx.hRebitOgDesc.value = rebitEditBackup.desc;
                if (ctx.hRebitOgImage) ctx.hRebitOgImage.value = rebitEditBackup.image;
                if (ctx.hRebitOgImageRemoved) ctx.hRebitOgImageRemoved.value = rebitEditBackup.imageRemoved;
                if (ctx.hRebitAttachmentId) ctx.hRebitAttachmentId.value = rebitEditBackup.attachmentId;
                if (ctx.inlineRebitTitle) ctx.inlineRebitTitle.value = rebitEditBackup.title;
                if (ctx.inlineRebitDesc) ctx.inlineRebitDesc.value = rebitEditBackup.desc;
                ctx.updateModalImagePreview();
                if (!skipPreview && ctx.hRebitUrl && ctx.hRebitUrl.value) {
                    ctx.renderRebitLivePreview(ctx.hRebitUrl.value);
                }
            }
            rebitEditBackup = null;

            ctx.inlineRebitMeta.hidden = true;
            const rebitHeader = ctx.form.querySelector('.bitstream-composer-preview-rebit .bitstream-composer-preview-header');
            if (rebitHeader) rebitHeader.hidden = false;
            if (ctx.previewRebitCard) ctx.previewRebitCard.hidden = false;
        };

        if (inlineRebitMetaSave) {
            inlineRebitMetaSave.addEventListener('click', (e) => {
                e.preventDefault();
                ctx.closeRebitMetaEditor(true);
            });
        }

        if (inlineRebitMetaClose) {
            inlineRebitMetaClose.addEventListener('click', (e) => {
                e.preventDefault();
                ctx.closeRebitMetaEditor(false);
            });
        }

        ctx.renderRebitLivePreview = function (url) {
            if (!url || !window.bitstream_ajax || !bitstream_ajax.og_fetch_nonce) return;
            ctx.updateRebitEditVisibility(url);
            const fd = new FormData();
            fd.append('action', 'bitstream_render_rebit_preview');
            fd.append('nonce', bitstream_ajax.og_fetch_nonce);
            fd.append('rebit_url', url);
            fd.append('rebit_og_title', (ctx.inlineRebitTitle && ctx.inlineRebitTitle.value) || (ctx.hRebitOgTitle ? ctx.hRebitOgTitle.value : ''));
            fd.append('rebit_og_desc', (ctx.inlineRebitDesc && ctx.inlineRebitDesc.value) || (ctx.hRebitOgDesc ? ctx.hRebitOgDesc.value : ''));
            fd.append('rebit_og_image', ctx.hRebitOgImage ? ctx.hRebitOgImage.value : '');
            fd.append('rebit_og_image_removed', ctx.hRebitOgImageRemoved ? ctx.hRebitOgImageRemoved.value : '0');
            fd.append('rebit_attachment_id', ctx.hRebitAttachmentId ? ctx.hRebitAttachmentId.value : '');

            window.BitStream.ajax(null, fd)
                .then(data => {
                    if (data.success && data.data && ctx.previewRebitCard) {
                        ctx.previewRebitCard.innerHTML = data.data.rendered_html || '';
                        ctx.updateRebitEditVisibility(url, data.data.is_embeddable);
                        if (ctx.previewRebit) ctx.previewRebit.hidden = false;
                        ctx.syncPreviewArea();
                        const isImageRemoved = ctx.hRebitOgImageRemoved && ctx.hRebitOgImageRemoved.value === '1';
                        if (data.data.og && ctx.hRebitOgImage && !ctx.hRebitOgImage.value && !isImageRemoved) {
                            ctx.hRebitOgImage.value = data.data.og.image || '';
                        }
                        ctx.updateModalImagePreview();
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

            // Attach the link (with or without the server's preview data) and close the popover.
            const attach = (editable, message) => {
                if (ctx.hRebitUrl) ctx.hRebitUrl.value = url;
                const hasQuote = ctx.hQuotePostId && parseInt(ctx.hQuotePostId.value || '0', 10) > 0;
                ctx.form.dataset.composerType = hasQuote ? 'bit' : 'rebit';
                if (ctx.textarea) ctx.textarea.required = false;
                ctx.renderRebitLivePreview(url);
                ctx.updateRebitEditVisibility(url, editable);
                if (ctx.previewRebit) ctx.previewRebit.hidden = false;
                ctx.syncPreviewArea();
                closeAllPopovers();
                if (rebitPopoverInput) rebitPopoverInput.value = '';
                setRebitStatus('');
                ctx.setStatus(message);
            };

            window.BitStream.ajax('bitstream_fetch_og_data', { nonce: bitstream_ajax.og_fetch_nonce, url: url, post_id: '0' })
                .then(data => {
                    if (!data.success) throw new Error(data.data || 'Fetch failed.');
                    const meta = data.data || {};
                    if (ctx.hRebitOgTitle) ctx.hRebitOgTitle.value = meta.title || '';
                    if (ctx.hRebitOgDesc) ctx.hRebitOgDesc.value = meta.description || '';
                    if (ctx.hRebitOgImage) ctx.hRebitOgImage.value = meta.image || '';
                    if (ctx.hRebitOgImageRemoved) ctx.hRebitOgImageRemoved.value = '0';
                    if (ctx.inlineRebitTitle) ctx.inlineRebitTitle.value = meta.title || '';
                    if (ctx.inlineRebitDesc) ctx.inlineRebitDesc.value = meta.description || '';
                    attach(meta.is_embeddable, 'Rebit attached.');
                })
                // No answer from the server: treat it as a plain link card, which can be edited.
                .catch(() => attach(false, 'Link attached.'))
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
                    if (ctx.hRebitAttachmentId) ctx.hRebitAttachmentId.value = attachment.id;
                    if (ctx.hRebitOgImage) ctx.hRebitOgImage.value = attachment.url;
                    if (ctx.hRebitOgImageRemoved) ctx.hRebitOgImageRemoved.value = '0';
                    ctx.updateModalImagePreview();
                });
                inlineRebitMediaFrame.open();
            });
        }

        if (inlineRebitImgCrop) {
            inlineRebitImgCrop.addEventListener('click', (e) => {
                e.preventDefault();
                const attachmentId = ctx.hRebitAttachmentId ? parseInt(ctx.hRebitAttachmentId.value || '0', 10) : 0;
                const imageUrl = ctx.hRebitOgImage ? (ctx.hRebitOgImage.value || '').trim() : '';

                if (!imageUrl) {
                    ctx.setStatus('No image to crop.', true);
                    return;
                }

                const openCropperForRebit = (targetAttachmentId, targetUrl) => {
                    window.BitStream.Cropper.open('', '', {
                        attachmentId: targetAttachmentId,
                        url: targetUrl,
                        onComplete: (croppedMedia, croppedUrl) => {
                            if (croppedMedia && croppedMedia.id) {
                                if (ctx.hRebitAttachmentId) ctx.hRebitAttachmentId.value = croppedMedia.id;
                            }
                            if (ctx.hRebitOgImage) {
                                ctx.hRebitOgImage.value = croppedUrl || (croppedMedia && croppedMedia.url) || '';
                            }
                            if (ctx.hRebitOgImageRemoved) {
                                ctx.hRebitOgImageRemoved.value = '0';
                            }
                            ctx.updateModalImagePreview();
                            ctx.setStatus('Image cropped.');
                        }
                    });
                };

                if (attachmentId > 0) {
                    openCropperForRebit(attachmentId, imageUrl);
                } else {
                    if (!window.bitstream_ajax || !bitstream_ajax.ajax_url || !bitstream_ajax.media_upload_nonce) {
                        ctx.setStatus('Image cropper is unavailable.', true);
                        return;
                    }

                    inlineRebitImgCrop.disabled = true;
                    ctx.setStatus('Preparing image for crop...');


                    window.BitStream.ajax('bitstream_prepare_rebit_image_for_crop', { nonce: bitstream_ajax.media_upload_nonce, image_url: imageUrl })
                        .then(data => {
                            if (!data.success) {
                                throw new Error(data.data || 'Could not prepare image for crop.');
                            }
                            const prepared = data.data || {};
                            if (ctx.hRebitAttachmentId) ctx.hRebitAttachmentId.value = prepared.id || '';
                            if (ctx.hRebitOgImage) ctx.hRebitOgImage.value = prepared.url || imageUrl;
                            if (ctx.hRebitOgImageRemoved) ctx.hRebitOgImageRemoved.value = '0';
                            ctx.updateModalImagePreview();
                            openCropperForRebit(prepared.id || 0, prepared.url || imageUrl);
                        })
                        .catch(err => {
                            ctx.setStatus(err.message || 'Could not prepare image for crop.', true);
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
                if (ctx.hRebitAttachmentId) ctx.hRebitAttachmentId.value = '';
                if (ctx.hRebitOgImage) ctx.hRebitOgImage.value = '';
                if (ctx.hRebitOgImageRemoved) ctx.hRebitOgImageRemoved.value = '1';
                ctx.updateModalImagePreview();
            });
        }

        // ── MEDIA POPOVER & UPLOAD ──
        const mediaFileInput = ctx.form.querySelector('#bitstream-composer-file-input');
        const popoverMediaUploadBtn = ctx.form.querySelector('#bitstream-popover-media-upload');
        const popoverMediaLibraryBtn = ctx.form.querySelector('#bitstream-popover-media-library');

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
                    ctx.handlePastedMedia(mediaFileInput.files);
                }
                mediaFileInput.value = '';
            });
        }

        if (popoverMediaLibraryBtn) {
            popoverMediaLibraryBtn.addEventListener('click', (e) => {
                e.preventDefault();
                closeAllPopovers();
                window.BitStream.Media.openMediaLibrary('bitstream-composer-attachment-id', ctx.previewMediaThumb, {
                    onSelect: () => {
                        if (ctx.previewMedia) ctx.previewMedia.hidden = false;
                        ctx.syncPreviewArea();
                        ctx.setStatus('Media attached.');
                    }
                });
            });
        }

        // ── DRAG & DROP ON COMPOSER ──

        // Shared with the other composer parts.
        Object.assign(ctx, {
            loadPostIntoComposer,
            closeAllPopovers,
            togglePopover,
            fetchAndAttachRebit,
        });
    };
})();
