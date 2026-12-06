/*
 * Notes, staff pages (qbank/notes.php, qbank/note_folders.php).
 *
 * A button with data-fill (JSON) fills its window's form before
 * popups.js opens it, and data-title names the window. Without script
 * the same button is a link that opens the window filled by the server.
 */
(function () {
    'use strict';

    function fill(form, data) {
        Object.keys(data).forEach(function (name) {
            var els = form.querySelectorAll('[name="' + name + '"]');
            // A list (batch_ids[]): tick exactly the boxes it names.
            if (Array.isArray(data[name])) {
                var list = data[name].map(String);
                els.forEach(function (el) { el.checked = list.indexOf(el.value) !== -1; });
                return;
            }
            var v = data[name] === null || data[name] === undefined ? '' : String(data[name]);
            els.forEach(function (el) {
                if (el.type === 'checkbox') {
                    el.checked = v === '1';
                } else if (el.type === 'radio') {
                    el.checked = el.value === v;
                } else if (el.type !== 'file') {
                    el.value = v;
                    el.dispatchEvent(new Event('change', { bubbles: true }));
                }
            });
        });
    }

    // Capture, so the form is filled before popups.js shows the window.
    document.addEventListener('click', function (e) {
        var b = e.target.closest('[data-fill]');
        if (!b || e.ctrlKey || e.metaKey || e.shiftKey) return;
        var d = document.getElementById(b.getAttribute('data-pp'));
        if (!d) return;
        var form = d.querySelector('form');
        var data;
        try { data = JSON.parse(b.getAttribute('data-fill')); } catch (err) { return; }
        if (form) {
            form.querySelectorAll('input[type=file]').forEach(function (f) { f.value = ''; });
            fill(form, data);
        }
        var t = b.getAttribute('data-title');
        var h = d.querySelector('.pp-head h2');
        if (t && h) h.textContent = t;
        d.querySelectorAll('[data-when-edit]').forEach(function (el) { el.hidden = !data.id; });
        d.querySelectorAll('[data-when-new]').forEach(function (el) { el.hidden = !!data.id; });
        d.dispatchEvent(new CustomEvent('nt-filled', { detail: data }));
    }, true);
})();
