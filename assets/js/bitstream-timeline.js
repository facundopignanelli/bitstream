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
        window.BitStream.setStatus(document.querySelector('.bitstream-sidebar-composer-status'), msg, isError);
    }

    function showDeleteConfirmation(message, onConfirm) {
        window.BitStream.confirm({ kind: 'delete', title: 'Confirm Delete', confirmLabel: 'Delete', message: message, onConfirm: onConfirm });
    }

    /**
     * Where to go once a bit is deleted: the same page, unless it only showed that bit
     * (its own page, or the feed's ?highlight_bit= view), which would now be empty or a 404.
     */
    function urlAfterDelete(postId) {
        const url = new URL(window.location.href);
        if (document.body.classList.contains('single-bit') && window.bitstream_ajax && bitstream_ajax.feed_url) {
            return bitstream_ajax.feed_url;
        }
        if (parseInt(url.searchParams.get('highlight_bit') || '0', 10) === postId) {
            url.searchParams.delete('highlight_bit');
            url.searchParams.delete('open_comments');
        }
        url.hash = '';
        return url.toString();
    }

    function showDiscardConfirmation(message, onConfirm, onSaveDraft = null) {
        window.BitStream.confirm({ kind: 'discard', title: 'Discard Changes?', confirmLabel: 'Discard', message: message, onConfirm: onConfirm, onSaveDraft: onSaveDraft });
    }

    function highlightFromQueryParams() {
        const params = new URLSearchParams(window.location.search);
        const highlightBit = parseInt(params.get('highlight_bit') || '0', 10);
        const highlightScheduled = parseInt(params.get('highlight_scheduled') || '0', 10);
        const openComments = parseInt(params.get('open_comments') || '0', 10);

        // A bit's own page prints its comments already open: give them the comment form.
        const openedSection = document.querySelector('.bit-comments.open');
        if (openedSection) {
            attachCommentForm(openedSection);
        }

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

    // Share and Quote buttons delegated handling
    document.addEventListener('click', (event) => {
        const shareButton = event.target.closest('.bit-share');
        if (shareButton) {
            event.preventDefault();
            const url = shareButton.dataset.url;
            const title = shareButton.dataset.title || '';
            const card = shareButton.closest('.bit-card');
            if (card) {
                ctx.openShareOptionsModal(card, title, url, shareButton);
            }
            return;
        }

        const quoteButton = event.target.closest('.bit-quote');
        if (quoteButton) {
            event.preventDefault();
            const postId = quoteButton.dataset.postId;
            if (postId && typeof window.BitStream.Composer?.openQuote === 'function') {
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

        if (postId && typeof window.BitStream.Composer?.openEdit === 'function') {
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
            window.BitStream.notify('Delete endpoint is unavailable.', { type: 'error' });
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
                                window.location.href = urlAfterDelete(postId);
                            }, 350);
                        }, 3000);
                    }
                })
                .catch(err => {
                    window.BitStream.notify(err.message || 'Could not delete post.', { type: 'error' });
                    button.classList.remove('is-active');
                });
        });
    });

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
            base: window.BitStream.twemojiBase() || undefined
        });
        container.querySelectorAll('img.emoji').forEach(window.BitStream.emojiFallback);
    }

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
        const isDesktop = !window.BitStream.isMobileLayout();

        archiveYears.forEach(year => {
            if (year.dataset.userToggled === 'true') return;
            if (isDesktop) {
                year.open = year.dataset.defaultOpen === '1';
            } else {
                year.open = false;
            }
        });
    }

    // How far below the screen the next page starts loading, so it is there before the reader
    // reaches the end and the content below the feed (e.g. the theme footer) never jumps on screen.
    const PRELOAD_MARGIN = '0px 0px 1500px 0px';
    let scrollObserver = null;

    // Watch the infinite-scroll trigger again: the observer reports at once if it is still near
    // the screen (it only reports changes, so a short page would otherwise stop loading).
    function rewatchScrollTrigger(trigger, delay) {
        if (!scrollObserver || !trigger) return;
        setTimeout(() => {
            scrollObserver.unobserve(trigger);
            scrollObserver.observe(trigger);
        }, delay || 0);
    }

    function loadNextPage() {
        const feed = document.querySelector('.bitstream-feed');
        if (!feed) return;
        const nextPage = parseInt(feed.dataset.page) + 1;
        const maxPage = parseInt(feed.dataset.maxPage);
        const perPage = parseInt(feed.dataset.perPage || '10', 10) || 10;
        const loadMoreButton = document.getElementById('bitstream-load-more');
        const scrollTrigger = document.querySelector('.bitstream-scroll-trigger');

        if (loading || nextPage > maxPage) return;
        loading = true;

        if (loadMoreButton) {
            loadMoreButton.textContent = 'Loading…';
        }
        if (scrollTrigger) {
            scrollTrigger.classList.add('is-loading');
            scrollTrigger.innerHTML = '<i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i>';
            scrollTrigger.setAttribute('aria-busy', 'true');
        }

        // The page continues after the last bit shown (not at a page number), so a bit posted or
        // deleted while reading neither repeats nor skips one.
        const cards = feed.querySelectorAll(':scope > .bit-card[id^="bit-"]');
        const lastCard = cards.length ? cards[cards.length - 1] : null;

        const formData = new FormData();
        formData.append('action', 'bitstream_load_more');
        formData.append('page', nextPage);
        formData.append('before_id', lastCard ? lastCard.id.replace('bit-', '') : '0');
        formData.append('per_page', String(perPage));
        formData.append('nonce', bitstream_ajax.load_more_nonce);
        formData.append('filter_type', feed.dataset.filterType || 'all');
        formData.append('filter_month', feed.dataset.filterMonth || '');
        formData.append('filter_search', feed.dataset.filterSearch || '');
        formData.append('filter_hashtag', feed.dataset.filterHashtag || '');
        formData.append('filter_emotion', feed.dataset.filterEmotion || '');
        formData.append('highlight_bit', feed.dataset.highlightBit || '0');

        const finish = (hasMore) => {
            loading = false;
            if (scrollTrigger) {
                scrollTrigger.classList.remove('is-loading');
                scrollTrigger.textContent = '';
                scrollTrigger.removeAttribute('aria-busy');
                if (!hasMore) scrollTrigger.style.display = 'none';
            }
            if (loadMoreButton) {
                loadMoreButton.textContent = 'Load More';
                if (!hasMore) loadMoreButton.style.display = 'none';
            }
        };

        window.BitStream.ajax(null, formData, { responseType: 'text' })
            .then(html => {
                const temp = document.createElement('div');
                temp.innerHTML = html;
                const newCards = temp.querySelectorAll(':scope > .bit-card');

                newCards.forEach(card => {
                    // Never show a bit twice (e.g. one already added by the composer).
                    if (card.id && document.getElementById(card.id)) return;
                    feed.appendChild(card);
                });

                syncLikeButtonState(feed);

                feed.dataset.page = nextPage;
                initCommentToggles();
                parseTimelineCards();

                // A short page means there is nothing older left.
                const hasMore = nextPage < maxPage && newCards.length >= perPage;
                finish(hasMore);
                if (hasMore) rewatchScrollTrigger(scrollTrigger);
            })
            .catch(() => {
                finish(true);
                // Infinite scroll: try again a little later (the observer will not fire by itself).
                rewatchScrollTrigger(scrollTrigger, 4000);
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
            scrollObserver = new IntersectionObserver((entries) => {
                entries.forEach(entry => {
                    if (entry.isIntersecting && !loading) {
                        loadNextPage();
                    }
                });
            }, {
                rootMargin: PRELOAD_MARGIN
            });

            scrollObserver.observe(scrollTrigger);
        }

        // Load more click
        if (loadMoreButton) {
            loadMoreButton.addEventListener('click', loadNextPage);
        }

        // Timeline card events: timestamp toggles, the hashtag search shortcut, likes.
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
        window.BitStream.removeUrlParams([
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
        ]);
    }

    // The rest of the timeline (assets/js/timeline/): each part gets the shared helpers on `ctx`
    // and adds the functions init() calls.
    const ctx = { bsFindIcon, bsSetIcon, showDiscardConfirmation, syncLikeButtonState, parseTimelineCards, initCommentToggles };
    ['share', 'media', 'push', 'nav'].forEach((part) => window.BitStream.TimelineParts[part](ctx));

    // Export namespace
    window.BitStream = window.BitStream || {};
    window.BitStream.Timeline = {
        init: function () {
            highlightFromQueryParams();
            window.BitStream.applyMediaDeterrents(document);
            initCommentToggles();
            ctx.initMediaSession(document);
            ctx.makeEmbedsResponsive();
            syncLikeButtonState(document);
            syncArchiveYearState();
            bindTimelineEvents();
            ctx.initPushNotifications();
            ctx.initBottomNavAndSheets();
            initImageDownloadProtection();
            cleanupUrlParams();
            parseTimelineCards();
            document.querySelectorAll('.bitstream-emotion-list, .bitstream-feed-sidebar-panel-emotions, .bs-search-section').forEach(el => parseEmojis(el));
        },
        showDeleteConfirmation: showDeleteConfirmation,
        showDiscardConfirmation: showDiscardConfirmation,
        parseEmojis: parseEmojis
    };
})();
