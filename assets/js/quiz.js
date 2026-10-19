const { attemptId, sections, answers, csrfToken, uploadUrl } = QUIZ_DATA;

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

function storeGet(key) {
    try { return window.localStorage.getItem(key); } catch (e) { return null; }
}
function storeSet(key, value) {
    try { window.localStorage.setItem(key, value); } catch (e) { /* private mode: memory only */ }
}
function storeDel(key) {
    try { window.localStorage.removeItem(key); } catch (e) { }
}

// Leftovers from earlier papers on this device are of no further use.
try {
    for (let i = window.localStorage.length - 1; i >= 0; i--) {
        const k = window.localStorage.key(i);
        if (/^pnq_(pending|seq|tabs)_\d+$/.test(k) && !k.endsWith('_' + attemptId)) {
            window.localStorage.removeItem(k);
        }
    }
} catch (e) { }

let pending = {};
let seq = Math.max(0, ...allQuestions.map(x => x.seq), parseInt(storeGet(SEQ_KEY) || '0') || 0);
let tabSwitches = Math.max(parseInt(QUIZ_DATA.tabSwitches || 0), parseInt(storeGet(TABS_KEY) || '0') || 0);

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
        t: qObj.timeSpent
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

function getQuestionStatus(qObj) {
    if (!qObj.isVisited) return 'not-visited';
    const hasAnswer = qObj.answer !== '';
    if (qObj.isMarked && hasAnswer) return 'marked-answered';
    if (qObj.isMarked && !hasAnswer) return 'marked';
    if (hasAnswer) return 'answered';
    return 'not-answered';
}

function updateCounts() {
    let counts = {
        'answered': 0,
        'not-answered': 0,
        'marked': 0,
        'marked-answered': 0,
        'not-visited': 0
    };
    allQuestions.forEach(q => {
        counts[getQuestionStatus(q)]++;
    });
    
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
    const sec = sections[currentSectionIdx];
    const gridEl = document.getElementById('palette-grid');
    gridEl.innerHTML = '';
    
    const secGrid = document.createElement('div');
    secGrid.className = 'section-grid';
    
    sec.questions.forEach((q, idx) => {
        const globalIdx = allQuestions.findIndex(x => x.qId == q.id);
        const qObj = allQuestions[globalIdx];
        const status = getQuestionStatus(qObj);
        
        const btn = document.createElement('button');
        btn.className = 'grid-btn pal-' + status;
        btn.textContent = (idx + 1);
        btn.onclick = () => loadQuestion(globalIdx);
        
        secGrid.appendChild(btn);
    });
    
    gridEl.appendChild(secGrid);
}

function showToast(msg, isError = false) {
    const c = document.getElementById('toast-container');
    const t = document.createElement('div');
    t.className = 'toast' + (isError ? ' error' : '');
    t.textContent = msg;
    c.appendChild(t);
    
    // Force reflow
    void t.offsetWidth;
    t.style.opacity = '1';
    
    setTimeout(() => {
        t.style.opacity = '0';
        setTimeout(() => t.remove(), 300);
    }, 2000);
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
    const el = document.getElementById('sync-banner');
    if (!el) return;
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
    el.textContent = msg;
    el.hidden = msg === '';
}

window.addEventListener('online', () => { retryDelay = 0; updateSyncBanner(); flush(); });
window.addEventListener('offline', updateSyncBanner);

// Closing the tab mid-save: hand what is left to the browser to send.
// If even that fails, localStorage still has it for the next visit.
window.addEventListener('pagehide', () => {
    if (finalSubmitting || pendingCount() === 0 || !navigator.sendBeacon) return;
    navigator.sendBeacon('save_answer.php', saveForm(Object.values(pending)));
});

function readCurrentAnswer() {
    // Before the first question is drawn there are no inputs to read,
    // and reading none would clear the saved answer.
    if (!questionShown) return;
    const qObj = allQuestions[currentQuestionIdx];
    const qType = qObj.q.question_type;
    
    if (qType === 'numerical') {
        const inp = document.getElementById('ans-numerical');
        if (inp) qObj.answer = inp.value.trim();
    } else {
        const checks = document.querySelectorAll('input[name="opt"]');
        let selected = [];
        checks.forEach(c => {
            if (c.checked) selected.push(c.value);
        });
        qObj.answer = selected.join(',');
    }
}

function renderQuestionArea() {
    const qObj = allQuestions[currentQuestionIdx];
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
            <div class="q-passage-text">${esc(q.passage.text)}</div>`;
        if (q.passage.image) {
            html += `<div class="q-image"><img src="${esc(q.passage.image)}" alt="Passage figure"></div>`;
        }
        html += `</div>`;
    }

    html += `<div class="q-text">${esc(q.question)}</div>`;

    if (q.image) {
        html += `<div class="q-image"><img src="${esc(q.image)}" alt="Figure"></div>`;
    }

    if (q.question_type === 'numerical') {
        html += `<input type="text" id="ans-numerical" class="numerical-input" inputmode="decimal" value="${esc(qObj.answer)}" autocomplete="off">`;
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
                    html += `<span>${esc(opt.text)}</span>`;
                }
                html += `</label>`;
            });
        }
        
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

function loadQuestion(globalIdx) {
    if (timeUp) return;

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

    // Switch section tab if needed
    if (qObj.sectionIdx !== currentSectionIdx) {
        currentSectionIdx = qObj.sectionIdx;
        const tabs = document.querySelectorAll('.section-tab');
        if (tabs.length > 0) {
            tabs.forEach(t => t.classList.remove('active'));
            tabs[currentSectionIdx].classList.add('active');
        }
    }
    
    renderQuestionArea();
    updateCounts();
    renderPaletteGrid();
    
    if (typeof fitToActionBar === 'function') {
        fitToActionBar();
    }
}

// Handlers
document.getElementById('btn-save-next').onclick = () => {
    if (timeUp) return;
    readCurrentAnswer();
    const qObj = allQuestions[currentQuestionIdx];
    qObj.isMarked = false; // unmark if they explicitly save
    queueSave(qObj);

    if (currentQuestionIdx < allQuestions.length - 1) {
        loadQuestion(currentQuestionIdx + 1);
    } else {
        flush();
        updateCounts();
        renderPaletteGrid();
    }
};

document.getElementById('btn-mark-next').onclick = () => {
    if (timeUp) return;
    readCurrentAnswer();
    const qObj = allQuestions[currentQuestionIdx];
    qObj.isMarked = true;
    queueSave(qObj);

    if (currentQuestionIdx < allQuestions.length - 1) {
        loadQuestion(currentQuestionIdx + 1);
    } else {
        flush();
        updateCounts();
        renderPaletteGrid();
    }
};

document.getElementById('btn-clear').onclick = () => {
    if (timeUp) return;
    const qObj = allQuestions[currentQuestionIdx];
    qObj.answer = '';
    qObj.isMarked = false;
    queueSave(qObj);
    flush();

    // Re-render
    renderQuestionArea();
    updateCounts();
    renderPaletteGrid();
};

// A choice is saved the moment it is made, not only on Save & Next.
// The old screen waited, so an answer picked in the last seconds, or
// just before the signal dropped, was the one that went missing.
let pickTimer = null;
document.getElementById('question-area').addEventListener('change', ev => {
    if (timeUp || !ev.target.matches('input[name="opt"]')) return;
    readCurrentAnswer();
    queueSave(allQuestions[currentQuestionIdx]);
    clearTimeout(pickTimer);
    pickTimer = setTimeout(flush, 400);
});
document.getElementById('question-area').addEventListener('input', ev => {
    if (timeUp || ev.target.id !== 'ans-numerical') return;
    clearTimeout(pickTimer);
    pickTimer = setTimeout(() => {
        readCurrentAnswer();
        queueSave(allQuestions[currentQuestionIdx]);
        flush();
    }, 1000);
});

// ---------------------------------------------------------------
// Handing in
// ---------------------------------------------------------------
let finalSubmitting = false;

// Every answer the screen holds goes into the form itself, so the
// paper is complete even if the separate saves never got through.
function finalSubmit() {
    if (finalSubmitting) return;
    if (!navigator.onLine) {
        showOverlay('You are offline', 'Your answers are kept on this device. The test will be submitted as soon as the connection returns.');
        window.addEventListener('online', finalSubmit, { once: true });
        return;
    }
    finalSubmitting = true;
    const items = allQuestions
        .filter(x => x.isVisited || x.answer !== '' || pending[x.qId])
        .map(itemFor);
    document.getElementById('submit-items').value = JSON.stringify(items);
    document.getElementById('submit-tabs').value = tabSwitches;
    document.getElementById('submit-form').submit();
}

function showOverlay(title, text) {
    const el = document.getElementById('timeup-overlay');
    if (!el) return;
    el.querySelector('.timeup-title').textContent = title;
    el.querySelector('.timeup-text').textContent = text;
    el.hidden = false;
}

document.getElementById('btn-submit-test').onclick = () => {
    if (timeUp) return;
    if (confirm("Are you sure you want to submit the test?")) {
        // Disable the button to prevent duplicate submissions
        const btn = document.getElementById('btn-submit-test');
        btn.disabled = true;
        btn.textContent = 'Submitting...';

        readCurrentAnswer();
        queueSave(allQuestions[currentQuestionIdx]);
        finalSubmit();
    }
};

// Tabs
const tabs = document.querySelectorAll('.section-tab');
tabs.forEach(t => {
    t.onclick = () => {
        const secIdx = parseInt(t.getAttribute('data-sec'));
        const firstQ = allQuestions.find(q => q.sectionIdx === secIdx);
        if (firstQ) {
            loadQuestion(firstQ.globalIdx);
        }
    };
});

// Timer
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
    document.getElementById('timer-display').textContent = formatTime(left);
    if (left <= 0 && !timeUp) onTimeUp();
}

// Whatever is on screen at zero is saved first, then the screen locks
// and the whole paper goes in with the form. The server keeps taking
// saves for a short grace period after the deadline, so this lands.
function onTimeUp() {
    if (questionShown) {
        readCurrentAnswer();
        queueSave(allQuestions[currentQuestionIdx]);
    }
    timeUp = true;
    clearInterval(clockTimer);
    showOverlay('Time is up', 'Submitting your answers. Please do not close this page.');
    finalSubmit();
}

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

// Initial load
if (allQuestions.length > 0) {
    // Find first not-visited, or just 0
    let startIdx = 0;
    for (let i = 0; i < allQuestions.length; i++) {
        if (!allQuestions[i].isVisited) {
            startIdx = i;
            break;
        }
    }
    loadQuestion(startIdx);
}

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
      if (typeof fitToActionBar === 'function') fitToActionBar();
    };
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
