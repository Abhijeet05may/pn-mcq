/*
 * A study file's upload form (qbank/notes.php, teacher/materials.php).
 *
 * The kind decides two things: a worksheet shows the box for its answer
 * key, and only a syllabus or reference may go on a whole subject (the
 * "whole subject" choices are greyed out for the rest). Without script
 * both are shown, and Notes::save() still refuses what does not fit.
 */
(function () {
    'use strict';

    var LOOSE = ['syllabus', 'reference'];

    function sync(form) {
        var kind = form.querySelector('[data-note-kind]');
        if (!kind) return;
        var key = form.querySelector('[data-note-key]');
        if (key) key.hidden = kind.value !== 'worksheet';
        var place = form.querySelector('[data-note-place]');
        if (!place) return;
        var loose = LOOSE.indexOf(kind.value) !== -1;
        place.querySelectorAll('option[data-whole]').forEach(function (o) { o.disabled = !loose; });
        var picked = place.options[place.selectedIndex];
        if (picked && picked.disabled) place.value = '';
    }

    document.querySelectorAll('[data-note-kind]').forEach(function (kind) {
        var form = kind.form;
        kind.addEventListener('change', function () { sync(form); });
        sync(form);
    });
})();
