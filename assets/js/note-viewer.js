/*
 * Study notes reader (student/note.php). Draws a PDF page by page with
 * PDF.js (assets/vendor/pdfjs, self-hosted), only the pages near the
 * screen, at the width of the column and the screen's sharpness. Each
 * page carries the reader's name faintly across it (data-mark).
 *
 * isEvalSupported is off: PDF.js 3.x could be made to run a font's code
 * (CVE-2024-4367); with it off, fonts are drawn without eval.
 */
(function () {
    'use strict';
    var box = document.getElementById('nv-pages');
    if (!box) return;
    var count = document.getElementById('nv-count');
    var lib = window.pdfjsLib;

    function say(text) {
        box.textContent = '';
        var p = document.createElement('p');
        p.className = 'nv-msg';
        p.textContent = text;
        box.appendChild(p);
        if (count) count.textContent = '';
    }
    if (!lib) { say('The reader did not load. Reload the page.'); return; }
    lib.GlobalWorkerOptions.workerSrc = box.getAttribute('data-worker');

    var mark = box.getAttribute('data-mark') || '';
    var doc = null, ratio = 1.414, zoom = 1, pages = [], drawn = {}, busy = {};

    box.addEventListener('contextmenu', function (e) { e.preventDefault(); });

    function width() {
        var w = Math.max(240, box.clientWidth - 24);
        return Math.round(Math.min(w, 1000) * zoom);
    }

    function markLayer() {
        var m = document.createElement('div');
        m.className = 'nv-mark';
        m.setAttribute('aria-hidden', 'true');
        for (var i = 0; i < 10; i++) {
            var s = document.createElement('span');
            s.textContent = mark;
            m.appendChild(s);
        }
        return m;
    }

    function size(el) {
        var w = width();
        el.style.width = w + 'px';
        el.style.height = Math.round(w * (parseFloat(el.getAttribute('data-ratio')) || ratio)) + 'px';
    }

    function draw(el) {
        var n = parseInt(el.getAttribute('data-n'), 10);
        var key = n + '@' + zoom + '@' + width();
        if (drawn[n] === key || busy[n]) return;
        busy[n] = true;
        doc.getPage(n).then(function (page) {
            var one = page.getViewport({ scale: 1 });
            el.setAttribute('data-ratio', String(one.height / one.width));
            size(el);
            var css = width() / one.width;
            var dpr = Math.min(window.devicePixelRatio || 1, 2);
            var vp = page.getViewport({ scale: css * dpr });
            var canvas = el.querySelector('canvas') || document.createElement('canvas');
            canvas.width = Math.floor(vp.width);
            canvas.height = Math.floor(vp.height);
            if (!canvas.parentNode) el.insertBefore(canvas, el.firstChild);
            return page.render({ canvasContext: canvas.getContext('2d'), viewport: vp }).promise;
        }).then(function () {
            drawn[n] = key;
        }, function () {
            drawn[n] = null;
        }).then(function () {
            busy[n] = false;
            // Zoomed while drawing: draw again at the new size.
            if (drawn[n] !== n + '@' + zoom + '@' + width() && near(el)) draw(el);
        });
    }

    function near(el) {
        var r = el.getBoundingClientRect();
        return r.bottom > -window.innerHeight && r.top < window.innerHeight * 2;
    }

    var watch = 'IntersectionObserver' in window ? new IntersectionObserver(function (list) {
        list.forEach(function (x) { if (x.isIntersecting) draw(x.target); });
    }, { rootMargin: '800px 0px' }) : null;

    function build() {
        box.textContent = '';
        pages = [];
        for (var i = 1; i <= doc.numPages; i++) {
            var el = document.createElement('div');
            el.className = 'nv-page';
            el.setAttribute('data-n', String(i));
            el.setAttribute('aria-label', 'Page ' + i);
            el.appendChild(markLayer());
            size(el);
            box.appendChild(el);
            pages.push(el);
            if (watch) watch.observe(el); else draw(el);
        }
        where();
    }

    function relayout() {
        pages.forEach(size);
        pages.forEach(function (el) { if (near(el)) draw(el); });
        where();
    }

    // "Page 3 of 12": the page whose middle is nearest the top third of the screen.
    function where() {
        if (!count || !pages.length) return;
        var line = window.innerHeight / 3, best = 1, gap = Infinity;
        pages.forEach(function (el, i) {
            var r = el.getBoundingClientRect();
            var d = Math.abs((r.top + r.bottom) / 2 - line);
            if (d < gap) { gap = d; best = i + 1; }
        });
        count.textContent = 'Page ' + best + ' of ' + pages.length;
    }

    document.querySelectorAll('[data-zoom]').forEach(function (b) {
        b.addEventListener('click', function () {
            var step = parseInt(b.getAttribute('data-zoom'), 10);
            zoom = step === 0 ? 1 : Math.max(0.5, Math.min(3, Math.round((zoom + step * 0.25) * 100) / 100));
            relayout();
        });
    });
    var t = null;
    window.addEventListener('resize', function () { clearTimeout(t); t = setTimeout(relayout, 200); });
    window.addEventListener('scroll', function () { window.requestAnimationFrame(where); }, { passive: true });

    lib.getDocument({ url: box.getAttribute('data-src'), withCredentials: true, isEvalSupported: false }).promise.then(function (pdf) {
        doc = pdf;
        return pdf.getPage(1).then(function (p) {
            var v = p.getViewport({ scale: 1 });
            ratio = v.height / v.width;
        });
    }).then(build, function () {
        say('This note could not be opened. Reload the page; if it still fails, tell your teacher.');
    });
})();
