/*
 * student/dpp_make.php: steps a student's own DPP (lib/OwnDpp.php), one
 * request at a time, each one model call, until it is ready; then the test
 * screen opens. After four failed steps in a row it stops and says so.
 */
(function () {
    'use strict';
    var box = document.getElementById('od-wait');
    if (!box) return;
    var endpoint = box.getAttribute('data-endpoint');
    var csrf = box.getAttribute('data-csrf');
    var label = document.getElementById('od-label');
    var fill = document.getElementById('od-fill');
    var err = document.getElementById('od-err');
    var fails = 0;

    function show(p) {
        if (p.label) label.textContent = p.label;
        var pc = Math.max(0, Math.min(100, parseInt(p.percent, 10) || 0));
        fill.style.width = pc + '%';
        fill.parentNode.setAttribute('aria-valuenow', String(pc));
        err.hidden = !p.error;
        if (p.error) err.textContent = p.error;
    }

    function step() {
        var fd = new FormData();
        fd.append('_csrf', csrf);
        fd.append('action', 'step');
        fetch(endpoint, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'The server did not answer properly (' + r.status + ').' }; }); })
            .catch(function () { return { ok: false, error: 'The connection dropped. It tries again.' }; })
            .then(function (p) {
                if (p.go && (!p.ok || p.done)) {
                    if (p.ok) show(p);
                    window.location.href = p.go;
                    return;
                }
                if (!p.ok) {
                    fails++;
                    err.hidden = false;
                    err.textContent = p.error || 'This step failed.';
                    if (fails >= 4) {
                        err.textContent += ' Reload the page to try again, or press Stop.';
                        return;
                    }
                    setTimeout(step, 2500);
                    return;
                }
                fails = 0;
                show(p);
                setTimeout(step, 300);
            });
    }
    step();
})();
