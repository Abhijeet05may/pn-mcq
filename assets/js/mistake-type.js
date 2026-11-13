/*
 * "What went wrong?" chips (includes/mistake_chips.php). A click records
 * the reason for that answer through student/mistake_type.php; clicking
 * the chosen one again clears it. MistakeType.box() builds the same box
 * for an answer revealed after the page loaded (the daily set).
 */
(function () {
    'use strict';

    function save(box, type) {
        var fd = new FormData();
        fd.append('_csrf', box.getAttribute('data-csrf'));
        fd.append('attempt', box.getAttribute('data-attempt'));
        fd.append('q', box.getAttribute('data-q'));
        fd.append('type', type);
        return fetch((window.MISTAKE_URL || 'mistake_type.php'), { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .catch(function () { return { ok: false }; });
    }

    document.addEventListener('click', function (ev) {
        var b = ev.target.closest('.mt-box [data-mt]');
        if (!b) return;
        var box = b.closest('.mt-box');
        var on = b.getAttribute('aria-pressed') !== 'true';
        var type = on ? b.getAttribute('data-mt') : '';
        box.querySelectorAll('[data-mt]').forEach(function (x) { x.disabled = true; });
        save(box, type).then(function (r) {
            box.querySelectorAll('[data-mt]').forEach(function (x) {
                x.disabled = false;
                if (r.ok) x.setAttribute('aria-pressed', String(x.getAttribute('data-mt') === r.type));
            });
            var tip = box.querySelector('.mt-tip');
            if (!r.ok) { tip.hidden = false; tip.textContent = 'That could not be saved. Try again.'; return; }
            tip.hidden = !r.tip;
            tip.textContent = r.tip || '';
        });
    });

    window.MistakeType = {
        box: function (attempt, q, csrf, current) {
            var box = document.createElement('div');
            box.className = 'mt-box';
            box.setAttribute('data-attempt', attempt);
            box.setAttribute('data-q', q);
            box.setAttribute('data-csrf', csrf);
            var ask = document.createElement('span');
            ask.className = 'mt-ask';
            ask.textContent = 'What went wrong?';
            var chips = document.createElement('span');
            chips.className = 'mt-chips';
            var types = window.MISTAKE_TYPES || {};
            Object.keys(types).forEach(function (k) {
                var b = document.createElement('button');
                b.type = 'button';
                b.setAttribute('data-mt', k);
                b.setAttribute('aria-pressed', String(k === current));
                b.textContent = types[k][0];
                chips.append(b);
            });
            var tip = document.createElement('p');
            tip.className = 'mt-tip';
            tip.hidden = !(current && types[current]);
            tip.textContent = current && types[current] ? types[current][1] : '';
            box.append(ask, chips, tip);
            return box;
        }
    };
})();
