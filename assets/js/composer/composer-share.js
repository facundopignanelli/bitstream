(function () {
    /**
     * Opening the composer from the URL: Web Share Target payloads (text, links, files kept by
     * the service worker), shortcuts, ?quote_post_id= / ?edit_post_id= and share errors.
     *
     * Part of the composer (assets/js/bitstream-composer.js): run once per composer by
     * BitStream.Composer.init() with the shared context `ctx` (the composer's elements, state
     * and the functions the parts share).
     */
    window.BitStream = window.BitStream || {};
    window.BitStream.ComposerParts = window.BitStream.ComposerParts || {};
    window.BitStream.ComposerParts.share = function (ctx) {
        const urlParams = new URLSearchParams(window.location.search);
        if (urlParams.has('show_drafts') || urlParams.get('composer_tab') === 'drafts') {
            ctx.openModal('drafts');
        }
        if (urlParams.has('show_scheduled') || urlParams.get('composer_tab') === 'scheduled') {
            ctx.openModal('scheduled-list');
        }
        if (urlParams.has('show_settings') || urlParams.get('composer_tab') === 'settings') {
            ctx.openModal('settings');
        }
        // Shared content: the server has already read the share (URL parameters or a
        // shared_key hand-off) into the link field and the text box
        // (BitStream_Shortcodes::render_composer_form), so only react to it here.
        const sharedUrlParam = ctx.hRebitUrl ? ctx.hRebitUrl.value.trim() : '';
        const isShareRequest = ['shared_url', 'url', 'shared_text', 'text', 'shared_title', 'title', 'shared_key', 'media_ids'].some(name => urlParams.has(name));
        const sharedTextParam = isShareRequest && ctx.textarea && window.BitStream.Editor ? window.BitStream.Editor.getEditorValue(ctx.textarea).trim() : '';
        // Re-apply the prefilled text through the editor so hashtags are highlighted and the
        // hidden field is in sync.
        const applySharedText = () => {
            if (!sharedTextParam || !ctx.textarea) return;
            window.BitStream.Editor.setEditorValue(ctx.textarea, sharedTextParam);
            ctx.textarea.dispatchEvent(new Event('input', { bubbles: true }));
        };

        const hasSharedLink = !!sharedUrlParam;
        const isRebitRequest = hasSharedLink || urlParams.has('show_rebit') || urlParams.get('composer_tab') === 'rebit';

        if (hasSharedLink) {
            ctx.composerRoot.hidden = false;
            ctx.openModal('composer');
            if (!window.BitStream.isMobileLayout()) {
                ctx.composerRoot.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }

            if (ctx.hRebitUrl) {
                ctx.hRebitUrl.value = sharedUrlParam;
            }
            ctx.form.dataset.composerType = 'rebit';
            if (ctx.textarea) ctx.textarea.required = false;

            applySharedText();

            const mRebitUrl = ctx.composerRoot.querySelector('#bitstream-composer-rebit-popover-input, .bitstream-rebit-popover-input');
            if (mRebitUrl) {
                mRebitUrl.value = sharedUrlParam;
            }

            ctx.fetchAndAttachRebit(sharedUrlParam);

            window.BitStream.removeUrlParams(['shared_url', 'url', 'shared_text', 'text', 'shared_title', 'title', 'shared_key', 'composer_tab', 'show_rebit']);
        } else if (isRebitRequest) {
            ctx.composerRoot.hidden = false;
            ctx.openModal('composer');
            const rebitBtn = ctx.composerRoot.querySelector('[data-composer-popover-trigger="rebit"], [data-composer-action="rebit"], [data-composer-modal="rebit"]');
            if (rebitBtn) {
                setTimeout(() => {
                    const isMobile = window.BitStream.isMobileLayout();
                    if (isMobile) {
                        ctx.composerRoot.dataset.quickActionSource = 'new-rebit';
                    }
                    rebitBtn.click();
                    if (!isMobile) {
                        rebitBtn.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    }
                    const popoverInput = ctx.composerRoot.querySelector('#bitstream-composer-rebit-popover-input, .bitstream-rebit-popover-input');
                    if (popoverInput) popoverInput.focus();
                }, 150);
            }
        } else if (urlParams.has('focus_composer') || urlParams.get('composer_tab') === 'bit') {
            ctx.composerRoot.hidden = false;
            ctx.openModal('composer');
            if (ctx.textarea) {
                setTimeout(() => {
                    ctx.textarea.focus();
                    if (!window.BitStream.isMobileLayout()) {
                        ctx.textarea.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    }
                }, 100);
            }
        } else if (sharedTextParam && ctx.textarea) {
            ctx.composerRoot.hidden = false;
            ctx.openModal('composer');
            applySharedText();
            window.BitStream.removeUrlParams(['shared_text', 'text', 'shared_title', 'title', 'shared_key']);
        }

        const quotePostIdFromUrl = parseInt(urlParams.get('quote_post_id') || '0', 10);
        if (quotePostIdFromUrl > 0) {
            setTimeout(() => ctx.loadQuoteData(quotePostIdFromUrl), 150);
        }

        const editPostIdFromUrl = parseInt(urlParams.get('edit_post_id') || '0', 10);
        if (editPostIdFromUrl > 0) {
            setTimeout(() => ctx.loadEditPostData(editPostIdFromUrl), 150);
        }

        // Handle PWA share target redirection payload
        if (urlParams.has('share_target') && urlParams.has('shared_id')) {
            const sharedId = urlParams.get('shared_id');
            const isMobile = window.BitStream.isMobileLayout();
            if (isMobile) {
                ctx.composerRoot.hidden = false;
                ctx.openModal('composer');
            }
            ctx.setStatus('Loading shared content...');

            let isFinished = false;
            const shareTimeout = setTimeout(() => {
                if (!isFinished) {
                    console.warn('BitStream: Timed out waiting for shared DB payload');
                    ctx.setStatus('Timed out loading shared media. Please try attaching it manually.', true);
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
                        ctx.setStatus('Shared media payload not found.', true);
                        try { db.close(); } catch (_) {}
                        return;
                    }

                    // Same rule as BitStream_Share_Target::extract_share_url() / clean_share_text():
                    // files shared through the service worker never reach the server as a share.
                    const extractShareUrl = (url, text, title) => {
                        if (url && url.startsWith('http')) return url;
                        if (text && text.startsWith('http')) return text;
                        const allContent = [url, text, title].filter(Boolean).join(' ');
                        const match = allContent.match(/https?:\/\/[^\s]+/);
                        return match ? trimUrlPunctuation(match[0]) : '';
                    };
                    // Same as BitStream_Share_Target::trim_url_punctuation().
                    function trimUrlPunctuation(link) {
                        const count = (ch) => link.split(ch).length - 1;
                        while (link) {
                            const last = link.slice(-1);
                            if (`.,;:!?'"*`.includes(last)
                                || (last === ')' && count('(') < count(')'))
                                || (last === ']' && count('[') < count(']'))) {
                                link = link.slice(0, -1);
                            } else {
                                break;
                            }
                        }
                        return link;
                    }

                    const cleanShareText = (text, finalUrl) => {
                        if (!text) return '';
                        let clean = text;
                        const at = finalUrl ? clean.indexOf(finalUrl) : -1;
                        if (at !== -1) {
                            const rest = clean.slice(at + finalUrl.length).replace(/^[.,;:!?]*/, '');
                            clean = (clean.slice(0, at) + '\u0000' + rest)
                                .replace(/[(\[] *\u0000 *[)\]]/, '').replace(/ *\u0000(?=[)\]])/, '').replace('\u0000', ' ');
                        }
                        clean = clean.replace(/\r/g, '').replace(/[^\S\n]+/g, ' ');
                        return clean.replace(/ *\n */g, '\n').replace(/\n{3,}/g, '\n\n').trim();
                    };

                    const finalUrl = extractShareUrl(payload.url, payload.text, payload.title);
                    const cleanText = cleanShareText(payload.text, finalUrl);

                    if (cleanText && ctx.textarea) {
                        window.BitStream.Editor.setEditorValue(ctx.textarea, cleanText);
                        ctx.textarea.dispatchEvent(new Event('input', { bubbles: true }));
                    }

                    if (finalUrl) {
                        if (ctx.hRebitUrl) {
                            ctx.hRebitUrl.value = finalUrl;
                        }
                        ctx.form.dataset.composerType = 'rebit';
                        if (ctx.textarea) ctx.textarea.required = false;

                        const mRebitUrl = ctx.composerRoot.querySelector('#bitstream-composer-rebit-popover-input, .bitstream-rebit-popover-input');
                        if (mRebitUrl) {
                            mRebitUrl.value = finalUrl;
                        }

                        ctx.fetchAndAttachRebit(finalUrl);
                    }

                    if (payload.mediaFiles && payload.mediaFiles.length > 0) {
                        ctx.setStatus('Preparing shared media for upload...');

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
                            ctx.uploadComposerMedia(normalizedFiles);
                        } else {
                            ctx.setStatus('Could not read shared video file.', true);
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
                            ctx.setStatus(statusMsg, true);
                        } else {
                            ctx.setStatus('');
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
                    ctx.setStatus('Error processing shared file: ' + (err.message || err), true);
                    try { db.close(); } catch (_) {}
                }

                window.BitStream.removeUrlParams(['share_target', 'shared_id']);
            }).catch((err) => {
                isFinished = true;
                clearTimeout(shareTimeout);
                console.error('BitStream: Failed to read share target payload from IndexedDB:', err);
                ctx.setStatus('Failed to read shared media from storage: ' + (err.message || err), true);
            });
        }

        // Handle PWA share target error redirect
        if (urlParams.has('share_error')) {
            const err = urlParams.get('share_error');
            const isMobile = window.BitStream.isMobileLayout();
            if (isMobile) {
                ctx.composerRoot.hidden = false;
                ctx.openModal('composer');
            }
            if (err === 'post_max_size') {
                ctx.setStatus('The shared video exceeds the server upload limit. Please attach it using the media button.', true);
            } else {
                ctx.setStatus('Could not process shared file: ' + err, true);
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
                    ctx.composerRoot.hidden = false;
                    ctx.openModal('composer');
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
                        const previewEl = ctx.previewMediaThumb || ctx.form.querySelector('.bitstream-composer-preview-media-thumb');
                        if (previewEl) {
                            window.BitStream.Media.updateAttachmentsList(previewEl, validAttachments);
                        }
                        if (ctx.hAttachmentId) ctx.hAttachmentId.value = String(validAttachments[0].id);
                        if (ctx.hAttachmentIds) ctx.hAttachmentIds.value = validAttachments.map(a => a.id).join(',');
                        if (ctx.previewMedia) ctx.previewMedia.hidden = false;
                        ctx.syncPreviewArea();
                        ctx.setStatus('Media attached.');
                    }
                });

                window.BitStream.removeUrlParams(['media_ids', 'shared_text', 'shared_url']);
            }
        }
    };
})();
