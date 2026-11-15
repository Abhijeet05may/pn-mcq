/*
 * The blog editor (admin/blog_edit.php): the formatting buttons, the
 * Write / Preview tabs (the preview is drawn on the server by
 * admin/blog_preview.php), the address made from the title, the counts,
 * the search-result look, the checklist, the cover picture, "Insert a
 * picture" (admin/blog_upload.php) and "Write a draft with AI"
 * (admin/blog_ai.php). Saving is the form's own Save button; nothing here
 * saves a post.
 */
(function () {
    'use strict';
    var form = document.getElementById('blog-form');
    if (!form) return;
    var $ = function (id) { return document.getElementById(id); };
    var csrf = form.querySelector('input[name="_csrf"]').value;
    var title = $('b-title'), slug = $('b-slug'), summary = $('b-summary'), body = $('b-body');
    var cat = $('b-cat'), when = $('b-when');

    function slugify(s) {
        return s.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 100);
    }
    function post(url, fd) {
        fd.append('_csrf', csrf);
        return fetch(url, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); });
    }

    /* ---- Title: one line that grows, never a line break ---- */
    function fitTitle() { title.style.height = 'auto'; title.style.height = title.scrollHeight + 'px'; }
    title.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); summary.focus(); } });
    title.addEventListener('input', function () {
        if (/\n/.test(title.value)) title.value = title.value.replace(/\s*\n\s*/g, ' ');
        fitTitle();
    });
    window.addEventListener('resize', fitTitle);

    /* ---- Counts, search result, checklist, word count ---- */
    var slugTouched = slug.value !== '';
    slug.addEventListener('input', function () { slugTouched = slug.value !== ''; });

    function words(text) {
        var plain = text.replace(/!\[[^\]]*\]\([^)]*\)/g, ' ').replace(/[#*>`\[\]()!$-]/g, ' ').trim();
        return plain === '' ? 0 : plain.split(/\s+/).length;
    }
    function check(name, ok) {
        var li = document.querySelector('#b-checks [data-check="' + name + '"]');
        if (li) li.classList.toggle('is-ok', !!ok);
    }
    var coverImg = $('b-cover-img');
    var removeCover = $('b-cover-remove');
    function hasCover() {
        return !!(coverImg && !coverImg.hidden && coverImg.getAttribute('src') && !(removeCover && removeCover.checked && coverImg.dataset.saved));
    }

    function refresh() {
        var t = title.value.trim(), s = summary.value.trim(), b = body.value;
        var tc = $('b-title-count');
        tc.textContent = t.length + ' / ' + title.maxLength;
        tc.classList.toggle('is-warn', t.length > 65);

        var sc = $('b-summary-count'), meter = $('b-summary-meter');
        sc.textContent = s.length + ' / ' + summary.maxLength;
        meter.firstElementChild.style.width = Math.min(100, s.length / 160 * 100) + '%';
        meter.classList.toggle('is-good', s.length >= 110 && s.length <= 170);
        meter.classList.toggle('is-warn', s.length > 200);
        sc.classList.toggle('is-warn', s.length > 200);

        var address = slugTouched ? slug.value : slugify(t);
        if (!slugTouched) slug.placeholder = address || 'made from the title';
        $('b-serp-url').textContent = form.getAttribute('data-site') + (address || '…');
        $('b-serp-title').textContent = t === '' ? 'The title of the post' : (t.length > 65 ? t.slice(0, 62).trim() + ' …' : t);
        var desc = $('b-serp-desc');
        desc.textContent = s === '' ? 'No summary yet: search engines would pick words from the article.' : (s.length > 160 ? s.slice(0, 157).trim() + ' …' : s);
        desc.classList.toggle('is-empty', s === '');

        var n = words(b);
        $('be-stats').textContent = n === 0 ? '' : n + ' words · about ' + Math.max(1, Math.ceil(n / 200)) + ' min read';
        var pics = b.match(/!\[[^\]]*\]\([^)]*\)/g) || [];
        check('summary', s !== '');
        check('title', t.length >= 5 && t.length <= 65);
        check('headings', /^##\s+\S/m.test(b));
        check('length', n >= 300);
        check('alts', pics.every(function (p) { return !/^!\[\s*\]/.test(p); }));
        check('cover', hasCover());
    }

    /* ---- Publishing: what Save will do ---- */
    var saveBtn = $('b-save'), note = $('b-when-note');
    function statusNow() { var r = form.querySelector('input[name="status"]:checked'); return r ? r.value : 'draft'; }
    function showPublishing() {
        var pub = statusNow() === 'published';
        saveBtn.textContent = pub ? 'Save and publish' : 'Save draft';
        if (!pub) { note.textContent = 'Only staff can see a draft, through Preview.'; return; }
        var d = when.value ? new Date(when.value) : null;
        if (d && !isNaN(d) && d.getTime() > Date.now()) {
            note.textContent = 'Scheduled: readers see it from ' + d.toLocaleString(undefined, { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) + '.';
        } else {
            note.textContent = when.value ? 'Readers see it once saved, dated ' + new Date(when.value).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' }) + '.' : 'Readers see it once saved, dated today.';
        }
    }
    form.querySelectorAll('input[name="status"]').forEach(function (r) { r.addEventListener('change', showPublishing); });
    when.addEventListener('input', showPublishing);

    /* ---- Unsaved changes ---- */
    var dirty = false, submitting = false;
    form.addEventListener('input', function () { dirty = true; $('b-dirty').hidden = false; });
    form.addEventListener('change', function () { dirty = true; $('b-dirty').hidden = false; });
    form.addEventListener('submit', function () { submitting = true; });
    window.addEventListener('beforeunload', function (e) { if (dirty && !submitting) { e.preventDefault(); e.returnValue = ''; } });
    function markDirty() { dirty = true; $('b-dirty').hidden = false; refresh(); }

    /* ---- Formatting buttons ---- */
    function wrap(before, after, placeholder) {
        var a = body.selectionStart, z = body.selectionEnd;
        var sel = body.value.slice(a, z) || placeholder;
        body.setRangeText(before + sel + after, a, z, 'end');
        body.selectionStart = a + before.length;
        body.selectionEnd = a + before.length + sel.length;
        body.focus();
        markDirty();
    }
    function prefixLines(make) {
        var v = body.value;
        var a = v.lastIndexOf('\n', body.selectionStart - 1) + 1;
        var zEnd = v.indexOf('\n', body.selectionEnd);
        var z = zEnd === -1 ? v.length : zEnd;
        var lines = v.slice(a, z).split('\n');
        var out = lines.map(function (l, i) { return make(l.replace(/^(#{2,3}\s+|[-*]\s+|\d+\.\s+|>\s?)/, ''), i); }).join('\n');
        body.setRangeText(out, a, z, 'select');
        body.focus();
        markDirty();
    }
    function insertLine(text) {
        var at = body.selectionStart || body.value.length;
        var before = body.value.slice(0, at), after = body.value.slice(at);
        var pre = before === '' || /\n\n$/.test(before) ? '' : (/\n$/.test(before) ? '\n' : '\n\n');
        var tail = /^\n/.test(after) ? '\n' : '\n\n';
        body.value = before + pre + text + tail + after;
        body.focus();
        body.selectionStart = body.selectionEnd = (before + pre + text).length;
        markDirty();
    }
    var actions = {
        h2: function () { prefixLines(function (l) { return '## ' + (l || 'A section heading'); }); },
        h3: function () { prefixLines(function (l) { return '### ' + (l || 'A smaller heading'); }); },
        bold: function () { wrap('**', '**', 'bold words'); },
        italic: function () { wrap('*', '*', 'words'); },
        ul: function () { prefixLines(function (l) { return '- ' + l; }); },
        ol: function () { prefixLines(function (l, i) { return (i + 1) + '. ' + l; }); },
        quote: function () { prefixLines(function (l) { return '> ' + l; }); },
        link: function () {
            var url = window.prompt('Address to link to (https://… or a page of this site, such as exams):', 'https://');
            if (url === null || url.trim() === '' || url.trim() === 'https://') return;
            wrap('[', '](' + url.trim().replace(/[()\s]/g, '') + ')', 'words to click');
        },
        math: function () { wrap('$', '$', 'v = u + at'); }
    };
    document.querySelectorAll('.be-tool[data-md]').forEach(function (b) {
        b.addEventListener('click', function () { showTab('write'); actions[b.getAttribute('data-md')](); });
    });
    body.addEventListener('keydown', function (e) {
        if (!(e.ctrlKey || e.metaKey) || e.altKey) return;
        var k = e.key.toLowerCase();
        if (k === 'b') { e.preventDefault(); actions.bold(); }
        if (k === 'i') { e.preventDefault(); actions.italic(); }
    });
    document.addEventListener('keydown', function (e) {
        if ((e.ctrlKey || e.metaKey) && !e.altKey && e.key.toLowerCase() === 's') {
            e.preventDefault();
            if (form.reportValidity()) { submitting = true; form.submit(); }
        }
    });

    /* ---- Write / Preview ---- */
    var tabW = $('b-tab-write'), tabP = $('b-tab-preview'), paneW = $('b-write'), paneP = $('b-preview');
    var tools = document.querySelectorAll('.be-tool');
    function showTab(which) {
        var p = which === 'preview';
        tabW.setAttribute('aria-selected', String(!p));
        tabP.setAttribute('aria-selected', String(p));
        paneW.hidden = p;
        paneP.hidden = !p;
        tools.forEach(function (t) { if (t.tagName === 'BUTTON') t.disabled = p; });
        if (p) drawPreview();
    }
    tabW.addEventListener('click', function () { showTab('write'); body.focus(); });
    tabP.addEventListener('click', function () { showTab('preview'); });

    function drawPreview() {
        $('b-pv-title').textContent = title.value.trim() || 'The title of the post';
        $('b-pv-sum').textContent = summary.value.trim();
        var pc = $('b-pv-cover');
        if (hasCover()) { pc.src = coverImg.getAttribute('src'); pc.hidden = false; } else { pc.hidden = true; }
        var out = $('b-pv-body');
        if (body.value.trim() === '') { out.innerHTML = '<p class="hint">Nothing written yet.</p>'; return; }
        out.innerHTML = '<p class="hint">Drawing the preview…</p>';
        var fd = new FormData();
        fd.append('body', body.value);
        post(form.getAttribute('data-preview'), fd)
            .then(function (j) {
                if (!j.ok) { out.textContent = j.error || 'The preview could not be drawn.'; return; }
                // Blog::render() escapes everything and adds only its own tags.
                out.innerHTML = j.html;
                if (window.renderMathInElement) {
                    window.renderMathInElement(out, { delimiters: [{ left: '$$', right: '$$', display: true }, { left: '$', right: '$', display: false }], throwOnError: false });
                }
            })
            .catch(function () { out.textContent = 'The preview could not be drawn. Try again.'; });
    }

    /* ---- Cover picture ---- */
    var drop = $('b-cover-drop'), coverIn = $('b-cover');
    if (drop && coverIn) {
        coverIn.addEventListener('change', function () {
            var f = coverIn.files && coverIn.files[0];
            if (!f) return;
            var r = new FileReader();
            r.onload = function () {
                coverImg.src = r.result;
                coverImg.hidden = false;
                delete coverImg.dataset.saved;
                drop.classList.add('has-pic');
                if (removeCover) removeCover.checked = false;
                refresh();
            };
            r.readAsDataURL(f);
        });
        ['dragenter', 'dragover'].forEach(function (ev) { drop.addEventListener(ev, function () { drop.classList.add('is-over'); }); });
        ['dragleave', 'drop'].forEach(function (ev) { drop.addEventListener(ev, function () { drop.classList.remove('is-over'); }); });
        if (removeCover) {
            removeCover.addEventListener('change', function () {
                coverImg.style.opacity = removeCover.checked ? '.3' : '';
                refresh();
            });
        }
    }

    /* ---- Insert a picture ---- */
    var pic = $('b-pic'), picStatus = $('b-pic-status');
    pic.addEventListener('change', function () {
        if (!pic.files.length) return;
        var fd = new FormData();
        fd.append('picture', pic.files[0]);
        picStatus.textContent = 'Uploading the picture…';
        showTab('write');
        post(form.getAttribute('data-upload'), fd)
            .then(function (j) {
                if (!j.ok) { picStatus.textContent = j.error; return; }
                var alt = window.prompt('Describe the picture in a few words (shown to readers who cannot see it):', '') || '';
                insertLine('![' + alt.replace(/[\[\]]/g, '') + '](' + j.path + ')');
                picStatus.textContent = 'Picture added. It is saved with the post when you press Save.';
            })
            .catch(function () { picStatus.textContent = 'The picture could not be uploaded. Try again.'; })
            .then(function () { pic.value = ''; });
    });

    /* ---- Write a draft with AI ---- */
    var aiBtn = $('b-ai'), aiBox = $('b-ai-box');
    if (aiBtn && aiBox) {
        aiBtn.addEventListener('click', function () {
            aiBox.hidden = !aiBox.hidden;
            aiBtn.setAttribute('aria-expanded', String(!aiBox.hidden));
            if (!aiBox.hidden) $('b-notes').focus();
        });
        var go = $('b-ai-go'), st = $('b-ai-status');
        go.addEventListener('click', function () {
            if (body.value.trim() !== '' && !window.confirm('Replace the summary and the article with the AI draft?')) return;
            var fd = new FormData();
            fd.append('title', title.value);
            fd.append('category', cat.value);
            fd.append('notes', $('b-notes').value);
            go.disabled = true;
            st.textContent = 'Writing… this can take up to a minute.';
            post(form.getAttribute('data-ai'), fd)
                .then(function (j) {
                    if (!j.ok) { st.textContent = j.error; return; }
                    if (j.summary) summary.value = j.summary;
                    body.value = j.body;
                    showTab('write');
                    markDirty();
                    st.textContent = 'Draft written. Read and correct it, then Save.';
                })
                .catch(function () { st.textContent = 'The AI did not answer. Try again.'; })
                .then(function () { go.disabled = false; });
        });
    }

    form.addEventListener('input', refresh);
    fitTitle();
    refresh();
    showPublishing();
})();
