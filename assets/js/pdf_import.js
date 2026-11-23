/*
 * Bulk upload, PDF tab (lib/PdfImport.php, qbank/bulk_pdf.php). The PDF is
 * opened here with PDF.js and never sent whole: each ticked page is drawn,
 * sent as a JPEG, read by the AI on the server (one request, one model
 * call), and each figure the AI places is cut from the drawn page and sent
 * as a PNG. Then the preview opens. isEvalSupported stays off (the fix for
 * CVE-2024-4367 in PDF.js 3.x).
 */
(function () {
    'use strict';
    var box = document.getElementById('pdf-import');
    if (!box) return;
    var lib = window.pdfjsLib;
    var progress = document.getElementById('pdf-progress');
    var say = function (text, bad) {
        progress.hidden = false;
        progress.textContent = text;
        progress.className = 'pdf-progress' + (bad ? ' is-bad' : '');
    };
    if (!lib) { say('The PDF reader did not load. Reload the page.', true); return; }
    lib.GlobalWorkerOptions.workerSrc = box.getAttribute('data-worker');

    var endpoint = box.getAttribute('data-endpoint');
    var csrf = box.getAttribute('data-csrf');
    var left = parseInt(box.getAttribute('data-left'), 10) || 0;
    var max = parseInt(box.getAttribute('data-max'), 10) || 100;
    var fileInput = document.getElementById('pdf-file');
    var grid = document.getElementById('pdf-grid');
    var pagesBox = document.getElementById('pdf-pages');
    var summary = document.getElementById('pdf-summary');
    var startBtn = document.getElementById('pdf-start');
    var cancelBtn = document.getElementById('pdf-cancel');
    var doc = null, fileName = '', stopped = false, running = false;

    function post(fields, blob, blobName) {
        var fd = new FormData();
        fd.append('_csrf', csrf);
        Object.keys(fields).forEach(function (k) { fd.append(k, fields[k]); });
        if (blob) fd.append('image', blob, blobName || 'page.jpg');
        return fetch(endpoint, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'The server did not answer properly (' + r.status + ').' }; }); });
    }

    function ticked() {
        return Array.prototype.filter.call(grid.querySelectorAll('input[type=checkbox]'), function (c) { return c.checked; });
    }

    function sum() {
        var n = ticked().length;
        summary.textContent = n + ' of ' + doc.numPages + ' pages ticked: ' + n + ' AI call' + (n === 1 ? '' : 's') + '. '
            + (n > left ? 'Only ' + left + ' pages are left today: untick some.' : left + ' pages are left today.');
        startBtn.disabled = running || n === 0 || n > left || !document.getElementById('pdf-chap').value;
    }

    function drawPage(no, width) {
        return doc.getPage(no).then(function (page) {
            var v1 = page.getViewport({ scale: 1 });
            var vp = page.getViewport({ scale: width / v1.width });
            var canvas = document.createElement('canvas');
            canvas.width = Math.round(vp.width);
            canvas.height = Math.round(vp.height);
            var ctx = canvas.getContext('2d');
            ctx.fillStyle = '#fff'; // a page is white paper; transparent JPEG would be black
            ctx.fillRect(0, 0, canvas.width, canvas.height);
            return page.render({ canvasContext: ctx, viewport: vp }).promise.then(function () { return canvas; });
        });
    }

    function blobOf(canvas, type, quality) {
        return new Promise(function (resolve) { canvas.toBlob(resolve, type, quality); });
    }

    fileInput.addEventListener('change', function () {
        var f = fileInput.files && fileInput.files[0];
        grid.textContent = '';
        pagesBox.hidden = true;
        doc = null;
        if (!f) return;
        fileName = f.name;
        f.arrayBuffer().then(function (buf) {
            return lib.getDocument({ data: new Uint8Array(buf), isEvalSupported: false }).promise;
        }).then(function (pdf) {
            doc = pdf;
            if (pdf.numPages > max) {
                say('This PDF has ' + pdf.numPages + ' pages; at most ' + max + ' are read at a time. Tick the ones to read.', false);
            } else {
                progress.hidden = true;
            }
            for (var i = 1; i <= pdf.numPages; i++) {
                var li = document.createElement('li');
                li.className = 'pdf-page';
                li.innerHTML = '<label class="pdf-tick"><input type="checkbox"' + (i <= max ? ' checked' : '') + ' data-page="' + i + '"> Page ' + i + '</label>'
                    + '<select class="form-control pdf-kind" aria-label="What page ' + i + ' holds"><option value="questions">Questions</option><option value="key">Answer key</option></select>'
                    + '<div class="pdf-thumb" data-thumb="' + i + '"></div>';
                grid.appendChild(li);
            }
            pagesBox.hidden = false;
            sum();
            // Small pictures of the pages, one after another.
            var n = 0;
            (function next() {
                n++;
                if (n > pdf.numPages || n > max) return;
                drawPage(n, 160).then(function (c) {
                    c.setAttribute('aria-hidden', 'true');
                    var t = grid.querySelector('[data-thumb="' + n + '"]');
                    if (t) t.appendChild(c);
                    next();
                }).catch(next);
            })();
        }).catch(function () {
            say('That file could not be opened as a PDF. A password-protected PDF cannot be read here.', true);
        });
    });
    grid.addEventListener('change', sum);
    document.getElementById('pdf-chap').addEventListener('change', function () { if (doc) sum(); });
    box.querySelectorAll('[data-pdf-all]').forEach(function (b) {
        b.addEventListener('click', function () {
            var on = b.getAttribute('data-pdf-all') === '1';
            grid.querySelectorAll('input[type=checkbox]').forEach(function (c, i) { c.checked = on && i < max; });
            sum();
        });
    });

    cancelBtn.addEventListener('click', function () {
        stopped = true;
        post({ action: 'cancel' }).then(function () { say('Stopped. Nothing was kept.', false); });
    });

    startBtn.addEventListener('click', function () {
        var pages = ticked().map(function (c) {
            return { no: parseInt(c.getAttribute('data-page'), 10), kind: c.closest('li').querySelector('.pdf-kind').value };
        });
        if (!pages.length) return;
        running = true;
        stopped = false;
        startBtn.disabled = true;
        cancelBtn.hidden = false;
        var questions = 0, keys = 0, figures = 0, failed = [];
        say('Starting…', false);
        post({
            action: 'start', chapter_id: document.getElementById('pdf-chap').value,
            difficulty: document.getElementById('pdf-diff').value, numerical_tolerance: document.getElementById('pdf-tol').value,
            from_ai: document.getElementById('pdf-ai').checked ? '1' : '', hidden: document.getElementById('pdf-hidden').checked ? '1' : '',
            filename: fileName, pages: String(pages.length)
        }).then(function (r) {
            if (!r.ok) throw new Error(r.error);
            var i = 0;
            return (function next() {
                if (stopped) return Promise.reject(new Error('stopped'));
                if (i >= pages.length) return Promise.resolve();
                var p = pages[i++];
                say('Reading page ' + p.no + ' (' + i + ' of ' + pages.length + ')… ' + questions + ' questions so far.', false);
                return drawPage(p.no, 1600).then(function (canvas) {
                    return blobOf(canvas, 'image/jpeg', 0.85).then(function (jpg) {
                        return post({ action: 'page', page: String(p.no), kind: p.kind }, jpg, 'page-' + p.no + '.jpg');
                    }).then(function (res) {
                        if (!res.ok) { failed.push(p.no + ' (' + res.error + ')'); return; }
                        questions += res.added.length;
                        keys += res.key;
                        left = res.left;
                        // Each figure the AI placed, cut from the page as drawn.
                        var cuts = res.added.filter(function (a) { return a.figure; });
                        return cuts.reduce(function (chain, a) {
                            return chain.then(function () {
                                var pad = 0.01;
                                var x = Math.max(0, a.figure.x - pad), y = Math.max(0, a.figure.y - pad);
                                var w = Math.min(1 - x, a.figure.w + 2 * pad), h = Math.min(1 - y, a.figure.h + 2 * pad);
                                var cut = document.createElement('canvas');
                                cut.width = Math.max(1, Math.round(w * canvas.width));
                                cut.height = Math.max(1, Math.round(h * canvas.height));
                                cut.getContext('2d').drawImage(canvas, x * canvas.width, y * canvas.height, cut.width, cut.height, 0, 0, cut.width, cut.height);
                                return blobOf(cut, 'image/png').then(function (png) {
                                    return post({ action: 'figure', index: String(a.index), field: 'image' }, png, 'figure.png');
                                }).then(function (fr) { if (fr.ok) figures++; });
                            });
                        }, Promise.resolve());
                    });
                }).then(next);
            })();
        }).then(function () {
            if (!questions) throw new Error('No question was read from the ticked pages.' + (failed.length ? ' Pages not read: ' + failed.join('; ') : ''));
            say('Read ' + questions + ' questions' + (keys ? ', ' + keys + ' answers from a key page' : '') + ', ' + figures + ' figures. Opening the preview…'
                + (failed.length ? ' Pages not read: ' + failed.join('; ') + '.' : ''), false);
            return post({ action: 'finish' });
        }).then(function (r) {
            if (!r.ok) throw new Error(r.error);
            window.location.href = r.next;
        }).catch(function (e) {
            running = false;
            cancelBtn.hidden = true;
            if (e.message !== 'stopped') say(e.message || 'Something went wrong. Reload the page and start again.', true);
            if (doc) sum();
        });
    });
})();
