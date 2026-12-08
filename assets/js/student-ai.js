/*
 * AI helper buttons on the student pages.
 *
 *   <button data-ai="explain" data-question="12" data-attempt="40" data-target="ai-12">
 *
 * The reply is plain text from the server. It is escaped before it goes
 * into the page and then handed to KaTeX, exactly as question text is.
 */
(function () {
    var token = document.querySelector('meta[name="csrf-token"]');
    var endpoint = document.querySelector('meta[name="ai-endpoint"]');
    if (!token || !endpoint) return;

    function esc(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }
    function math(el) {
        if (window.renderMathInElement) {
            renderMathInElement(el, {
                delimiters: [{ left: '$$', right: '$$', display: true }, { left: '$', right: '$', display: false }],
                throwOnError: false
            });
        }
    }
    function post(data) {
        var fd = new FormData();
        fd.append('csrf_token', token.content);
        Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
        return fetch(endpoint.content, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .catch(function () { return { ok: false, error: 'Could not reach the server. Check your connection.' }; });
    }
    function box(target) {
        target.hidden = false;
        target.className = 'ai-box';
        return target;
    }

    document.addEventListener('click', function (ev) {
        var btn = ev.target.closest('[data-ai]');
        if (!btn || btn.disabled) return;
        var target = document.getElementById(btn.getAttribute('data-target'));
        if (!target) return;
        var kind = btn.getAttribute('data-ai');
        var label = btn.textContent;
        btn.disabled = true;
        btn.textContent = 'Thinking…';
        box(target).innerHTML = '<span class="ai-wait">The AI tutor is writing. This can take up to half a minute.</span>';

        post({
            action: kind,
            question_id: btn.getAttribute('data-question') || '',
            attempt_id: btn.getAttribute('data-attempt') || ''
        }).then(function (res) {
            btn.disabled = false;
            btn.textContent = label;
            if (!res.ok) {
                target.innerHTML = '<span class="ai-error">' + esc(res.error) + '</span>';
                return;
            }
            if (kind === 'similar') {
                var html = '<div class="ai-tag">Practice question written by AI · not checked by a teacher</div>'
                    + '<div class="ai-text">' + esc(res.question) + '</div><div class="ai-opts">';
                res.options.forEach(function (o, i) {
                    html += '<button type="button" class="ai-opt" data-n="' + (i + 1) + '">('
                        + String.fromCharCode(97 + i) + ') ' + esc(o) + '</button>';
                });
                html += '</div><div class="ai-check"></div>';
                target.innerHTML = html;
                math(target);
                target.querySelectorAll('.ai-opt').forEach(function (ob) {
                    ob.addEventListener('click', function () {
                        target.querySelectorAll('.ai-opt').forEach(function (x) { x.disabled = true; });
                        post({ action: 'similar_check', id: res.id, chosen: ob.getAttribute('data-n') }).then(function (c) {
                            if (!c.ok) { target.querySelector('.ai-check').innerHTML = '<span class="ai-error">' + esc(c.error) + '</span>'; return; }
                            target.querySelectorAll('.ai-opt').forEach(function (x) {
                                var n = parseInt(x.getAttribute('data-n'), 10);
                                if (n === c.correct) x.classList.add('is-correct');
                                else if (x === ob) x.classList.add('is-wrong');
                            });
                            var chk = target.querySelector('.ai-check');
                            chk.innerHTML = '<b>' + (c.right ? 'Correct.' : 'Not quite.') + '</b> ' + esc(c.explanation).replace(/\n/g, '<br>');
                            math(chk);
                        });
                    });
                });
                return;
            }
            target.innerHTML = '<div class="ai-tag">AI tutor · check with your teacher if unsure</div><div class="ai-text">'
                + esc(res.text).replace(/\n/g, '<br>') + '</div>';
            // Still stuck: the same question goes to a teacher, with what the AI said.
            if (kind === 'explain' && btn.getAttribute('data-question')) {
                var after = document.createElement('div');
                after.className = 'ai-after';
                var ask = document.createElement('a');
                ask.className = 's-btn quiet sm ai-ask';
                ask.href = 'doubts.php?from=ai&question_id=' + encodeURIComponent(btn.getAttribute('data-question'))
                    + '&attempt_id=' + encodeURIComponent(btn.getAttribute('data-attempt') || '');
                ask.textContent = 'Still not clear? Ask a teacher';
                after.appendChild(ask);
                // The same explanation is shown to every student with this answer,
                // so a wrong one is reported; two reports and it is written again.
                var flag = document.createElement('button');
                flag.type = 'button';
                flag.className = 's-btn quiet sm ai-flag';
                flag.textContent = 'This explanation looks wrong';
                flag.addEventListener('click', function () {
                    flag.disabled = true;
                    post({
                        action: 'explain_flag',
                        question_id: btn.getAttribute('data-question'),
                        attempt_id: btn.getAttribute('data-attempt') || ''
                    }).then(function (r) {
                        var note = document.createElement('span');
                        note.className = r.ok ? 'ai-flag-note' : 'ai-error';
                        note.textContent = r.ok ? r.text : r.error;
                        flag.replaceWith(note);
                    });
                });
                after.appendChild(flag);
                target.appendChild(after);
            }
            math(target);
        });
    });
})();
