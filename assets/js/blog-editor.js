/*
 * The blog editor (admin/blog_edit.php): the address made from the title,
 * the summary's length, "Insert a picture" (admin/blog_upload.php) and
 * "Write a draft with AI" (admin/blog_ai.php). Saving is the form's own
 * Save button; nothing here saves a post.
 */
(function () {
    'use strict';
    var form = document.getElementById('blog-form');
    if (!form) return;
    var csrf = form.querySelector('input[name="_csrf"]').value;
    var title = document.getElementById('b-title');
    var slug = document.getElementById('b-slug');
    var slugShow = document.getElementById('b-slug-show');
    var summary = document.getElementById('b-summary');
    var count = document.getElementById('b-summary-count');
    var body = document.getElementById('b-body');

    function slugify(s) {
        return s.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 100);
    }
    var slugTouched = slug.value !== '';
    slug.addEventListener('input', function () { slugTouched = true; slugShow.textContent = slug.value; });
    title.addEventListener('input', function () {
        if (!slugTouched) slugShow.textContent = slugify(title.value);
    });
    if (!slugTouched) slugShow.textContent = slugify(title.value);

    function showCount() { count.textContent = '(' + summary.value.length + ' of ' + summary.maxLength + ')'; }
    summary.addEventListener('input', showCount);
    showCount();

    function insertLine(text) {
        var at = body.selectionStart || body.value.length;
        var before = body.value.slice(0, at), after = body.value.slice(at);
        var pre = before === '' || /\n\n$/.test(before) ? '' : (/\n$/.test(before) ? '\n' : '\n\n');
        var post = /^\n/.test(after) ? '\n' : '\n\n';
        body.value = before + pre + text + post + after;
        body.focus();
        body.selectionStart = body.selectionEnd = (before + pre + text).length;
    }

    var pic = document.getElementById('b-pic');
    var picStatus = document.getElementById('b-pic-status');
    pic.addEventListener('change', function () {
        if (!pic.files.length) return;
        var fd = new FormData();
        fd.append('_csrf', csrf);
        fd.append('picture', pic.files[0]);
        picStatus.textContent = 'Uploading the picture…';
        fetch(form.getAttribute('data-upload'), { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (j) {
                if (!j.ok) { picStatus.textContent = j.error; return; }
                var alt = window.prompt('Describe the picture in a few words (shown to readers who cannot see it):', '') || '';
                insertLine('![' + alt.replace(/[\[\]]/g, '') + '](' + j.path + ')');
                picStatus.textContent = 'Picture added. It is saved with the post when you press Save.';
            })
            .catch(function () { picStatus.textContent = 'The picture could not be uploaded. Try again.'; })
            .then(function () { pic.value = ''; });
    });

    var aiBtn = document.getElementById('b-ai');
    var aiBox = document.getElementById('b-ai-box');
    if (aiBtn && aiBox) {
        aiBtn.addEventListener('click', function () { aiBox.hidden = !aiBox.hidden; });
        var go = document.getElementById('b-ai-go');
        var st = document.getElementById('b-ai-status');
        go.addEventListener('click', function () {
            if (body.value.trim() !== '' && !window.confirm('Replace the summary and the article with the AI draft?')) return;
            var fd = new FormData();
            fd.append('_csrf', csrf);
            fd.append('title', title.value);
            fd.append('category', document.getElementById('b-cat').value);
            fd.append('notes', document.getElementById('b-notes').value);
            go.disabled = true;
            st.textContent = 'Writing… this can take up to a minute.';
            fetch(form.getAttribute('data-ai'), { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (j) {
                    if (!j.ok) { st.textContent = j.error; return; }
                    if (j.summary) { summary.value = j.summary; showCount(); }
                    body.value = j.body;
                    st.textContent = 'Draft written. Read and correct it, then Save.';
                })
                .catch(function () { st.textContent = 'The AI did not answer. Try again.'; })
                .then(function () { go.disabled = false; });
        });
    }
})();
