/*
 * Public homepage (index.php): day/night switch, the phone menu, the
 * chapter search, and when the floating buttons show.
 *
 * Everything on the page works without this file; it only adds
 * conveniences. The chosen theme is kept in this browser's
 * localStorage, read before the page paints by the small script in
 * <head>.
 */
(function () {
    'use strict';

    var root = document.documentElement;
    var KEY = 'pn-home-theme';

    // ---- day and night ------------------------------------------------
    var themeBtn = document.getElementById('theme-toggle');
    var media = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;

    function current() {
        var set = root.getAttribute('data-theme');
        if (set === 'dark' || set === 'light') return set;
        return media && media.matches ? 'dark' : 'light';
    }
    function label() {
        if (!themeBtn) return;
        var dark = current() === 'dark';
        themeBtn.setAttribute('aria-label', dark ? 'Switch to day mode' : 'Switch to night mode');
        themeBtn.setAttribute('title', dark ? 'Day mode' : 'Night mode');
    }
    if (themeBtn) {
        themeBtn.addEventListener('click', function () {
            var next = current() === 'dark' ? 'light' : 'dark';
            root.setAttribute('data-theme', next);
            try { localStorage.setItem(KEY, next); } catch (e) { /* private window: this visit only */ }
            label();
        });
        if (media && media.addEventListener) media.addEventListener('change', label);
        label();
    }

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

    // A link to an answer inside a folded section opens it.
    function openTarget() {
        if (!location.hash) return;
        var el = document.getElementById(location.hash.slice(1));
        var d = el && el.closest('details');
        if (d) d.open = true;
    }
    window.addEventListener('hashchange', openTarget);
    openTarget();
})();
