/*
 * Conversations (includes/chat_page.php): keeps the open conversation at
 * its newest message and asks the page every 30 seconds for messages after
 * the last one shown (there is no live connection on the host). Without
 * this script the page still works: a reload shows new messages.
 */
(function () {
    'use strict';
    var list = document.querySelector('[data-chat-thread]');
    if (!list) { return; }
    list.scrollTop = list.scrollHeight;
    var busy = false;
    function poll() {
        if (busy || document.hidden) { return; }
        busy = true;
        var url = window.location.pathname + '?poll=1&t=' + encodeURIComponent(list.getAttribute('data-chat-thread'))
            + '&after=' + encodeURIComponent(list.getAttribute('data-last') || '0');
        fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (d) {
                if (d && d.html) {
                    var atEnd = list.scrollHeight - list.scrollTop - list.clientHeight < 40;
                    list.insertAdjacentHTML('beforeend', d.html);
                    list.setAttribute('data-last', String(d.last));
                    if (atEnd) { list.scrollTop = list.scrollHeight; }
                }
            })
            .catch(function () { /* the next try may work */ })
            .then(function () { busy = false; });
    }
    setInterval(poll, 30000);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) { poll(); } });
})();
