/*
 * The course page editor (admin/course_page_edit.php): the address shown
 * as it is typed, the summary's length, the empty fact and FAQ rows kept
 * behind "Add", and "Insert a picture" through the blog's uploader.
 * Saving is the form's own Save button; nothing here saves a page.
 * Without this script every row is simply shown.
 */
(function () {
    'use strict';
    var form = document.getElementById('course-page-form');
    if (!form) return;
    var csrf = form.querySelector('input[name="_csrf"]').value;

    var slug = document.getElementById('cp-slug');
    var slugShow = document.getElementById('cp-slug-show');
    slug.addEventListener('input', function () { slugShow.textContent = slug.value; });

    var summary = document.getElementById('cp-summary');
    var count = document.getElementById('cp-summary-count');
    function showCount() { count.textContent = '(' + summary.value.length + ' of ' + summary.maxLength + ')'; }
    summary.addEventListener('input', showCount);
    showCount();

    function isEmpty(row) {
        var fields = row.querySelectorAll('input, textarea');
        for (var i = 0; i < fields.length; i++) if (fields[i].value.trim() !== '') return false;
        return true;
    }
    Array.prototype.forEach.call(form.querySelectorAll('.cp-rows'), function (box) {
        var rows = box.querySelectorAll('.cp-row');
        var add = form.querySelector('.cp-add[data-for="' + box.getAttribute('data-rows') + '"]');
        var shownEmpty = false;
        Array.prototype.forEach.call(rows, function (row) {
            if (isEmpty(row)) {
                if (shownEmpty) row.hidden = true;
                shownEmpty = true;
            }
        });
        function refresh() { add.hidden = !box.querySelector('.cp-row[hidden]'); }
        add.addEventListener('click', function () {
            var next = box.querySelector('.cp-row[hidden]');
            if (next) {
                next.hidden = false;
                var f = next.querySelector('input, textarea');
                if (f) f.focus();
            }
            refresh();
        });
        refresh();
    });

    var body = document.getElementById('cp-body');

    // "Write a draft with AI" (admin/course_page_ai.php) fills the form;
    // the date the facts were checked is cleared and the page set back to
    // a draft, so nothing the model wrote is published unchecked.
    function fillRows(name, pairs) {
        var box = form.querySelector('.cp-rows[data-rows="' + name + '"]');
        var rows = box.querySelectorAll('.cp-row');
        Array.prototype.forEach.call(rows, function (row, i) {
            var f = row.querySelectorAll('input, textarea');
            var p = pairs[i] || ['', ''];
            f[0].value = p[0];
            f[1].value = p[1];
            row.hidden = i > pairs.length;
        });
        var add = form.querySelector('.cp-add[data-for="' + name + '"]');
        add.hidden = !box.querySelector('.cp-row[hidden]');
    }
    var aiBtn = document.getElementById('cp-ai');
    var aiBox = document.getElementById('cp-ai-box');
    if (aiBtn && aiBox) {
        aiBtn.addEventListener('click', function () { aiBox.hidden = !aiBox.hidden; });
        var go = document.getElementById('cp-ai-go');
        var st = document.getElementById('cp-ai-status');
        go.addEventListener('click', function () {
            if (body.value.trim() !== '' && !window.confirm('Replace the heading, summary, text, facts and questions with the AI draft?')) return;
            var fd = new FormData();
            fd.append('_csrf', csrf);
            fd.append('course', form.querySelector('input[name="course"]').value);
            fd.append('notes', document.getElementById('cp-notes').value);
            go.disabled = true;
            st.textContent = 'Writing… this can take up to a minute.';
            fetch(form.getAttribute('data-ai'), { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (j) {
                    if (!j.ok) { st.textContent = j.error; return; }
                    if (j.headline) document.getElementById('cp-headline').value = j.headline;
                    if (j.summary) { summary.value = j.summary; showCount(); }
                    body.value = j.body;
                    fillRows('facts', j.facts || []);
                    fillRows('faq', j.faq || []);
                    document.getElementById('cp-checked').value = '';
                    document.getElementById('cp-status').value = 'draft';
                    st.textContent = 'Draft written. Check every fact against the official notice, enter the date you checked them, then Save.';
                })
                .catch(function () { st.textContent = 'The AI did not answer. Try again.'; })
                .then(function () { go.disabled = false; });
        });
    }

    function insertLine(text) {
        var at = body.selectionStart || body.value.length;
        var before = body.value.slice(0, at), after = body.value.slice(at);
        var pre = before === '' || /\n\n$/.test(before) ? '' : (/\n$/.test(before) ? '\n' : '\n\n');
        var post = /^\n/.test(after) ? '\n' : '\n\n';
        body.value = before + pre + text + post + after;
        body.focus();
        body.selectionStart = body.selectionEnd = (before + pre + text).length;
    }
    var pic = document.getElementById('cp-pic');
    var picStatus = document.getElementById('cp-pic-status');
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
                picStatus.textContent = 'Picture added. It is saved with the page when you press Save.';
            })
            .catch(function () { picStatus.textContent = 'The picture could not be uploaded. Try again.'; })
            .then(function () { pic.value = ''; });
    });
})();
