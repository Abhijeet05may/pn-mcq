/*
 * The reports overview (admin/reports_overview.php): charts grow in as
 * they come into view, the figures count up, every bar and point shows
 * its numbers on hover and keyboard focus, and the students table can be
 * searched. Every number is also in the page as text or a table; nothing
 * here is needed to read it. Less motion is respected.
 */
(function () {
    'use strict';
    var calm = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    /* ---- Charts grow in when seen ---- */
    var charts = document.querySelectorAll('.rc-anim');
    if ('IntersectionObserver' in window && !calm) {
        var io = new IntersectionObserver(function (entries) {
            entries.forEach(function (en) {
                if (en.isIntersecting) { en.target.classList.add('is-in'); io.unobserve(en.target); }
            });
        }, { threshold: 0.15 });
        charts.forEach(function (c) { io.observe(c); });
    } else {
        charts.forEach(function (c) { c.classList.add('is-in'); });
    }

    /* ---- Figures count up ---- */
    document.querySelectorAll('[data-count]').forEach(function (el) {
        var to = parseFloat(el.getAttribute('data-count'));
        var dec = parseInt(el.getAttribute('data-dec') || '0', 10);
        var suffix = el.getAttribute('data-suffix') || '', prefix = el.getAttribute('data-prefix') || '';
        // en-US grouping, as the page's own PHP number_format writes it.
        var fmt = function (v) { return prefix + v.toLocaleString('en-US', { minimumFractionDigits: dec, maximumFractionDigits: dec }) + suffix; };
        if (calm || isNaN(to)) return;
        var start = null, dur = 900;
        el.textContent = fmt(0);
        function step(ts) {
            if (start === null) start = ts;
            var t = Math.min(1, (ts - start) / dur);
            var eased = 1 - Math.pow(1 - t, 3);
            el.textContent = fmt(to * eased);
            if (t < 1) requestAnimationFrame(step); else el.textContent = fmt(to);
        }
        requestAnimationFrame(step);
    });

    /* ---- One tooltip for every mark: the value first, then what it is ---- */
    var tip = document.getElementById('rc-tip');
    function show(el, x, y) {
        var v = el.getAttribute('data-v'), l = el.getAttribute('data-l');
        if (!v || !tip) return;
        tip.textContent = '';
        var b = document.createElement('b');
        b.textContent = v;
        var s = document.createElement('span');
        s.textContent = l || '';
        tip.appendChild(b);
        tip.appendChild(s);
        tip.hidden = false;
        var w = tip.offsetWidth, h = tip.offsetHeight;
        var left = Math.min(window.innerWidth - w - 8, Math.max(8, x - w / 2));
        var top = y - h - 12;
        if (top < 8) top = y + 16;
        tip.style.left = left + 'px';
        tip.style.top = top + 'px';
    }
    function hide() { if (tip) tip.hidden = true; }
    function fromPointer(e) { show(e.currentTarget, e.clientX, e.clientY); }
    function fromFocus(e) {
        var r = e.currentTarget.getBoundingClientRect();
        show(e.currentTarget, r.left + r.width / 2, r.top);
    }
    document.querySelectorAll('.rc-col, .rb-row').forEach(function (el) {
        el.addEventListener('pointermove', fromPointer);
        el.addEventListener('pointerleave', hide);
        el.addEventListener('focus', fromFocus);
        el.addEventListener('blur', hide);
    });

    /* ---- The line chart: a hairline finds the nearest point ---- */
    document.querySelectorAll('[data-line]').forEach(function (wrap) {
        var hair = wrap.querySelector('.rl-hair'), dot = wrap.querySelector('.rl-hover');
        function at(span) {
            hair.style.left = span.getAttribute('data-x') + '%';
            hair.hidden = false;
            var y = span.getAttribute('data-y');
            if (y !== '') {
                dot.style.left = span.getAttribute('data-x') + '%';
                dot.style.top = y + '%';
                dot.hidden = false;
            } else {
                dot.hidden = true;
            }
        }
        function off() { hair.hidden = true; dot.hidden = true; hide(); }
        wrap.querySelectorAll('.rl-hits span').forEach(function (span) {
            span.addEventListener('pointermove', function (e) {
                at(span);
                var r = dot.hidden ? span.getBoundingClientRect() : dot.getBoundingClientRect();
                show(span, dot.hidden ? e.clientX : r.left + r.width / 2, dot.hidden ? e.clientY : r.top);
            });
            span.addEventListener('focus', function () {
                at(span);
                var r = (dot.hidden ? span : dot).getBoundingClientRect();
                show(span, r.left + r.width / 2, r.top);
            });
            span.addEventListener('blur', off);
        });
        wrap.addEventListener('pointerleave', off);
    });
    window.addEventListener('scroll', hide, { passive: true });

    /* ---- Find a student ---- */
    var q = document.getElementById('rp-student-q');
    if (q) {
        q.addEventListener('input', function () {
            var w = q.value.trim().toLowerCase();
            document.querySelectorAll('#rp-students tbody tr').forEach(function (tr) {
                tr.hidden = w !== '' && (tr.getAttribute('data-text') || '').indexOf(w) === -1;
            });
        });
    }
})();
