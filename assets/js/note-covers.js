/*
 * Note covers on the staff Notes page (qbank/notes.php, qbank/note_cover.php).
 *
 * - Choosing a PDF to upload draws its first page in the browser (PDF.js)
 *   and puts that picture in the form's hidden "pdf_thumb" input; a
 *   picture the person chose wins on the server.
 * - "Covers from PDFs" does the same for PDF notes that have no picture,
 *   one at a time, then reloads.
 * - "AI cover" asks for a drawing, shows it, and keeps it only on
 *   "Use this cover".
 * The buttons are hidden until this script runs; without it nothing
 * changes and covers are drawn in the section's colour.
 */
(function () {
    'use strict';
    var cfg = document.getElementById('nt-covers');
    if (!cfg) return;
    var lib = window.pdfjsLib;
    if (lib) lib.GlobalWorkerOptions.workerSrc = cfg.getAttribute('data-worker');

    /** The first page of a PDF (ArrayBuffer) as a JPEG Blob, 600 pixels wide. */
    function firstPage(buf) {
        return lib.getDocument({ data: buf, isEvalSupported: false }).promise.then(function (doc) {
            return doc.getPage(1).then(function (page) {
                var one = page.getViewport({ scale: 1 });
                var vp = page.getViewport({ scale: 600 / one.width });
                var c = document.createElement('canvas');
                c.width = Math.round(vp.width);
                c.height = Math.round(vp.height);
                var ctx = c.getContext('2d');
                ctx.fillStyle = '#fff';
                ctx.fillRect(0, 0, c.width, c.height);
                return page.render({ canvasContext: ctx, viewport: vp }).promise.then(function () {
                    doc.destroy();
                    return new Promise(function (ok, no) {
                        c.toBlob(function (b) { b ? ok(b) : no(new Error('no picture')); }, 'image/jpeg', 0.85);
                    });
                });
            });
        });
    }

    function post(fields) {
        var fd = new FormData();
        fd.append('_csrf', cfg.getAttribute('data-csrf'));
        Object.keys(fields).forEach(function (k) {
            var v = fields[k];
            if (v instanceof Blob) fd.append(k, v, 'cover.jpg'); else fd.append(k, v);
        });
        return fetch(cfg.getAttribute('data-post'), { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .catch(function () { return { ok: false, error: 'Could not reach the server.' }; });
    }

    // ---- the upload window ----------------------------------------------------------
    var file = document.getElementById('nn-file');
    var hidden = document.getElementById('nn-pdf-thumb');
    var auto = document.getElementById('nn-auto');
    var autoImg = document.getElementById('nn-auto-img');
    function clearAuto() {
        if (hidden) hidden.value = '';
        if (auto) auto.hidden = true;
    }
    if (file && hidden && lib && typeof DataTransfer === 'function') {
        file.addEventListener('change', function () {
            clearAuto();
            var f = file.files[0];
            if (!f || !(f.type === 'application/pdf' || /\.pdf$/i.test(f.name))) return;
            f.arrayBuffer().then(firstPage).then(function (blob) {
                if (file.files[0] !== f) return;
                var dt = new DataTransfer();
                dt.items.add(new File([blob], 'cover.jpg', { type: 'image/jpeg' }));
                hidden.files = dt.files;
                autoImg.src = URL.createObjectURL(blob);
                auto.hidden = false;
            }).catch(function () { /* no cover: the section's colour is used */ });
        });
        var d = document.getElementById('pp-note');
        if (d) d.addEventListener('nt-filled', clearAuto);
    }

    // ---- covers for PDFs without one ------------------------------------------------
    var many = document.getElementById('nt-make-covers');
    var progress = document.getElementById('nt-cover-progress');
    if (many && lib) {
        many.hidden = false;
        many.addEventListener('click', function () {
            var ids = JSON.parse(many.getAttribute('data-ids') || '[]');
            var done = 0, failed = 0;
            many.disabled = true;
            progress.hidden = false;
            function next(i) {
                if (i >= ids.length) {
                    progress.textContent = done + ' covers made' + (failed ? ', ' + failed + ' PDFs could not be read' : '') + '. Reloading…';
                    setTimeout(function () { location.reload(); }, 800);
                    return;
                }
                progress.textContent = 'Making covers: ' + (i + 1) + ' of ' + ids.length + '…';
                fetch(cfg.getAttribute('data-file') + ids[i], { credentials: 'same-origin' })
                    .then(function (r) { if (!r.ok) throw new Error(String(r.status)); return r.arrayBuffer(); })
                    .then(firstPage)
                    .then(function (blob) { return post({ action: 'pdf', id: ids[i], cover: blob }); })
                    .then(function (res) { if (res && res.ok) done++; else failed++; }, function () { failed++; })
                    .then(function () { next(i + 1); });
            }
            next(0);
        });
    }

    // ---- AI cover -------------------------------------------------------------------
    var dlg = document.getElementById('pp-cover');
    var img = document.getElementById('nt-ai-img');
    var status = document.getElementById('nt-ai-status');
    var again = document.getElementById('nt-ai-again');
    var use = document.getElementById('nt-ai-use');
    var current = 0, busy = false;
    function ask() {
        if (busy) return;
        busy = true;
        img.hidden = true;
        use.disabled = true;
        again.disabled = true;
        status.textContent = 'Drawing… this takes up to a minute.';
        post({ action: 'ai', id: current }).then(function (res) {
            busy = false;
            again.disabled = false;
            if (!res.ok) { status.textContent = res.error || 'Something went wrong. Try again.'; return; }
            img.src = res.src;
            img.hidden = false;
            status.textContent = '';
            use.disabled = false;
        });
    }
    if (dlg && typeof dlg.showModal === 'function') {
        document.querySelectorAll('.js-nt-ai').forEach(function (b) {
            b.hidden = false;
            b.addEventListener('click', function () {
                current = parseInt(b.getAttribute('data-id'), 10);
                document.getElementById('nt-ai-for').textContent = b.getAttribute('data-name');
                dlg.showModal();
                ask();
            });
        });
        again.addEventListener('click', ask);
        use.addEventListener('click', function () {
            use.disabled = true;
            post({ action: 'ai_use', id: current }).then(function (res) {
                if (!res.ok) { status.textContent = res.error; return; }
                status.textContent = 'Saved. Reloading…';
                location.reload();
            });
        });
        dlg.querySelector('.pp-close').addEventListener('click', function () { dlg.close(); });
    }
})();
