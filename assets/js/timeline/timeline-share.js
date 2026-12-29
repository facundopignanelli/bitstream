(function () {
    /**
     * Sharing a bit: the share popover (copy link, native share, share as image) and the
     * "Share as Image" capture (html-to-image, loaded on first use) with its preview dialog.
     *
     * Part of the timeline (assets/js/bitstream-timeline.js): run once by that script with the
     * shared context `ctx` (the helpers the parts share); the functions it puts on `ctx` are
     * called from there.
     */
    window.BitStream = window.BitStream || {};
    window.BitStream.TimelineParts = window.BitStream.TimelineParts || {};
    window.BitStream.TimelineParts.share = function (ctx) {
        let _htmlToImageLoaded = false;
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
        // The play button drawn over videos and embeds in a shared image (inline styles: the clone is
        // rendered to a picture, and this is always-dark/light media UI).
        function sharePlayOverlay() {
            const overlay = document.createElement('div');
            overlay.style.cssText = 'position:absolute;top:0;left:0;right:0;bottom:0;display:flex;align-items:center;justify-content:center;pointer-events:none;';
            const circle = document.createElement('div');
            circle.style.cssText = 'width:50px;height:50px;background:rgba(255,255,255,0.9);border-radius:50%;display:flex;align-items:center;justify-content:center;box-shadow:0 4px 12px rgba(0,0,0,0.25);';
            circle.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24" fill="#1e293b"><path d="M8 5v14l11-7z"/></svg>';
            overlay.appendChild(circle);
            return overlay;
        }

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

                videoReplaceContainer.appendChild(img);
                videoReplaceContainer.appendChild(sharePlayOverlay());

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

                iframeReplaceContainer.appendChild(sharePlayOverlay());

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
                    skipFonts: !fontEmbedCSS,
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
            modal.hidden = true;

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
                        <button type="button" id="bitstream-share-copy-link" class="bitstream-composer-modal-cancel">
                            <i class="fa-solid fa-link" aria-hidden="true"></i>Copy Link
                        </button>
                        <button type="button" id="bitstream-share-download" class="bitstream-composer-modal-confirm">
                            <i class="fa-solid fa-download" aria-hidden="true"></i>Download
                        </button>
                    </footer>
                </div>`;

            document.body.appendChild(modal);
            window.BitStream.modal(modal, {
                onClose: () => setTimeout(() => { modal.remove(); URL.revokeObjectURL(imgUrl); }, 300)
            }).open();

            modal.querySelector('#bitstream-share-download').addEventListener('click', () => {
                const a = document.createElement('a');
                a.href = imgUrl;
                a.download = `bit-${Date.now()}.png`;
                a.click();
            });

            const copyBtn = modal.querySelector('#bitstream-share-copy-link');
            copyBtn.addEventListener('click', () => {
                window.BitStream.copyText(url).then(() => {
                    copyBtn.innerHTML = '<i class="fa-solid fa-check" aria-hidden="true"></i>Copied!';
                    setTimeout(() => {
                        copyBtn.innerHTML = '<i class="fa-solid fa-link" aria-hidden="true"></i>Copy Link';
                    }, 1800);
                });
            });
        }

        // --- Share options popover (replaces modal for the initial two-option picker) ---
        let activeSharePopover = null;
        let stopShareDismiss = null;

        function closeSharePopover() {
            if (activeSharePopover) {
                activeSharePopover.remove();
                activeSharePopover = null;
            }
            if (stopShareDismiss) {
                stopShareDismiss();
                stopShareDismiss = null;
            }
            window.removeEventListener('scroll', closeSharePopover, true);
            window.removeEventListener('resize', closeSharePopover);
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
            const popW = 220;
            const pos = window.BitStream.placePopup(shareButton.getBoundingClientRect(), popW, popover.offsetHeight || 110, { prefer: 'above', gap: 8, margin: 8 });
            const top = pos.top;
            const left = pos.left;
            const fitsAbove = pos.above;

            popover.style.top = `${top}px`;
            popover.style.left = `${left}px`;
            popover.style.width = `${popW}px`;
            popover.style.transformOrigin = fitsAbove ? 'bottom right' : 'top right';

            // Animate in
            requestAnimationFrame(() => popover.classList.add('is-visible'));

            // Close on click outside, scroll, or resize
            // (presses on a share button are left to its own toggle)
            stopShareDismiss = window.BitStream.onDismiss(popover, closeSharePopover, { ignore: '.bit-share' });
            setTimeout(() => {
                window.addEventListener('scroll', closeSharePopover, true);
                window.addEventListener('resize', closeSharePopover);
            }, 0);

            // Share Link
            popover.querySelector('#bs-share-link-btn').addEventListener('click', async () => {
                closeSharePopover();
                if (navigator.share) {
                    try { await navigator.share({ title, url }); } catch (_) { /* cancelled */ }
                } else {
                    await window.BitStream.copyText(url);
                    const shareIcon = ctx.bsFindIcon(shareButton);
                    if (shareIcon) {
                        const check = ctx.bsSetIcon(shareIcon, 'fa-solid fa-check');
                        setTimeout(() => { if (check && check.isConnected) check.replaceWith(shareIcon); }, 1500);
                    }
                }
            });

            // Share as Image
            popover.querySelector('#bs-share-image-btn').addEventListener('click', async () => {
                ctx.bsSetIcon(ctx.bsFindIcon(popover, '#bs-share-image-btn'), 'fa-solid fa-spinner fa-spin');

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
                        if (!blob) throw new Error('Empty picture');
                    } catch (err) {
                        closeSharePopover();
                        console.error('BitStream: card capture failed', err);
                        window.BitStream.notify('Could not make the image. Please try again.', { type: 'error' });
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

                await window.BitStream.copyText(url);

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

        Object.assign(ctx, { openShareOptionsModal });
    };
})();
