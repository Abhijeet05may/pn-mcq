/*
 * A teacher's classes as the minutes pass (2.1.0): the top bar's chip (the
 * class on now, or next today) and, on the dashboard, each class's stage and
 * the "next class" line. Times come from the server in seconds, and the gap
 * between the server's clock and this device's is taken out, so a phone with
 * a wrong clock still reads right. It only draws: nothing is sent or kept.
 * Without it each page shows what was true when it was drawn.
 */
(function () {
    'use strict';
    var root = document.querySelector('[data-tt-now]');
    if (!root) { return; }
    var skew = parseInt(root.getAttribute('data-tt-now'), 10) * 1000 - Date.now();
    var SOON = 15 * 60; // Timetable::SOON_MIN
    var STAGES = ['later', 'soon', 'now', 'over'];

    function now() { return Math.floor((Date.now() + skew) / 1000); }
    function mins(sec) { return Math.max(1, Math.ceil(sec / 60)); }
    function until(sec) {
        var m = mins(sec);
        return m < 60 ? 'in ' + m + ' min' : 'in ' + Math.floor(m / 60) + ' h ' + (m % 60) + ' min';
    }

    // The chip is drawn twice: in the top bar (computer) and as a strip under it (phone).
    function chip(t) {
        document.querySelectorAll('[data-tt-chip]').forEach(function (el) {
            var list;
            try { list = JSON.parse(el.getAttribute('data-tt-list') || '[]'); } catch (e) { return; }
            var c = null;
            for (var i = 0; i < list.length; i++) {
                if (list[i].e > t) { c = list[i]; break; }
            }
            if (!c) { el.hidden = true; return; }
            var on = c.s <= t;
            el.classList.toggle('is-now', on);
            el.querySelector('.tt-chip-lead').textContent = on ? 'On now' : 'Next class';
            el.querySelector('.tt-chip-time').textContent = on ? 'till ' + c.u : c.t;
            el.querySelector('.tt-chip-batch').textContent = c.b;
        });
    }

    function stages(t) {
        document.querySelectorAll('.td-state[data-tt-start]').forEach(function (el) {
            var s = +el.getAttribute('data-tt-start');
            var e = +el.getAttribute('data-tt-end');
            var st = t >= e ? 'over' : (t >= s ? 'now' : (t >= s - SOON ? 'soon' : 'later'));
            var label = { later: 'Later', soon: 'In ' + mins(s - t) + ' min', now: 'On now', over: 'Not marked' }[st];
            var row = el.closest('.td-class');
            STAGES.forEach(function (k) {
                el.classList.toggle('is-' + k, k === st);
                if (row) { row.classList.toggle('is-' + k, k === st); }
            });
            var dot = el.querySelector('i');
            if (st === 'now' && !dot) {
                dot = document.createElement('i');
                dot.setAttribute('aria-hidden', 'true');
                el.insertBefore(dot, el.firstChild);
            } else if (st !== 'now' && dot) {
                dot.remove();
            }
            var text = el.querySelector('span');
            if (text) { text.textContent = label; }
        });

        // The line above the list: the class on now, else the next; it moves on as each one ends.
        var next = document.querySelector('[data-tt-next]');
        if (next) {
            var ahead;
            try { ahead = JSON.parse(next.getAttribute('data-tt-list') || '[]'); } catch (e) { return; }
            var c = null;
            for (var i = 0; i < ahead.length; i++) {
                if (ahead[i].e > t) { c = ahead[i]; break; }
            }
            if (!c) {
                next.hidden = true;
            } else {
                next.classList.toggle('is-now', t >= c.s);
                next.querySelector('[data-tt-next-lead]').textContent = t >= c.s ? 'On now' : 'Next class ' + until(c.s - t);
                next.querySelector('[data-tt-next-what]').textContent = c.w;
            }
        }
    }

    function tick() {
        var t = now();
        chip(t);
        stages(t);
    }
    tick();
    setInterval(tick, 30000);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) { tick(); } });
})();
