/*
 * teacher/dpp.php, "Write a DPP with the AI" (lib/Dpp.php). A PDF of the
 * teacher's notes is drawn here, page by page, with the self-hosted PDF.js
 * and sent as JPEG pictures; large photos are made smaller first. The
 * pictures go back into the same file box, so the form posts and the server
 * checks them as any upload (type from content, rule 8). isEvalSupported
 * stays off (the fix for CVE-2024-4367 in PDF.js 3.x). Also: the topic list
 * shows only the chosen chapter's topics.
 */
(function () {
    'use strict';
    var form = document.getElementById('dpp-ai-form');
    if (!form) return;

    // Topics of the chosen chapter only.
    var chap = document.getElementById('dpp-chap');
    var topic = document.getElementById('dpp-topic');
    function filterTopics() {
        if (!topic) return;
        var c = chap.value;
        Array.prototype.forEach.call(topic.options, function (o) {
            var ch = o.getAttribute('data-chapter');
            if (!ch) return;
            var show = ch === c;
            o.hidden = !show;
            o.disabled = !show;
            if (!show && o.selected) topic.value = '0';
        });
    }
    if (chap) {
        chap.addEventListener('change', filterTopics);
        filterTopics();
    }

    var input = document.getElementById('dpp-files');
    var note = document.getElementById('dpp-files-note');
    var go = document.getElementById('dpp-go');
    var max = parseInt(form.getAttribute('data-max'), 10) || 5;
    var plainNote = note ? note.textContent : '';
    var lib = window.pdfjsLib;
    if (lib) lib.GlobalWorkerOptions.workerSrc = form.getAttribute('data-worker');
    var WIDTH = 1500, QUALITY = 0.82, KEEP_BYTES = 1500000;
    var busy = false;

    function say(text, bad) {
        if (!note) return;
        note.textContent = text;
        note.classList.toggle('is-bad', !!bad);
    }

    function blobOf(canvas) {
        return new Promise(function (resolve) { canvas.toBlob(resolve, 'image/jpeg', QUALITY); });
    }

    function whiteCanvas(w, h) {
        var c = document.createElement('canvas');
        c.width = Math.max(1, Math.round(w));
        c.height = Math.max(1, Math.round(h));
        var ctx = c.getContext('2d');
        ctx.fillStyle = '#fff'; // paper is white; a transparent JPEG would be black
        ctx.fillRect(0, 0, c.width, c.height);
        return c;
    }

    function pdfPages(file, room) {
        if (!lib) return Promise.reject(new Error('pdf'));
        return file.arrayBuffer().then(function (buf) {
            return lib.getDocument({ data: new Uint8Array(buf), isEvalSupported: false }).promise;
        }).then(function (doc) {
            var out = [], n = Math.min(doc.numPages, room);
            var chain = Promise.resolve();
            for (var i = 1; i <= n; i++) {
                (function (no) {
                    chain = chain.then(function () {
                        say('Reading page ' + no + ' of ' + n + '…');
                        return doc.getPage(no);
                    }).then(function (page) {
                        var v1 = page.getViewport({ scale: 1 });
                        var vp = page.getViewport({ scale: WIDTH / v1.width });
                        var c = whiteCanvas(vp.width, vp.height);
                        return page.render({ canvasContext: c.getContext('2d'), viewport: vp }).promise.then(function () { return blobOf(c); });
                    }).then(function (b) { if (b) out.push(b); });
                })(i);
            }
            return chain.then(function () { return { blobs: out, more: doc.numPages > n }; });
        });
    }

    function smaller(file) {
        if (file.size <= KEEP_BYTES && (file.type === 'image/jpeg' || file.type === 'image/png')) {
            return Promise.resolve(file);
        }
        return new Promise(function (resolve) {
            var img = new Image();
            var u = URL.createObjectURL(file);
            img.onload = function () {
                URL.revokeObjectURL(u);
                var scale = Math.min(1, WIDTH / Math.max(img.width, 1));
                var c = whiteCanvas(img.width * scale, img.height * scale);
                c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
                blobOf(c).then(function (b) { resolve(b || file); });
            };
            img.onerror = function () { URL.revokeObjectURL(u); resolve(file); };
            img.src = u;
        });
    }

    if (input && window.DataTransfer) {
        input.addEventListener('change', function () {
            var files = Array.prototype.slice.call(input.files || []);
            if (!files.length) { say(plainNote); return; }
            busy = true;
            if (go) go.disabled = true;
            var out = [], dropped = false;
            var chain = Promise.resolve();
            files.forEach(function (f) {
                chain = chain.then(function () {
                    var room = max - out.length;
                    if (room <= 0) { dropped = true; return; }
                    var isPdf = f.type === 'application/pdf' || /\.pdf$/i.test(f.name);
                    if (isPdf) {
                        return pdfPages(f, room).then(function (r) {
                            r.blobs.forEach(function (b) { out.push(b); });
                            if (r.more) dropped = true;
                        });
                    }
                    if (!/^image\//.test(f.type)) { dropped = true; return; }
                    return smaller(f).then(function (b) { out.push(b); });
                });
            });
            chain.then(function () {
                var dt = new DataTransfer();
                out.forEach(function (b, i) {
                    var name = 'notes-' + (i + 1) + (b.type === 'image/png' ? '.png' : '.jpg');
                    dt.items.add(b instanceof File ? b : new File([b], name, { type: b.type || 'image/jpeg' }));
                });
                input.files = dt.files;
                if (!out.length) {
                    say('Nothing could be read from that. Choose photos (JPG or PNG) or a PDF.', true);
                } else {
                    say(out.length + ' page' + (out.length === 1 ? '' : 's') + ' ready.'
                        + (dropped ? ' Only the first ' + max + ' pages are read.' : '')
                        + ' They are read by the AI once and then deleted.');
                }
            }).catch(function () {
                input.value = '';
                say('That file could not be opened. A password-protected PDF cannot be read here.', true);
            }).then(function () {
                busy = false;
                if (go) go.disabled = false;
            });
        });
    }

    form.addEventListener('submit', function (ev) {
        if (busy) { ev.preventDefault(); return; }
        if (go) {
            go.disabled = true;
            go.textContent = 'Starting…';
        }
    });
})();
