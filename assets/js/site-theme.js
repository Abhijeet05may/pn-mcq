/*
 * Day and night switch for the student-facing pages (includes/theme.php).
 * Not assets/js/theme.js, which is the staff side's (theme select,
 * sidebar, drawer).
 * The pick is kept in this browser and read before paint by the small
 * script theme_head() puts in <head>. Any button with data-theme-toggle
 * (or the homepage's #theme-toggle) switches it.
 */
(function () {
    'use strict';

    var root = document.documentElement;
    var KEY = 'pn-home-theme';
    var media = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
    var buttons = document.querySelectorAll('[data-theme-toggle], #theme-toggle');

    function current() {
        var set = root.getAttribute('data-theme');
        if (set === 'dark' || set === 'light') return set;
        return media && media.matches ? 'dark' : 'light';
    }
    function label() {
        var dark = current() === 'dark';
        for (var i = 0; i < buttons.length; i++) {
            buttons[i].setAttribute('aria-label', dark ? 'Switch to day mode' : 'Switch to night mode');
            buttons[i].setAttribute('title', dark ? 'Day mode' : 'Night mode');
        }
    }
    function toggle() {
        var next = current() === 'dark' ? 'light' : 'dark';
        root.setAttribute('data-theme', next);
        try { localStorage.setItem(KEY, next); } catch (e) { /* private window: this visit only */ }
        label();
    }
    for (var i = 0; i < buttons.length; i++) {
        buttons[i].addEventListener('click', toggle);
    }
    if (media && media.addEventListener) media.addEventListener('change', label);
    label();
})();
