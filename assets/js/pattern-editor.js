/*
 * The pattern editor (admin/pattern_edit.php): sections as cards (add,
 * remove, move), the part marks and chapter rules under each, what the
 * bank holds for each section, the paper's totals and the points worth
 * checking, and plain-words notes on timing and who may sit it. Saving
 * and every check that matters happen on the server; nothing here saves.
 */
(function () {
    'use strict';
    var form = document.getElementById('pe-form');
    if (!form) return;
    var data = JSON.parse(document.getElementById('pe-data').textContent);
    var body = document.getElementById('sections-body');
    var $ = function (id) { return document.getElementById(id); };
    var all = function (sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); };

    function num(v) { var n = parseFloat(v); return isNaN(n) ? 0 : n; }
    function fmt(n) { return String(Math.round(n * 100) / 100); }
    function signed(n) { return n > 0 ? '+' + fmt(n) : fmt(n); }
    function mode() { var r = form.querySelector('input[name="mode"]:checked'); return r ? r.value : 'practice'; }
    function course() { var c = $('p-cat'); return c ? c.value : ''; }
    function sections() { return all('.section-row', body); }
    function nameOf(sec, i) { var n = sec.querySelector('[name="s_name[]"]').value.trim(); return n || 'Section ' + (i + 1); }

    /* ---- What the bank holds for a section's type ---- */
    function available(type) {
        var byCat = data.available[type] || {};
        var c = course();
        if (c) {
            var sources = data.banks[c] || [c], n = 0;
            sources.forEach(function (s) { n += byCat[s] || 0; });
            return { total: n, text: n + ' in the bank for ' + c };
        }
        var parts = [], total = 0;
        Object.keys(byCat).forEach(function (k) { parts.push(k + ' ' + byCat[k]); total += byCat[k]; });
        return { total: null, text: parts.length ? 'In the bank: ' + parts.join(' · ') : 'None in the bank yet' };
    }

    /* ---- Chapter rules (mock papers) ---- */
    function ruleWarn(rule, sec) {
        var type = sec.querySelector('.js-sec-type').value;
        var chap = rule.querySelector('.js-rule-chap').value;
        var diff = rule.querySelector('.js-rule-diff').value || 'any';
        var cnt = parseInt(rule.querySelector('.js-rule-cnt').value || '0', 10);
        var warn = rule.querySelector('.js-rule-warn');
        warn.textContent = '';
        if (!chap) return false;
        var have = (((data.ruleAvailable[chap] || {})[type] || {})[diff]) || 0;
        if (cnt > have) { warn.textContent = 'Only ' + have + ' available'; return true; }
        return false;
    }
    function rulesOf(sec) { return all('.rule-row', sec); }
    function syncRules(sec) {
        var box = sec.querySelector('.rules-row');
        var rules = rulesOf(sec), mock = mode() === 'mock', total = 0;
        rules.forEach(function (r) {
            total += parseInt(r.querySelector('.js-rule-cnt').value || '0', 10);
            // A practice pattern keeps no rules: hidden ones must not block the form.
            all('select, input', r).forEach(function (el) { el.disabled = !mock; });
        });
        box.querySelector('.js-rule-total').textContent = total;
        box.querySelector('.js-rules-empty').hidden = rules.length > 0;
        box.hidden = !mock;
        var count = sec.querySelector('.js-sec-count');
        if (mock && rules.length) { count.value = total; count.readOnly = true; } else { count.readOnly = false; }
    }

    /* ---- One section: hints, part marks, passage box, its line ---- */
    function syncSection(sec) {
        var type = sec.querySelector('.js-sec-type').value;
        sec.querySelector('.js-passage-field').hidden = type !== 'passage';
        sec.querySelector('.ladder-row').hidden = sec.querySelector('.js-sec-partial').value !== 'jee_adv_partial';
        syncRules(sec);
        var count = parseInt(sec.querySelector('.js-sec-count').value || '0', 10);
        var av = available(type), hint = sec.querySelector('.js-sec-hint');
        hint.textContent = av.text;
        hint.classList.toggle('is-warn', av.total !== null && count > av.total);
        var right = num(sec.querySelector('[name="s_marks_c[]"]').value);
        var wrong = num(sec.querySelector('[name="s_marks_w[]"]').value);
        var mins = parseInt(sec.querySelector('[name="s_minutes[]"]').value || '0', 10);
        var bits = [count + ' × ' + signed(right) + ' = ' + fmt(count * right) + ' marks',
            wrong < 0 ? fmt(wrong) + ' for a wrong answer' : 'no penalty for a wrong answer'];
        if (sec.querySelector('.js-sec-partial').value === 'jee_adv_partial') bits.push('part marks');
        if (mins > 0) bits.push(mins + ' min');
        sec.querySelector('.js-sec-sum').textContent = bits.join(' · ');
    }

    /* ---- The paper: totals, timing, things to check ---- */
    function refresh() {
        var secs = sections(), q = 0, marks = 0, timed = 0, minsTotal = 0, warns = [], lines = [];
        secs.forEach(function (sec, i) {
            syncSection(sec);
            sec.querySelector('.js-sec-no').textContent = i + 1;
            sec.querySelector('.js-move-up').disabled = i === 0;
            sec.querySelector('.js-move-down').disabled = i === secs.length - 1;
            var count = parseInt(sec.querySelector('.js-sec-count').value || '0', 10);
            var right = num(sec.querySelector('[name="s_marks_c[]"]').value);
            var wrong = num(sec.querySelector('[name="s_marks_w[]"]').value);
            var mins = parseInt(sec.querySelector('[name="s_minutes[]"]').value || '0', 10);
            var type = sec.querySelector('.js-sec-type').value;
            q += count;
            marks += count * right;
            if (mins > 0) { timed++; minsTotal += mins; }
            lines.push([nameOf(sec, i), count + ' Q · ' + fmt(count * right)]);
            var label = nameOf(sec, i);
            var av = available(type);
            if (av.total !== null && count > av.total) warns.push(label + ' asks for ' + count + ' questions; the bank holds ' + av.total + ' for this course, so the paper would be shorter.');
            if (sec.querySelector('.js-sec-partial').value === 'jee_adv_partial' && type !== 'multiple') warns.push(label + ': part marks apply only to one-or-more-correct questions.');
            if (wrong > 0) warns.push(label + ': a wrong answer gains marks. A penalty is written as a negative number, such as -1.');
            if (right <= 0) warns.push(label + ': a right answer earns nothing.');
            if (mode() === 'mock' && rulesOf(sec).some(function (r) { return ruleWarn(r, sec); })) warns.push(label + ': a chapter has fewer questions than asked for.');
        });

        var dur = $('p-dur'), durHint = form.querySelector('.js-dur-hint'), timing = form.querySelector('.js-timing');
        var early = form.querySelector('.js-early');
        if (timed > 0 && timed === secs.length) {
            dur.value = minsTotal;
            dur.readOnly = true;
            durHint.textContent = 'The total of the sections\' minutes.';
            timing.textContent = 'Section by section: ' + minsTotal + ' minutes in all. Each section closes when its time is up and cannot be opened again.';
            timing.classList.remove('is-warn');
            early.hidden = false;
        } else {
            dur.readOnly = false;
            durHint.textContent = 'One clock for the whole paper.';
            early.hidden = true;
            if (timed > 0) {
                timing.textContent = 'Minutes are set on some sections but not all. Give every section its minutes, or clear them all for one clock.';
                timing.classList.add('is-warn');
                warns.push('Give every section its minutes, or none.');
            } else {
                timing.textContent = 'One clock: ' + (parseInt(dur.value || '0', 10)) + ' minutes for the whole paper. Give every section minutes to time them one by one.';
                timing.classList.remove('is-warn');
            }
        }

        $('pe-q').textContent = q;
        $('pe-m').textContent = fmt(marks);
        $('pe-t').textContent = dur.value || 0;
        $('pe-s').textContent = secs.length;
        var br = $('pe-break');
        br.innerHTML = '';
        lines.forEach(function (l) {
            var li = document.createElement('li');
            var a = document.createElement('span'), b = document.createElement('span');
            a.textContent = l[0]; b.textContent = l[1];
            li.appendChild(a); li.appendChild(b);
            br.appendChild(li);
        });

        warns = warns.concat(whenNote());
        var wl = $('pe-warns');
        wl.innerHTML = '';
        warns.forEach(function (w) { var li = document.createElement('li'); li.textContent = w; wl.appendChild(li); });
        $('pe-ok').hidden = warns.length > 0;

        catHint();
        uiDefault();
        batchNote();
    }

    /* ---- Notes in plain words ---- */
    function when(v) {
        var d = new Date(v);
        return isNaN(d) ? v : d.toLocaleString(undefined, { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
    }
    function whenNote() {
        var note = form.querySelector('.js-when'), warns = [];
        var on = form.querySelector('input[name="is_active"]').checked;
        var o = $('p-opens').value, c = $('p-closes').value, max = parseInt($('p-max').value || '0', 10);
        var text;
        if (o && c && new Date(c) <= new Date(o)) {
            text = 'The closing time has to be after the opening time.';
            warns.push(text);
        } else if (!on) {
            text = 'Hidden: no student can start it until "Shown to students" is on.';
        } else if (!o && !c) {
            text = 'Always open.';
        } else {
            text = (o ? (new Date(o) > new Date() ? 'Opens ' : 'Opened ') + when(o) : 'Open now') + (c ? '; closes ' + when(c) + ', and every paper still open ends then.' : '.');
        }
        if (max > 0) text += ' Each student may sit it ' + (max === 1 ? 'once' : max + ' times') + '.';
        note.textContent = text;
        note.classList.toggle('is-warn', warns.length > 0);
        return warns;
    }
    function catHint() {
        var h = form.querySelector('.js-cat-hint');
        if (!h) return;
        var c = course();
        if (mode() === 'mock') {
            h.textContent = c ? 'Listed only under ' + c + '.' : 'Listed under every course.';
        } else {
            h.textContent = c ? 'Practice papers of ' + c + ' are marked with this pattern.' : 'Used where its name matches a course, or as the fallback.';
        }
    }
    function uiDefault() {
        var r = form.querySelector('input[name="ui_allowed"]:checked');
        form.querySelector('.js-ui-default').hidden = !r || r.value !== 'both';
    }
    function batchNote() {
        var n = form.querySelector('.js-batch-note');
        if (!n) return;
        var ticked = all('input[name="batches[]"]:checked', form).length;
        n.textContent = ticked
            ? 'Only students of the ' + (ticked === 1 ? 'ticked batch' : ticked + ' ticked batches') + ' can sit it; it is listed on their dashboard under "Set for you". Guests cannot.'
            : 'No batch ticked: open to everyone, guests included.';
    }

    /* ---- The code made from the name, for a new pattern ---- */
    var code = $('p-code'), nameIn = $('p-name');
    var codeTouched = code.getAttribute('data-new') !== '1' || code.value !== '';
    code.addEventListener('input', function () { codeTouched = code.value !== ''; });
    nameIn.addEventListener('input', function () {
        if (!codeTouched) code.value = nameIn.value.toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 40);
    });

    /* ---- Adding, removing and moving ---- */
    var nextKey = sections().reduce(function (m, s) { return Math.max(m, parseInt(s.getAttribute('data-sidx'), 10) || 0); }, 0) + 1;
    function fromTemplate(id, key) {
        var t = document.createElement('template');
        t.innerHTML = $(id).innerHTML.replace(/__KEY__/g, String(key));
        return t.content;
    }
    $('add-section').addEventListener('click', function () {
        var key = nextKey++;
        body.appendChild(fromTemplate('section-template', key));
        var sec = body.lastElementChild;
        refresh();
        sec.querySelector('[name="s_name[]"]').focus();
        sec.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    });
    body.addEventListener('click', function (ev) {
        var b = ev.target.closest('button');
        if (!b) return;
        var sec = b.closest('.section-row');
        if (b.classList.contains('js-remove-section')) {
            if (sections().length === 1) { window.alert('A pattern needs at least one section.'); return; }
            if (!window.confirm('Remove "' + nameOf(sec, sections().indexOf(sec)) + '"? It is gone once you save.')) return;
            sec.remove();
        } else if (b.classList.contains('js-move-up') && sec.previousElementSibling) {
            body.insertBefore(sec, sec.previousElementSibling);
            b.focus();
        } else if (b.classList.contains('js-move-down') && sec.nextElementSibling) {
            body.insertBefore(sec.nextElementSibling, sec);
            b.focus();
        } else if (b.classList.contains('js-add-rule')) {
            var key = sec.getAttribute('data-sidx');
            sec.querySelector('.rules-body').appendChild(fromTemplate('rule-template', key));
            sec.querySelector('.rules-body').lastElementChild.querySelector('select').focus();
        } else if (b.classList.contains('js-remove-rule')) {
            b.closest('.rule-row').remove();
        } else {
            return;
        }
        dirty = true;
        refresh();
    });

    /* ---- Everything else just redraws ---- */
    var dirty = false, submitting = false;
    form.addEventListener('input', function () { dirty = true; refresh(); });
    form.addEventListener('change', function () { dirty = true; refresh(); });
    form.addEventListener('submit', function () { submitting = true; });
    window.addEventListener('beforeunload', function (e) { if (dirty && !submitting) { e.preventDefault(); e.returnValue = ''; } });
    document.addEventListener('keydown', function (e) {
        if ((e.ctrlKey || e.metaKey) && !e.altKey && e.key.toLowerCase() === 's') {
            e.preventDefault();
            if (form.reportValidity()) { submitting = true; form.submit(); }
        }
    });

    refresh();
})();
