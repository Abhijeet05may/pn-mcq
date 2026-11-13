/*
 * Public homepage (index.php): the phone menu, the chapter search, and
 * when the floating buttons show. The day/night switch is
 * assets/js/site-theme.js, shared with the student pages.
 *
 * Everything on the page works without this file; it only adds
 * conveniences.
 */
(function () {
    'use strict';

    // Day and night: assets/js/site-theme.js, shared with the student pages.

    // ---- phone menu -----------------------------------------------------
    var menuBtn = document.getElementById('menu-toggle');
    var menu = document.getElementById('menu-panel');
    function setMenu(open) {
        if (!menuBtn || !menu) return;
        menu.hidden = !open;
        menuBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        menuBtn.setAttribute('aria-label', open ? 'Close the menu' : 'Open the menu');
    }
    if (menuBtn && menu) {
        menuBtn.addEventListener('click', function () { setMenu(menu.hidden); });
        menu.addEventListener('click', function (ev) {
            if (ev.target.closest('a')) setMenu(false);
        });
        document.addEventListener('keydown', function (ev) {
            if (ev.key === 'Escape' && !menu.hidden) { setMenu(false); menuBtn.focus(); }
        });
    }

    // ---- chapter search -------------------------------------------------
    var search = document.getElementById('chapter-search');
    if (search) {
        var groups = document.querySelectorAll('.h-chgroup');
        var none = document.getElementById('chapter-none');
        search.addEventListener('input', function () {
            var q = search.value.trim().toLowerCase();
            var shown = 0;
            groups.forEach(function (g) {
                var inGroup = 0;
                g.querySelectorAll('li').forEach(function (li) {
                    var hit = q === '' || li.firstElementChild.textContent.toLowerCase().indexOf(q) !== -1;
                    li.hidden = !hit;
                    if (hit) inGroup++;
                });
                g.hidden = inGroup === 0;
                shown += inGroup;
            });
            if (none) none.hidden = shown !== 0;
        });
    }

    // ---- floating buttons ---------------------------------------------------
    // The dock and "back to top" appear once the start form (or, without
    // it, the hero's own buttons) is out of view, so the same way in is
    // never on screen twice.
    var dock = document.getElementById('dock');
    var top = document.querySelector('.h-fab-top');
    var heroActions = document.getElementById('start') || document.getElementById('hero-actions');
    function show(on) {
        if (dock) dock.classList.toggle('show', on);
        if (top) top.classList.toggle('show', on);
    }
    if (heroActions && 'IntersectionObserver' in window) {
        new IntersectionObserver(function (entries) {
            show(!entries[0].isIntersecting && entries[0].boundingClientRect.top < 0);
        }).observe(heroActions);
    } else {
        show(true);
    }

    // ---- exam tabs ---------------------------------------------------------
    // Without this file every exam is shown one under another.
    var tabs = document.querySelectorAll('[data-exam-tab]');
    function showExam(id) {
        var found = false;
        tabs.forEach(function (t) {
            var on = t.getAttribute('data-exam-tab') === id;
            t.setAttribute('aria-selected', on ? 'true' : 'false');
            t.tabIndex = on ? 0 : -1;
            found = found || on;
        });
        if (!found) return false;
        document.querySelectorAll('.h-xpane').forEach(function (p) { p.classList.toggle('on', p.id === id); });
        return true;
    }
    tabs.forEach(function (t, i) {
        t.addEventListener('click', function () { showExam(t.getAttribute('data-exam-tab')); });
        t.addEventListener('keydown', function (ev) {
            var step = ev.key === 'ArrowRight' ? 1 : ev.key === 'ArrowLeft' ? -1 : 0;
            if (!step) return;
            var next = tabs[(i + step + tabs.length) % tabs.length];
            next.focus();
            showExam(next.getAttribute('data-exam-tab'));
        });
    });

    // A link to an exam opens its tab; one to an answer inside a folded
    // section opens it.
    function openTarget() {
        if (!location.hash) return;
        var id = location.hash.slice(1);
        if (showExam(id)) {
            var pane = document.getElementById(id);
            if (pane) pane.scrollIntoView({ block: 'start' });
            return;
        }
        var el = document.getElementById(id);
        var d = el && el.closest('details');
        if (d) d.open = true;
    }
    window.addEventListener('hashchange', openTarget);
    openTarget();
})();
