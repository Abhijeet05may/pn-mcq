/*
 * AI question studio (qbank/ai_studio.php): start a run from the form,
 * step it through ai_generate_step.php, and show each draft as an
 * editable card the moment it is written. After every step the page
 * asks which drafts changed and fetches only those cards. A card the
 * person is editing is never replaced; only its verdict is updated.
 */
(function () {
    'use strict';

    window.AiStudio = function (opts) {
        var form = document.getElementById('gen-form');
        var csrf = form.querySelector('input[name="_csrf"]').value;
        var cards = document.getElementById('studio-cards');
        var panel = document.getElementById('studio-run');
        var title = document.getElementById('studio-title');
        var bar = document.getElementById('studio-bar');
        var text = document.getElementById('studio-text');
        var status = document.getElementById('studio-status');
        var msg = document.getElementById('studio-msg');
        var cancelBtn = document.getElementById('studio-cancel');
        var contBtn = document.getElementById('studio-continue');
        var bulkBtn = document.getElementById('studio-bulk');
        var bulkMsg = document.getElementById('studio-bulk-msg');
        var runId = opts.run || 0;
        var stopped = !opts.running;
        var seen = {};
        var act = AiActivity(document.getElementById('studio-activity'), { link: function () { return null; } });

        function post(url, data) {
            var fd = data instanceof FormData ? data : new FormData();
            if (!(data instanceof FormData)) {
                Object.keys(data || {}).forEach(function (k) { fd.append(k, data[k]); });
            }
            fd.set('_csrf', csrf);
            return fetch(url, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .catch(function () { return { ok: false, error: 'Could not reach the server. Check the connection and try again.' }; });
        }
        function toEl(html) {
            var box = document.createElement('div');
            box.innerHTML = html.trim();
            return box.firstElementChild;
        }

        // ---- cards ------------------------------------------------------------
        function preview(t) {
            var out = t.nextElementSibling;
            if (!out || !out.classList.contains('studio-preview')) return;
            out.innerHTML = window.RichText.html(t.value, { staff: true });
            window.RichText.math(out);
        }
        function bindCard(card) {
            card.querySelectorAll('.studio-edit').forEach(function (t) {
                preview(t);
                var timer = null;
                t.addEventListener('input', function () {
                    clearTimeout(timer);
                    timer = setTimeout(function () { preview(t); }, 250);
                });
            });
            card.querySelectorAll('.notice .math').forEach(function (el) { window.RichText.math(el); });
            var f = card.querySelector('.studio-form');
            var mark = function () { card.dataset.dirty = '1'; };
            f.addEventListener('input', mark);
            f.addEventListener('change', function (ev) {
                mark();
                if (ev.target.name === 'correct[]') {
                    ev.target.closest('.studio-option').classList.toggle('is-correct', ev.target.checked);
                }
            });
            card.querySelectorAll('[data-act]').forEach(function (b) {
                b.addEventListener('click', function () { cardAction(card, b.getAttribute('data-act')); });
            });
            card.querySelectorAll('[data-figure]').forEach(function (b) {
                b.addEventListener('click', function () { drawFigure(card, b); });
            });
            seen[card.dataset.id] = card.dataset.status + '|' + card.dataset.review;
        }
        function replace(old, html) {
            var el = toEl(html);
            old.replaceWith(el);
            bindCard(el);
            return el;
        }
        function cardAction(card, what) {
            if (what === 'reject' && !confirm('Reject this question? It is kept on record so the AI does not write it again.')) {
                return Promise.resolve(false);
            }
            var fd = new FormData(card.querySelector('.studio-form'));
            fd.append('action', what);
            if (what === 'approve' && card.dataset.dirty === '1') fd.append('edited', '1');
            var note = card.querySelector('.studio-msg');
            var buttons = card.querySelectorAll('[data-act]');
            buttons.forEach(function (b) { b.disabled = true; });
            note.classList.remove('studio-msg-error');
            note.textContent = { save: 'Saving and checking again…', approve: 'Adding to the bank…', reject: 'Rejecting…' }[what];
            return post('ai_studio.php', fd).then(function (r) {
                if (!r.ok) {
                    buttons.forEach(function (b) { b.disabled = false; });
                    note.classList.add('studio-msg-error');
                    note.textContent = r.error;
                    return false;
                }
                var el = replace(card, r.html);
                var fresh = el.querySelector('.studio-msg');
                if (r.message && fresh) fresh.textContent = r.message;
                return true;
            });
        }

        // The AI draws the figure again from the text in the card, edits included.
        // It lands in the card only; Add to bank or Save is what stores it.
        function drawFigure(card, btn) {
            var which = btn.getAttribute('data-figure');
            var box = card.querySelector('.studio-figure[data-which="' + which + '"]');
            var note = box.querySelector('.studio-figure-msg');
            var fd = new FormData(card.querySelector('.studio-form'));
            fd.set('which', which);
            btn.disabled = true;
            note.classList.remove('studio-msg-error');
            note.textContent = 'Drawing…';
            return post('ai_figure.php', fd).then(function (r) {
                btn.disabled = false;
                if (!r.ok) {
                    note.classList.add('studio-msg-error');
                    note.textContent = r.error;
                    return;
                }
                // Cleaned by the server's allowlist before it was sent.
                var fig = box.querySelector('.ai-figure');
                fig.innerHTML = r.svg;
                fig.hidden = false;
                box.querySelector('textarea[name="' + which + '_svg"]').value = r.svg;
                var remove = box.querySelector('input[name="remove_' + which + '_svg"]');
                if (remove) remove.checked = false;
                card.dataset.dirty = '1';
                btn.textContent = 'Draw this figure again with AI';
                note.textContent = 'New figure: check its labels and numbers, then Add to bank or Save. Nothing is stored until then.';
            });
        }

        // Which drafts of the run changed since last time; fetch those cards only.
        function sync() {
            if (!runId) return Promise.resolve();
            return post('ai_studio.php', { action: 'list', run: runId }).then(function (r) {
                if (!r.ok) return;
                var chain = Promise.resolve();
                r.drafts.forEach(function (d) {
                    var state = d.status + '|' + d.review_status;
                    if (seen[d.id] === state) return;
                    seen[d.id] = state;
                    chain = chain.then(function () {
                        return post('ai_studio.php', { action: 'card', id: d.id }).then(function (c) {
                            if (!c.ok || !c.html) return;
                            var old = document.getElementById('draft-' + d.id);
                            if (!old) {
                                var el = toEl(c.html);
                                cards.insertBefore(el, cards.firstChild);
                                bindCard(el);
                            } else if (old.dataset.dirty === '1') {
                                // The person is editing: keep their text, show the new verdict.
                                var fresh = toEl(c.html);
                                old.querySelector('.studio-pills').replaceWith(fresh.querySelector('.studio-pills'));
                                old.dataset.review = fresh.dataset.review;
                                old.dataset.bulk = '0';
                            } else {
                                replace(old, c.html);
                            }
                        });
                    });
                });
                return chain;
            });
        }

        // ---- the run ------------------------------------------------------------
        function render(p) {
            if (!p.ok) return;
            bar.style.width = (p.requested ? Math.min(100, Math.round(100 * p.saved / p.requested)) : 0) + '%';
            text.textContent = p.saved + ' of ' + p.requested + ' written · ' + p.duplicates + ' duplicates skipped · ' + p.failed + ' failed'
                + (p.pending ? ' · ' + p.pending + ' waiting for the reviewer' : '');
            status.textContent = p.status;
            status.className = 'pill ' + (p.status === 'done' ? 'pill-ok' : (p.status === 'running' ? '' : 'pill-warn'));
            cancelBtn.hidden = !!p.done;
        }
        function showNext(next) {
            if (next) act.now(next, next.verb === 'Reviewing' ? 'Checking' : 'Writing');
        }
        function pause(error) {
            stopped = true;
            msg.hidden = false;
            msg.textContent = error;
            contBtn.hidden = false;
            act.idle('Paused: ' + error);
        }
        function step() {
            if (stopped) return;
            post('ai_generate_step.php', { action: 'step', run: runId }).then(function (p) {
                if (!p.ok) { pause(p.error || 'The step failed.'); return; }
                render(p);
                (p.log || []).forEach(function (item) { act.done(item); });
                sync().then(function () {
                    if (p.message) { pause(p.message + ' Press Continue to try again.'); return; }
                    if (!p.done) {
                        if (!p.busy) showNext(p.next);
                        setTimeout(step, p.busy ? 1500 : 200);
                    } else {
                        act.idle(p.status === 'done' ? 'Finished: ' + p.saved + ' of ' + p.requested + ' written. Correct them below and add them to the bank.' : 'Stopped: ' + (p.error || p.status));
                        if (p.error && p.status !== 'done') { msg.hidden = false; msg.textContent = p.error; }
                    }
                });
            });
        }

        form.addEventListener('submit', function (ev) {
            if (ev.defaultPrevented) return;
            ev.preventDefault();
            var fd = new FormData(form);
            fd.set('action', 'start');
            var go = document.getElementById('gen-submit');
            go.disabled = true;
            post('ai_studio.php', fd).then(function (r) {
                go.disabled = false;
                panel.hidden = false;
                if (!r.ok) {
                    msg.hidden = false;
                    msg.textContent = r.error;
                    return;
                }
                runId = r.run;
                stopped = false;
                seen = {};
                cards.innerHTML = '';
                msg.hidden = true;
                contBtn.hidden = true;
                title.textContent = 'Run #' + runId;
                // Reloading the page, or coming back to it, picks the same run up again.
                history.replaceState(null, '', 'ai_studio.php?run=' + runId);
                showNext(r.next);
                panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
                step();
            });
        });
        cancelBtn.addEventListener('click', function () {
            if (!confirm('Stop writing more questions? Everything written so far stays below.')) return;
            stopped = true;
            post('ai_generate_step.php', { action: 'cancel', run: runId }).then(function (p) {
                render(p);
                act.idle('Stopped. Everything written so far is below.');
            });
        });
        contBtn.addEventListener('click', function () {
            stopped = false;
            msg.hidden = true;
            contBtn.hidden = true;
            act.now(null, 'Trying again');
            step();
        });
        bulkBtn.addEventListener('click', function () {
            var ready = Array.from(cards.querySelectorAll('.studio-card[data-bulk="1"]')).filter(function (c) { return c.dataset.dirty !== '1'; });
            if (!ready.length) { bulkMsg.textContent = 'None ready: a question qualifies when the reviewer passed it, it has no similarity warning, and you have not changed it.'; return; }
            if (!confirm('Add ' + ready.length + ' question' + (ready.length === 1 ? '' : 's') + ' to the bank?')) return;
            bulkBtn.disabled = true;
            var added = 0;
            ready.reduce(function (chain, card) {
                return chain.then(function () {
                    bulkMsg.textContent = 'Adding ' + (added + 1) + ' of ' + ready.length + '…';
                    return cardAction(card, 'approve').then(function (ok) { if (ok) added++; });
                });
            }, Promise.resolve()).then(function () {
                bulkBtn.disabled = false;
                bulkMsg.textContent = added + ' added to the bank.' + (added < ready.length ? ' The others say why on their cards.' : '');
            });
        });

        cards.querySelectorAll('.studio-card').forEach(bindCard);
        if (runId) {
            post('ai_generate_step.php', { action: 'progress', run: runId }).then(render);
            if (!stopped) { showNext(opts.next); step(); } else { act.idle('This run is not writing. Its questions are below.'); }
        }
    };
})();
