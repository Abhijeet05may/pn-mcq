/*
 * The public pages (includes/public_shell.php): the phone menu, the
 * chapter search, when the floating buttons show, exam tabs, the numbers
 * band, the sample question and the marks calculator. The day/night
 * switch is assets/js/site-theme.js, shared with the student pages.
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

    // ---- the numbers band counts up once it comes into view -----------------
    // The real figure is already in the page; this only animates to it.
    function indian(n) {
        var s = String(n);
        if (s.length <= 3) return s;
        var head = s.slice(0, -3).replace(/\B(?=(\d{2})+(?!\d))/g, ',');
        return head + ',' + s.slice(-3);
    }
    var counters = document.querySelectorAll('[data-count]');
    var still = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if (counters.length && 'IntersectionObserver' in window && !still) {
        var countUp = function (el) {
            var end = parseInt(el.getAttribute('data-count'), 10) || 0;
            var plus = el.getAttribute('data-plus') === '1' ? '+' : '';
            var t0 = null;
            function step(ts) {
                if (t0 === null) t0 = ts;
                var p = Math.min(1, (ts - t0) / 1200);
                var eased = 1 - Math.pow(1 - p, 3);
                el.textContent = indian(Math.round(end * eased)) + (p === 1 ? plus : '');
                if (p < 1) requestAnimationFrame(step);
            }
            requestAnimationFrame(step);
        };
        var seen = new IntersectionObserver(function (entries) {
            entries.forEach(function (en) {
                if (en.isIntersecting) { countUp(en.target); seen.unobserve(en.target); }
            });
        }, { threshold: 0.6 });
        counters.forEach(function (el) { seen.observe(el); });
    }

    // ---- try a question -------------------------------------------------------
    // A sample written for this page, not a question from any test, so its
    // answer may sit in the page. Without the script the solution is still
    // there to open.
    document.querySelectorAll('[data-try]').forEach(function (form) {
        var out = form.querySelector('.h-try-out');
        var sol = form.querySelector('.h-try-sol');
        form.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var picked = form.querySelector('input[type=radio]:checked');
            form.querySelectorAll('.h-try-opts label').forEach(function (l) { l.classList.remove('right', 'wrong'); });
            if (!picked) {
                out.className = 'h-try-out';
                out.textContent = 'Pick an option first.';
                return;
            }
            var right = picked.value === form.getAttribute('data-answer');
            picked.closest('label').classList.add(right ? 'right' : 'wrong');
            out.className = 'h-try-out ' + (right ? 'right' : 'wrong');
            out.textContent = right ? 'Correct. That is +4 in JEE Main.' : 'Not this one. That is −1 in JEE Main. Read the solution below.';
            if (sol) sol.open = true;
        });
    });

    // ---- marks calculator ------------------------------------------------------
    // The marking per exam comes from the option's data attributes, written
    // from the content file, so the page and this agree.
    document.querySelectorAll('[data-calc]').forEach(function (form) {
        var exam = form.querySelector('[name=exam]');
        var right = form.querySelector('[name=right]');
        var wrong = form.querySelector('[name=wrong]');
        var score = form.querySelector('[data-out=score]');
        var max = form.querySelector('[data-out=max]');
        var left = form.querySelector('[data-out=left]');
        var msg = form.querySelector('.h-calc-msg');
        function num(input) { var v = parseInt(input.value, 10); return isNaN(v) || v < 0 ? 0 : v; }
        function run() {
            var o = exam.options[exam.selectedIndex];
            var q = +o.getAttribute('data-q'), plus = +o.getAttribute('data-right'), minus = +o.getAttribute('data-wrong');
            right.max = q; wrong.max = q;
            var r = num(right), w = num(wrong);
            max.textContent = q * plus;
            if (r + w > q) {
                msg.className = 'h-calc-msg bad';
                msg.textContent = 'Right and wrong together cannot be more than ' + q + ' questions.';
                score.textContent = '–'; left.textContent = '–';
                return;
            }
            score.textContent = r * plus - w * minus;
            left.textContent = q - r - w;
            msg.className = 'h-calc-msg';
            msg.textContent = '+' + plus + ' for each right answer, −' + minus + ' for each wrong one, 0 for one left.';
        }
        form.addEventListener('input', run);
        form.addEventListener('submit', function (ev) { ev.preventDefault(); run(); });
        run();
    });
})();
