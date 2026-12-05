/*
 * Conversations (includes/chat_page.php): keeps the open conversation at
 * its newest message and asks the page every 30 seconds for messages after
 * the last one shown (there is no live connection on the host). The writing
 * box grows with its text, Ctrl (or Cmd) + Enter sends, the chosen files are
 * named beside the clip, and Send is pressed once. Without this script the
 * page still works: a reload shows new messages.
 */
(function () {
    'use strict';

    var forms = document.querySelectorAll('[data-chat-form]');
    Array.prototype.forEach.call(forms, function (form) {
        var box = form.querySelector('textarea');
        var file = form.querySelector('input[type="file"]');
        var picked = form.querySelector('.c-picked');
        var send = form.querySelector('button[type="submit"]');
        function grow() {
            if (!box) { return; }
            box.style.height = 'auto';
            box.style.height = Math.min(box.scrollHeight, 200) + 'px';
        }
        if (box) {
            box.addEventListener('input', grow);
            box.addEventListener('keydown', function (ev) {
                if (ev.key === 'Enter' && (ev.ctrlKey || ev.metaKey)) {
                    ev.preventDefault();
                    if (form.reportValidity()) { form.requestSubmit ? form.requestSubmit(send) : form.submit(); }
                }
            });
            grow();
        }
        if (file && picked) {
            file.addEventListener('change', function () {
                var names = Array.prototype.map.call(file.files, function (f) { return f.name; });
                picked.textContent = names.length > 1 ? names.length + ' files: ' + names.join(', ') : (names[0] || '');
                picked.title = names.join(', ');
            });
        }
        form.addEventListener('submit', function () {
            // A second press would send the message twice.
            setTimeout(function () { if (send) { send.disabled = true; } }, 0);
        });
    });

    var list = document.querySelector('[data-chat-thread]');
    if (!list) { return; }
    list.scrollTop = list.scrollHeight;
    var busy = false;
    function poll() {
        if (busy || document.hidden) { return; }
        busy = true;
        var url = window.location.pathname + '?poll=1&t=' + encodeURIComponent(list.getAttribute('data-chat-thread'))
            + '&after=' + encodeURIComponent(list.getAttribute('data-last') || '0')
            + '&day=' + encodeURIComponent(list.getAttribute('data-day') || '');
        fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (d) {
                if (d && d.html) {
                    var atEnd = list.scrollHeight - list.scrollTop - list.clientHeight < 40;
                    list.insertAdjacentHTML('beforeend', d.html);
                    list.setAttribute('data-last', String(d.last));
                    if (d.day) { list.setAttribute('data-day', d.day); }
                    if (atEnd) { list.scrollTop = list.scrollHeight; }
                }
            })
            .catch(function () { /* the next try may work */ })
            .then(function () { busy = false; });
    }
    setInterval(poll, 30000);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) { poll(); } });
})();
