/*
 * The posters carousel (includes/poster_carousel.php). The slides are a
 * row the browser scrolls with snap points, so a swipe or a trackpad
 * works on its own; this adds arrows, dots and turning every few
 * seconds. Turning stops for good when the student presses pause, and
 * for a moment while the pointer or keyboard focus is on it or the tab
 * is hidden. Someone who asked for less motion starts paused.
 */
(function () {
    'use strict';

    var DELAY = 5000;
    var still = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    document.querySelectorAll('[data-carousel]').forEach(function (box) {
        var track = box.querySelector('.pc-track');
        var slides = box.querySelectorAll('.pc-slide');
        var dots = box.querySelectorAll('[data-pc-dot]');
        var play = box.querySelector('[data-pc-play]');
        if (!track || slides.length < 2) return;

        box.querySelectorAll('[hidden]').forEach(function (el) { el.hidden = false; });
        box.classList.add('pc-ready');

        var at = 0, timer = null, stopped = still, held = false;

        function index() { return Math.round(track.scrollLeft / Math.max(1, track.clientWidth)); }
        function go(i, smooth) {
            at = (i + slides.length) % slides.length;
            track.scrollTo({ left: at * track.clientWidth, behavior: smooth === false || still ? 'auto' : 'smooth' });
            mark();
        }
        function mark() {
            dots.forEach(function (d, i) {
                if (i === at) d.setAttribute('aria-current', 'true'); else d.removeAttribute('aria-current');
            });
            slides.forEach(function (s, i) { s.setAttribute('aria-hidden', i === at ? 'false' : 'true'); });
            slides.forEach(function (s, i) {
                s.querySelectorAll('a').forEach(function (a) { a.tabIndex = i === at ? 0 : -1; });
            });
        }
        function tick() {
            clearTimeout(timer);
            if (stopped || held || document.hidden) return;
            timer = setTimeout(function () { go(at + 1); tick(); }, DELAY);
        }
        function setStopped(s) {
            stopped = s;
            box.classList.toggle('pc-stopped', s);
            if (play) play.setAttribute('aria-label', s ? 'Start the posters turning' : 'Stop the posters turning');
            // While it turns, a screen reader is not interrupted; once
            // stopped, a change the student makes is read out.
            track.setAttribute('aria-live', s ? 'polite' : 'off');
            tick();
        }

        box.querySelector('[data-pc-prev]').addEventListener('click', function () { go(at - 1); tick(); });
        box.querySelector('[data-pc-next]').addEventListener('click', function () { go(at + 1); tick(); });
        dots.forEach(function (d) {
            d.addEventListener('click', function () { go(parseInt(d.getAttribute('data-pc-dot'), 10)); tick(); });
        });
        if (play) play.addEventListener('click', function () { setStopped(!stopped); });

        var settle = null;
        track.addEventListener('scroll', function () {
            clearTimeout(settle);
            settle = setTimeout(function () {
                var i = index();
                if (i !== at) { at = i; mark(); tick(); }
            }, 120);
        }, { passive: true });

        function hold(h) { held = h; tick(); }
        box.addEventListener('mouseenter', function () { hold(true); });
        box.addEventListener('mouseleave', function () { hold(false); });
        box.addEventListener('focusin', function () { hold(true); });
        box.addEventListener('focusout', function (ev) { if (!box.contains(ev.relatedTarget)) hold(false); });
        document.addEventListener('visibilitychange', tick);
        window.addEventListener('resize', function () { go(at, false); });

        box.addEventListener('keydown', function (ev) {
            if (ev.key === 'ArrowRight') { go(at + 1); ev.preventDefault(); }
            if (ev.key === 'ArrowLeft') { go(at - 1); ev.preventDefault(); }
        });

        mark();
        setStopped(stopped);
    });
})();
