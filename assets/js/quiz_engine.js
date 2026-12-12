/*
 * The test engine: the paper's state, the offline answer queue, the
 * server-set clock and handing in. It draws nothing. A screen
 * (ui_modern.js, ui_exam_center.js) draws the paper and calls in here,
 * so both screens save, time and submit in exactly the same way.
 *
 * The screen passes itself to QuizEngine.start(). The engine calls back:
 *   render()            the current question changed: draw it all
 *   refresh()           counts or palette changed, question did not
 *   readAnswer()        the answer shown on screen ('' for none), or
 *                       undefined when there is nothing to read
 *   tick(text, secs)    once a second
 *   sync(message)       '' when every answer is on the server
 *   overlay(title, text), timeUp()
 *
 * saveOnChange (default true) is the Modern rule: whatever is on screen
 * is the answer. With it off (the exam-centre rule) an answer becomes the
 * answer only through saveAndNext() / markAndNext(); moving away, running
 * out of time or handing in leaves the last saved one in place.
 */
const QuizEngine = (function () {
    const { attemptId, sections, answers, csrfToken } = QUIZ_DATA;

    // The staff demo test (qbank/demo_test.php): nothing is sent until the
    // paper is handed in, and nothing is kept on this device, so a student's
    // unsent answers on a shared computer are never read or removed.
    const DEMO = !!QUIZ_DATA.demo;

    let ui = null;
    let saveOnChange = true;

    // The deadline as a moment on this device's clock, not a countdown.
    // A countdown decremented once a second stops while the phone sleeps
    // and wakes up minutes behind; Date.now() keeps moving. It is reset
    // from the server's own figure on every save and whenever the page
    // comes back into view, so a wrong phone clock does not matter either.
    let deadlineMs = Date.now() + QUIZ_DATA.secondsLeft * 1000;
    let timeUp = false;

    let currentSectionIdx = 0;
    let currentQuestionIdx = 0;
    let questionShown = false;
    let clockTimer = null;

    // Each section on its own clock (SectionClock on the server, migration
    // 035), or null for one clock. A section is 'done', 'open' or 'later';
    // only the open one can be seen or answered. Its deadline is kept like
    // the paper's: a moment on this device's clock, reset from the server
    // on every save. When it passes, the next section opens at once, as the
    // server will have opened it at that same moment.
    const TIMING = DEMO ? null : (QUIZ_DATA.timing || null);
    const secState = sections.map(() => 'open');
    let openSection = null;
    let sectionDeadlineMs = 0;
    if (TIMING) {
        const byId = {};
        TIMING.sections.forEach(s => { byId[s.id] = s; });
        sections.forEach((sec, i) => {
            const t = byId[parseInt(sec.id)];
            secState[i] = t ? t.state : 'done';
        });
        openSection = sections.findIndex(sec => parseInt(sec.id) === TIMING.current);
        if (openSection < 0) openSection = null;
        sectionDeadlineMs = Date.now() + TIMING.left * 1000;
    }

    function sectionSeconds(sIdx) {
        const t = TIMING ? TIMING.sections.find(s => s.id === parseInt(sections[sIdx].id)) : null;
        return t ? t.seconds : 0;
    }
    function sectionLocked(sIdx) {
        return !!TIMING && secState[sIdx] !== 'open';
    }
    function nextLaterSection() {
        if (!TIMING || openSection === null) return -1;
        return secState.findIndex((s, i) => i > openSection && s === 'later');
    }
    function isLastSection() {
        return nextLaterSection() < 0;
    }

    // Build flat array of all questions and initialize answers state
    const allQuestions = [];
    sections.forEach((sec, sIdx) => {
        sec.questions.forEach((q, qIdx) => {
            const qId = parseInt(q.id);
            const ans = answers[qId] || {};
            const isVisited = ans.is_visited == 1;

            allQuestions.push({
                qId: qId,
                sectionIdx: sIdx,
                localIdx: qIdx, // index within section
                globalIdx: allQuestions.length,
                q: q,
                answer: ans.answer_value || '',
                isMarked: ans.is_marked == 1,
                isVisited: isVisited,
                seq: parseInt(ans.client_seq || 0),
                timeSpent: parseInt(ans.time_spent_sec || 0),
                confidence: ans.confidence || null,
                // Photos of a written answer (class tests): kept on the server only.
                files: (QUIZ_DATA.files && QUIZ_DATA.files[qId]) || [],
                secMarks: sec
            });
        });
    });

    // ---------------------------------------------------------------
    // Answers waiting to be confirmed by the server.
    //
    // Every change is numbered and put in `pending`, which is mirrored to
    // localStorage. It leaves only when the server says it has it. A
    // phone that loses signal, or a page closed mid-save, therefore keeps
    // the answer and sends it later; the number lets the server ignore a
    // stale copy that arrives after a newer one.
    // ---------------------------------------------------------------
    const PENDING_KEY = 'pnq_pending_' + attemptId;
    const SEQ_KEY = 'pnq_seq_' + attemptId;
    const TABS_KEY = 'pnq_tabs_' + attemptId;
    const FS_KEY = 'pnq_fs_' + attemptId;

    function storeGet(key) {
        if (DEMO) return null;
        try { return window.localStorage.getItem(key); } catch (e) { return null; }
    }
    function storeSet(key, value) {
        if (DEMO) return;
        try { window.localStorage.setItem(key, value); } catch (e) { /* private mode: memory only */ }
    }

    // Leftovers from earlier papers on this device are of no further use.
    if (!DEMO) try {
        for (let i = window.localStorage.length - 1; i >= 0; i--) {
            const k = window.localStorage.key(i);
            if (/^pnq_(pending|seq|tabs|fs)_\d+$/.test(k) && !k.endsWith('_' + attemptId)) {
                window.localStorage.removeItem(k);
            }
        }
    } catch (e) { }

    let pending = {};
    let seq = Math.max(0, ...allQuestions.map(x => x.seq), parseInt(storeGet(SEQ_KEY) || '0') || 0);
    let tabSwitches = Math.max(parseInt(QUIZ_DATA.tabSwitches || 0), parseInt(storeGet(TABS_KEY) || '0') || 0);
    // Strict mode (migration 080): times full screen was left, counted here
    // and sent with every save, like tab switches. The screen draws the rest.
    let fsExits = Math.max(parseInt(QUIZ_DATA.fullscreenExits || 0), parseInt(storeGet(FS_KEY) || '0') || 0);

    // Anything this device holds that is newer than what the server has
    // wins: that is the answer the student last chose.
    (function restorePending() {
        let saved = null;
        try { saved = JSON.parse(storeGet(PENDING_KEY) || 'null'); } catch (e) { saved = null; }
        if (!saved || typeof saved !== 'object') return;
        Object.keys(saved).forEach(k => {
            const it = saved[k];
            const qObj = allQuestions.find(x => x.qId === parseInt(it.q));
            if (!qObj || !(parseInt(it.s) > qObj.seq)) return;
            qObj.answer = it.a || '';
            qObj.isMarked = !!it.m;
            qObj.isVisited = qObj.isVisited || !!it.v;
            qObj.seq = parseInt(it.s);
            qObj.timeSpent = Math.max(qObj.timeSpent, parseInt(it.t || 0));
            qObj.confidence = it.c || null;
            pending[qObj.qId] = it;
        });
    })();

    function persistPending() {
        storeSet(PENDING_KEY, JSON.stringify(pending));
        storeSet(SEQ_KEY, String(seq));
    }

    function pendingCount() {
        return Object.keys(pending).length;
    }

    // Time on the question now open, counted only while the page is in
    // view. A study aid for the result page; marking never reads it.
    let activeSince = document.hidden ? null : Date.now();

    function commitTime() {
        const qObj = allQuestions[currentQuestionIdx];
        if (qObj && activeSince !== null) {
            qObj.timeSpent += Math.round((Date.now() - activeSince) / 1000);
        }
        activeSince = document.hidden ? null : Date.now();
    }

    function itemFor(qObj) {
        return {
            q: qObj.qId,
            a: qObj.answer,
            m: qObj.isMarked ? 1 : 0,
            v: qObj.isVisited ? 1 : 0,
            s: qObj.seq,
            t: qObj.timeSpent,
            c: qObj.confidence || ''
        };
    }

    function queueSave(qObj) {
        // After time is up the screen is locked and nothing new may count.
        if (timeUp) return;
        if (qObj === allQuestions[currentQuestionIdx]) commitTime();
        seq++;
        qObj.seq = seq;
        pending[qObj.qId] = itemFor(qObj);
        persistPending();
    }

    // Question text is physics, and physics is full of "<": written into
    // innerHTML as it stands, "v<v_0" opens a tag and takes the rest of
    // the sentence with it. Everything from the database goes through
    // this first. KaTeX reads the text afterwards, so maths is unaffected.
    function esc(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    const STATES = ['answered', 'not-answered', 'marked', 'marked-answered', 'not-visited'];

    // A written answer may be photos alone.
    function answered(qObj) {
        return qObj.answer !== '' || qObj.files.length > 0;
    }

    // ---------------------------------------------------------------
    // Photos of a written answer (class tests, migration 053). Made
    // smaller on the phone first, so a 4 MB camera picture goes up as a
    // few hundred kilobytes; sent at once, never queued, because a photo
    // cannot wait in localStorage. The demo keeps nothing.
    function shrink(file) {
        return new Promise(resolve => {
            const url = URL.createObjectURL(file);
            const img = new Image();
            img.onload = () => {
                const k = Math.min(1, 1600 / Math.max(img.naturalWidth, img.naturalHeight));
                const c = document.createElement('canvas');
                c.width = Math.round(img.naturalWidth * k);
                c.height = Math.round(img.naturalHeight * k);
                c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
                URL.revokeObjectURL(url);
                c.toBlob(b => resolve(b || file), 'image/jpeg', 0.8);
            };
            img.onerror = () => { URL.revokeObjectURL(url); resolve(file); };
            img.src = url;
        });
    }

    function photoRequest(qObj, fill) {
        if (DEMO) return Promise.reject(new Error('Photos are not kept in the demo test.'));
        if (timeUp) return Promise.reject(new Error('Time is up.'));
        const fd = new FormData();
        fd.append('csrf_token', csrfToken);
        fd.append('attempt_id', attemptId);
        fd.append('question_id', qObj.qId);
        fill(fd);
        return fetch('answer_photo.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(r => r.json())
            .catch(() => ({ ok: false, error: 'The photo could not be sent. Check the connection and try again.' }))
            .then(res => {
                if (!res.ok) throw new Error(res.error || 'The photo could not be kept.');
                qObj.files = res.files || [];
                ui.refresh();
                return qObj.files;
            });
    }

    function addPhoto(file) {
        const qObj = allQuestions[currentQuestionIdx];
        return shrink(file).then(blob => photoRequest(qObj, fd => fd.append('photo', blob, 'answer.jpg')));
    }

    function removePhoto(fileId) {
        const qObj = allQuestions[currentQuestionIdx];
        return photoRequest(qObj, fd => { fd.append('action', 'remove'); fd.append('file_id', fileId); });
    }

    function getQuestionStatus(qObj) {
        if (!qObj.isVisited) return 'not-visited';
        const hasAnswer = answered(qObj);
        if (qObj.isMarked && hasAnswer) return 'marked-answered';
        if (qObj.isMarked && !hasAnswer) return 'marked';
        if (hasAnswer) return 'answered';
        return 'not-answered';
    }

    /** Questions in each of the five states, for one section or the paper. */
    function counts(sectionIdx) {
        const c = { total: 0 };
        STATES.forEach(s => { c[s] = 0; });
        allQuestions.forEach(x => {
            if (sectionIdx !== undefined && x.sectionIdx !== sectionIdx) return;
            c.total++;
            c[getQuestionStatus(x)]++;
        });
        return c;
    }

    // ---------------------------------------------------------------
    // Sending
    // ---------------------------------------------------------------
    let inFlight = null;
    let flushTimer = null;
    let retryDelay = 0;
    let lastProblem = '';   // '', 'network', 'session'

    function saveForm(items) {
        const fd = new FormData();
        fd.append('csrf_token', csrfToken);
        fd.append('attempt_id', attemptId);
        fd.append('items', JSON.stringify(items));
        fd.append('tab_switches', tabSwitches);
        if (QUIZ_DATA.strict) fd.append('fullscreen_exits', fsExits);
        return fd;
    }

    function scheduleFlush(ms) {
        clearTimeout(flushTimer);
        flushTimer = setTimeout(flush, ms);
    }

    // Sends everything pending in one request. With nothing pending it is
    // still worth calling: the reply carries the server's time left.
    function flush() {
        clearTimeout(flushTimer);
        // A demo keeps its answers on the screen; they go in with the hand-in form.
        if (DEMO) {
            pending = {};
            return Promise.resolve();
        }
        if (inFlight) return inFlight;

        const sent = {};
        const items = Object.keys(pending).map(k => {
            sent[k] = pending[k].s;
            return pending[k];
        });

        const ctrl = window.AbortController ? new AbortController() : null;
        const guard = setTimeout(() => { if (ctrl) ctrl.abort(); }, 15000);

        inFlight = fetch('save_answer.php', {
            method: 'POST',
            body: saveForm(items),
            credentials: 'same-origin',
            signal: ctrl ? ctrl.signal : undefined
        })
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                (data.saved || []).forEach(qid => {
                    // A change made while this request was out has a newer
                    // number and stays queued for the next one.
                    if (pending[qid] && pending[qid].s === sent[qid]) delete pending[qid];
                });
                persistPending();
                lastProblem = '';
                retryDelay = 0;
                if (typeof data.seconds_left === 'number') resyncClock(data.seconds_left);
                if (TIMING && data.section) syncSection(data.section);
                if (pendingCount() > 0) scheduleFlush(300);
            } else if (data.code === 'ended') {
                // Closed on the server (time and grace both over, or handed
                // in from another tab). Nothing more can be saved.
                pending = {};
                persistPending();
                window.location.href = 'result.php';
            } else if (data.code === 'session') {
                lastProblem = 'session';
            } else {
                lastProblem = 'network';
                retryLater();
            }
        })
        .catch(() => {
            lastProblem = 'network';
            retryLater();
        })
        .finally(() => {
            clearTimeout(guard);
            inFlight = null;
            updateSyncBanner();
        });

        return inFlight;
    }

    // 2, 4, 8, 16, then every 30 seconds. Coming back online cuts it short.
    function retryLater() {
        if (pendingCount() === 0) return;
        retryDelay = retryDelay ? Math.min(retryDelay * 2, 30000) : 2000;
        scheduleFlush(retryDelay);
    }

    function updateSyncBanner() {
        if (!ui) return;
        const n = pendingCount();
        const what = n === 1 ? '1 answer' : n + ' answers';
        let msg = '';
        if (lastProblem === 'session') {
            msg = 'Your session has ended, so answers cannot be saved. Reload the page to continue.';
        } else if (n > 0 && !navigator.onLine) {
            msg = 'You are offline. ' + what + ' kept on this device will be sent when the connection returns.';
        } else if (n > 0 && lastProblem === 'network') {
            msg = 'Could not reach the server. Trying again — ' + what + ' waiting to be sent.';
        }
        ui.sync(msg);
    }

    window.addEventListener('online', () => { retryDelay = 0; updateSyncBanner(); flush(); });
    window.addEventListener('offline', updateSyncBanner);

    // Closing the tab mid-save: hand what is left to the browser to send.
    // If even that fails, localStorage still has it for the next visit.
    window.addEventListener('pagehide', () => {
        if (finalSubmitting || pendingCount() === 0 || !navigator.sendBeacon) return;
        navigator.sendBeacon('save_answer.php', saveForm(Object.values(pending)));
    });

    // Digits, one decimal point, a minus sign only at the front. A phone's
    // decimal keypad still offers a comma and a space, and "3,5" or "1 2"
    // would be stored, marked wrong, and look right to the student.
    function cleanNumber(raw) {
        let s = String(raw).trim().replace(/,/g, '.').replace(/[^0-9.\-]/g, '');
        const neg = s.charAt(0) === '-';
        s = s.replace(/-/g, '');
        const dot = s.indexOf('.');
        if (dot !== -1) s = s.slice(0, dot + 1) + s.slice(dot + 1).replace(/\./g, '');
        return (neg ? '-' : '') + s;
    }

    // Takes the answer on screen as the answer. Under the exam-centre rule
    // only Save & Next and Mark for Review & Next do that (force).
    function readCurrentAnswer(force) {
        // Before the first question is drawn there are no inputs to read,
        // and reading none would clear the saved answer.
        if (!questionShown || !(force || saveOnChange)) return;
        const a = ui.readAnswer();
        if (a !== undefined) allQuestions[currentQuestionIdx].answer = a;
    }

    function loadQuestion(globalIdx) {
        if (timeUp) return;
        // A section that is over, or not yet open, cannot be visited.
        if (!allQuestions[globalIdx] || sectionLocked(allQuestions[globalIdx].sectionIdx)) return;

        // Save current before switching. Done even when nothing changed, so
        // the time spent on it is recorded.
        if (allQuestions[currentQuestionIdx] && questionShown) {
            readCurrentAnswer();
            queueSave(allQuestions[currentQuestionIdx]);
        }

        currentQuestionIdx = globalIdx;
        questionShown = true;
        activeSince = document.hidden ? null : Date.now();
        const qObj = allQuestions[currentQuestionIdx];

        // Mark the new one as visited immediately
        if (!qObj.isVisited) {
            qObj.isVisited = true;
            queueSave(qObj);
        }
        flush();

        currentSectionIdx = qObj.sectionIdx;
        ui.render();
    }

    // Save & Next, or Mark for Review & Next. False at the last question,
    // where it saves and stays.
    function saveAndMove(marked) {
        if (timeUp) return false;
        readCurrentAnswer(true);
        const qObj = allQuestions[currentQuestionIdx];
        qObj.isMarked = marked;
        queueSave(qObj);

        const next = allQuestions[currentQuestionIdx + 1];
        // Timed by section, the last question of a section is as far as it goes.
        if (next && !sectionLocked(next.sectionIdx)) {
            loadQuestion(currentQuestionIdx + 1);
            return true;
        }
        flush();
        ui.refresh();
        return false;
    }

    // No question after this one can be opened: the paper's last, or, timed
    // by section, the open section's last.
    function atLastQuestion() {
        const next = allQuestions[currentQuestionIdx + 1];
        return !next || sectionLocked(next.sectionIdx);
    }

    // ---------------------------------------------------------------
    // Sections on their own clocks
    // ---------------------------------------------------------------

    /** The first question of a section not yet opened, else its first. */
    function entryOf(sIdx) {
        return allQuestions.find(q => q.sectionIdx === sIdx && !q.isVisited)
            || allQuestions.find(q => q.sectionIdx === sIdx);
    }

    // The open section is over: the answer on screen counts, as at the end
    // of the paper, then the next section opens. leftSecs comes from the
    // server; without it the next section starts where this one ended.
    function advanceSection(leftSecs, toIdx) {
        if (!TIMING || openSection === null || timeUp) return;
        const from = openSection;
        const to = toIdx !== undefined ? toIdx : nextLaterSection();
        if (to < 0) return;
        if (questionShown) {
            readCurrentAnswer();
            queueSave(allQuestions[currentQuestionIdx]);
        }
        for (let i = 0; i < to; i++) secState[i] = 'done';
        secState[to] = 'open';
        openSection = to;
        sectionDeadlineMs = typeof leftSecs === 'number'
            ? Date.now() + leftSecs * 1000
            : sectionDeadlineMs + sectionSeconds(to) * 1000;
        const entry = entryOf(to);
        // The old section's question is already saved; nothing to read now.
        questionShown = false;
        if (entry) loadQuestion(entry.globalIdx);
        // Called from inside a save's reply too, while that request is still
        // out: sent just after it rather than with the next heartbeat.
        scheduleFlush(300);
        if (ui.sectionChanged) ui.sectionChanged(sections[from].name, sections[to].name);
    }

    // The server's word on which section is open wins: a phone that slept
    // through a section's end catches up on its next save.
    function syncSection(sec) {
        if (!TIMING || sec.id === null || sec.id === undefined) return;
        const idx = sections.findIndex(s => parseInt(s.id) === sec.id);
        if (idx < 0 || openSection === null) return;
        if (idx === openSection) {
            sectionDeadlineMs = Date.now() + sec.left * 1000;
        } else if (idx > openSection) {
            advanceSection(sec.left, idx);
        }
    }

    // "Next section", where the pattern allows it: the open answer is saved
    // first, then the server closes the section and opens the next.
    let movingOn = false;
    function nextSection() {
        if (!TIMING || !TIMING.early || timeUp || movingOn || isLastSection()) return Promise.resolve(false);
        if (!navigator.onLine) return Promise.resolve(false);
        movingOn = true;
        readCurrentAnswer();
        queueSave(allQuestions[currentQuestionIdx]);
        const fromId = parseInt(sections[openSection].id);
        return flush().then(() => {
            const fd = new FormData();
            fd.append('csrf_token', csrfToken);
            fd.append('attempt_id', attemptId);
            fd.append('section_id', fromId);
            return fetch('next_section.php', { method: 'POST', body: fd, credentials: 'same-origin' });
        })
        .then(res => res.json())
        .then(data => {
            if (!data.success) {
                if (data.code === 'ended') window.location.href = 'result.php';
                return false;
            }
            if (typeof data.seconds_left === 'number') resyncClock(data.seconds_left);
            if (data.section) syncSection(data.section);
            return true;
        })
        .catch(() => false)
        .finally(() => { movingOn = false; });
    }

    function clearResponse() {
        if (timeUp) return;
        const qObj = allQuestions[currentQuestionIdx];
        qObj.answer = '';
        qObj.isMarked = false;
        qObj.confidence = null;
        queueSave(qObj);
        flush();
        ui.render();
    }

    // A choice is saved the moment it is made, not only on Save & Next.
    // The old screen waited, so an answer picked in the last seconds, or
    // just before the signal dropped, was the one that went missing.
    let pickTimer = null;
    function answerPicked() {
        if (timeUp || !saveOnChange) return;
        readCurrentAnswer();
        queueSave(allQuestions[currentQuestionIdx]);
        // The palette and counts follow at once; on the last question there
        // is no Save & Next to move on and redraw them.
        ui.refresh();
        clearTimeout(pickTimer);
        pickTimer = setTimeout(flush, 400);
    }

    // A number still being entered: saved once the student pauses.
    function answerTyped() {
        if (timeUp || !saveOnChange) return;
        clearTimeout(pickTimer);
        pickTimer = setTimeout(() => {
            readCurrentAnswer();
            queueSave(allQuestions[currentQuestionIdx]);
            ui.refresh();
            flush();
        }, 1000);
    }

    // A second tap on the same tag takes it off again. Returns the tag now set.
    function toggleConfidence(v) {
        if (timeUp) return null;
        const qObj = allQuestions[currentQuestionIdx];
        qObj.confidence = qObj.confidence === v ? null : v;
        readCurrentAnswer();
        queueSave(qObj);
        clearTimeout(pickTimer);
        pickTimer = setTimeout(flush, 400);
        return qObj.confidence;
    }

    // ---------------------------------------------------------------
    // Handing in
    // ---------------------------------------------------------------
    let finalSubmitting = false;

    // Every answer the screen holds goes into the form itself, so the
    // paper is complete even if the separate saves never got through.
    function finalSubmit() {
        if (finalSubmitting) return;
        if (!navigator.onLine) {
            ui.overlay('You are offline', 'Your answers are kept on this device. The test will be submitted as soon as the connection returns.');
            window.addEventListener('online', finalSubmit, { once: true });
            return;
        }
        finalSubmitting = true;
        const items = allQuestions
            .filter(x => x.isVisited || x.answer !== '' || pending[x.qId])
            .map(itemFor);
        document.getElementById('submit-items').value = JSON.stringify(items);
        document.getElementById('submit-tabs').value = tabSwitches;
        const fsField = document.getElementById('submit-fs');
        if (fsField) fsField.value = fsExits;
        document.getElementById('submit-form').submit();
    }

    // The exam's own summary before handing in: counts per section in the
    // palette's five states, so a student sees the eight they never opened
    // before it is too late, which a bare "Are you sure?" never showed.
    function summary() {
        readCurrentAnswer();
        queueSave(allQuestions[currentQuestionIdx]);
        flush();

        const rows = sections.map((sec, sIdx) => ({ name: sec.name, c: counts(sIdx) }));
        const left = allQuestions.filter(x => !answered(x)).length;
        const n = pendingCount();
        let note = left === 0
            ? 'Every question has an answer.'
            : left + (left === 1 ? ' question has no answer and will score nothing for it.' : ' questions have no answer and will score nothing for them.');
        if (n > 0) {
            note += ' ' + (n === 1 ? '1 answer is not yet confirmed by the server; it is' : n + ' answers are not yet confirmed by the server; they are') + ' sent with the submission.';
        }
        note += ' After submitting you cannot change any answer.';
        return { states: STATES, rows: rows, note: note };
    }

    function submit() {
        // Timed by section, the paper is handed in from its last section.
        if (timeUp || (TIMING && !isLastSection())) return false;
        readCurrentAnswer();
        queueSave(allQuestions[currentQuestionIdx]);
        finalSubmit();
        return true;
    }

    // ---------------------------------------------------------------
    // The clock
    // ---------------------------------------------------------------
    function formatTime(s) {
        if (s < 0) s = 0;
        const h = Math.floor(s / 3600);
        const m = Math.floor((s % 3600) / 60);
        const sec = s % 60;
        return `${h.toString().padStart(2, '0')}:${m.toString().padStart(2, '0')}:${sec.toString().padStart(2, '0')}`;
    }

    function secondsLeftNow() {
        return Math.max(0, Math.ceil((deadlineMs - Date.now()) / 1000));
    }

    function resyncClock(serverSecondsLeft) {
        deadlineMs = Date.now() + serverSecondsLeft * 1000;
    }

    function updateTimer() {
        const left = secondsLeftNow();
        if (TIMING && openSection !== null && !timeUp) {
            // The screen shows the open section's time, as the exam does.
            const sLeft = Math.min(left, Math.max(0, Math.ceil((sectionDeadlineMs - Date.now()) / 1000)));
            ui.tick(formatTime(sLeft), sLeft, { section: true, paperLeft: left });
            if (sLeft <= 0 && !isLastSection()) {
                advanceSection();
                return;
            }
        } else {
            ui.tick(formatTime(left), left, { section: false, paperLeft: left });
        }
        if (left <= 0 && !timeUp) onTimeUp();
    }

    // Whatever counts as the answer at zero is saved first, then the screen
    // locks and the whole paper goes in with the form. The server keeps
    // taking saves for a short grace period after the deadline, so this lands.
    function onTimeUp() {
        if (questionShown) {
            readCurrentAnswer();
            queueSave(allQuestions[currentQuestionIdx]);
        }
        timeUp = true;
        clearInterval(clockTimer);
        ui.timeUp();
        ui.overlay('Time is up', 'Submitting your answers. Please do not close this page.');
        finalSubmit();
    }

    function start(screen, options) {
        ui = screen;
        saveOnChange = !(options && options.saveOnChange === false);

        clockTimer = setInterval(updateTimer, 1000);
        updateTimer();

        // Coming back to the page — phone unlocked, tab reopened — is when the
        // clock is most likely to be wrong and saves most likely to be stuck.
        // Leaving it is counted for staff to see.
        document.addEventListener('visibilitychange', () => {
            if (document.hidden) {
                commitTime();
                activeSince = null;
                tabSwitches++;
                storeSet(TABS_KEY, String(tabSwitches));
            } else {
                activeSince = Date.now();
                updateTimer();
                if (!timeUp) flush();
            }
        });
        window.addEventListener('focus', () => { if (!timeUp) flush(); });

        // A slow heartbeat: picks up the time spent on the open question, keeps
        // the clock honest, and retries anything still pending.
        setInterval(() => {
            if (timeUp) return;
            readCurrentAnswer();
            const cur = allQuestions[currentQuestionIdx];
            if (cur) queueSave(cur);
            flush();
        }, 30000);

        updateSyncBanner();
        if (pendingCount() > 0) flush();

        // Initial load: the first question not yet opened (in the open
        // section, when timed by section), or the first.
        if (TIMING) {
            const entry = openSection !== null ? entryOf(openSection) : null;
            if (entry) loadQuestion(entry.globalIdx);
        } else if (allQuestions.length > 0) {
            let startIdx = 0;
            for (let i = 0; i < allQuestions.length; i++) {
                if (!allQuestions[i].isVisited) {
                    startIdx = i;
                    break;
                }
            }
            loadQuestion(startIdx);
        }
    }

    return {
        sections: sections,
        questions: allQuestions,
        start: start,
        current: () => allQuestions[currentQuestionIdx],
        currentSection: () => currentSectionIdx,
        isTimeUp: () => timeUp,
        status: getQuestionStatus,
        counts: counts,
        goTo: loadQuestion,
        firstOfSection: sIdx => allQuestions.find(q => q.sectionIdx === sIdx),
        saveAndNext: () => saveAndMove(false),
        markAndNext: () => saveAndMove(true),
        clearResponse: clearResponse,
        answerPicked: answerPicked,
        answerTyped: answerTyped,
        toggleConfidence: toggleConfidence,
        summary: summary,
        submit: submit,
        isLastQuestion: atLastQuestion,
        // Timed by section (all false or no-ops on one clock).
        timed: !!TIMING,
        sectionLocked: sectionLocked,
        isLastSection: isLastSection,
        canEndSection: () => !!TIMING && !!TIMING.early && !timeUp && !isLastSection(),
        nextSection: nextSection,
        addPhoto: addPhoto,
        removePhoto: removePhoto,
        cleanNumber: cleanNumber,
        esc: esc,
        storeGet: storeGet,
        storeSet: storeSet,
        // Strict mode: the screen reports leaving full screen; the engine counts and sends it.
        strict: !!QUIZ_DATA.strict && !DEMO,
        handingIn: () => finalSubmitting,
        fullscreenExits: () => fsExits,
        noteFullscreenExit: () => {
            if (!QUIZ_DATA.strict || DEMO || timeUp || finalSubmitting) return fsExits;
            fsExits++;
            storeSet(FS_KEY, String(fsExits));
            flush();
            return fsExits;
        }
    };
})();
