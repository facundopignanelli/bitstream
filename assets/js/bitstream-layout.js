/**
 * BitStream feed layout: one column (`.is-narrow`) when the theme leaves too little room for three,
 * whatever the screen size, and the button that then opens the sidebars. The first measurement is
 * made while the page loads (BitStream_Theme_Compat::print_layout_start()).
 */
(function () {
    'use strict';

    document.querySelectorAll('.bitstream-feed-layout').forEach(layout => {
        const min = Number(layout.dataset.threeColumnMin) || 0;
        const measure = () => layout.classList.toggle('is-narrow', layout.clientWidth < min);
        measure();
        if (typeof ResizeObserver === 'function') {
            new ResizeObserver(measure).observe(layout);
        } else {
            window.addEventListener('resize', measure);
        }

        const toggle = layout.querySelector('.bitstream-sidebar-toggle');
        if (!toggle) return;
        toggle.addEventListener('click', () => {
            const open = layout.classList.toggle('is-sidebar-open');
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
    });
})();
