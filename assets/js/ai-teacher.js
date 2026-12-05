/*
 * The AI teacher's page (student/ai_teacher.php). Without this script the
 * form posts and the page reloads with the answer. With it: the photo is
 * made smaller on the phone first (and shown before sending), the question
 * appears at once with the AI "writing", the answer is fetched in place,
 * the box grows with its text, Ctrl (or Cmd) + Enter asks, the idea chips
 * start a question, maths is drawn with KaTeX, and Delete asks first.
 * Saving, limits and every check stay on the server.
 */
(function () {
    'use strict';

    var MAX_SIDE = 1600;      // longest side of a photo sent, in pixels
    var QUALITY = 0.85;

    function math(el) {
        if (window.renderMathInElement && el) {
            window.renderMathInElement(el, {
                delimiters: [{ left: '$$', right: '$$', display: true }, { left: '\\[', right: '\\]', display: true },
                             { left: '$', right: '$', display: false }, { left: '\\(', right: '\\)', display: false }],
                throwOnError: false
            });
        }
    }
    function esc(s) {
        return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
    }

    var list = document.querySelector('[data-at-msgs]');
    function toEnd() { if (list) { list.scrollTop = list.scrollHeight; } }

    // KaTeX loads deferred too: draw once it is there.
    window.addEventListener('load', function () {
        document.querySelectorAll('.at-text').forEach(math);
        toEnd();
    });

    document.querySelectorAll('form[data-confirm]').forEach(function (f) {
        f.addEventListener('submit', function (ev) {
            if (!window.confirm(f.getAttribute('data-confirm'))) { ev.preventDefault(); }
        });
    });

    var form = document.querySelector('[data-at-form]');
    if (!form) { return; }
    var box = form.querySelector('textarea');
    var file = form.querySelector('input[type="file"]');
    var preview = form.querySelector('[data-at-preview]');
    var send = form.querySelector('button[type="submit"]');
    var left = document.querySelector('[data-at-left] b');
    var photo = null;          // the smaller photo, as a Blob
    var photoUrl = null;

    function grow() {
        box.style.height = 'auto';
        box.style.height = Math.min(box.scrollHeight, 220) + 'px';
    }
    box.addEventListener('input', grow);
    box.addEventListener('keydown', function (ev) {
        if (ev.key === 'Enter' && (ev.ctrlKey || ev.metaKey)) {
            ev.preventDefault();
            if (form.requestSubmit) { form.requestSubmit(send); } else { send.click(); }
        }
    });

    document.querySelectorAll('[data-idea]').forEach(function (b) {
        b.addEventListener('click', function () {
            box.value = b.getAttribute('data-idea');
            box.focus();
            box.setSelectionRange(box.value.length, box.value.length);
            grow();
        });
    });

    function clearPhoto() {
        photo = null;
        if (photoUrl) { URL.revokeObjectURL(photoUrl); photoUrl = null; }
        file.value = '';
        preview.hidden = true;
        preview.innerHTML = '';
    }
    function showPhoto(name) {
        preview.innerHTML = '<img alt="" src="' + photoUrl + '"><span>' + esc(name) + '</span><button type="button">Remove</button>';
        preview.hidden = false;
        preview.querySelector('button').addEventListener('click', clearPhoto);
    }
    // Draw the picture smaller as a JPEG; a picture the browser cannot read goes as it is.
    function shrink(f) {
        return new Promise(function (resolve) {
            var img = new Image();
            var u = URL.createObjectURL(f);
            img.onload = function () {
                var scale = Math.min(1, MAX_SIDE / Math.max(img.naturalWidth, img.naturalHeight));
                var c = document.createElement('canvas');
                c.width = Math.round(img.naturalWidth * scale);
                c.height = Math.round(img.naturalHeight * scale);
                var g = c.getContext('2d');
                g.fillStyle = '#ffffff';
                g.fillRect(0, 0, c.width, c.height);
                g.drawImage(img, 0, 0, c.width, c.height);
                URL.revokeObjectURL(u);
                c.toBlob(function (b) { resolve(b && b.size < f.size ? b : f); }, 'image/jpeg', QUALITY);
            };
            img.onerror = function () { URL.revokeObjectURL(u); resolve(f); };
            img.src = u;
        });
    }
    if (file) {
        file.addEventListener('change', function () {
            var f = file.files && file.files[0];
            if (!f) { clearPhoto(); return; }
            shrink(f).then(function (b) {
                photo = b;
                if (photoUrl) { URL.revokeObjectURL(photoUrl); }
                photoUrl = URL.createObjectURL(b);
                showPhoto(f.name);
            });
        });
    }

    function bubbleMe(text) {
        var li = document.createElement('li');
        li.className = 'at-msg me';
        li.innerHTML = '<div class="at-bubble">' + (photoUrl ? '<img class="at-photo-img" alt="Your photo" src="' + photoUrl + '">' : '')
            + (text ? '<div class="at-text">' + esc(text).replace(/\n/g, '<br>') + '</div>' : '') + '</div>';
        return li;
    }
    function typing() {
        var li = document.createElement('li');
        li.className = 'at-msg ai at-typing';
        li.setAttribute('aria-label', 'The AI teacher is writing');
        li.innerHTML = '<span class="at-av" aria-hidden="true"></span><div class="at-bubble"><i></i><i></i><i></i></div>';
        return li;
    }
    function showError(msg) {
        var p = form.parentNode.querySelector('.at-err');
        if (!p) {
            p = document.createElement('p');
            p.className = 'at-err';
            p.setAttribute('role', 'alert');
            form.parentNode.insertBefore(p, form);
        }
        p.textContent = msg;
    }

    form.addEventListener('submit', function (ev) {
        if (!window.fetch || !window.FormData) { return; }
        ev.preventDefault();
        var text = box.value.trim();
        if (!text && !photo) { box.focus(); return; }
        var data = new FormData(form);
        data.set('ajax', '1');
        data.delete('photo');
        if (photo) { data.append('photo', photo, 'question.jpg'); }
        send.disabled = true;
        var old = form.parentNode.querySelector('.at-err');
        if (old) { old.remove(); }

        var mine = null, wait = null;
        if (list) {
            mine = bubbleMe(text);
            wait = typing();
            list.appendChild(mine);
            list.appendChild(wait);
            toEnd();
        } else {
            send.textContent = 'Asking…';
        }
        // getAttribute, not form.action: the form's hidden field named "action" hides that property.
        fetch(form.getAttribute('action'), { method: 'POST', body: data, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json().catch(function () { return null; }); })
            .then(function (d) {
                if (d && d.ok && d.redirect) { window.location.href = d.redirect; return; }
                if (!d || !d.ok) { throw new Error((d && d.error) || 'The AI teacher could not answer just now. Please try again.'); }
                if (mine) { mine.remove(); }
                if (wait) { wait.remove(); }
                list.insertAdjacentHTML('beforeend', d.html);
                list.querySelectorAll('.at-text').forEach(math);
                toEnd();
                if (left && typeof d.left === 'number') { left.textContent = String(d.left); }
                box.value = '';
                grow();
                clearPhoto();
                send.disabled = false;
            })
            .catch(function (e) {
                if (mine) { mine.remove(); }
                if (wait) { wait.remove(); }
                // A dropped connection says "Failed to fetch"; the student gets a plain line.
                showError(e && e.message && e.name !== 'TypeError' ? e.message : 'The connection dropped. Please try again.');
                send.disabled = false;
                send.innerHTML = send.innerHTML.replace('Asking…', 'Ask');
            });
    });
    grow();
})();
