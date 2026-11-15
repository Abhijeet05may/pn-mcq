/*
 * The eye button on Students and Users opens one account's details in a
 * window (admin/student_view.php?part=1); its Sign out buttons post there
 * and the window shows the answer. Without script the eye button is a
 * link to the full page. Every button that signs a device out asks first.
 */
(function () {
    'use strict';
    var dialog = document.getElementById('sv-dialog');
    var body = dialog ? dialog.querySelector('.sv-dialog-body') : null;
    var last = null;

    function load(url, opts) {
        body.classList.add('is-busy');
        return fetch(url, Object.assign({ credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } }, opts || {}))
            .then(function (r) { return r.text(); })
            .then(function (html) {
                // The page is ours and every value in it is escaped on the server.
                body.innerHTML = html;
                body.classList.remove('is-busy');
            })
            .catch(function () {
                body.textContent = 'The details could not be loaded. Try again.';
                body.classList.remove('is-busy');
            });
    }

    if (dialog && body) {
        document.addEventListener('click', function (e) {
            var a = e.target.closest('a[data-view]');
            if (!a || e.ctrlKey || e.metaKey || e.shiftKey || e.button === 1) return;
            e.preventDefault();
            last = a;
            body.innerHTML = '<p class="hint">Loading…</p>';
            if (typeof dialog.showModal === 'function') { dialog.showModal(); } else { location.href = a.href; return; }
            load(a.href + (a.href.indexOf('?') === -1 ? '?' : '&') + 'part=1');
        });
        dialog.querySelector('.sv-close').addEventListener('click', function () { dialog.close(); });
        dialog.addEventListener('click', function (e) { if (e.target === dialog) dialog.close(); });
        dialog.addEventListener('close', function () { if (last) last.focus(); });
    }

    // Sign-out forms: ask, then post (in the window, without leaving the list).
    document.addEventListener('submit', function (e) {
        var f = e.target.closest('form.sv-form');
        if (!f) return;
        var ask = f.getAttribute('data-confirm');
        if (ask && !window.confirm(ask)) { e.preventDefault(); return; }
        if (dialog && body && dialog.contains(f)) {
            e.preventDefault();
            load(f.getAttribute('action'), { method: 'POST', body: new FormData(f) });
        }
    });
})();
