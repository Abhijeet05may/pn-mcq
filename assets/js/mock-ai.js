/*
 * The AI fixer on the mock test preview (qbank/mock_preview.php). Every
 * button posts to qbank/mock_ai.php, which changes the session's copy of the
 * file and sends the card back drawn again; this script only swaps the card
 * in, draws its maths, opens Save when no question has a problem, and steps
 * "Check all" one question at a time (with Stop). Also draws the page's maths.
 */
(function () {
    'use strict';

    var me = document.getElementById('mock-ai-js');
    var endpoint = me ? me.getAttribute('data-endpoint') : '';
    var csrf = me ? me.getAttribute('data-csrf') : '';

    function math(root) {
        if (!window.renderMathInElement || !root) { return; }
        root.querySelectorAll('.mq-text, .mq-opt').forEach(function (el) {
            window.renderMathInElement(el, {
                delimiters: [{ left: '$$', right: '$$', display: true }, { left: '\\[', right: '\\]', display: true },
                             { left: '$', right: '$', display: false }, { left: '\\(', right: '\\)', display: false }],
                throwOnError: false
            });
        });
    }
    window.addEventListener('load', function () { math(document); });

    function setProblems(n) {
        var box = document.getElementById('mq-problems');
        if (box) {
            box.hidden = n === 0;
            var c = box.querySelector('[data-mq-count]');
            if (c) { c.textContent = String(n); }
        }
        document.querySelectorAll('[data-mq-save]').forEach(function (b) { b.disabled = n > 0; });
    }

    function cardError(card, msg) {
        var p = card.querySelector('.mq-ai-err');
        if (!p) {
            p = document.createElement('p');
            p.className = 'mq-ai-err';
            p.setAttribute('role', 'alert');
            card.querySelector('.mq-head').insertAdjacentElement('afterend', p);
        }
        p.textContent = msg;
    }

    // One step for one card; resolves with the server's answer (or a stand-in on a dropped connection).
    function run(card, action, button) {
        var fd = new FormData();
        fd.append('_csrf', csrf);
        fd.append('action', action);
        fd.append('i', card.getAttribute('data-mq-i'));
        card.classList.add('is-busy');
        var old = button ? button.textContent : '';
        if (button) {
            button.disabled = true;
            button.textContent = action === 'draw' ? 'Drawing…' : (action === 'check' ? 'Checking…' : 'Working…');
        }
        return fetch(endpoint, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'The server did not answer properly. Reload the page.' }; }); })
            .catch(function () { return { ok: false, error: 'The connection dropped. Try again.' }; })
            .then(function (d) {
                card.classList.remove('is-busy');
                if (d.ok) {
                    var wrap = document.createElement('div');
                    wrap.innerHTML = d.html;
                    var fresh = wrap.firstElementChild;
                    card.replaceWith(fresh);
                    math(fresh);
                    setProblems(d.problems);
                } else {
                    if (button) { button.disabled = false; button.textContent = old; }
                    cardError(card, d.error || 'Something went wrong.');
                }
                return d;
            });
    }

    document.addEventListener('click', function (ev) {
        var b = ev.target.closest('[data-mq-ai]');
        if (!b) { return; }
        var card = b.closest('[data-mq-i]');
        if (!card || card.classList.contains('is-busy')) { return; }
        var action = b.getAttribute('data-mq-ai');
        if (action === 'key' && !window.confirm('Change this question\'s key to the AI\'s answer? Check the answer yourself first.')) { return; }
        run(card, action, b);
    });

    // "Check all": one question after another, so a slow model never holds the page.
    var all = document.querySelector('[data-mq-all]');
    if (!all) { return; }
    var bar = document.getElementById('mq-ai-bar');
    var prog = bar.querySelector('progress');
    var status = bar.querySelector('[data-mq-status]');
    var stopping = false;
    var running = false;
    var stopWhy = '';
    all.addEventListener('click', function () {
        if (running) {
            stopping = true;
            all.textContent = 'Stopping…';
            return;
        }
        var cards = Array.prototype.slice.call(document.querySelectorAll('[data-mq-i]'));
        running = true;
        stopping = false;
        stopWhy = '';
        prog.hidden = false;
        prog.max = cards.length;
        prog.value = 0;
        all.textContent = 'Stop';
        var found = 0;
        var i = 0;
        (function next() {
            if (stopping || i >= cards.length) {
                running = false;
                all.textContent = 'Check all with AI';
                status.textContent = (stopping ? (stopWhy ? stopWhy + ' ' : '') + 'Stopped after ' + i + ' questions. ' : 'All ' + cards.length + ' questions checked. ')
                    + found + ' with something to look at.';
                return;
            }
            var id = cards[i].id;
            var card = document.getElementById(id);
            status.textContent = 'Checking question ' + (i + 1) + ' of ' + cards.length + '…';
            run(card, 'check', card.querySelector('[data-mq-ai="check"]')).then(function (d) {
                i++;
                prog.value = i;
                if (d.ok && d.html.indexOf('mq-ai-ok') === -1) { found++; }
                if (!d.ok && d.stop) {
                    stopping = true;
                    stopWhy = d.error;
                }
                next();
            });
        })();
    });
})();
