// The bell in the staff top bar (includes/header.php). Asks
// qbank/notices.php what is new for this staff member (lib/Notices.php
// decides by role), shows the count, and opens a small list in place.
// Opening the list marks everything read. Checks again every two minutes
// while the tab is in view. Without script the bell is a link to the
// full list (qbank/notifications.php).
(function () {
    'use strict';

    var POLL_MS = 120000;

    function ready(fn) {
        if (document.readyState !== 'loading') fn();
        else document.addEventListener('DOMContentLoaded', fn);
    }

    ready(function () {
        var menu = document.getElementById('nt-menu');
        var btn = document.getElementById('nt-btn');
        var pop = document.getElementById('nt-pop');
        var list = document.getElementById('nt-list');
        var badge = document.getElementById('nt-badge');
        if (!menu || !btn || !pop || !list || !badge || !window.fetch) return;

        var src = btn.getAttribute('data-src');
        var token = btn.getAttribute('data-csrf');
        var items = null;
        var unread = 0;

        function setBadge(n) {
            unread = n;
            badge.hidden = n < 1;
            badge.textContent = n > 99 ? '99+' : String(n);
            btn.setAttribute('aria-label', n ? 'Notifications, ' + n + ' new' : 'Notifications');
        }

        function el(tag, cls, text) {
            var x = document.createElement(tag);
            if (cls) x.className = cls;
            if (text !== undefined) x.textContent = text;
            return x;
        }

        function draw() {
            list.textContent = '';
            if (items === null) {
                list.appendChild(el('li', 'nt-empty', 'Loading…'));
                return;
            }
            if (!items.length) {
                list.appendChild(el('li', 'nt-empty', 'Nothing new in the last two weeks.'));
                return;
            }
            items.forEach(function (it) {
                var li = el('li');
                var a = el('a', 'nt-item' + (it.unread ? ' is-new' : ''));
                a.href = it.link;
                var ic = el('span', 'nt-ic');
                ic.setAttribute('aria-hidden', 'true');
                // Our own line icon from the menu's set, never user text.
                ic.innerHTML = it.icon;
                var tx = el('span', 'nt-tx');
                tx.appendChild(el('b', '', it.title));
                tx.appendChild(el('span', '', it.text));
                var when = el('small', '', it.ago);
                when.title = it.when;
                tx.appendChild(when);
                a.appendChild(ic);
                a.appendChild(tx);
                li.appendChild(a);
                list.appendChild(li);
            });
        }

        function load() {
            return fetch(src, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
                .then(function (r) { return r.ok ? r.json() : null; })
                .then(function (d) {
                    if (!d || !Array.isArray(d.items)) return;
                    items = d.items;
                    setBadge(d.unread || 0);
                    if (!pop.hidden) draw();
                })
                .catch(function () { /* offline for a moment: the next check tries again */ });
        }

        function markSeen() {
            var body = new URLSearchParams();
            body.append('_csrf', token);
            fetch(src, { method: 'POST', credentials: 'same-origin', body: body }).catch(function () {});
            setBadge(0);
        }

        function open(on) {
            pop.hidden = !on;
            btn.setAttribute('aria-expanded', on ? 'true' : 'false');
            if (!on) return;
            draw();
            // Read now; the items keep their "new" mark while this list is open.
            if (unread > 0) markSeen();
            if (items === null) load();
        }

        btn.addEventListener('click', function (ev) {
            ev.preventDefault();
            open(pop.hidden);
        });
        document.addEventListener('click', function (ev) {
            if (!pop.hidden && !menu.contains(ev.target)) open(false);
        });
        document.addEventListener('keydown', function (ev) {
            if (ev.key === 'Escape' && !pop.hidden) {
                open(false);
                btn.focus();
            }
        });
        document.addEventListener('visibilitychange', function () {
            if (!document.hidden) load();
        });
        setInterval(function () {
            if (!document.hidden) load();
        }, POLL_MS);
        load();
    });
})();
