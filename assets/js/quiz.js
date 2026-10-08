const { attemptId, sections, answers, csrfToken, uploadUrl } = QUIZ_DATA;
let secondsLeft = QUIZ_DATA.secondsLeft;

let currentSectionIdx = 0;
let currentQuestionIdx = 0;
let saveTimer = null;
let clockTimer = null;
let autoSaveInterval = 30000; // 30s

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
            secMarks: sec
        });
    });
});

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

function saveAnswerToServer(qObj, background = false) {
    const formData = new FormData();
    formData.append('csrf_token', csrfToken);
    formData.append('attempt_id', attemptId);
    formData.append('question_id', qObj.qId);
    formData.append('answer', qObj.answer);
    formData.append('marked', qObj.isMarked ? '1' : '0');
    formData.append('visited', qObj.isVisited ? '1' : '0');

    fetch('save_answer.php', {
        method: 'POST',
        body: formData
    })
    .then(res => res.json())
    .then(data => {
        if (!data.success) {
            showToast('Save failed: ' + (data.error || 'Unknown error'), true);
        } else if (!background) {
            showToast('Saved');
        }
    })
    .catch(err => {
        showToast('Network error while saving', true);
    });
}

function readCurrentAnswer() {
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
            // Older imports wrote cosec as a command KaTeX has never
            // had. Defining it here shows those questions correctly
            // without rewriting them in the database.
            macros: {"\\cosec": "\\operatorname{cosec}"},
            throwOnError: false
        });
    }
}

function loadQuestion(globalIdx) {
    // Save current before switching
    if (allQuestions[currentQuestionIdx]) {
        readCurrentAnswer();
        // Always auto-save before leaving the question
        saveAnswerToServer(allQuestions[currentQuestionIdx], true);
    }

    currentQuestionIdx = globalIdx;
    const qObj = allQuestions[currentQuestionIdx];
    
    // Mark the new one as visited immediately
    if (!qObj.isVisited) {
        qObj.isVisited = true;
        saveAnswerToServer(qObj, true);
    }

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
    readCurrentAnswer();
    const qObj = allQuestions[currentQuestionIdx];
    qObj.isMarked = false; // unmark if they explicitly save
    saveAnswerToServer(qObj, false);
    
    if (currentQuestionIdx < allQuestions.length - 1) {
        loadQuestion(currentQuestionIdx + 1);
    } else {
        updateCounts();
        renderPaletteGrid();
    }
};

document.getElementById('btn-mark-next').onclick = () => {
    readCurrentAnswer();
    const qObj = allQuestions[currentQuestionIdx];
    qObj.isMarked = true;
    saveAnswerToServer(qObj, false);
    
    if (currentQuestionIdx < allQuestions.length - 1) {
        loadQuestion(currentQuestionIdx + 1);
    } else {
        updateCounts();
        renderPaletteGrid();
    }
};

document.getElementById('btn-clear').onclick = () => {
    const qObj = allQuestions[currentQuestionIdx];
    qObj.answer = '';
    qObj.isMarked = false;
    saveAnswerToServer(qObj, false);
    
    // Re-render
    renderQuestionArea();
    updateCounts();
    renderPaletteGrid();
};

document.getElementById('btn-submit-test').onclick = () => {
    if (confirm("Are you sure you want to submit the test?")) {
        // Disable the button to prevent duplicate submissions
        const btn = document.getElementById('btn-submit-test');
        btn.disabled = true;
        btn.textContent = 'Submitting...';

        // Flush current answer to the server before submitting the form
        readCurrentAnswer();
        const qObj = allQuestions[currentQuestionIdx];
        
        const formData = new FormData();
        formData.append('csrf_token', csrfToken);
        formData.append('attempt_id', attemptId);
        formData.append('question_id', qObj.qId);
        formData.append('answer', qObj.answer);
        formData.append('marked', qObj.isMarked ? '1' : '0');
        formData.append('visited', qObj.isVisited ? '1' : '0');

        fetch('save_answer.php', {
            method: 'POST',
            body: formData
        }).finally(() => {
            document.getElementById('submit-form').submit();
        });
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

function updateTimer() {
    document.getElementById('timer-display').textContent = formatTime(secondsLeft);
    if (secondsLeft <= 0) {
        clearInterval(clockTimer);
        document.getElementById('submit-form').submit();
    }
    secondsLeft--;
}

clockTimer = setInterval(updateTimer, 1000);
updateTimer();

// Autosave loop
saveTimer = setInterval(() => {
    readCurrentAnswer();
    saveAnswerToServer(allQuestions[currentQuestionIdx], true);
}, autoSaveInterval);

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
