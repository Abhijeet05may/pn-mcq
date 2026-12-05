/*
 * Day and night switch for the student-facing pages (includes/theme.php).
 * Not assets/js/theme.js, which is the staff side's (theme select,
 * sidebar, drawer).
 * The pick is kept in this browser and read before paint by the small
 * script theme_head() puts in <head>. Any button with data-theme-toggle
 * (or the homepage's #theme-toggle) switches it; the three-way switch's
 * buttons (data-theme-pick: light, dark, system) set it, "system" by
 * forgetting the pick so the device decides again.
 */
(function () {
    'use strict';

    var root = document.documentElement;
    var KEY = 'pn-home-theme';
    var media = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
    var buttons = document.querySelectorAll('[data-theme-toggle], #theme-toggle');
    var picks = document.querySelectorAll('[data-theme-pick]');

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
        var set = root.getAttribute('data-theme');
        var picked = set === 'dark' || set === 'light' ? set : 'system';
        for (var j = 0; j < picks.length; j++) {
            picks[j].setAttribute('aria-pressed', picks[j].getAttribute('data-theme-pick') === picked ? 'true' : 'false');
        }
    }
    function choose(value) {
        if (value === 'dark' || value === 'light') {
            root.setAttribute('data-theme', value);
            try { localStorage.setItem(KEY, value); } catch (e) { /* private window: this visit only */ }
        } else {
            root.removeAttribute('data-theme');
            try { localStorage.removeItem(KEY); } catch (e) { /* private window: this visit only */ }
        }
        label();
    }
    function toggle() {
        choose(current() === 'dark' ? 'light' : 'dark');
    }
    for (var i = 0; i < buttons.length; i++) {
        buttons[i].addEventListener('click', toggle);
    }
    for (var j = 0; j < picks.length; j++) {
        picks[j].addEventListener('click', function () { choose(this.getAttribute('data-theme-pick')); });
    }
    if (media && media.addEventListener) media.addEventListener('change', label);
    label();
})();
