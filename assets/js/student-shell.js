/*
 * The student sidebar (includes/student_shell.php): folding it to icons
 * from 900px (kept in this browser as 'pn-s-side', read before paint by
 * the shell's <head>), and opening it as a drawer below that. The pages
 * work without it: the tab bar and every link are plain HTML.
 */
(function () {
    'use strict';

    var root = document.documentElement;
    var opener = document.querySelector('[data-drawer-open]');

    function setDrawer(open) {
        root.classList.toggle('s-drawer-open', open);
        if (opener) opener.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (open) {
            var first = document.querySelector('.s-sidebar .s-side-nav a');
            if (first) first.focus();
        } else if (opener && document.activeElement && document.activeElement.closest('.s-sidebar')) {
            opener.focus();
        }
    }

    if (opener) opener.addEventListener('click', function () { setDrawer(true); });
    document.querySelectorAll('[data-drawer-close]').forEach(function (el) {
        el.addEventListener('click', function () { setDrawer(false); });
    });
    document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape' && root.classList.contains('s-drawer-open')) setDrawer(false);
    });
    // A link to "#results" on the page already open does not reload it.
    document.querySelectorAll('.s-sidebar a').forEach(function (a) {
        a.addEventListener('click', function () { setDrawer(false); });
    });

    var fold = document.querySelector('[data-side-fold]');
    function foldLabel() {
        if (!fold) return;
        var mini = root.classList.contains('s-mini');
        fold.setAttribute('aria-label', mini ? 'Open the menu out' : 'Fold the menu');
        fold.setAttribute('title', mini ? 'Open the menu out' : 'Fold the menu');
        fold.setAttribute('aria-expanded', mini ? 'false' : 'true');
    }
    if (fold) {
        fold.addEventListener('click', function () {
            var mini = root.classList.toggle('s-mini');
            try { localStorage.setItem('pn-s-side', mini ? 'mini' : 'full'); } catch (e) { /* this visit only */ }
            foldLabel();
        });
        foldLabel();
    }
})();
