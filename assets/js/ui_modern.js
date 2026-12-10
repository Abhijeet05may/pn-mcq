/*
 * The Modern test screen: draws the paper and wires the buttons to
 * QuizEngine (quiz_engine.js), which does all saving, timing and
 * handing in. Every choice is saved the moment it is made.
 */
(function () {
    const E = QuizEngine;
    const esc = E.esc;
    const allQuestions = E.questions;

    function updateCounts() {
        const counts = E.counts();
        document.getElementById('count-ans').textContent = counts['answered'];
        document.getElementById('count-not-ans').textContent = counts['not-answered'];
        document.getElementById('count-mark').textContent = counts['marked'];
        document.getElementById('count-mark-ans').textContent = counts['marked-answered'];
        document.getElementById('count-not-vis').textContent = counts['not-visited'];

        if (typeof window.updatePaletteButton === 'function') {
            window.updatePaletteButton(counts['answered'] + counts['marked-answered'], allQuestions.length);
        }
    }

    function renderPaletteGrid() {
        const sec = E.sections[E.currentSection()];
        const gridEl = document.getElementById('palette-grid');
        gridEl.innerHTML = '';

        const secGrid = document.createElement('div');
        secGrid.className = 'section-grid';

        sec.questions.forEach((q, idx) => {
            const globalIdx = allQuestions.findIndex(x => x.qId == q.id);
            const qObj = allQuestions[globalIdx];
            const status = E.status(qObj);

            const btn = document.createElement('button');
            btn.className = 'grid-btn pal-' + status;
            btn.textContent = (idx + 1);
            btn.onclick = () => E.goTo(globalIdx);

            secGrid.appendChild(btn);
        });

        gridEl.appendChild(secGrid);
    }

    function readAnswer() {
        const qObj = E.current();
        if (qObj.q.question_type === 'subjective') {
            const box = document.getElementById('ans-written');
            return box ? box.value.trim() : undefined;
        }
        if (qObj.q.question_type === 'numerical') {
            const inp = document.getElementById('ans-numerical');
            if (!inp) return undefined;
            const v = E.cleanNumber(inp.value);
            // "-" or "." on its own is a number still being typed, not an answer.
            return /\d/.test(v) ? v : '';
        }
        const selected = [];
        document.querySelectorAll('input[name="opt"]').forEach(c => {
            if (c.checked) selected.push(c.value);
        });
        return selected.join(',');
    }

    // The photos of a written answer, each with a way to take it off.
    function photosHtml(qObj) {
        return qObj.files.map((f, i) => `<figure class="written-photo">
            <a href="${esc(f.url)}" target="_blank" rel="noopener"><img src="${esc(f.url)}" alt="Photo ${i + 1} of your working"></a>
            <button type="button" class="written-remove" data-file="${esc(f.id)}" aria-label="Remove photo ${i + 1}">Remove</button>
        </figure>`).join('');
    }

    function redrawPhotos() {
        const qObj = E.current();
        const box = document.getElementById('written-photos');
        if (!qObj || !box) return;
        box.innerHTML = photosHtml(qObj);
        const add = document.querySelector('.written-add');
        if (add) add.hidden = qObj.files.length >= 3;
    }

    function renderQuestionArea() {
        const qObj = E.current();
        const q = qObj.q;
        const area = document.getElementById('question-area');

        let html = `<div class="q-meta">
        <span>Question ${qObj.localIdx + 1}</span>
        <span class="q-marks">${esc(qObj.q.marks)}</span>
    </div>`;

        // A passage question makes no sense without its passage. It is
        // repeated above each question that hangs off it, as the real CBT
        // screen does, so jumping around the palette never loses it.
        if (q.passage) {
            html += `<div class="q-passage">
            <div class="q-passage-label">Passage</div>
            <div class="q-passage-text">${q.passage.html ?? esc(q.passage.text)}</div>`;
            if (q.passage.image) {
                html += `<div class="q-image"><img src="${esc(q.passage.image)}" alt="Passage figure"></div>`;
            }
            html += `</div>`;
        }

        // question_html is made safe on the server (lib/RichText.php).
        html += `<div class="q-text">${q.question_html ?? esc(q.question)}</div>`;

        if (q.image) {
            html += `<div class="q-image"><img src="${esc(q.image)}" alt="Figure"></div>`;
        }

        if (q.question_type === 'subjective') {
            // A written answer (class tests): typed, or photos of the working,
            // or both. The engine sends the photos; this only draws them.
            html += `<textarea id="ans-written" class="written-input" rows="7" maxlength="4000"
                placeholder="Write your answer here" aria-label="Your answer">${esc(qObj.answer)}</textarea>
            <div class="written-photos" id="written-photos">${photosHtml(qObj)}</div>
            <div class="written-add-row">
                <label class="written-add"${qObj.files.length >= 3 ? ' hidden' : ''}>
                    <input type="file" id="ans-photo" accept="image/*" hidden>
                    Add a photo of your working
                </label>
                <span class="written-hint" id="written-hint">Up to 3 photos. Your teacher checks this answer by hand.</span>
            </div>`;
        } else if (q.question_type === 'numerical') {
            // As on the real exam: the answer is entered on the pad only.
            // readonly keeps the keyboard (and a phone's own keypad) out;
            // the pad writes the value and fires the same input event.
            html += `<input type="text" id="ans-numerical" class="numerical-input" value="${esc(qObj.answer)}" readonly inputmode="none"
                autocomplete="off" aria-label="Your answer" aria-describedby="num-hint">
            <div class="numpad" role="group" aria-label="Number pad">
                <button type="button" class="numpad-key numpad-wide" data-key="back">Backspace</button>
                ${['7', '8', '9', '4', '5', '6', '1', '2', '3', '0', '.', '-'].map(k =>
                    `<button type="button" class="numpad-key" data-key="${k}" aria-label="${k === '-' ? 'Minus' : (k === '.' ? 'Decimal point' : k)}">${k === '-' ? '&minus;' : k}</button>`).join('')}
                <button type="button" class="numpad-key numpad-wide" data-key="clear">Clear all</button>
            </div>
            <div class="num-hint" id="num-hint">Use the number pad, for example 12, 0.5 or -3.25</div>`;
        } else {
            html += `<div class="options-list">`;

            const isMultiple = (q.question_type === 'multiple');
            const inputType = isMultiple ? 'checkbox' : 'radio';
            const selectedArr = qObj.answer ? qObj.answer.split(',') : [];

            // A figure-choice question still has options: their text is the
            // label, "(a)" to "(d)", exactly as printed inside the figure,
            // and there can be five or six. The fixed A to D list is only
            // for a row that somehow has none.
            if (q.options_in_figure == 1 && !(q.options && q.options.length)) {
                ['A', 'B', 'C', 'D'].forEach((letter, i) => {
                    const optNum = (i + 1).toString();
                    const checked = selectedArr.includes(optNum) ? 'checked' : '';
                    html += `<label class="option-item">
                    <input type="${inputType}" name="opt" value="${optNum}" ${checked}>
                    <span>${letter}</span>
                </label>`;
                });
            } else if (q.options) {
                // Render from q.options array
                q.options.forEach(opt => {
                    const checked = selectedArr.includes(opt.n.toString()) ? 'checked' : '';
                    html += `<label class="option-item">
                    <input type="${inputType}" name="opt" value="${esc(opt.n)}" ${checked}>`;
                    if (opt.image) {
                        html += `<span><img src="${esc(opt.image)}" alt="Option ${esc(opt.n)}" style="max-height: 100px;"></span>`;
                    } else {
                        html += `<span>${opt.html ?? esc(opt.text)}</span>`;
                    }
                    html += `</label>`;
                });
            }

            html += `</div>`;
        }

        // How sure the student is. Optional, never marked; the result page
        // uses it to tell a lucky guess from a real gap. Not for a written
        // answer, which a teacher reads.
        if (q.question_type !== 'subjective') {
            html += `<div class="confidence" role="group" aria-label="How sure are you?">
            <span class="confidence-label">How sure?</span>`;
            [['sure', 'Sure'], ['unsure', '50-50'], ['guess', 'Guess']].forEach(([v, l]) => {
                html += `<button type="button" class="conf-chip${qObj.confidence === v ? ' is-on' : ''}" data-conf="${v}" aria-pressed="${qObj.confidence === v}">${l}</button>`;
            });
            html += `</div>`;
        }

        area.innerHTML = html;
        if (window.renderMathInElement) {
            renderMathInElement(area, {
                delimiters: [
                    {left: "$$", right: "$$", display: true},
                    {left: "\\[", right: "\\]", display: true},
                    {left: "$", right: "$", display: false},
                    {left: "\\(", right: "\\)", display: false}
                ],
                throwOnError: false
            });
        }
    }

    // Timed by section: the button hands in only from the last section;
    // before it, it ends the section early where the pattern allows that.
    const submitBtn = document.getElementById('btn-submit-test');
    const submitText = submitBtn.textContent;
    // The phone bar's copy of it (includes/quiz_screen.php).
    const submitBar = document.getElementById('btn-submit-bar');
    if (submitBar) submitBar.onclick = () => submitBtn.click();
    function updateSubmit() {
        if (!E.timed || E.isLastSection()) {
            submitBtn.hidden = false;
            submitBtn.textContent = submitText;
            submitBtn.dataset.next = '';
        } else {
            submitBtn.hidden = !E.canEndSection();
            submitBtn.textContent = 'Next section';
            submitBtn.dataset.next = '1';
        }
        if (submitBar) {
            submitBar.hidden = submitBtn.hidden;
            submitBar.textContent = submitBtn.dataset.next === '1' ? 'Next section' : 'Submit';
        }
        fitToActionBar();
    }

    function render() {
        const tabs = document.querySelectorAll('.section-tab');
        tabs.forEach((t, i) => {
            t.classList.toggle('active', i === E.currentSection());
            t.classList.toggle('locked', E.sectionLocked(i));
            t.disabled = E.sectionLocked(i);
        });
        updateSubmit();
        // Nothing comes next, and every choice here is saved the moment it
        // is made, so Save & Next is greyed out (Submit is in the bar).
        document.getElementById('btn-save-next').disabled = E.isLastQuestion();
        renderQuestionArea();
        updateCounts();
        renderPaletteGrid();
        fitToActionBar();
    }

    function refresh() {
        updateCounts();
        renderPaletteGrid();
        // The engine changed a written answer's photos.
        redrawPhotos();
    }

    function showOverlay(title, text) {
        const el = document.getElementById('timeup-overlay');
        if (!el) return;
        el.querySelector('.timeup-title').textContent = title;
        el.querySelector('.timeup-text').textContent = text;
        el.hidden = false;
    }

    // Handlers
    document.getElementById('btn-save-next').onclick = () => E.saveAndNext();
    document.getElementById('btn-mark-next').onclick = () => E.markAndNext();
    document.getElementById('btn-clear').onclick = () => E.clearResponse();

    const qArea = document.getElementById('question-area');
    qArea.addEventListener('change', ev => {
        if (ev.target.matches('input[name="opt"]')) E.answerPicked();
    });
    qArea.addEventListener('click', ev => {
        const chip = ev.target.closest('.conf-chip');
        if (!chip) return;
        const now = E.toggleConfidence(chip.getAttribute('data-conf'));
        if (E.isTimeUp()) return;
        document.querySelectorAll('.conf-chip').forEach(b => {
            const on = b.getAttribute('data-conf') === now;
            b.classList.toggle('is-on', on);
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
    });
    // The number pad. One decimal point, a minus sign only at the front, and
    // no longer than the box can show; the change then goes through the same
    // input handler (and save) below.
    qArea.addEventListener('click', ev => {
        const key = ev.target.closest('.numpad-key');
        const inp = document.getElementById('ans-numerical');
        if (E.isTimeUp() || !key || !inp) return;
        const k = key.getAttribute('data-key');
        let v = inp.value;
        if (k === 'back') {
            v = v.slice(0, -1);
        } else if (k === 'clear') {
            v = '';
        } else if (k === '-') {
            if (v !== '') return;
            v = '-';
        } else if (k === '.') {
            if (v.includes('.')) return;
            v += (v === '' || v === '-') ? '0.' : '.';
        } else if (v.replace(/[-.]/g, '').length < 12) {
            v += k;
        }
        inp.value = v;
        inp.dispatchEvent(new Event('input', { bubbles: true }));
    });
    // readonly already refuses typing; this stops a key from moving or
    // selecting in the box as well, so the pad is the only way in.
    qArea.addEventListener('keydown', ev => {
        if (ev.target.id === 'ans-numerical' && ev.key !== 'Tab') ev.preventDefault();
    });
    qArea.addEventListener('paste', ev => {
        if (ev.target.id === 'ans-numerical') ev.preventDefault();
    });

    // A written answer: typed text is saved once the student pauses; a photo
    // goes up at once through the engine.
    qArea.addEventListener('input', ev => {
        if (!E.isTimeUp() && ev.target.id === 'ans-written') E.answerTyped();
    });
    qArea.addEventListener('change', ev => {
        if (ev.target.id !== 'ans-photo' || !ev.target.files || !ev.target.files[0] || E.isTimeUp()) return;
        const hint = document.getElementById('written-hint');
        const add = document.querySelector('.written-add');
        if (add) add.classList.add('is-busy');
        if (hint) { hint.textContent = 'Sending the photo…'; hint.classList.remove('is-warning'); }
        E.addPhoto(ev.target.files[0])
            .then(() => { if (hint) hint.textContent = 'Photo added. Up to 3 photos.'; })
            .catch(err => { if (hint) { hint.textContent = err.message; hint.classList.add('is-warning'); } })
            .then(() => { ev.target.value = ''; if (add) add.classList.remove('is-busy'); redrawPhotos(); });
    });
    qArea.addEventListener('click', ev => {
        const btn = ev.target.closest('.written-remove');
        if (!btn || E.isTimeUp()) return;
        btn.disabled = true;
        const hint = document.getElementById('written-hint');
        E.removePhoto(btn.getAttribute('data-file'))
            .catch(err => { if (hint) { hint.textContent = err.message; hint.classList.add('is-warning'); } })
            .then(redrawPhotos);
    });

    qArea.addEventListener('input', ev => {
        if (E.isTimeUp() || ev.target.id !== 'ans-numerical') return;
        const inp = ev.target;
        const clean = E.cleanNumber(inp.value);
        const hint = document.getElementById('num-hint');
        if (clean !== inp.value.trim()) {
            inp.value = clean;
            if (hint) {
                hint.textContent = 'Only digits, one decimal point and a leading minus sign are allowed.';
                hint.classList.add('is-warning');
            }
        } else if (hint) {
            hint.textContent = 'Use the number pad, for example 12, 0.5 or -3.25';
            hint.classList.remove('is-warning');
        }
        E.answerTyped();
    });

    function hideSubmitSummary() {
        document.getElementById('submit-summary').hidden = true;
    }

    function showSubmitSummary() {
        const s = E.summary();
        document.getElementById('summary-body').innerHTML = s.rows.map(r =>
            `<tr><td>${esc(r.name)}<span class="summary-count"> (${r.c.total})</span></td><td>${r.c.total}</td>` +
            s.states.map(st => `<td>${r.c[st]}</td>`).join('') + `</tr>`
        ).join('');
        document.getElementById('summary-note').textContent = s.note;
        document.getElementById('submit-summary').hidden = false;
        document.getElementById('summary-confirm').focus();
    }

    document.getElementById('btn-submit-test').onclick = () => {
        if (E.isTimeUp()) return;
        if (submitBtn.dataset.next === '1') {
            if (!window.confirm('Leave this section now? You cannot come back to it.')) return;
            submitBtn.disabled = true;
            E.nextSection().then(ok => {
                submitBtn.disabled = false;
                if (!ok) window.alert('Could not move to the next section. Check the connection and try again.');
            });
            return;
        }
        showSubmitSummary();
    };
    document.getElementById('summary-cancel').onclick = hideSubmitSummary;
    document.addEventListener('keydown', ev => {
        if (ev.key === 'Escape' && !document.getElementById('submit-summary').hidden) hideSubmitSummary();
    });
    document.getElementById('summary-confirm').onclick = () => {
        if (E.isTimeUp()) return;
        // Disable the buttons to prevent duplicate submissions
        const btn = document.getElementById('summary-confirm');
        btn.disabled = true;
        btn.textContent = 'Submitting...';
        document.getElementById('summary-cancel').disabled = true;
        document.getElementById('btn-submit-test').disabled = true;
        if (submitBar) submitBar.disabled = true;
        E.submit();
    };

    // Tabs
    document.querySelectorAll('.section-tab').forEach(t => {
        t.onclick = () => {
            const firstQ = E.firstOfSection(parseInt(t.getAttribute('data-sec')));
            if (firstQ) E.goTo(firstQ.globalIdx);
        };
    });

    (function () {
        var openBtn = document.getElementById('palette-open');
        var scrim   = document.getElementById('palette-scrim');
        if (!openBtn) return;

        function open()  { document.body.classList.add('palette-open'); }
        function close() { document.body.classList.remove('palette-open'); }

        openBtn.addEventListener('click', open);
        scrim.addEventListener('click', close);

        // Escape closes it, and so does picking a question — the point of
        // opening the palette is almost always to jump somewhere, and being
        // left staring at the sheet afterwards is a small daily annoyance.
        document.addEventListener('keydown', function (ev) {
            if (ev.key === 'Escape') close();
        });

        var grid = document.getElementById('palette-grid');
        if (grid) {
            grid.addEventListener('click', function (ev) {
                if (ev.target.closest('button')) close();
            });
        }

        // Dragging back to desktop width with the sheet open would otherwise
        // leave the scrim covering the page.
        window.addEventListener('resize', function () {
            if (window.innerWidth >= 900) close();
        });

        // Keep the count on the button current. A student checks how many
        // are left far more often than they open the palette, so putting the
        // number on the button saves most of those taps.
        window.updatePaletteButton = function (answered, total) {
            var label = document.getElementById('palette-open-label');
            if (label) label.textContent = 'Questions — ' + answered + ' of ' + total + ' answered';
            fitToActionBar();
        };
    })();

    // Text size, remembered on this device. Only the question and its
    // options grow; the palette and buttons keep their size so the layout
    // does not shift under the student's thumb.
    (function () {
        const sizes = { '-1': 0.9, '0': 1, '1': 1.15, '2': 1.3 };
        let level = parseInt(E.storeGet('pnq_text_size') || '0');
        if (!(String(level) in sizes)) level = 0;

        function apply() {
            document.documentElement.style.setProperty('--q-scale', sizes[String(level)]);
            document.querySelectorAll('.text-size button').forEach(b => {
                const d = parseInt(b.getAttribute('data-size'));
                b.classList.toggle('is-active', d === 0 ? level === 0 : (d < 0 ? level < 0 : level > 0));
            });
            E.storeSet('pnq_text_size', String(level));
            fitToActionBar();
        }

        document.querySelectorAll('.text-size button').forEach(b => {
            b.addEventListener('click', () => {
                const d = parseInt(b.getAttribute('data-size'));
                level = d === 0 ? 0 : Math.max(-1, Math.min(2, level + d));
                apply();
            });
        });
        apply();
    })();

    function fitToActionBar() {
        var bar  = document.querySelector('.quiz-footer');
        var main = document.querySelector('.quiz-main');
        if (!bar || !main || window.innerWidth >= 900) {
            if (main) main.style.paddingBottom = '';
            return;
        }
        // A few px of breathing room beyond the exact height, so the last
        // option never sits flush against the bar's top edge.
        main.style.paddingBottom = (bar.offsetHeight + 16) + 'px';
    }

    document.addEventListener('DOMContentLoaded', fitToActionBar);
    window.addEventListener('resize', fitToActionBar);
    window.addEventListener('orientationchange', fitToActionBar);

    E.start({
        render: render,
        refresh: refresh,
        readAnswer: readAnswer,
        tick: (text, secs, info) => {
            const label = document.getElementById('timer-label');
            // A DPP with no time limit shows when it must be handed in; a clock only in its last hour.
            if (QUIZ_DATA.untimed && secs > 3600) {
                document.getElementById('timer-display').textContent = QUIZ_DATA.dueText;
                document.getElementById('timer-display').classList.add('is-due');
                if (label) label.textContent = 'Hand in by';
                return;
            }
            document.getElementById('timer-display').textContent = text;
            document.getElementById('timer-display').classList.remove('is-due');
            if (label) label.textContent = QUIZ_DATA.untimed ? 'Closes in' : (info && info.section ? 'Section Time Left' : 'Time Left');
        },
        sectionChanged: (from, to) => {
            showOverlay('Section over', from + ' is over. ' + to + ' has started.');
            setTimeout(() => {
                const el = document.getElementById('timeup-overlay');
                if (el && !E.isTimeUp()) el.hidden = true;
            }, 2500);
        },
        sync: msg => {
            const el = document.getElementById('sync-banner');
            if (!el) return;
            el.textContent = msg;
            el.hidden = msg === '';
        },
        overlay: showOverlay,
        timeUp: hideSubmitSummary
    });
})();
