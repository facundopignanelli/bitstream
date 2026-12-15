(function () {
    // ═══ FONT AWESOME ICON HELPERS ═══
    // Icons are <i class="fa-…"> with webfont Font Awesome, but become <svg class="svg-inline--fa"> when the
    // site's official Font Awesome plugin uses "SVG with JavaScript". These helpers work with both.
    const BS_ICON_SELECTOR = 'i, svg.svg-inline--fa';
    function bsFindIcon(root, scopeSelector) {
        const scope = root && scopeSelector ? root.querySelector(scopeSelector) : root;
        return scope ? scope.querySelector(BS_ICON_SELECTOR) : null;
    }
    /** Replaces an icon element with a fresh <i> (Font Awesome's SVG mode converts it automatically). */
    function bsSetIcon(iconEl, classes) {
        if (!iconEl) return null;
        const i = document.createElement('i');
        i.className = classes;
        i.setAttribute('aria-hidden', 'true');
        iconEl.replaceWith(i);
        return i;
    }

    // ═══ TIMELINE & EDIT MODAL STATE ═══
    let _htmlToImageLoaded = false;
    let activeMediaElement = null;
    let mediaSessionHandlersBound = false;
    let loading = false;

    // Short "pulse" animation on a button's icon.
    function pulseIcon(button) {
        const icon = bsFindIcon(button);
        if (!icon) return;
        icon.classList.remove('pulse');
        void icon.offsetWidth;
        icon.classList.add('pulse');
        setTimeout(() => icon.classList.remove('pulse'), 300);
    }

    function setStatus(msg, isError = false) {
        const statusEl = document.querySelector('.bitstream-sidebar-composer-status');
        if (!statusEl) return;
        statusEl.textContent = msg;
        statusEl.style.color = isError ? 'var(--bitstream-danger-strong, #c81e1e)' : 'var(--bitstream-accent, #2c6e49)';
    }

    // One confirmation dialog per kind (delete, discard), built on first use with the modal design system.
    function showConfirmDialog(kind, title, confirmLabel, message, onConfirm, onSaveDraft) {
        const name = kind + '-confirm';
        let confirmModal = document.querySelector('.bitstream-composer-modal-' + name);
        const close = () => {
            confirmModal.hidden = true;
            document.body.style.overflow = '';
        };

        if (!confirmModal) {
            confirmModal = document.createElement('div');
            confirmModal.className = 'bitstream-composer-modal bitstream-composer-modal-' + name;
            confirmModal.hidden = true;
            confirmModal.innerHTML = `
                <div class="bitstream-composer-modal-backdrop" data-composer-modal-close="${name}"></div>
                <div class="bitstream-composer-modal-dialog" role="dialog" aria-modal="true">
                    <header class="bitstream-composer-modal-header">
                        <h3></h3>
                        <button type="button" class="bitstream-composer-modal-close" data-composer-modal-close="${name}" aria-label="Close">
                            <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                        </button>
                    </header>
                    <div class="bitstream-composer-modal-body">
                        <p class="bitstream-${name}-message" style="margin: 0; font-size: 0.95rem; color: var(--bitstream-text-secondary, #4a5568); line-height: 1.5;"></p>
                    </div>
                    <footer class="bitstream-composer-modal-footer">
                        <button type="button" class="bitstream-composer-modal-cancel" data-composer-modal-close="${name}">Cancel</button>
                        <button type="button" class="bitstream-composer-modal-confirm bitstream-composer-${name}-btn is-${kind}"></button>
                        <button type="button" class="bitstream-composer-modal-confirm bitstream-composer-save-draft-action" style="display:none; background: var(--bitstream-text-muted, #64748b); box-shadow:none;">Save Draft</button>
                    </footer>
                </div>
            `;
            confirmModal.querySelector('h3').textContent = title;
            confirmModal.querySelector('.bitstream-composer-modal-dialog').setAttribute('aria-label', title);
            confirmModal.querySelector('.bitstream-composer-' + name + '-btn').textContent = confirmLabel;
            document.body.appendChild(confirmModal);

            confirmModal.querySelectorAll('[data-composer-modal-close="' + name + '"]').forEach(el => {
                el.addEventListener('click', close);
            });
            document.addEventListener('keydown', (event) => {
                if (event.key === 'Escape' && !confirmModal.hidden) {
                    close();
                }
            });
        }

        confirmModal.querySelector('.bitstream-' + name + '-message').textContent = message;

        // Replace the buttons so handlers from an earlier call do not run again.
        const rebind = (selector, handler) => {
            const oldBtn = confirmModal.querySelector(selector);
            const btn = oldBtn.cloneNode(true);
            oldBtn.parentNode.replaceChild(btn, oldBtn);
            btn.addEventListener('click', () => {
                close();
                handler();
            });
            return btn;
        };
        rebind('.bitstream-composer-' + name + '-btn', onConfirm);
        if (onSaveDraft) {
            rebind('.bitstream-composer-save-draft-action', onSaveDraft).style.display = 'inline-block';
        } else {
            confirmModal.querySelector('.bitstream-composer-save-draft-action').style.display = 'none';
        }

        confirmModal.hidden = false;
        document.body.style.overflow = 'hidden';
    }

    function showDeleteConfirmation(message, onConfirm) {
        showConfirmDialog('delete', 'Confirm Delete', 'Delete', message, onConfirm, null);
    }
    window.showDeleteConfirmation = showDeleteConfirmation;

    function showDiscardConfirmation(message, onConfirm, onSaveDraft = null) {
        showConfirmDialog('discard', 'Discard Changes?', 'Discard', message, onConfirm, onSaveDraft);
    }
    window.showDiscardConfirmation = showDiscardConfirmation;

    function highlightFromQueryParams() {
        const params = new URLSearchParams(window.location.search);
        const highlightBit = parseInt(params.get('highlight_bit') || '0', 10);
        const highlightScheduled = parseInt(params.get('highlight_scheduled') || '0', 10);
        const openComments = parseInt(params.get('open_comments') || '0', 10);

        if (openComments > 0) {
            const targetSection = document.getElementById('comments-' + openComments);
            if (targetSection) {
                const bitCard = targetSection.closest('.bit-card');
                if (bitCard) {
                    bitCard.classList.add('comments-open');
                }
                targetSection.classList.add('open');
                attachCommentForm(targetSection);
                setTimeout(() => {
                    targetSection.scrollIntoView({ behavior: 'smooth', block: 'center' });
                }, 150);
            }
        }

        if (highlightBit > 0 && openComments <= 0) {
            const bitCard = document.getElementById('bit-' + highlightBit);
            if (bitCard) {
                bitCard.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
        }

        if (highlightScheduled > 0) {
            const scheduledRow = document.querySelector('.bitstream-scheduled-item[data-post-id="' + highlightScheduled + '"]');
            if (scheduledRow) {
                scheduledRow.classList.add('is-highlighted');
                scheduledRow.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
        }
    }

    function syncLikeButtonState(scope = document) {
        scope.querySelectorAll('.bit-like').forEach(button => {
            const postId = button.dataset.postId;
            if (!postId) {
                return;
            }

            // Logged-in users: the server renders the liked state, which follows them across devices.
            // Visitors: pages may be cached, so their own likes are remembered in this browser.
            if (window.bitstream_ajax && bitstream_ajax.is_logged_in) {
                return;
            }
            const storageKey = 'bitstream-liked-' + postId;
            button.classList.toggle('liked', !!localStorage.getItem(storageKey));
        });
    }
    window.syncLikeButtonState = syncLikeButtonState;

    // --- html-to-image dynamic loader ---
    function loadHtmlToImage() {
        return new Promise((resolve, reject) => {
            if (_htmlToImageLoaded && window.htmlToImage) { resolve(); return; }
            const vendor = window.bitstream_ajax && window.bitstream_ajax.vendor;
            if (!vendor || !vendor.html_to_image) { reject(new Error('BitStream vendor URLs unavailable')); return; }
            // Bundled locally (assets/vendor/html-to-image, MIT) — no third-party code is loaded.
            const s = document.createElement('script');
            s.src = vendor.html_to_image;
            s.onload = () => { _htmlToImageLoaded = true; resolve(); };
            s.onerror = () => reject(new Error('Failed to load html-to-image'));
            document.head.appendChild(s);
        });
    }

    // --- Capture card as PNG blob ---
    async function captureBitCard(card) {
        await loadHtmlToImage();
        
        // Create a 500px-wide container to render the clone in the active viewport layout without visual shift
        const wrapper = document.createElement('div');
        wrapper.style.cssText = 'position: absolute; top: 0; left: 0; width: 500px; height: 0; overflow: hidden; z-index: -9999; pointer-events: none;';
        
        const clone = card.cloneNode(true);
        clone.classList.add('bit-card-capturing');
        clone.style.margin = '0';
        
        // Replace video elements in clone with images of their current frame to support image sharing
        const originalVideos = card.querySelectorAll('video');
        const clonedVideos = clone.querySelectorAll('video');
        originalVideos.forEach((video, index) => {
            const clonedVideo = clonedVideos[index];
            if (!clonedVideo) return;

            let frameDataUrl = '';
            const hasFrame = video.readyState >= 2 && video.videoWidth > 0;
            if (hasFrame) {
                try {
                    const canvas = document.createElement('canvas');
                    canvas.width = video.videoWidth;
                    canvas.height = video.videoHeight;
                    canvas.getContext('2d').drawImage(video, 0, 0);
                    frameDataUrl = canvas.toDataURL('image/png');
                } catch (err) {
                    console.warn('BitStream: Could not draw video frame to canvas (possibly CORS).', err);
                }
            }

            const img = document.createElement('img');
            img.style.cssText = 'display:block;width:100%;height:auto;border-radius:15px;';

            if (frameDataUrl) {
                img.src = frameDataUrl;
            } else if (video.poster) {
                img.src = video.poster;
            } else {
                const w = video.clientWidth || 640;
                const h = video.clientHeight || 360;
                img.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(
                    `<svg xmlns="http://www.w3.org/2000/svg" width="${w}" height="${h}" viewBox="0 0 ${w} ${h}"><rect width="100%" height="100%" fill="#1e293b" rx="15"/></svg>`
                );
            }

            const videoReplaceContainer = document.createElement('div');
            videoReplaceContainer.style.cssText = 'position:relative;width:100%;display:block;border-radius:15px;overflow:hidden;';

            const playOverlay = document.createElement('div');
            playOverlay.style.cssText = 'position:absolute;top:0;left:0;right:0;bottom:0;display:flex;align-items:center;justify-content:center;pointer-events:none;';

            const playCircle = document.createElement('div');
            playCircle.style.cssText = 'width:50px;height:50px;background:rgba(255,255,255,0.9);border-radius:50%;display:flex;align-items:center;justify-content:center;box-shadow:0 4px 12px rgba(0,0,0,0.25);';
            playCircle.innerHTML = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24" fill="var(--bitstream-accent, #2c6e49)"><path d="M8 5v14l11-7z"/></svg>`;

            playOverlay.appendChild(playCircle);
            videoReplaceContainer.appendChild(img);
            videoReplaceContainer.appendChild(playOverlay);

            const outerWrapper = clonedVideo.closest('.mejs-container') || clonedVideo.closest('.wp-video') || clonedVideo.parentNode;
            if (outerWrapper && outerWrapper !== clone && outerWrapper.parentNode) {
                outerWrapper.parentNode.replaceChild(videoReplaceContainer, outerWrapper);
            } else if (clonedVideo.parentNode) {
                clonedVideo.parentNode.replaceChild(videoReplaceContainer, clonedVideo);
            }
        });

        // Replace iframe elements in clone with static placeholders
        const clonedIframes = clone.querySelectorAll('iframe');
        clonedIframes.forEach(iframe => {
            const iframeReplaceContainer = document.createElement('div');
            iframeReplaceContainer.style.cssText = 'position:relative;width:100%;height:0;padding-bottom:56.25%;background:#1e293b;border-radius:15px;overflow:hidden;';

            const playOverlay = document.createElement('div');
            playOverlay.style.cssText = 'position:absolute;top:0;left:0;right:0;bottom:0;display:flex;align-items:center;justify-content:center;';

            const playCircle = document.createElement('div');
            playCircle.style.cssText = 'width:50px;height:50px;background:rgba(255,255,255,0.9);border-radius:50%;display:flex;align-items:center;justify-content:center;box-shadow:0 4px 12px rgba(0,0,0,0.25);';
            playCircle.innerHTML = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24" fill="var(--bitstream-accent, #2c6e49)"><path d="M8 5v14l11-7z"/></svg>`;

            playOverlay.appendChild(playCircle);
            iframeReplaceContainer.appendChild(playOverlay);

            const embedWrapper = iframe.closest('.wp-video') || iframe.parentNode;
            if (embedWrapper && embedWrapper !== clone && embedWrapper.parentNode) {
                embedWrapper.parentNode.replaceChild(iframeReplaceContainer, embedWrapper);
            } else if (iframe.parentNode) {
                iframe.parentNode.replaceChild(iframeReplaceContainer, iframe);
            }
        });

        wrapper.appendChild(clone);
        document.body.appendChild(wrapper);
        
        await new Promise(r => setTimeout(r, 60));
        let blob;
        try {
            let fontEmbedCSS = '';
            try {
                fontEmbedCSS = await window.htmlToImage.getFontEmbedCSS(clone);
            } catch (fontErr) {
                console.warn('BitStream: Could not pre-embed some fonts due to CORS/network security rules.', fontErr);
            }

            blob = await window.htmlToImage.toBlob(clone, {
                pixelRatio: 2,
                skipFonts: fontEmbedCSS ? false : true,
                // html-to-image needs a literal colour: use the card surface of the active light/dark scheme.
                backgroundColor: getComputedStyle(clone).getPropertyValue('--bitstream-surface').trim() || '#ffffff',
                fontEmbedCSS: fontEmbedCSS || undefined,
            });
        } finally {
            wrapper.remove();
        }
        return blob;
    }

    // --- Fallback download/copy modal for desktop ---
    function showShareImageModal(blob, title, url) {
        const existing = document.getElementById('bitstream-share-image-modal');
        if (existing) existing.remove();

        const imgUrl = URL.createObjectURL(blob);
        const modal = document.createElement('div');
        modal.id = 'bitstream-share-image-modal';
        modal.className = 'bitstream-composer-modal bitstream-composer-modal-share-image';

        modal.innerHTML = `
            <div class="bitstream-composer-modal-backdrop" data-composer-modal-close="share-image"></div>
            <div class="bitstream-composer-modal-dialog" role="dialog" aria-modal="true" aria-label="Share Image">
                <header class="bitstream-composer-modal-header">
                    <h3>Share Image</h3>
                    <button type="button" class="bitstream-composer-modal-close" data-composer-modal-close="share-image" aria-label="Close">
                        <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                    </button>
                </header>
                <div class="bitstream-composer-modal-body">
                    <div class="bitstream-share-image-preview">
                        <img src="${imgUrl}" alt="Post preview">
                    </div>
                </div>
                <footer class="bitstream-composer-modal-footer">
                    <button type="button" class="bitstream-composer-modal-cancel" data-composer-modal-close="share-image">Cancel</button>
                    <button type="button" id="bitstream-share-copy-link" class="bitstream-composer-modal-confirm" style="background:#64748b;box-shadow:none;">
                        <i class="fa-solid fa-link" style="margin-right:0.4rem;"></i>Copy Link
                    </button>
                    <button type="button" id="bitstream-share-download" class="bitstream-composer-modal-confirm">
                        <i class="fa-solid fa-download" style="margin-right:0.4rem;"></i>Download
                    </button>
                </footer>
            </div>`;

        document.body.appendChild(modal);
        requestAnimationFrame(() => modal.removeAttribute('hidden'));

        modal.querySelector('#bitstream-share-download').addEventListener('click', () => {
            const a = document.createElement('a');
            a.href = imgUrl;
            a.download = `bit-${Date.now()}.png`;
            a.click();
        });

        const copyBtn = modal.querySelector('#bitstream-share-copy-link');
        copyBtn.addEventListener('click', () => {
            navigator.clipboard.writeText(url).then(() => {
                copyBtn.innerHTML = '<i class="fa-solid fa-check" style="margin-right:0.4rem;"></i>Copied!';
                setTimeout(() => {
                    copyBtn.innerHTML = '<i class="fa-solid fa-link" style="margin-right:0.4rem;"></i>Copy Link';
                }, 1800);
            });
        });

        modal.querySelectorAll('[data-composer-modal-close="share-image"]').forEach(el => {
            el.addEventListener('click', () => {
                modal.setAttribute('hidden', '');
                setTimeout(() => { modal.remove(); URL.revokeObjectURL(imgUrl); }, 300);
            });
        });
    }
    window.showShareImageModal = showShareImageModal;

    // --- Share options popover (replaces modal for the initial two-option picker) ---
    let activeSharePopover = null;

    function closeSharePopover() {
        if (activeSharePopover) {
            activeSharePopover.remove();
            activeSharePopover = null;
        }
        document.removeEventListener('pointerdown', sharePopoverOutsideHandler, true);
        window.removeEventListener('scroll', closeSharePopover, true);
        window.removeEventListener('resize', closeSharePopover);
    }

    function sharePopoverOutsideHandler(e) {
        if (activeSharePopover && !activeSharePopover.contains(e.target) && !e.target.closest('.bit-share')) {
            closeSharePopover();
        }
    }

    function openShareOptionsModal(card, title, url, shareButton) {
        // Toggle close if clicking the same share button again
        if (activeSharePopover && activeSharePopover._triggerBtn === shareButton) {
            closeSharePopover();
            return;
        }

        // Close any already-open popover
        closeSharePopover();

        const popover = document.createElement('div');
        popover.className = 'bitstream-share-popover';
        popover.setAttribute('role', 'menu');
        popover.setAttribute('aria-label', 'Share options');
        popover._triggerBtn = shareButton;
        popover.innerHTML = `
            <button type="button" class="bitstream-share-popover-item" id="bs-share-link-btn" role="menuitem">
                <i class="fa-solid fa-link" aria-hidden="true"></i>
                <div class="bitstream-share-popover-detail">
                    <span class="bitstream-share-popover-label">Share Link</span>
                    <span class="bitstream-share-popover-desc">Copy or share the post URL</span>
                </div>
            </button>
            <button type="button" class="bitstream-share-popover-item" id="bs-share-image-btn" role="menuitem">
                <i class="fa-solid fa-image" aria-hidden="true"></i>
                <div class="bitstream-share-popover-detail">
                    <span class="bitstream-share-popover-label">Share as Image</span>
                    <span class="bitstream-share-popover-desc">Generate a card for stories &amp; statuses</span>
                </div>
            </button>`;

        document.body.appendChild(popover);
        activeSharePopover = popover;

        // Position anchored to the share button in viewport coordinates (fixed positioning)
        const btnRect = shareButton.getBoundingClientRect();
        const popW = 220;
        const popH = popover.offsetHeight || 110;

        // Prefer above; flip below if not enough room
        const fitsAbove = (btnRect.top - popH - 8 >= 8);
        const top = fitsAbove ? (btnRect.top - popH - 8) : (btnRect.bottom + 8);

        // Align right edge with button right, clamp to viewport
        let left = btnRect.right - popW;
        left = Math.max(8, Math.min(left, window.innerWidth - popW - 8));

        popover.style.top = `${top}px`;
        popover.style.left = `${left}px`;
        popover.style.width = `${popW}px`;
        popover.style.transformOrigin = fitsAbove ? 'bottom right' : 'top right';

        // Animate in
        requestAnimationFrame(() => popover.classList.add('is-visible'));

        // Close on click outside, scroll, or resize
        setTimeout(() => {
            document.addEventListener('pointerdown', sharePopoverOutsideHandler, true);
            window.addEventListener('scroll', closeSharePopover, true);
            window.addEventListener('resize', closeSharePopover);
        }, 0);

        // Share Link
        popover.querySelector('#bs-share-link-btn').addEventListener('click', async () => {
            closeSharePopover();
            if (navigator.share) {
                try { await navigator.share({ title, url }); } catch (_) { /* cancelled */ }
            } else {
                try { await navigator.clipboard.writeText(url); } catch (_) { }
                const shareIcon = bsFindIcon(shareButton);
                if (shareIcon) {
                    const check = bsSetIcon(shareIcon, 'fa-solid fa-check');
                    setTimeout(() => { if (check && check.isConnected) check.replaceWith(shareIcon); }, 1500);
                }
            }
        });

        // Share as Image
        popover.querySelector('#bs-share-image-btn').addEventListener('click', async () => {
            bsSetIcon(bsFindIcon(popover, '#bs-share-image-btn'), 'fa-solid fa-spinner fa-spin');

            const cachedUrl = shareButton.dataset.shareImage;
            let blob;

            if (cachedUrl) {
                try {
                    const resp = await fetch(cachedUrl);
                    if (resp.ok) blob = await resp.blob();
                } catch (_) { /* fall through */ }
            }

            if (!blob) {
                try {
                    blob = await captureBitCard(card);
                } catch (err) {
                    closeSharePopover();
                    console.error('BitStream: card capture failed', err);
                    return;
                }

                if (window.bitstream_ajax && window.bitstream_ajax.ajax_url) {
                    const reader = new FileReader();
                    reader.onload = () => {
                        window.BitStream.ajax('bitstream_save_share_image', {
                            nonce: bitstream_ajax.save_share_image_nonce,
                            post_id: shareButton.dataset.postId || '',
                            image_data: reader.result
                        })
                            .then(json => {
                                if (json.success && json.data && json.data.url) {
                                    shareButton.dataset.shareImage = json.data.url;
                                }
                            })
                            .catch(() => {});
                    };
                    reader.readAsDataURL(blob);
                }
            }

            closeSharePopover();

            try { await navigator.clipboard.writeText(url); } catch (_) { }

            const file = new File([blob], `bitstream-${Date.now()}.png`, { type: 'image/png' });

            if (navigator.canShare && navigator.canShare({ files: [file] })) {
                try {
                    await navigator.share({ files: [file], title, url });
                    return;
                } catch (e) {
                    if (e.name === 'AbortError') return;
                }
            }

            showShareImageModal(blob, title, url);
        });
    }
    window.openShareOptionsModal = openShareOptionsModal;

    // Share and Quote buttons delegated handling
    document.addEventListener('click', (event) => {
        const shareButton = event.target.closest('.bit-share');
        if (shareButton) {
            event.preventDefault();
            const url = shareButton.dataset.url;
            const title = shareButton.dataset.title || '';
            const card = shareButton.closest('.bit-card');
            if (card) {
                openShareOptionsModal(card, title, url, shareButton);
            }
            return;
        }

        const quoteButton = event.target.closest('.bit-quote');
        if (quoteButton) {
            event.preventDefault();
            const postId = quoteButton.dataset.postId;
            if (postId && window.BitStream && window.BitStream.Composer && typeof window.BitStream.Composer.openQuote === 'function') {
                window.BitStream.Composer.openQuote(postId);
                pulseIcon(quoteButton);
                return;
            }

            const basePosterUrl = (window.bitstream_ajax && bitstream_ajax.composer_url)
                ? bitstream_ajax.composer_url
                : (window.location.origin + '/bitstream/');
            const quoteUrl = new URL(basePosterUrl, window.location.origin);
            quoteUrl.searchParams.set('composer_tab', 'bit');
            quoteUrl.searchParams.set('quote_post_id', postId);

            window.location.href = quoteUrl.toString();
        }
    });

    // Edit button functionality
    document.addEventListener('click', (event) => {
        const button = event.target.closest('.bit-edit');
        if (!button) {
            return;
        }

        event.preventDefault();

        const postId = button.dataset.postId;
        const postType = (button.dataset.postType === 'rebit') ? 'rebit' : 'bit';

        if (postId && window.BitStream && window.BitStream.Composer && typeof window.BitStream.Composer.openEdit === 'function') {
            window.BitStream.Composer.openEdit(postId, postType);
            pulseIcon(button);
            return;
        }

        const basePosterUrl = (window.bitstream_ajax && bitstream_ajax.composer_url)
            ? bitstream_ajax.composer_url
            : (window.location.origin + '/bitstream/');
        const editUrl = new URL(basePosterUrl, window.location.origin);
        editUrl.searchParams.set('edit_post_id', postId);

        window.location.href = editUrl.toString();
    });

    // Delete button functionality (delegated for dynamically loaded cards)
    document.addEventListener('click', (event) => {
        const button = event.target.closest('.bit-delete');
        if (!button) {
            return;
        }

        event.preventDefault();

        const postId = parseInt(button.dataset.postId || '0', 10);
        if (!postId) {
            return;
        }

        if (!window.bitstream_ajax || !bitstream_ajax.ajax_url || !bitstream_ajax.delete_post_nonce) {
            alert('Delete endpoint is unavailable.');
            return;
        }

        showDeleteConfirmation('Delete this Bit? It will be moved to the Trash, where it can be restored from WP Admin.', () => {
            button.classList.add('is-active');


            window.BitStream.ajax('bitstream_delete_post', { post_id: postId, nonce: bitstream_ajax.delete_post_nonce })
                .then(data => {
                    if (!data.success) {
                        throw new Error(data.data || 'Could not delete post.');
                    }

                    const card = button.closest('.bit-card');
                    if (card) {
                        const lockedHeight = card.offsetHeight;
                        card.style.minHeight = lockedHeight + 'px';
                        card.classList.add('bit-card-delete-pending');
                        card.innerHTML = '<div class="bit-delete-toast">Deleted successfully</div>';

                        setTimeout(() => {
                            card.classList.add('bit-card-delete-fade');
                            setTimeout(() => {
                                card.remove();
                                window.location.reload();
                            }, 350);
                        }, 3000);
                    }
                })
                .catch(err => {
                    alert(err.message || 'Could not delete post.');
                    button.classList.remove('is-active');
                });
        });
    });

    function makeEmbedsResponsive() {
        document.querySelectorAll('iframe').forEach(iframe => {
            if (iframe.dataset.responsive === 'true') return;
            iframe.dataset.responsive = 'true';
            iframe.style.maxWidth = '100%';
            iframe.style.height = 'auto';

            if (iframe.src && (iframe.src.includes('youtube.com') || iframe.src.includes('youtu.be'))) {
                iframe.style.aspectRatio = '16/9';
                iframe.style.width = '100%';
            }

            let parent = iframe.parentElement;
            while (parent && parent !== document.body) {
                if (parent.classList.contains('wp-embedded-content') ||
                    parent.classList.contains('wp-block-embed') ||
                    parent.classList.contains('wp-embed') ||
                    parent.classList.contains('bit-content') ||
                    parent.classList.contains('bit-rebit-content')) {
                    parent.style.maxWidth = '100%';
                    parent.style.width = '100%';
                    parent.style.overflowX = 'hidden';
                }
                parent = parent.parentElement;
            }
        });

        document.querySelectorAll('.wp-embedded-content, .wp-block-embed, .wp-embed').forEach(container => {
            container.style.maxWidth = '100%';
            container.style.width = '100%';
            container.style.overflowX = 'hidden';
        });
    }

    function getSiteName() {
        const ogSiteName = document.querySelector('meta[property="og:site_name"]');
        return (ogSiteName && ogSiteName.content) ? ogSiteName.content : 'BitStream';
    }

    function getCardTextTitle(mediaEl) {
        const card = mediaEl.closest('.bit-card, .bitstream-media-preview, .bitstream-composer');
        if (!card) return '';

        const explicitTitle = card.querySelector('.bitstream-audio-title, .bitstream-rebit-preview-title');
        if (explicitTitle && explicitTitle.textContent) {
            return explicitTitle.textContent.trim();
        }

        const content = card.querySelector('.bit-card-content, textarea, p');
        if (!content || !content.textContent) return '';

        const text = content.textContent.trim().replace(/\s+/g, ' ');
        return text.length > 80 ? (text.slice(0, 77) + '...') : text;
    }

    function buildArtworkList(src) {
        if (!src) return [];
        const sizes = ['96x96', '128x128', '192x192', '256x256', '384x384', '512x512'];
        return sizes.map(size => ({ src, sizes: size, type: 'image/png' }));
    }

    function sanitizeVideoTitleFromBitContent(rawTitle, mediaEl) {
        if (!rawTitle) return '';

        let cleaned = rawTitle;
        const sourceValues = new Set();

        if (mediaEl.currentSrc) sourceValues.add(mediaEl.currentSrc);
        const directSrc = mediaEl.getAttribute('src');
        if (directSrc) sourceValues.add(directSrc);

        mediaEl.querySelectorAll('source[src]').forEach(sourceEl => {
            const sourceSrc = sourceEl.getAttribute('src');
            if (sourceSrc) sourceValues.add(sourceSrc);
        });

        sourceValues.forEach(src => {
            cleaned = cleaned.split(src).join(' ');
        });

        cleaned = cleaned.replace(/https?:\/\/\S+/gi, ' ').replace(/\s+/g, ' ').trim();
        return cleaned;
    }

    function resolveMediaSessionMeta(mediaEl) {
        const tagName = (mediaEl.tagName || '').toLowerCase();
        const siteName = getSiteName();

        if (tagName === 'audio') {
            const audioEmbed = mediaEl.closest('.bitstream-audio-embed');
            const titleEl = audioEmbed ? audioEmbed.querySelector('.bitstream-audio-title') : null;
            const artistEl = audioEmbed ? audioEmbed.querySelector('.bitstream-audio-artist') : null;
            const albumEl = audioEmbed ? audioEmbed.querySelector('.bitstream-audio-album') : null;
            const artworkEl = audioEmbed ? audioEmbed.querySelector('.bitstream-audio-artwork') : null;

            const title = (titleEl && titleEl.textContent && titleEl.textContent.trim())
                || mediaEl.getAttribute('title')
                || getCardTextTitle(mediaEl)
                || 'Audio';
            const artist = (artistEl && artistEl.textContent && artistEl.textContent.trim()) || siteName;
            const album = (albumEl && albumEl.textContent && albumEl.textContent.trim()) || 'BitStream';
            const artworkSrc = (artworkEl && artworkEl.src) || '';

            return {
                title,
                artist,
                album,
                artwork: buildArtworkList(artworkSrc),
            };
        }

        if (tagName === 'video') {
            const composerSrc = mediaEl.getAttribute('composer') || '';
            const fallbackImage = mediaEl.closest('.bit-card, .bitstream-media-preview, .bitstream-composer')
                ?.querySelector('img')
                ?.getAttribute('src') || '';
            const bitContentTitle = sanitizeVideoTitleFromBitContent(getCardTextTitle(mediaEl), mediaEl);

            const title = mediaEl.getAttribute('title') || bitContentTitle || 'Video';

            return {
                title,
                artist: siteName,
                album: 'BitStream',
                artwork: buildArtworkList(composerSrc || fallbackImage),
            };
        }

        return null;
    }

    function setMediaSessionMetadataFor(mediaEl) {
        if (!('mediaSession' in navigator) || typeof window.MediaMetadata !== 'function' || !mediaEl) {
            return;
        }

        const meta = resolveMediaSessionMeta(mediaEl);
        if (!meta) return;

        try {
            navigator.mediaSession.metadata = new window.MediaMetadata(meta);
            navigator.mediaSession.playbackState = mediaEl.paused ? 'paused' : 'playing';
        } catch (error) {
            console.warn('BitStream: MediaSession metadata update failed', error);
        }
    }

    function bindMediaSessionForElement(mediaEl) {
        if (!mediaEl || mediaEl.dataset.bitstreamMediaSessionBound === 'true') {
            return;
        }

        mediaEl.dataset.bitstreamMediaSessionBound = 'true';

        mediaEl.addEventListener('play', () => {
            activeMediaElement = mediaEl;
            setMediaSessionMetadataFor(mediaEl);
            if ('mediaSession' in navigator) {
                navigator.mediaSession.playbackState = 'playing';
            }
        });

        mediaEl.addEventListener('pause', () => {
            if (activeMediaElement === mediaEl && 'mediaSession' in navigator) {
                navigator.mediaSession.playbackState = 'paused';
            }
        });

        mediaEl.addEventListener('ended', () => {
            if (activeMediaElement === mediaEl && 'mediaSession' in navigator) {
                navigator.mediaSession.playbackState = 'none';
            }
        });

        mediaEl.addEventListener('loadedmetadata', () => {
            if (activeMediaElement === mediaEl) {
                setMediaSessionMetadataFor(mediaEl);
            }
        });
    }

    function adjustCardMediaDimensions(scope = document) {
        scope.querySelectorAll('.bit-card-content img:not(.emoji):not(.bitstream-gallery-media), .bit-rebit-preview img:not(.emoji):not(.bitstream-gallery-media), .bitstream-quoted-preview img:not(.emoji):not(.bitstream-gallery-media), .bitstream-composer-preview-media-thumb img:not(.emoji):not(.bitstream-gallery-media)').forEach(img => {
            const processImage = () => {
                const width = img.naturalWidth;
                const height = img.naturalHeight;
                if (width && height) {
                    if (height / width > 1.2) {
                        img.classList.add('bit-image-portrait');
                        img.classList.remove('bit-image-landscape');
                    } else {
                        img.classList.add('bit-image-landscape');
                        img.classList.remove('bit-image-portrait');
                    }
                }
            };

            if (img.complete) {
                processImage();
            } else {
                img.addEventListener('load', processImage);
            }
        });
    }

    function initMediaSession(scope = document) {
        if (!scope || !scope.querySelectorAll) return;

        if ('mediaSession' in navigator && !mediaSessionHandlersBound) {
            mediaSessionHandlersBound = true;
            try {
                navigator.mediaSession.setActionHandler('play', () => {
                    if (activeMediaElement && typeof activeMediaElement.play === 'function') {
                        activeMediaElement.play().catch(() => { });
                    }
                });
                navigator.mediaSession.setActionHandler('pause', () => {
                    if (activeMediaElement && typeof activeMediaElement.pause === 'function') {
                        activeMediaElement.pause();
                    }
                });
                navigator.mediaSession.setActionHandler('seekbackward', null);
                navigator.mediaSession.setActionHandler('seekforward', null);
            } catch (error) {
                console.warn('BitStream: MediaSession action handlers not fully supported', error);
            }
        }

        scope.querySelectorAll('audio, video').forEach(bindMediaSessionForElement);
    }

    function parseEmojis(container) {
        if (typeof twemoji === 'undefined' || !container) return;
        if (container.hasAttribute && (container.hasAttribute('contenteditable') || container.getAttribute('role') === 'textbox')) {
            return;
        }

        const editables = Array.from(container.querySelectorAll('[contenteditable], [role="textbox"]'));
        if (editables.length > 0) {
            Array.from(container.children).forEach(child => {
                if (!child.hasAttribute('contenteditable') && child.getAttribute('role') !== 'textbox' && !child.querySelector('[contenteditable]')) {
                    parseEmojis(child);
                } else if (!child.hasAttribute('contenteditable') && child.getAttribute('role') !== 'textbox') {
                    Array.from(child.children).forEach(subChild => {
                        if (!subChild.hasAttribute('contenteditable') && subChild.getAttribute('role') !== 'textbox') {
                            parseEmojis(subChild);
                        }
                    });
                }
            });
            return;
        }

        twemoji.parse(container, {
            folder: 'svg',
            ext: '.svg',
            // Pinned Twemoji image release (vendor-manifest). twemoji computes the file name itself.
            base: (window.bitstream_ajax && window.bitstream_ajax.vendor && window.bitstream_ajax.vendor.twemoji_base) || undefined
        });
        container.querySelectorAll('img.emoji').forEach(img => {
            if (img.dataset.hasErrorListener) return;
            img.dataset.hasErrorListener = 'true';
            img.addEventListener('error', () => {
                const alt = img.getAttribute('alt');
                if (alt) {
                    const span = document.createElement('span');
                    span.className = 'bitstream-native-emoji';
                    span.textContent = alt;
                    img.replaceWith(span);
                }
            });
        });
    }
    window.parseEmojis = parseEmojis;

    function parseTimelineCards(container) {
        const root = container || document;
        const targets = Array.from(root.querySelectorAll('.bit-card:not([data-emoji-parsed])'));
        if (root !== document && root.matches && root.matches('.bit-card:not([data-emoji-parsed])')) {
            targets.push(root);
        }
        targets.forEach(card => {
            card.setAttribute('data-emoji-parsed', 'true');
            parseEmojis(card);
        });
    }
    window.parseTimelineCards = parseTimelineCards;

    // The page has one comment form (printed hidden in the footer). Opening a bit's comments moves
    // it into that bit's slot and points it at the bit; WordPress's reply script then moves it under
    // a comment when "Reply" is clicked.
    function attachCommentForm(section) {
        const slot = section ? section.querySelector('.bit-comment-form[data-post-id]') : null;
        const respond = document.getElementById('respond');
        if (!slot || !respond || slot.contains(respond)) {
            return;
        }
        const cancelReply = document.getElementById('cancel-comment-reply-link');
        if (document.getElementById('wp-temp-form-div') && cancelReply) {
            cancelReply.click();
        }
        slot.appendChild(respond);
        const postField = document.getElementById('comment_post_ID');
        const parentField = document.getElementById('comment_parent');
        if (postField) postField.value = slot.dataset.postId;
        if (parentField) parentField.value = '0';
    }
    window.bitstreamAttachCommentForm = attachCommentForm;

    function initCommentToggles() {
        document.querySelectorAll('.bit-comment-toggle').forEach(button => {
            if (button.dataset.initialized === 'true') return;
            button.dataset.initialized = 'true';
            button.addEventListener('click', (e) => {
                e.preventDefault();
                const targetId = button.dataset.target;
                const section = document.getElementById(targetId);
                if (section) {
                    const bitCard = section.closest('.bit-card');
                    if (bitCard) {
                        if (!section.classList.contains('open')) {
                            bitCard.classList.add('comments-open');
                        }
                    }

                    section.classList.toggle('open');
                    if (section.classList.contains('open')) {
                        attachCommentForm(section);
                    }

                    if (bitCard) {
                        if (!section.classList.contains('open')) {
                            setTimeout(() => {
                                bitCard.classList.remove('comments-open');
                            }, 450);
                        }
                    }
                }
            });
        });
    }

    const archiveYears = document.querySelectorAll('.bitstream-archive-year');

    function syncArchiveYearState() {
        if (!archiveYears.length) return;
        const isDesktop = window.innerWidth >= 1024;

        archiveYears.forEach(year => {
            if (year.dataset.userToggled === 'true') return;
            if (isDesktop) {
                year.open = year.dataset.defaultOpen === '1';
            } else {
                year.open = false;
            }
        });
    }

    function loadNextPage() {
        const feed = document.querySelector('.bitstream-feed');
        if (!feed) return;
        const nextPage = parseInt(feed.dataset.page) + 1;
        const maxPage = parseInt(feed.dataset.maxPage);
        const loadMoreButton = document.getElementById('bitstream-load-more');
        const scrollTrigger = document.querySelector('.bitstream-scroll-trigger');

        if (loading || nextPage > maxPage) return;
        loading = true;

        if (loadMoreButton) {
            loadMoreButton.textContent = 'Loading…';
        }

        const formData = new FormData();
        formData.append('action', 'bitstream_load_more');
        formData.append('page', nextPage);
        formData.append('nonce', bitstream_ajax.load_more_nonce);
        formData.append('filter_type', feed.dataset.filterType || 'all');
        formData.append('filter_month', feed.dataset.filterMonth || '');
        formData.append('filter_search', feed.dataset.filterSearch || '');
        formData.append('filter_hashtag', feed.dataset.filterHashtag || '');
        formData.append('filter_emotion', feed.dataset.filterEmotion || '');
        formData.append('highlight_bit', feed.dataset.highlightBit || '0');

        fetch(bitstream_ajax.ajax_url, {
            method: 'POST',
            credentials: 'same-origin',
            body: formData
        })
            .then(response => response.text())
            .then(html => {
                const temp = document.createElement('div');
                temp.innerHTML = html;
                const newCards = temp.querySelectorAll(':scope > .bit-card');

                newCards.forEach(card => {
                    feed.appendChild(card);
                });

                syncLikeButtonState(feed);

                feed.dataset.page = nextPage;
                loading = false;

                initCommentToggles();
                parseTimelineCards();

                if (loadMoreButton) {
                    loadMoreButton.textContent = 'Load More';
                    if (nextPage >= maxPage) {
                        loadMoreButton.style.display = 'none';
                    }
                }

                if (scrollTrigger && nextPage >= maxPage) {
                    scrollTrigger.style.display = 'none';
                }
            })
            .catch(() => {
                loading = false;
                if (loadMoreButton) {
                    loadMoreButton.textContent = 'Load More';
                }
            });
    }

    function applyCommentStyles() {
        const styles = {
            authorName: 'display: inline !important; font-size: 0.75em !important; font-style: normal !important; font-weight: 400 !important; margin-right: 0.25em !important; color: var(--bitstream-accent, #2c6e49) !important;',
            says: 'display: inline !important; font-size: 0.75em !important; font-style: normal !important; font-weight: 400 !important; margin-left: 0.3em !important; color: var(--bitstream-accent, #2c6e49) !important;',
            dateLinks: 'color: var(--bitstream-accent-2, #044389) !important; font-style: normal !important; font-size: 0.8em !important; text-decoration: underline !important; pointer-events: auto !important; cursor: pointer !important;'
        };

        jQuery('.bit-comments-list .comment-author .fn').attr('style', styles.authorName);

        jQuery('.bit-comments-list .comment-author').each(function () {
            var $author = jQuery(this);
            if ($author.find('.says').length === 0) {
                $author.append('<span class="says">says:</span>');
            }
            $author.find('.says').attr('style', styles.says);
        });

        jQuery('.bit-comments-list .comment-metadata a, .bit-comments-list .edit-link a, .bit-comments-list .comment-edit-link').attr('style', styles.dateLinks);

        jQuery('.bit-comments-list .comment.depth-2, .bit-comments-list .comment.depth-3, .bit-comments-list .comment.depth-4').css({
            'margin-left': '2em',
            'border-left': '2px solid var(--bitstream-accent, #2c6e49)',
            'padding-left': '1em',
            'background': '#fafafa'
        });

        jQuery('.bit-comments-list .comment.depth-2 > .comment-body, .bit-comments-list .comment.depth-3 > .comment-body, .bit-comments-list .comment.depth-4 > .comment-body').css({
            'border-top': 'none',
            'margin-top': '0',
            'padding-top': '0'
        });
    }

    function bindTimelineEvents() {
        const feed = document.querySelector('.bitstream-feed');
        if (!feed) return;

        const isInfiniteScroll = feed.dataset.infiniteScroll === 'true';
        const scrollTrigger = document.querySelector('.bitstream-scroll-trigger');
        const loadMoreButton = document.getElementById('bitstream-load-more');

        // Infinite scroll observer
        if (isInfiniteScroll && scrollTrigger) {
            const observer = new IntersectionObserver((entries) => {
                entries.forEach(entry => {
                    if (entry.isIntersecting && !loading) {
                        loadNextPage();
                    }
                });
            }, {
                rootMargin: '100px'
            });

            observer.observe(scrollTrigger);
        }

        // Load more click
        if (loadMoreButton) {
            loadMoreButton.addEventListener('click', loadNextPage);
        }

        // Delegate timeline card events (likes, timestamp expansions, etc.)
        jQuery(document).ready(function ($) {
            applyCommentStyles();

            document.addEventListener('click', (e) => {
                const timestampEl = e.target.closest('.bit-timestamp');
                if (timestampEl) {
                    e.preventDefault();
                    const fullSpan = timestampEl.querySelector('.bit-timestamp-full');
                    if (fullSpan) {
                        fullSpan.style.display = fullSpan.style.display === 'none' ? 'inline' : 'none';
                    }
                }
            });

            document.querySelectorAll('.bitstream-filter-search').forEach(form => {
                form.addEventListener('submit', (e) => {
                    const input = form.querySelector('input[name="bitstream_search"]');
                    if (!input) return;
                    const value = input.value.trim();
                    if (value.startsWith('#') && value.length > 1) {
                        e.preventDefault();
                        const tag = value.substring(1);
                        const url = new URL(form.action || window.location.href);
                        url.searchParams.delete('bitstream_search');
                        url.searchParams.set('bitstream_hashtag', tag);
                        window.location.href = url.toString();
                    }
                });
            });
        });

        // Click likes
        document.addEventListener('click', (e) => {
            const button = e.target.closest('.bit-like');
            if (!button) return;

            e.preventDefault();
            const postId = button.dataset.postId;
            if (!postId) return;

            if (!window.bitstream_ajax || !bitstream_ajax.ajax_url || !bitstream_ajax.like_nonce) {
                console.error('BitStream: Unable to process like request — missing AJAX configuration.');
                return;
            }

            const storageKey = 'bitstream-liked-' + postId;
            const isLoggedIn = !!bitstream_ajax.is_logged_in;
            const isCurrentlyLiked = button.classList.contains('liked') || (!isLoggedIn && !!localStorage.getItem(storageKey));
            const span = button.querySelector('.bit-like-count') || button.querySelector('span');

            button.disabled = true;


            window.BitStream.ajax('bitstream_like', {
                nonce: bitstream_ajax.like_nonce,
                post_id: postId,
                type: isCurrentlyLiked ? 'unlike' : 'like'
            })
                .then(data => {
                    if (data.success) {
                        const newLikedState = (data.data && typeof data.data.liked === 'boolean') ? data.data.liked : !isCurrentlyLiked;
                        // Signed-in users' likes are stored on the server; visitors' in this browser.
                        if (!isLoggedIn) {
                            if (newLikedState) {
                                localStorage.setItem(storageKey, '1');
                            } else {
                                localStorage.removeItem(storageKey);
                            }
                        }
                        button.classList.toggle('liked', newLikedState);
                        if (span && data.data && typeof data.data.likes !== 'undefined') {
                            span.textContent = data.data.likes;
                        }

                        pulseIcon(button);
                    } else {
                        console.error('BitStream like error:', data.data || 'Failed to update like status.');
                    }
                })
                .catch(err => console.error('BitStream like network error:', err))
                .finally(() => {
                    button.disabled = false;
                });
        });
    }

    function initPushNotifications() {
        const subscribeButtons = document.querySelectorAll('.bitstream-push-subscribe-btn');
        const widgetContainers = document.querySelectorAll('.bitstream-push-widget-container');
        const unsupportedDiv = document.getElementById('bitstream-push-device-unsupported');

        if (subscribeButtons.length > 0) {
            if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
                if (unsupportedDiv) unsupportedDiv.style.display = 'block';
                subscribeButtons.forEach(btn => { btn.style.display = 'none'; });
                widgetContainers.forEach(container => { container.style.display = 'none'; });
            } else {
                widgetContainers.forEach(container => { container.style.display = 'block'; });

                if (Notification.permission === 'denied') {
                    subscribeButtons.forEach(btn => {
                        updateSubscriptionButton(btn, false, true);
                        btn.disabled = false;
                    });
                }

                const swScope = bitstream_ajax.sw_scope || '/bitstream/';
                let getRegistrationPromise;
                if (navigator.serviceWorker.controller) {
                    getRegistrationPromise = navigator.serviceWorker.getRegistration();
                } else {
                    getRegistrationPromise = navigator.serviceWorker.getRegistration(swScope);
                }

                getRegistrationPromise.then(function (registration) {
                    if (!registration && bitstream_ajax.sw_url) {
                        // Same script URL as the head registration: a different URL would
                        // install a second worker that replaces the active one mid-navigation.
                        return navigator.serviceWorker.register(bitstream_ajax.sw_url, {
                            scope: swScope,
                            updateViaCache: 'none'
                        }).then(function (newReg) {
                            return newReg;
                        }).catch(function (err) {
                            return null;
                        });
                    }
                    return registration;
                }).then(function (registration) {
                    if (!registration) {
                        subscribeButtons.forEach(btn => {
                            btn.disabled = false;
                            if (btn.classList.contains('bitstream-filter-link')) {
                                const span = btn.querySelector('span');
                                if (span) span.textContent = 'SW Active Check Failed';
                            } else {
                                btn.textContent = 'Service Worker inactive. Visit homepage feed once.';
                                btn.style.background = '#666';
                            }
                        });
                        return;
                    }

                    registration.pushManager.getSubscription().then(function (subscription) {
                        let isSubscribed = !(subscription === null);
                        subscribeButtons.forEach(btn => {
                            updateSubscriptionButton(btn, isSubscribed);
                            btn.disabled = false;
                        });

                        subscribeButtons.forEach(btn => {
                            btn.addEventListener('click', function (e) {
                                if (btn.tagName.toLowerCase() === 'a') {
                                    e.preventDefault();
                                }

                                subscribeButtons.forEach(b => { b.disabled = true; });

                                if (isSubscribed) {
                                    subscription.unsubscribe().then(function (successful) {
                                        if (successful) {
                                            sendSubscriptionToServer(subscription, 'unsubscribe', function (res) {
                                                if (res.success) {
                                                    isSubscribed = false;
                                                    subscribeButtons.forEach(b => {
                                                        updateSubscriptionButton(b, false);
                                                        b.disabled = false;
                                                    });
                                                } else {
                                                    alert('Failed to remove subscription from server.');
                                                    subscribeButtons.forEach(b => { b.disabled = false; });
                                                }
                                            });
                                        } else {
                                            alert('Failed to unsubscribe from device.');
                                            subscribeButtons.forEach(b => { b.disabled = false; });
                                        }
                                    }).catch(function (err) {
                                        console.error('Error unsubscribing:', err);
                                        subscribeButtons.forEach(b => { b.disabled = false; });
                                    });
                                } else {
                                    if (Notification.permission === 'denied') {
                                        subscribeButtons.forEach(b => {
                                            updateSubscriptionButton(b, false, true);
                                            b.disabled = false;
                                        });
                                        return;
                                    }

                                    const doSubscribe = function () {
                                        const vapidKeyB64 = btn.getAttribute('data-vapid-public');
                                        if (!vapidKeyB64) {
                                            alert('VAPID public key not configured.');
                                            subscribeButtons.forEach(b => { b.disabled = false; });
                                            return;
                                        }

                                        try {
                                            const applicationServerKey = urlBase64ToUint8Array(vapidKeyB64);
                                            registration.pushManager.subscribe({
                                                userVisibleOnly: true,
                                                applicationServerKey: applicationServerKey
                                            }).then(function (newSubscription) {
                                                sendSubscriptionToServer(newSubscription, 'subscribe', function (res) {
                                                    if (res.success) {
                                                        isSubscribed = true;
                                                        subscription = newSubscription;
                                                        subscribeButtons.forEach(b => {
                                                            updateSubscriptionButton(b, true);
                                                            b.disabled = false;
                                                        });
                                                    } else {
                                                        alert('Subscription registration failed on server.');
                                                        newSubscription.unsubscribe();
                                                        subscribeButtons.forEach(b => { b.disabled = false; });
                                                    }
                                                });
                                            }).catch(function (err) {
                                                console.error('Failed to subscribe:', err);
                                                if (err.name === 'NotAllowedError') {
                                                    subscribeButtons.forEach(b => {
                                                        updateSubscriptionButton(b, false, true);
                                                        b.disabled = false;
                                                    });
                                                } else {
                                                    alert('Subscription failed: ' + err.message);
                                                    subscribeButtons.forEach(b => { b.disabled = false; });
                                                }
                                            });
                                        } catch (e) {
                                            console.error('VAPID key parsing error:', e);
                                            subscribeButtons.forEach(b => { b.disabled = false; });
                                        }
                                    };

                                    if (Notification.permission === 'granted') {
                                        doSubscribe();
                                    } else {
                                        Notification.requestPermission().then(function (result) {
                                            if (result === 'granted') {
                                                doSubscribe();
                                            } else {
                                                subscribeButtons.forEach(b => {
                                                    updateSubscriptionButton(b, false, result === 'denied');
                                                    b.disabled = false;
                                                });
                                            }
                                        });
                                    }
                                }
                            });
                        });
                    }).catch(function (err) {
                        console.error('Error getting subscription:', err);
                    });
                });
            }
        }
    }

    function updateSubscriptionButton(btn, isSubscribed, isBlocked) {
        const span = btn.querySelector('span');
        let icon = bsFindIcon(btn);

        if (isBlocked) {
            if (btn.classList.contains('bitstream-filter-link')) {
                if (span) span.textContent = 'Notifications Blocked';
                if (icon) icon = bsSetIcon(icon, 'fa-solid fa-bell-slash');
                btn.style.background = '';
                btn.title = 'Notifications are blocked. Go to your browser\'s site settings to re-enable them.';
            } else {
                btn.textContent = 'Notifications Blocked — Enable in Browser Settings';
                btn.style.background = '#e67e22';
                btn.title = 'Tap to learn how to re-enable notifications for this site in your browser settings.';
            }
            return;
        }

        if (btn.classList.contains('bitstream-filter-link')) {
            if (span) span.textContent = isSubscribed ? 'Mute Notifications' : 'Get Notifications';
            if (icon) icon = bsSetIcon(icon, isSubscribed ? 'fa-solid fa-bell-slash' : 'fa-solid fa-bell');
            btn.style.background = '';
            btn.title = '';
        } else {
            if (isSubscribed) {
                btn.textContent = 'Unsubscribe this Device';
                btn.style.background = '#dc3545';
                btn.style.color = '#fff';
            } else {
                btn.textContent = 'Subscribe this Device';
                btn.style.background = 'var(--bitstream-accent, #2c6e49)';
                btn.style.color = 'var(--bitstream-accent-contrast, #fff)';
            }
            btn.title = '';
        }
    }

    function sendSubscriptionToServer(subscription, action, callback) {
        const payload = subscription.toJSON();
        payload.action = action;

        fetch(bitstream_ajax.ajax_url + '?action=bitstream_save_push_subscription', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        })
            .then(response => response.json())
            .then(data => callback(data))
            .catch(error => {
                console.error('Error saving subscription:', error);
                callback({ success: false });
            });
    }

    function urlBase64ToUint8Array(base64String) {
        const padding = '='.repeat((4 - base64String.length % 4) % 4);
        const base64 = (base64String + padding).replace(/\-/g, '+').replace(/_/g, '/');
        const rawData = window.atob(base64);
        const outputArray = new Uint8Array(rawData.length);
        for (let i = 0; i < rawData.length; ++i) {
            outputArray[i] = rawData.charCodeAt(i);
        }
        return outputArray;
    }

    function initBottomNavAndSheets() {
        const navHome    = document.getElementById('bs-nav-home');
        const navSearch  = document.getElementById('bs-nav-search');
        const navCompose = document.getElementById('bs-compose-fab') || document.getElementById('bs-nav-compose');
        const navDrafts  = document.getElementById('bs-nav-drafts');
        const navMore    = document.getElementById('bs-nav-more');

        const searchScreen  = document.getElementById('bs-search-screen');
        const searchClose   = document.getElementById('bs-search-screen-close');

        const moreSheet     = document.getElementById('bs-more-sheet');
        const moreBackdrop  = document.getElementById('bs-more-backdrop');
        const moreClose     = document.getElementById('bs-more-sheet-close');

        // Before the bottom nav leaves an open composer: ask to discard (or save) a draft that has
        // content, then run onDiscard. Returns false when the question was asked (stop here).
        function leaveComposer(e, onDiscard) {
            const composerEl = document.querySelector('.bitstream-composer');
            if (!composerEl || composerEl.hidden) return true;

            const value = (selector) => {
                const el = composerEl.querySelector(selector);
                return el ? String(el.value || '').trim() : '';
            };
            const hasDraft = value('#bitstream-quick-bit-content-value') !== ''
                || value('#bitstream-composer-rebit-url') !== ''
                || parseInt(value('#bitstream-composer-attachment-id') || '0', 10) > 0
                || value('#bitstream-composer-mood-emotion') !== ''
                || parseInt(value('#bitstream-composer-quote-post-id') || '0', 10) > 0;

            const closeComposer = () => {
                composerEl.hidden = true;
                composerEl.querySelectorAll('.bitstream-composer-modal').forEach(m => m.hidden = true);
            };

            if (!hasDraft) {
                closeComposer();
                return true;
            }

            e.preventDefault();
            showDiscardConfirmation('Are you sure you want to discard your draft?', () => {
                closeComposer();
                if (window.bitstreamClearComposer) window.bitstreamClearComposer();
                onDiscard();
            }, () => {
                const saveBtn = composerEl.querySelector('.bitstream-composer-save-draft-action');
                if (saveBtn) saveBtn.click();
            });
            return false;
        }

        function syncBottomNav() {
            const composerEl = document.querySelector('.bitstream-composer');
            const isComposerOpen = composerEl && !composerEl.hidden;
            const isSearchOpen = searchScreen && !searchScreen.hidden;
            const isMoreOpen = moreSheet && !moreSheet.hidden;
            const fab = document.getElementById('bs-compose-fab');
            const bottomNav = document.querySelector('.bitstream-bottom-nav');
            if (fab) {
                fab.style.display = (isComposerOpen || isSearchOpen || isMoreOpen) ? 'none' : '';
            }
            if (bottomNav) {
                bottomNav.style.display = isComposerOpen ? 'none' : '';
            }
            document.body.classList.toggle('bitstream-composer-open', !!isComposerOpen);
            if (navHome) navHome.classList.toggle('is-active', !isComposerOpen && !isSearchOpen && !isMoreOpen);
            if (navSearch) navSearch.classList.toggle('is-active', isSearchOpen);
            if (navMore) navMore.classList.toggle('is-active', isMoreOpen);
        }
        window.bitstreamSyncBottomNav = syncBottomNav;

        function closeSearch() {
            if (searchScreen) searchScreen.hidden = true;
            syncLikeButtonState(document);
            syncBottomNav();
        }

        function openSearch() {
            closeMore();
            if (searchScreen) searchScreen.hidden = false;
            syncBottomNav();
        }

        if (searchScreen) {
            const urlParams = new URLSearchParams(window.location.search);
            const activeSearch = urlParams.get('bitstream_search');
            if (activeSearch) {
                const searchInput = searchScreen.querySelector('input[type="search"]');
                if (searchInput) searchInput.value = activeSearch;
            }
        }

        function closeMore() {
            if (moreSheet)    moreSheet.hidden    = true;
            if (moreBackdrop) moreBackdrop.hidden = true;
            syncBottomNav();
        }

        window.bitstreamCloseMore = closeMore;
        window.bitstreamCloseSearch = closeSearch;

        function openMore() {
            closeSearch();
            if (moreSheet)    moreSheet.hidden    = false;
            if (moreBackdrop) moreBackdrop.hidden = false;
            syncBottomNav();
        }

        syncBottomNav();

        if (navHome) {
            const feedUrl = navHome.dataset.feedUrl;
            const isOnFeed = feedUrl && window.location.pathname === new URL(feedUrl, window.location.origin).pathname;

            navHome.addEventListener('click', (e) => {
                if (!leaveComposer(e, () => {
                    if (isOnFeed) {
                        executeHomeClick();
                    } else if (feedUrl) {
                        window.location.href = feedUrl;
                    }
                })) return;

                e.preventDefault();
                if (isOnFeed) {
                    executeHomeClick();
                } else if (feedUrl) {
                    window.location.href = feedUrl;
                }

                function executeHomeClick() {
                    closeSearch();
                    closeMore();

                    if (isOnFeed && feedUrl) {
                        window.scrollTo({ top: 0, behavior: 'smooth' });
                        window.history.pushState({}, document.title, feedUrl);
                        
                        fetch(feedUrl)
                            .then(response => response.text())
                            .then(htmlText => {
                                const parser = new DOMParser();
                                const doc = parser.parseFromString(htmlText, 'text/html');
                                const newFeed = doc.querySelector('.bitstream-feed');
                                const currentFeed = document.querySelector('.bitstream-feed');
                                
                                if (newFeed && currentFeed) {
                                    currentFeed.innerHTML = newFeed.innerHTML;
                                    currentFeed.dataset.page = newFeed.dataset.page || '1';
                                    currentFeed.dataset.maxPage = newFeed.dataset.maxPage || '1';
                                    currentFeed.dataset.filterType = 'all';
                                    currentFeed.dataset.filterMonth = '';
                                    currentFeed.dataset.filterSearch = '';
                                    currentFeed.dataset.filterHashtag = '';
                                    currentFeed.dataset.filterEmotion = '';
                                    currentFeed.removeAttribute('data-highlight-bit');
                                    
                                    syncLikeButtonState(currentFeed);
                                    initCommentToggles();
                 parseTimelineCards();
                                }
                                
                                const newLoadMore = doc.getElementById('bitstream-load-more');
                                const currentLoadMore = document.getElementById('bitstream-load-more');
                                if (currentLoadMore) {
                                    currentLoadMore.style.display = newLoadMore ? '' : 'none';
                                    if (newLoadMore) currentLoadMore.textContent = 'Load More';
                                }
                                
                                const currentScrollTrigger = document.querySelector('.bitstream-scroll-trigger');
                                const newScrollTrigger = doc.querySelector('.bitstream-scroll-trigger');
                                if (currentScrollTrigger) {
                                    currentScrollTrigger.style.display = newScrollTrigger ? '' : 'none';
                                }
                                
                                const searchInputs = document.querySelectorAll('form.bitstream-filter-search input[name="bitstream_search"]');
                                searchInputs.forEach(input => input.value = '');
                                
                                const filterLinks = document.querySelectorAll('.bitstream-filter-link');
                                filterLinks.forEach(link => {
                                    const text = link.textContent.trim().toLowerCase();
                                    const isAll = text === 'all' || text === 'all dates';
                                    link.classList.toggle('is-active', isAll);
                                });
                                
                                if (typeof window.bitstreamSyncBottomNav === 'function') window.bitstreamSyncBottomNav();
                            });
                    } else if (feedUrl) {
                        window.scrollTo({ top: 0, behavior: 'smooth' });
                        setTimeout(() => { window.location.href = feedUrl; }, 300);
                    } else {
                        window.scrollTo({ top: 0, behavior: 'smooth' });
                        if (typeof window.bitstreamSyncBottomNav === 'function') window.bitstreamSyncBottomNav();
                    }
                }
            });
        }

        if (navSearch) {
            navSearch.addEventListener('click', (e) => {
                if (!leaveComposer(e, toggleSearch)) return;
                toggleSearch();
            });
        }

        function toggleSearch() {
            if (searchScreen && !searchScreen.hidden) {
                closeSearch();
            } else {
                openSearch();
            }
        }

        if (searchClose) searchClose.addEventListener('click', closeSearch);

        if (navCompose) {
            navCompose.addEventListener('click', (e) => {
                e.preventDefault();
                const composerEl = document.querySelector('.bitstream-composer');
                if (composerEl) {
                    if (!composerEl.hidden) {
                        if (typeof window.bitstreamCloseModal === 'function') {
                            window.bitstreamCloseModal('composer');
                        } else {
                            composerEl.hidden = true;
                            if (typeof window.bitstreamSyncBottomNav === 'function') window.bitstreamSyncBottomNav();
                        }
                    } else {
                        closeSearch();
                        closeMore();
                        composerEl.hidden = false;
                        if (typeof window.bitstreamSyncBottomNav === 'function') window.bitstreamSyncBottomNav();
                        const modalBody = composerEl.querySelector('.bitstream-composer-modal-body');
                        if (modalBody) modalBody.scrollTop = 0;
                        const textarea = composerEl.querySelector('#bitstream-quick-bit-content');
                        setTimeout(() => {
                            if (textarea) textarea.focus({ preventScroll: true });
                        }, 300);
                    }
                } else {
                    const composerBaseUrl = (window.bitstream_ajax && bitstream_ajax.composer_url) ? bitstream_ajax.composer_url : window.location.href;
                    const url = new URL(composerBaseUrl, window.location.origin);
                    url.searchParams.set('composer_tab', 'bit');
                    window.location.href = url.toString();
                }
            });
        }

        if (navDrafts) {
            navDrafts.addEventListener('click', (e) => {
                const composerEl = document.querySelector('.bitstream-composer');
                if (composerEl) {
                    const draftsModal = composerEl.querySelector('.bitstream-composer-modal-drafts');
                    if (draftsModal && !draftsModal.hidden) {
                        e.preventDefault();
                        e.stopPropagation();
                        if (typeof window.bitstreamCloseModal === 'function') {
                            window.bitstreamCloseModal('drafts');
                        } else {
                            draftsModal.hidden = true;
                            composerEl.hidden = true;
                            if (typeof window.bitstreamSyncBottomNav === 'function') window.bitstreamSyncBottomNav();
                        }
                    }
                }
            });
        }

        if (navMore) {
            navMore.addEventListener('click', (e) => {
                if (moreSheet && !moreSheet.hidden) {
                    closeMore();
                    return;
                }

                if (!leaveComposer(e, openMore)) return;

                openMore();
            });
        }

        if (moreClose) moreClose.addEventListener('click', closeMore);
        if (moreBackdrop) {
            moreBackdrop.addEventListener('click', closeMore);
            moreBackdrop.addEventListener('touchstart', (e) => { e.preventDefault(); closeMore(); }, { passive: false });
            moreBackdrop.addEventListener('touchmove', (e) => { e.preventDefault(); closeMore(); }, { passive: false });
            moreBackdrop.addEventListener('wheel', (e) => { e.preventDefault(); closeMore(); }, { passive: false });
        }

        // Standing About Modal
        const aboutTrigger = document.getElementById('bs-more-about-trigger');
        const aboutModal   = document.getElementById('bs-about-modal');

        function openAboutModal() {
            closeMore();
            if (aboutModal) aboutModal.hidden = false;
            if (typeof window.bitstreamSyncBottomNav === 'function') window.bitstreamSyncBottomNav();
        }

        function closeAboutModal() {
            if (aboutModal) aboutModal.hidden = true;
            if (typeof window.bitstreamSyncBottomNav === 'function') window.bitstreamSyncBottomNav();
        }

        if (aboutTrigger) {
            aboutTrigger.addEventListener('click', (e) => {
                e.preventDefault();
                openAboutModal();
            });
        }

        const aboutCloseBtn = document.getElementById('bs-about-modal-close-btn');
        const aboutCancelBtn = document.getElementById('bs-about-modal-cancel-btn');
        const aboutBackdrop = document.getElementById('bs-about-modal-close-backdrop');

        if (aboutCloseBtn)  aboutCloseBtn.addEventListener('click', closeAboutModal);
        if (aboutCancelBtn) aboutCancelBtn.addEventListener('click', closeAboutModal);
        if (aboutBackdrop)  aboutBackdrop.addEventListener('click', closeAboutModal);
    }

    function getHashtags() {
        const allTags = [];
        if (window.bitstream_ajax && bitstream_ajax.hashtags) {
            for (const [tag, count] of Object.entries(bitstream_ajax.hashtags)) {
                allTags.push({ tag, count: parseInt(count, 10) });
            }
        }
        allTags.sort((a, b) => b.count - a.count);
        return allTags;
    }

    const PROTECTED_IMAGE_AREAS = '.bitstream-lightbox, .bit-card-content, .bitstream-gallery, .bitstream-quoted-preview, .bit-rebit-preview, .bitstream-media-preview-item';

    function isProtectedImage(target) {
        return !!target && target.tagName === 'IMG' && !!target.closest(PROTECTED_IMAGE_AREAS);
    }

    function initImageDownloadProtection() {
        document.addEventListener('contextmenu', function (e) {
            if (isProtectedImage(e.target)) {
                e.preventDefault();
            }
        });

        document.addEventListener('dragstart', function (e) {
            if (isProtectedImage(e.target)) {
                e.preventDefault();
            }
        });
    }

    // Quoted bit click navigation
    document.addEventListener('click', (event) => {
        const quotedPreview = event.target.closest('.bitstream-quoted-preview');
        if (quotedPreview) {
            const interactive = event.target.closest('a, button, input, textarea, select, option, audio, video, iframe, [role="button"]');
            if (interactive) return;

            const selection = window.getSelection();
            if (selection && selection.toString().trim() !== '') return;

            const permalink = quotedPreview.dataset.permalink;
            if (permalink) {
                event.preventDefault();
                window.location.href = permalink;
            }
        }
    });

    // Clean up parameters
    function cleanupUrlParams() {
        if (typeof window.history.replaceState !== 'function') return;
        const url = new URL(window.location.href);
        const paramsToRemove = [
            'highlight_draft',
            'highlight_scheduled',
            'open_comments',
            'show_drafts',
            'show_scheduled',
            'show_rebit',
            'focus_composer',
            'quote_post_id',
            'composer_tab',
            'url',
            'shared_url',
            'shared_title',
            'shared_text',
            'share_target',
            'shared_id'
        ];
        let urlChanged = false;
        paramsToRemove.forEach(param => {
            if (url.searchParams.has(param)) {
                url.searchParams.delete(param);
                urlChanged = true;
            }
        });
        if (urlChanged) {
            const newUrl = url.pathname + (url.search ? url.search : '') + url.hash;
            window.history.replaceState({}, document.title, newUrl);
        }
    }

    // Export namespace
    window.BitStream = window.BitStream || {};
    window.BitStream.Timeline = {
        init: function () {
            highlightFromQueryParams();
            if (typeof window.applyMediaDeterrents === 'function') {
                window.applyMediaDeterrents(document);
            }
            initCommentToggles();
            initMediaSession(document);
            makeEmbedsResponsive();
            syncLikeButtonState(document);
            syncArchiveYearState();
            bindTimelineEvents();
            initPushNotifications();
            initBottomNavAndSheets();
            initImageDownloadProtection();
            cleanupUrlParams();
            parseTimelineCards();
            if (typeof parseEmojis === 'function') {
                document.querySelectorAll('.bitstream-emotion-list, .bitstream-feed-sidebar-panel-emotions, .bs-search-section').forEach(el => parseEmojis(el));
            }
        },
        showDeleteConfirmation: showDeleteConfirmation,
        showDiscardConfirmation: showDiscardConfirmation,
        getHashtags: getHashtags
    };
})();
