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
