/*
 * The Exam Center test screen: the computer-based exam's layout and its
 * rules, drawn on top of QuizEngine (quiz_engine.js), which does all
 * saving, timing and handing in exactly as for the Modern screen.
 *
 * Strict save (QUIZ_UI.strictSave, the default) is the exam's own rule:
 * what is ticked or typed is only a draft until Save & Next or Mark for
 * Review & Next. Moving away, running out of time or handing in keeps the
 * last saved answer; the engine is started with saveOnChange off for that.
 * With strict save off every change is saved as on the Modern screen.
 */
(function () {
    const E = QuizEngine;
    const esc = E.esc;
    const T = QUIZ_UI.text;
    const STRICT = QUIZ_UI.strictSave;
    const KEYPAD_ONLY = QUIZ_UI.keypadOnly;
    const all = E.questions;
    const $ = id => document.getElementById(id);

    const TYPE = { single: 'MCQ', passage: 'MCQ', multiple: 'MSQ', numerical: 'SA' };
    const STATES = ['answered', 'not-answered', 'not-visited', 'marked', 'marked-answered'];
    const STATE_TEXT = {
        'answered': T.answered, 'not-answered': T.not_answered, 'not-visited': T.not_visited,
        'marked': T.marked, 'marked-answered': T.marked_answered
    };
    const WORDS = ['ZERO', 'ONE', 'TWO', 'THREE', 'FOUR', 'FIVE', 'SIX', 'SEVEN', 'EIGHT', 'NINE', 'TEN',
        'ELEVEN', 'TWELVE', 'THIRTEEN', 'FOURTEEN', 'FIFTEEN', 'SIXTEEN', 'SEVENTEEN', 'EIGHTEEN', 'NINETEEN', 'TWENTY'];

    // The strings carry our own <b> markup; only numbers go into them.
    function t(key, vars) {
        let s = T[key] || key;
        Object.keys(vars || {}).forEach(k => { s = s.split('{' + k + '}').join(String(vars[k])); });
        return s;
    }
    function num(n) { return String(Math.round(n * 100) / 100); }
    function signed(n) { return n > 0 ? '+' + num(n) : (n < 0 ? '−' + num(-n) : '0'); }

    function katex(el) {
        if (!window.renderMathInElement) return;
        renderMathInElement(el, {
            delimiters: [
                {left: "$$", right: "$$", display: true},
                {left: "\\[", right: "\\]", display: true},
                {left: "$", right: "$", display: false},
                {left: "\\(", right: "\\)", display: false}
            ],
            throwOnError: false
        });
    }

    // ---------------------------------------------------------------
    // The section box: the rules of the section, from its own marking,
    // shown above every question in it as the real screen does.
    // ---------------------------------------------------------------
    function sectionType(sec) {
        const n = { single: 0, multiple: 0, numerical: 0 };
        sec.questions.forEach(q => { n[q.question_type === 'passage' ? 'single' : q.question_type]++; });
        return Object.keys(n).reduce((a, b) => (n[b] > n[a] ? b : a));
    }

    const boxes = {};
    function sectionBox(sIdx) {
        if (boxes[sIdx]) return boxes[sIdx];
        const sec = E.sections[sIdx];
        const r = sec.rules || { no: sIdx + 1, correct: 0, wrong: 0, blank: 0, partial: false };
        const count = sec.questions.length;
        const type = sectionType(sec);
        const options = Math.max(0, ...sec.questions.map(q => (q.options || []).length)) || 4;
        const li = s => `<li>${s}</li>`;

        let h = `<div class="ec-secbox"><div class="ec-secbox-title">${esc(t('box.title', { n: r.no || sIdx + 1, max: num(count * r.correct) }))}</div><ul>`;
        h += li(t('box.count', { words: WORDS[count] || count, count: (count < 10 ? '0' : '') + count, s: count === 1 ? '' : 's' }));
        if (type === 'multiple') {
            h += li(t('box.msq', { options: WORDS[options] || options })) + li(t('box.msq.do'));
        } else if (type === 'numerical') {
            h += li(t('box.sa')) + li(t('box.sa.do')) + li(t('box.sa.round'));
        } else {
            h += li(t('box.mcq', { options: WORDS[options] || options })) + li(t('box.mcq.do'));
        }
        if (sec.questions.some(q => q.passage)) h += li(t('box.passage'));

        const rows = [];
        const full = type === 'multiple' ? 'box.full.msq' : (type === 'numerical' ? 'box.full.sa' : 'box.full.one');
        rows.push([t('box.full'), signed(r.correct), t(full)]);
        // The section's own part marks; the site default for an older payload.
        const ladder = r.ladder || QUIZ_UI.ladder || {};
        if (type === 'multiple' && r.partial) {
            rows.push([t('box.partial'), signed(ladder.three_of_four), t('box.p3')]);
            rows.push([t('box.partial'), signed(ladder.two), t('box.p2')]);
            rows.push([t('box.partial'), signed(ladder.one), t('box.p1')]);
        }
        if (type === 'numerical' && r.wrong === 0) {
            rows.push([t('box.zero'), signed(r.blank), t('box.zero.sa')]);
        } else {
            rows.push([t('box.zero'), signed(r.blank), t(type === 'numerical' ? 'box.zero.blank_sa' : 'box.zero.blank')]);
        }
        if (r.wrong !== 0) rows.push([t('box.negative'), signed(r.wrong), t('box.other')]);

        h += `<li>${t('box.scheme')}<table class="ec-scheme">` + rows.map(x =>
            `<tr><td><i>${x[0]}</i></td><td>:</td><td>${x[1]}</td><td>${x[2]}</td></tr>`).join('') + `</table></li>`;

        if (type === 'multiple' && r.partial) {
            const lines = [t('box.ex.all', { full: signed(r.correct) })];
            [['A', 'B'], ['A', 'D'], ['B', 'D']].forEach(p => lines.push(t('box.ex.two', { a: p[0], b: p[1], m: signed(ladder.two) })));
            ['A', 'B', 'D'].forEach(a => lines.push(t('box.ex.one', { a: a, m: signed(ladder.one), s: ladder.one === 1 ? '' : 's' })));
            lines.push(t('box.ex.none'), t('box.ex.other', { neg: signed(r.wrong) }));
            h += li(t('box.example') + '<br>' + lines.join('<br>'));
        }
        h += `</ul></div>`;
        return (boxes[sIdx] = h);
    }

    // ---------------------------------------------------------------
    // The question
    // ---------------------------------------------------------------
    function questionBody(q) {
        let h = `<div class="ec-qbox">`;
        if (q.passage) {
            h += `<div class="ec-passage">${q.passage.html ?? esc(q.passage.text)}</div>`;
            if (q.passage.image) h += `<div class="ec-qimg"><img src="${esc(q.passage.image)}" alt="Passage figure"></div>`;
        }
        // question_html is made safe on the server (lib/RichText.php).
        h += `<div class="ec-qtext">${q.question_html ?? esc(q.question)}</div>`;
        if (q.image) h += `<div class="ec-qimg"><img src="${esc(q.image)}" alt="Figure"></div>`;
        return h + `</div>`;
    }

    function optionList(q, answer, readOnly) {
        const type = q.question_type === 'multiple' ? 'checkbox' : 'radio';
        const picked = answer ? answer.split(',') : [];
        // A figure-choice question with no option rows: the labels are all
        // there is to pick, so they are shown, as in the Modern screen.
        const opts = (q.options_in_figure == 1 && !(q.options && q.options.length))
            ? ['A', 'B', 'C', 'D'].map((l, i) => ({ n: i + 1, html: l, label: true }))
            : (q.options || []);
        return `<div class="ec-opts">` + opts.map(o => {
            const body = o.image
                ? `<img class="ec-opt-img" src="${esc(o.image)}" alt="Option ${esc(o.n)}">`
                : (o.label ? esc(o.html) : (o.html ?? esc(o.text)));
            // Read-only (the Question Paper window) shows a letter where the
            // answer screen has a button, so the options can still be told apart.
            const input = readOnly ? `<span class="ec-opt-letter">(${'ABCDEF'.charAt(o.n - 1)})</span>` :
                `<input type="${type}" name="opt" value="${esc(o.n)}" ${picked.includes(String(o.n)) ? 'checked' : ''}>`;
            return `<label class="ec-opt">${input}<span class="ec-opt-text">${body}</span></label>`;
        }).join('') + `</div>`;
    }

    function keypad(value) {
        const key = (k, label, cls, aria) =>
            `<button type="button" class="ec-key${cls ? ' ' + cls : ''}" data-key="${k}"${aria ? ` aria-label="${esc(aria)}"` : ''}>${label}</button>`;
        return `<div class="ec-sa">
            <input type="text" id="ans-numerical" class="ec-sa-box" value="${esc(value)}" inputmode="none" autocomplete="off"
                spellcheck="false" aria-label="${esc(T.answer_box)}"${KEYPAD_ONLY ? ' readonly' : ''}>
            <div class="ec-keypad" role="group" aria-label="Keypad">
                ${key('back', esc(T.backspace), 'ec-key-wide')}
                <div class="ec-keys">${['7', '8', '9', '4', '5', '6', '1', '2', '3', '0', '.', '-'].map(k =>
                    key(k, k, '', k === '-' ? T.minus : (k === '.' ? T.point : ''))).join('')}</div>
                <div class="ec-keys ec-keys-two">${key('left', '&larr;', '', T.left)}${key('right', '&rarr;', '', T.right)}</div>
                ${key('clear', esc(T.clear_all), 'ec-key-wide')}
            </div>
        </div>`;
    }

    function renderQuestion() {
        const qObj = E.current();
        const q = qObj.q;
        const r = E.sections[qObj.sectionIdx].rules || { correct: 0, wrong: 0 };
        $('ec-qno').textContent = qObj.localIdx + 1;
        $('ec-qtype').textContent = TYPE[q.question_type] || 'MCQ';
        $('ec-marks').innerHTML = `${esc(T.marks)}: <b class="ec-plus">${num(r.correct)}</b> | ${esc(T.negative)}: `
            + `<b class="ec-minus">${r.wrong === 0 ? '0' : Math.abs(r.wrong).toFixed(1)}</b>`;

        let h = sectionBox(qObj.sectionIdx) + questionBody(q);
        h += q.question_type === 'numerical' ? keypad(qObj.answer) : optionList(q, qObj.answer, false);
        if (QUIZ_UI.showConfidence) {
            h += `<div class="ec-conf" role="group" aria-label="${esc(T.how_sure)}"><span>${esc(T.how_sure)}</span>` +
                [['sure', T.sure], ['unsure', T.unsure], ['guess', T.guess]].map(([v, l]) =>
                    `<button type="button" class="ec-conf-chip${qObj.confidence === v ? ' is-on' : ''}" data-conf="${v}" aria-pressed="${qObj.confidence === v}">${esc(l)}</button>`).join('') +
                `</div>`;
        }
        const area = $('question-area');
        area.innerHTML = h;
        katex(area);
        caret = null;
        lastGood = q.question_type === 'numerical' ? qObj.answer : '';
        $('ec-qscroll').scrollTop = 0;
    }

    // ---------------------------------------------------------------
    // Palette, legend, tabs
    // ---------------------------------------------------------------
    function renderPalette() {
        const sIdx = E.currentSection();
        const cur = E.current();
        $('palette-grid').innerHTML = E.sections[sIdx].questions.map((q, i) => {
            const g = all.findIndex(x => x.qId == q.id);
            const st = E.status(all[g]);
            return `<button type="button" class="ec-sym ec-pal ec-${st}${all[g] === cur ? ' is-current' : ''}" data-g="${g}"
                aria-label="${i + 1}: ${esc(STATE_TEXT[st])}"${all[g] === cur ? ' aria-current="true"' : ''}><span>${i + 1}</span><i class="ec-tick"></i></button>`;
        }).join('');
        $('ec-panel-sec').textContent = E.sections[sIdx].name;

        const c = E.counts(sIdx);
        $('count-ans').textContent = c['answered'];
        $('count-not-ans').textContent = c['not-answered'];
        $('count-not-vis').textContent = c['not-visited'];
        $('count-mark').textContent = c['marked'];
        $('count-mark-ans').textContent = c['marked-answered'];

        // Each tab's counts, for the hover and focus tooltip.
        document.querySelectorAll('.ec-tab').forEach((tab, i) => {
            const k = E.counts(i);
            tab.querySelector('.ec-tip').innerHTML = `<b>${esc(E.sections[i].name)}</b>` +
                STATES.map(s => `<span>${esc(STATE_TEXT[s])}: ${k[s]}</span>`).join('');
        });
    }

    // Timed by section: Submit only in the last section; before it the
    // button ends the section early where the pattern allows that.
    function updateSubmit() {
        const btn = $('btn-submit-test');
        if (!E.timed || E.isLastSection()) {
            btn.hidden = false;
            btn.textContent = T.submit;
            btn.dataset.next = '';
            return;
        }
        btn.hidden = !E.canEndSection();
        btn.textContent = T.next_section;
        btn.dataset.next = '1';
    }

    // On the last question Save & Next becomes Save & Submit (saves, then
    // the summary); timed by section, an earlier section's last only saves.
    function updateNextButtons() {
        const last = E.isLastQuestion();
        const finish = last && E.canSubmit();
        $('btn-save-next').textContent = finish ? T.save_submit : (last ? T.save : T.save_next);
        $('btn-save-next').dataset.finish = finish ? '1' : '';
        $('btn-mark-next').textContent = last ? T.mark : T.mark_next;
    }

    function render() {
        document.querySelectorAll('.ec-tab').forEach((tab, i) => {
            const on = i === E.currentSection();
            tab.classList.toggle('active', on);
            tab.setAttribute('aria-selected', on ? 'true' : 'false');
            tab.classList.toggle('locked', E.sectionLocked(i));
            tab.disabled = E.sectionLocked(i);
        });
        updateSubmit();
        updateNextButtons();
        $('ec-last-note').hidden = true;
        renderQuestion();
        renderPalette();
    }

    function readAnswer() {
        const qObj = E.current();
        if (qObj.q.question_type === 'numerical') {
            const box = $('ans-numerical');
            if (!box) return undefined;
            const v = E.cleanNumber(box.value);
            // "-" or "." on its own is a number still being entered, not an answer.
            return /\d/.test(v) ? v : '';
        }
        const picked = [];
        document.querySelectorAll('input[name="opt"]').forEach(c => { if (c.checked) picked.push(c.value); });
        return picked.join(',');
    }

    // ---------------------------------------------------------------
    // The three buttons
    // ---------------------------------------------------------------
    function showLast() {
        if (E.isTimeUp()) return;
        $('ec-last-note').textContent = E.timed && !E.isLastSection() ? T.last_in_section : T.last;
        $('ec-last-note').hidden = false;
    }
    $('btn-save-next').addEventListener('click', () => {
        if (E.isTimeUp()) return;
        const finish = $('btn-save-next').dataset.finish === '1';
        if (E.saveAndNext()) return;
        if (finish && E.canSubmit()) showSummary(); else showLast();
    });
    $('btn-mark-next').addEventListener('click', () => { if (!E.isTimeUp() && !E.markAndNext()) showLast(); });
    $('btn-clear').addEventListener('click', () => {
        if (E.isTimeUp()) return;
        if (!STRICT) { E.clearResponse(); return; }
        // Only the screen is cleared. A saved answer goes when the student
        // saves this empty response, as in the real exam.
        document.querySelectorAll('input[name="opt"]').forEach(c => { c.checked = false; });
        const box = $('ans-numerical');
        if (box) { box.value = ''; caret = 0; lastGood = ''; }
    });

    const area = $('question-area');
    area.addEventListener('change', ev => {
        if (ev.target.matches('input[name="opt"]')) E.answerPicked();
    });
    area.addEventListener('click', ev => {
        const chip = ev.target.closest('.ec-conf-chip');
        if (!chip) return;
        const now = E.toggleConfidence(chip.getAttribute('data-conf'));
        if (E.isTimeUp()) return;
        document.querySelectorAll('.ec-conf-chip').forEach(b => {
            const on = b.getAttribute('data-conf') === now;
            b.classList.toggle('is-on', on);
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
    });

    // ---------------------------------------------------------------
    // The numeric keypad. It writes at the cursor, as the real one does;
    // the arrows move the cursor. Only a number can be built: digits, one
    // decimal point, a minus sign only at the front, at most 12 digits.
    // ---------------------------------------------------------------
    let caret = null;
    let lastGood = '';
    function valid(v) {
        return /^-?\d*\.?\d*$/.test(v) && v.replace(/[-.]/g, '').length <= 12;
    }
    function boxChanged() {
        if (!STRICT) E.answerTyped();
    }
    area.addEventListener('click', ev => {
        const key = ev.target.closest('.ec-key');
        const box = $('ans-numerical');
        if (E.isTimeUp() || !key || !box) return;
        const k = key.getAttribute('data-key');
        let v = box.value;
        let pos = caret === null ? v.length : Math.min(caret, v.length);
        if (k === 'left') { pos = Math.max(0, pos - 1); }
        else if (k === 'right') { pos = Math.min(v.length, pos + 1); }
        else if (k === 'back') { if (pos > 0) { v = v.slice(0, pos - 1) + v.slice(pos); pos--; } }
        else if (k === 'clear') { v = ''; pos = 0; }
        else {
            const next = v.slice(0, pos) + k + v.slice(pos);
            if (!valid(next)) return;
            v = next;
            pos++;
        }
        const changed = v !== box.value;
        box.value = v;
        lastGood = v;
        caret = pos;
        try { box.setSelectionRange(pos, pos); } catch (e) { }
        if (changed) boxChanged();
    });
    function trackCaret(ev) {
        if (ev.target.id === 'ans-numerical') caret = ev.target.selectionStart;
    }
    area.addEventListener('keyup', trackCaret);
    area.addEventListener('click', trackCaret);
    area.addEventListener('focusin', ev => { if (ev.target.id === 'ans-numerical') lastGood = ev.target.value; });
    area.addEventListener('keydown', ev => {
        if (ev.target.id !== 'ans-numerical') return;
        if (KEYPAD_ONLY) {
            // As in the real exam: the on-screen keypad is the only way in.
            if (ev.key !== 'Tab') ev.preventDefault();
            return;
        }
        if (ev.ctrlKey || ev.metaKey || ev.key.length > 1) return;
        if (!/[0-9.\-]/.test(ev.key)) ev.preventDefault();
    });
    area.addEventListener('paste', ev => { if (ev.target.id === 'ans-numerical' && KEYPAD_ONLY) ev.preventDefault(); });
    area.addEventListener('input', ev => {
        if (ev.target.id !== 'ans-numerical' || E.isTimeUp()) return;
        const box = ev.target;
        // Typed or pasted: anything that is not a number is undone.
        if (!valid(box.value)) {
            const at = Math.max(0, (box.selectionStart || 0) - (box.value.length - lastGood.length));
            box.value = lastGood;
            try { box.setSelectionRange(at, at); } catch (e) { }
            return;
        }
        lastGood = box.value;
        caret = box.selectionStart;
        boxChanged();
    });

    // ---------------------------------------------------------------
    // Navigation: palette, tabs, scrolling, folding the panel
    // ---------------------------------------------------------------
    const body = document.body;
    function narrow() { return window.innerWidth < 900; }
    function closeSheet() { body.classList.remove('ec-panel-open'); }

    $('palette-grid').addEventListener('click', ev => {
        const b = ev.target.closest('[data-g]');
        if (!b) return;
        E.goTo(parseInt(b.getAttribute('data-g'), 10));
        if (narrow()) closeSheet();
    });
    document.querySelectorAll('.ec-tab').forEach(tab => {
        tab.addEventListener('click', () => {
            const first = E.firstOfSection(parseInt(tab.getAttribute('data-sec'), 10));
            if (first) E.goTo(first.globalIdx);
        });
    });
    $('ec-to-top').addEventListener('click', () => { $('ec-qscroll').scrollTo({ top: 0, behavior: 'smooth' }); });
    $('ec-to-bottom').addEventListener('click', () => {
        const s = $('ec-qscroll');
        s.scrollTo({ top: s.scrollHeight, behavior: 'smooth' });
    });

    function setFolded(folded) {
        body.classList.toggle('ec-folded', folded);
        $('ec-collapse').setAttribute('aria-expanded', folded ? 'false' : 'true');
        $('ec-collapse').setAttribute('aria-label', folded ? T.expand : T.collapse);
    }
    $('ec-collapse').addEventListener('click', () => {
        if (narrow()) { body.classList.add('ec-panel-open'); return; }
        setFolded(!body.classList.contains('ec-folded'));
    });
    $('ec-palette-open').addEventListener('click', () => body.classList.add('ec-panel-open'));
    $('ec-scrim').addEventListener('click', closeSheet);
    window.addEventListener('resize', () => { if (!narrow()) closeSheet(); });

    // ---------------------------------------------------------------
    // Windows: instructions, question paper, submit summary
    // ---------------------------------------------------------------
    let opener = null;
    function openModal(id) {
        opener = document.activeElement;
        $(id).hidden = false;
        const focusable = $(id).querySelector('[data-close], button');
        if (focusable) focusable.focus();
    }
    function closeModal(id) {
        $(id).hidden = true;
        if (opener && opener.focus) opener.focus();
    }
    ['ec-instr-modal', 'ec-paper-modal'].forEach(id => {
        $(id).addEventListener('click', ev => {
            if (ev.target === $(id) || ev.target.closest('[data-close]')) closeModal(id);
        });
    });
    document.addEventListener('keydown', ev => {
        if (ev.key !== 'Escape') return;
        ['ec-instr-modal', 'ec-paper-modal', 'submit-summary'].forEach(id => { if (!$(id).hidden) closeModal(id); });
        closeSheet();
    });
    $('ec-open-instr').addEventListener('click', () => openModal('ec-instr-modal'));

    // Every question of the open section, to read; nothing can be answered here.
    $('ec-open-paper').addEventListener('click', () => {
        const sec = E.sections[E.currentSection()];
        const out = $('ec-paper-body');
        out.innerHTML = `<h3 class="ec-paper-sec">${esc(sec.name)}</h3>` + sec.questions.map((q, i) =>
            `<div class="ec-paper-q"><div class="ec-qno">${esc(T.question_no)} ${i + 1}</div>${questionBody(q)}` +
            (q.question_type === 'numerical' ? '' : optionList(q, '', true)) + `</div>`).join('');
        katex(out);
        openModal('ec-paper-modal');
    });

    function showSummary() {
        const s = E.summary();
        $('summary-body').innerHTML = s.rows.map(r =>
            `<tr><td>${esc(r.name)}</td><td>${r.c.total}</td>` + STATES.map(st => `<td>${r.c[st]}</td>`).join('') + `</tr>`
        ).join('');
        $('summary-note').textContent = s.note;
        openModal('submit-summary');
        $('summary-confirm').focus();
    }
    $('btn-submit-test').addEventListener('click', () => {
        if (E.isTimeUp()) return;
        const btn = $('btn-submit-test');
        if (btn.dataset.next === '1') {
            if (!window.confirm(T.next_section_ask)) return;
            btn.disabled = true;
            E.nextSection().then(ok => {
                btn.disabled = false;
                if (!ok) window.alert(T.next_section_fail);
            });
            return;
        }
        showSummary();
    });
    $('summary-cancel').addEventListener('click', () => closeModal('submit-summary'));
    $('summary-confirm').addEventListener('click', () => {
        if (E.isTimeUp()) return;
        $('summary-confirm').disabled = true;
        $('summary-confirm').textContent = T.submitting;
        $('summary-cancel').disabled = true;
        $('btn-submit-test').disabled = true;
        E.submit();
    });

    function showOverlay(title, text) {
        const el = $('timeup-overlay');
        el.querySelector('.timeup-title').textContent = title;
        el.querySelector('.timeup-text').textContent = text;
        el.hidden = false;
    }

    E.start({
        render: render,
        refresh: renderPalette,
        readAnswer: readAnswer,
        // MMM:SS, as the exam's own clock shows it.
        tick: (text, secs, info) => {
            $('timer-display').textContent = Math.floor(secs / 60) + ':' + String(secs % 60).padStart(2, '0');
            $('timer-label').textContent = info && info.section ? T.section_time : T.time_left;
        },
        sectionChanged: (from, to) => {
            ['ec-instr-modal', 'ec-paper-modal', 'submit-summary'].forEach(id => { $(id).hidden = true; });
            showOverlay(T.section_over_title, t('section_over', { from: from, to: to }));
            setTimeout(() => { if (!E.isTimeUp()) $('timeup-overlay').hidden = true; }, 2500);
        },
        sync: msg => {
            const el = $('sync-banner');
            el.textContent = msg;
            el.hidden = msg === '';
        },
        overlay: showOverlay,
        timeUp: () => {
            ['ec-instr-modal', 'ec-paper-modal', 'submit-summary'].forEach(id => { $(id).hidden = true; });
            closeSheet();
        }
    }, { saveOnChange: !STRICT });
})();
