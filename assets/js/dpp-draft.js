/*
 * teacher/dpp_draft.php: steps a DPP the AI is writing (lib/Dpp.php), one
 * request to teacher/dpp_step.php at a time, each one model call, until the
 * draft is ready; then the page reloads to show every question. After three
 * failed steps in a row it stops and offers Continue.
 */
(function () {
    'use strict';
    var box = document.getElementById('dpp-progress');
    if (!box) return;
    var endpoint = box.getAttribute('data-endpoint');
    var draft = box.getAttribute('data-draft');
    var csrf = box.getAttribute('data-csrf');
    var label = document.getElementById('dpp-label');
    var percent = document.getElementById('dpp-percent');
    var bar = document.getElementById('dpp-bar');
    var errorBox = document.getElementById('dpp-error');
    var again = document.getElementById('dpp-continue');
    var fails = 0, lastKey = '';

    function show(p) {
        if (p.label) label.textContent = p.label;
        var pc = Math.max(0, Math.min(100, parseInt(p.percent, 10) || 0));
        percent.textContent = pc + '%';
        bar.style.width = pc + '%';
        bar.parentNode.setAttribute('aria-valuenow', String(pc));
    }

    function stop(text) {
        errorBox.textContent = text;
        errorBox.hidden = false;
        again.hidden = false;
    }

    function step() {
        var fd = new FormData();
        fd.append('_csrf', csrf);
        fd.append('draft', draft);
        fd.append('action', 'step');
        fetch(endpoint, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'The server did not answer properly (' + r.status + ').' }; }); })
            .catch(function () { return { ok: false, error: 'The connection dropped.' }; })
            .then(function (p) {
                if (!p.ok) {
                    fails++;
                    if (fails >= 3) { stop(p.error || 'This step failed.'); return; }
                    setTimeout(step, 2000);
                    return;
                }
                show(p);
                if (p.done || p.status !== 'writing') {
                    label.textContent = 'Done. Opening the questions…';
                    window.location.reload();
                    return;
                }
                // A step that moved nothing and left an error counts as a failure.
                var key = p.stage + ':' + p.written + ':' + p.reviewed;
                if (p.error && key === lastKey) {
                    fails++;
                    if (fails >= 3) { stop(p.error); return; }
                } else {
                    fails = 0;
                    errorBox.hidden = true;
                }
                lastKey = key;
                setTimeout(step, 300);
            });
    }

    again.addEventListener('click', function () {
        again.hidden = true;
        errorBox.hidden = true;
        fails = 0;
        lastKey = '';
        step();
    });
    step();
})();
