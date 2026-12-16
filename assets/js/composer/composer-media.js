(function () {
    /**
     * Media in the composer: drag and drop, pasting images, and uploading through BitStream.Media.
     *
     * Part of the composer (assets/js/bitstream-composer.js): run once per composer by
     * BitStream.Composer.init() with the shared context `ctx` (the composer's elements, state
     * and the functions the parts share).
     */
    window.BitStream = window.BitStream || {};
    window.BitStream.ComposerParts = window.BitStream.ComposerParts || {};
    window.BitStream.ComposerParts.media = function (ctx) {
        let dragCounter = 0;
        ctx.form.classList.remove('bitstream-composer-dragover');

        function isFileDrag(e) {
            if (!e.dataTransfer || !e.dataTransfer.types) return false;
            const types = Array.from(e.dataTransfer.types);
            return types.includes('Files') || types.includes('public.file-url');
        }

        ctx.form.addEventListener('dragenter', (e) => {
            if (!isFileDrag(e)) return;
            e.preventDefault();
            e.stopPropagation();
            dragCounter++;
            ctx.form.classList.add('bitstream-composer-dragover');
        });

        ctx.form.addEventListener('dragover', (e) => {
            if (!isFileDrag(e)) return;
            e.preventDefault();
            e.stopPropagation();
            e.dataTransfer.dropEffect = 'copy';
            if (!ctx.form.classList.contains('bitstream-composer-dragover')) {
                ctx.form.classList.add('bitstream-composer-dragover');
            }
        });

        ctx.form.addEventListener('dragleave', (e) => {
            e.preventDefault();
            e.stopPropagation();
            if (e.relatedTarget && ctx.form.contains(e.relatedTarget)) {
                return;
            }
            dragCounter--;
            if (dragCounter <= 0 || !e.relatedTarget || !ctx.form.contains(e.relatedTarget)) {
                dragCounter = 0;
                ctx.form.classList.remove('bitstream-composer-dragover');
            }
        });

        function onFilesDropped(e) {
            e.preventDefault();
            e.stopPropagation();
            dragCounter = 0;
            ctx.form.classList.remove('bitstream-composer-dragover');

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

        ctx.form.addEventListener('drop', onFilesDropped);

        window.addEventListener('dragend', () => {
            dragCounter = 0;
            ctx.form.classList.remove('bitstream-composer-dragover');
        });

        document.addEventListener('dragleave', (e) => {
            if (!e.relatedTarget && (e.clientX <= 0 || e.clientY <= 0 || e.clientX >= window.innerWidth || e.clientY >= window.innerHeight)) {
                dragCounter = 0;
                ctx.form.classList.remove('bitstream-composer-dragover');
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
                    ctx.setStatus('Preparing media uploader...');
                    setTimeout(() => uploadComposerMedia(files, retries - 1), 200);
                    return;
                }
                ctx.setStatus('Media uploader is unavailable.', true);
                return;
            }

            ctx.setStatus('Uploading media...');

            uploadFn(files, 'bitstream-composer-attachment-id', ctx.previewMediaThumb || 'bitstream-composer-preview-media-thumb', {
                setStatus: (msg, isError) => ctx.setStatus(msg, isError)
            }).then((resultAttachments) => {
                const previewEl = ctx.previewMediaThumb || document.getElementById('bitstream-composer-preview-media-thumb') || ctx.form.querySelector('.bitstream-composer-preview-media-thumb');
                const attachments = (Array.isArray(resultAttachments) && resultAttachments.length > 0)
                    ? resultAttachments
                    : (previewEl ? window.BitStream.Media.getExistingAttachments(previewEl) : []);

                if (attachments.length > 0) {
                    const attachId = attachments[0].id;
                    const attachIds = attachments.map(item => item.id).join(',');
                    if (ctx.hAttachmentId) ctx.hAttachmentId.value = String(attachId);
                    if (ctx.hAttachmentIds) ctx.hAttachmentIds.value = attachIds;
                    if (ctx.previewMedia) ctx.previewMedia.hidden = false;
                    ctx.syncPreviewArea();
                    ctx.setStatus('Media attached.');
                }
            }).catch(err => {
                console.error('BitStream: Media upload failed:', err);
                ctx.setStatus(err.message || 'Media upload failed.', true);
            });
        }
        const handlePastedMedia = uploadComposerMedia;

        ctx.composerRoot.addEventListener('bitstream:paste-media', (e) => {
            const files = e.detail && e.detail.files;
            if (files && files.length > 0) {
                handlePastedMedia(files);
            }
        });

        ctx.composerRoot.addEventListener('paste', (e) => {
            if (e.defaultPrevented) return;
            const clipboardData = e.clipboardData || window.clipboardData;
            if (!clipboardData) return;

            const mediaFiles = window.BitStream.Editor.getClipboardMedia(clipboardData);

            if (mediaFiles.length > 0) {
                e.preventDefault();
                handlePastedMedia(mediaFiles);
            }
        });

        // ── DRAFTS AND SCHEDULED LISTS (same markup: BitStream_Shortcodes::render_post_list_modal) ──

        // Shared with the other composer parts.
        Object.assign(ctx, {
            uploadComposerMedia,
            handlePastedMedia,
        });
    };
})();
