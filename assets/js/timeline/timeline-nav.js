(function () {
    /**
     * Mobile navigation: the bottom nav bar, the Search screen, the More sheet and the About
     * dialog, and asking before the nav leaves a composer with unsaved text.
     *
     * Part of the timeline (assets/js/bitstream-timeline.js): run once by that script with the
     * shared context `ctx` (the helpers the parts share); the functions it puts on `ctx` are
     * called from there.
     */
    window.BitStream = window.BitStream || {};
    window.BitStream.TimelineParts = window.BitStream.TimelineParts || {};
    window.BitStream.TimelineParts.nav = function (ctx) {
        function initBottomNavAndSheets() {
            const navHome    = document.getElementById('bs-nav-home');
            const navSearch  = document.getElementById('bs-nav-search');
            const navCompose = document.getElementById('bs-compose-fab');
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
                window.BitStream.Composer.confirmDiscard(() => {
                    closeComposer();
                    window.BitStream.Composer.discard();
                    onDiscard();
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
            window.BitStream.Timeline.syncBottomNav = syncBottomNav;

            function closeSearch() {
                if (searchScreen) searchScreen.hidden = true;
                ctx.syncLikeButtonState(document);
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

            window.BitStream.Timeline.closeMore = closeMore;
            window.BitStream.Timeline.closeSearch = closeSearch;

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
                                .then(response => {
                                    if (!response.ok) throw new Error('HTTP ' + response.status);
                                    return response.text();
                                })
                                .then(htmlText => {
                                    const parser = new DOMParser();
                                    const doc = parser.parseFromString(htmlText, 'text/html');
                                    const newFeed = doc.querySelector('.bitstream-feed');
                                    const currentFeed = document.querySelector('.bitstream-feed');

                                    if (newFeed && currentFeed) {
                                        ctx.releaseCommentForm(currentFeed);
                                        currentFeed.innerHTML = newFeed.innerHTML;
                                        currentFeed.dataset.page = newFeed.dataset.page || '1';
                                        currentFeed.dataset.maxPage = newFeed.dataset.maxPage || '1';
                                        currentFeed.dataset.filterType = 'all';
                                        currentFeed.dataset.filterMonth = '';
                                        currentFeed.dataset.filterSearch = '';
                                        currentFeed.dataset.filterHashtag = '';
                                        currentFeed.dataset.filterEmotion = '';
                                        currentFeed.removeAttribute('data-highlight-bit');

                                        ctx.syncLikeButtonState(currentFeed);
                                        ctx.prepareCards(currentFeed);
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

                                    if (typeof window.BitStream.Timeline?.syncBottomNav === 'function') window.BitStream.Timeline?.syncBottomNav();
                                })
                                .catch(() => { window.location.href = feedUrl; });
                        } else if (feedUrl) {
                            window.scrollTo({ top: 0, behavior: 'smooth' });
                            setTimeout(() => { window.location.href = feedUrl; }, 300);
                        } else {
                            window.scrollTo({ top: 0, behavior: 'smooth' });
                            if (typeof window.BitStream.Timeline?.syncBottomNav === 'function') window.BitStream.Timeline?.syncBottomNav();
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
                            if (typeof window.BitStream.Composer?.closeModal === 'function') {
                                window.BitStream.Composer?.closeModal('composer');
                            } else {
                                composerEl.hidden = true;
                                if (typeof window.BitStream.Timeline?.syncBottomNav === 'function') window.BitStream.Timeline?.syncBottomNav();
                            }
                        } else {
                            closeSearch();
                            closeMore();
                            composerEl.hidden = false;
                            if (typeof window.BitStream.Timeline?.syncBottomNav === 'function') window.BitStream.Timeline?.syncBottomNav();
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

            // Escape closes the More sheet or the Search screen (unless a layer above took the press).
            document.addEventListener('keydown', (e) => {
                if (e.key !== 'Escape' || window.BitStream.keyTaken(e)) return;
                if (moreSheet && !moreSheet.hidden) {
                    window.BitStream.takeKey(e);
                    closeMore();
                } else if (searchScreen && !searchScreen.hidden) {
                    window.BitStream.takeKey(e);
                    closeSearch();
                }
            });
            if (moreBackdrop) {
                moreBackdrop.addEventListener('click', closeMore);
                moreBackdrop.addEventListener('touchstart', (e) => { e.preventDefault(); closeMore(); }, { passive: false });
                moreBackdrop.addEventListener('touchmove', (e) => { e.preventDefault(); closeMore(); }, { passive: false });
                moreBackdrop.addEventListener('wheel', (e) => { e.preventDefault(); closeMore(); }, { passive: false });
            }

            // Standing About Modal
            const aboutTrigger = document.getElementById('bs-more-about-trigger');
            const aboutModal   = document.getElementById('bs-about-modal');

            const aboutDialog = aboutModal ? window.BitStream.modal(aboutModal, {
                closeSelector: '#bs-about-modal-close-btn, #bs-about-modal-cancel-btn, #bs-about-modal-close-backdrop',
                onClose: syncBottomNav
            }) : null;

            function openAboutModal() {
                closeMore();
                if (aboutDialog) aboutDialog.open();
                syncBottomNav();
            }

            if (aboutTrigger) {
                aboutTrigger.addEventListener('click', (e) => {
                    e.preventDefault();
                    openAboutModal();
                });
            }
        }

        Object.assign(ctx, { initBottomNavAndSheets });
    };
})();
