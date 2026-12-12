<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';

Student::requireStudent();

$mode = $_GET['mode'] ?? 'practice';
if (!in_array($mode, ['practice', 'mock'])) {
    $mode = 'practice';
}

$categories = [];
$patterns = [];

if ($mode === 'practice') {
    $chapters = Db::all(
        'SELECT c.id, c.name, c.category, c.subject_id, s.name AS subject_name, COUNT(q.id) as q_count
           FROM chapters c
           JOIN subjects s ON s.id = c.subject_id AND s.is_active = 1
           LEFT JOIN questions q ON q.chapter_id = c.id AND q.is_active = 1
          WHERE c.is_visible = 1
          GROUP BY c.id, c.name, c.category, c.subject_id, s.name
          ORDER BY c.category, c.sort_order, c.name'
    );
    // The subjects a student can actually practise: active, with at
    // least one visible chapter. Asked for only when there is more
    // than one, so a Physics-only institute sees the page unchanged.
    $practiceSubjects = [];
    $byBank = [];
    foreach ($chapters as $c) {
        $byBank[$c['category']][] = $c;
        $practiceSubjects[(int)$c['subject_id']] = $c['subject_name'];
    }
    asort($practiceSubjects);
    // Each exam offers its own chapters and those of the banks it shares
    // (ExamBank): NEET and BITSAT list the JEE Mains chapters.
    foreach (Course::names(true) as $exam) {
        $list = [];
        foreach (ExamBank::sources($exam) as $bank) {
            array_push($list, ...($byBank[$bank] ?? []));
        }
        if ($list) {
            $categories[$exam] = $list;
        }
    }
    unset($exam);

    // How this student does in each chapter, for the rings on the cards.
    // Only where results are shown and the progress map is open to them.
    $chStats = [];
    if (Student::id() !== null && get_setting('show_result_to_student') === '1' && Access::allows('progress')) {
        foreach (Db::all(
            "SELECT q.chapter_id, COUNT(*) AS n, SUM(aa.result = 'correct') AS ok, MAX(a.started_at) AS last
               FROM attempt_answers aa
               JOIN quiz_attempts a ON a.id = aa.attempt_id
               JOIN questions q     ON q.id = aa.question_id
              WHERE a.student_id = ? AND a.status <> 'in_progress' AND aa.result <> 'unattempted' AND " . Attempt::shownSql('a') . "
              GROUP BY q.chapter_id",
            [Student::id()]
        ) as $r) {
            $chStats[(int)$r['chapter_id']] = [
                'acc'  => (int)round(100 * (int)$r['ok'] / max(1, (int)$r['n'])),
                'n'    => (int)$r['n'],
                'last' => substr((string)$r['last'], 0, 10),
            ];
        }
    }
} else {
    // One exam's full mock tests at a time, chosen in the sidebar.
    $categories = Exams::offered();
    $exam = (string)($_GET['exam'] ?? '');
    if (!in_array($exam, $categories, true)) {
        $exam = Exams::forStudent(Student::id());
    }
    $patterns = $exam !== '' ? Exams::mockPapers($exam) : [];
    $showScores = get_setting('show_result_to_student') === '1';

    // This student's finished sittings of each paper, oldest first.
    $mine = [];
    if (Student::id() !== null && $patterns) {
        $ids = array_map(static fn(array $p): int => (int)$p['id'], $patterns);
        foreach (Db::all(
            "SELECT id, pattern_id, score, max_score, started_at FROM quiz_attempts
              WHERE student_id = ? AND mode = 'mock' AND status <> 'in_progress'
                AND pattern_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")
              ORDER BY started_at",
            array_merge([Student::id()], $ids)
        ) as $a) {
            $mine[(int)$a['pattern_id']][] = $a;
        }
    }
}

// What this person may use (lib/Access.php); start.php checks it all again.
$testsLeft = Access::testsLeft();
$multiOn   = Access::allows('multi_chapter');
$maxQ      = Access::value('max_questions');
$firstOnly = [];
if ($mode === 'practice' && (int)Access::value('first_chapter_only') === 1) {
    foreach (array_keys($categories) as $foExam) {
        $firstOnly[$foExam] = Access::firstChapter((string)$foExam);
    }
}
$mockBlock = $mode === 'mock' && !Access::allows('mock_papers', null, (string)($exam ?? '')) ? Access::why('Mock papers are', null, (string)($exam ?? ''), false) : null;

require_once __DIR__ . '/../includes/poster_carousel.php';
student_shell_start(
    $mode === 'practice' ? 'Chapter practice' : ($exam !== '' ? Exams::label($exam) . ' mock tests' : 'Mock papers'),
    $mode === 'practice' ? 'practice' : ($exam !== '' ? 'exam:' . $exam : 'mock')
);
?>
<main class="s-main">
<?= poster_carousel() ?>
<?php if ($testsLeft !== null):
    // A guest is told what the number means and given the way to more.
    $isGuest = Student::id() === null;
    $joinLink = !$isGuest ? null
        : (Student::signupOpen() ? [$testsLeft > 0 ? 'Create a free account' : 'Create a free account for a test every day', url('signup.php')] : ['Sign in to take more tests', url('signin.php')]); ?>
    <div class="s-note <?= $testsLeft > 0 ? '' : 'bad' ?>" style="margin-bottom: 12px;">
        <?= $testsLeft > 0
            ? e($isGuest
                ? 'As a guest you can take ' . $testsLeft . ' more free test' . ($testsLeft === 1 ? '' : 's') . '.'
                : $testsLeft . ' test' . ($testsLeft === 1 ? '' : 's') . ' left today.')
            : e(Access::noTestsNote(null, '', false)) ?>
        <?php if ($joinLink): ?> <a href="<?= e($joinLink[1]) ?>"><?= e($joinLink[0]) ?></a><?php endif; ?>
    </div>
<?php endif; ?>
<?php if ($mode === 'practice'):
    $examNames = array_keys($categories);
    // A course page's "Practise" button names its course.
    $examPick = in_array((string)($_GET['exam'] ?? ''), $examNames, true) ? (string)$_GET['exam'] : '';
    // Else the student's own exam; else (a guest) the first exam with chapters
    // of its own, so a paper is not filed under an exam that only borrows them.
    foreach (Exams::mine(Student::id()) as $own) {
        if ($examPick === '' && in_array($own, $examNames, true)) {
            $examPick = $own;
        }
    }
    foreach ($examNames as $own) {
        if ($examPick === '' && !empty($byBank[$own])) {
            $examPick = $own;
        }
    }
    $examPick = $examPick !== '' ? $examPick : ($examNames[0] ?? '');
    $quickCount = in_array(10, Attempt::PRACTICE_COUNTS, true) && ($maxQ === null || $maxQ >= 10) ? 10 : null;
    $firstMocks = Exams::offered() ? url('student/select.php?mode=mock&exam=' . urlencode(Exams::offered()[0])) : url('student/select.php?mode=mock'); ?>
    <div class="s-head">
        <h1>Chapter practice</h1>
        <p><?= $multiOn ? 'Pick one chapter or several, and a level.' : 'Pick a chapter and a level.' ?> The next page shows the length and time before the clock starts.</p>
        <?php if ($firstOnly): ?>
            <p class="s-small"><?= e(Access::firstChapterNote((string)array_key_first($firstOnly))) ?></p>
        <?php endif; ?>
    </div>

    <?php if (!$categories): ?>
        <div class="s-card"><p class="s-muted">No chapters are available for practice yet.</p></div>
    <?php else: ?>
        <form action="instructions.php" method="GET" id="practice-form" class="s-cols s-pr">
            <input type="hidden" name="mode" value="practice">
            <?php // Sent on: the exam the student chose decides the marking and where the paper is counted. ?>
            <input type="hidden" id="exam-type" name="category" value="<?= e($examPick) ?>">

            <div class="s-grid">
                <?php if (count($examNames) > 1): ?>
                    <div class="s-tabs" role="tablist" aria-label="Exam" id="exam-tabs">
                        <?php foreach ($examNames as $i => $cat): ?>
                            <button type="button" role="tab" aria-selected="<?= $cat === $examPick ? 'true' : 'false' ?>" data-exam="<?= e($cat) ?>">
                                <span class="s-xb x-<?= e(Exams::key($cat)) ?>" aria-hidden="true"><?= e(Exams::badge($cat)) ?></span><?= e(Exams::label($cat)) ?>
                            </button>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <?php if (count($practiceSubjects) > 1): ?>
                    <div class="s-tabs" role="tablist" aria-label="Subject" id="subject-tabs">
                        <?php $si = 0; foreach ($practiceSubjects as $subId => $subName): ?>
                            <button type="button" role="tab" aria-selected="<?= $si++ === 0 ? 'true' : 'false' ?>" data-subject="<?= (int)$subId ?>"><?= e($subName) ?></button>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <div class="s-prbar">
                    <?php if ($chStats): ?>
                        <div class="s-filters" id="chapter-filters" role="group" aria-label="Show chapters">
                            <button type="button" aria-pressed="true" data-f="all">All</button>
                            <button type="button" aria-pressed="false" data-f="weak">Weak</button>
                            <button type="button" aria-pressed="false" data-f="new">Not started</button>
                            <button type="button" aria-pressed="false" data-f="strong">Strong</button>
                        </div>
                    <?php endif; ?>
                    <input type="search" id="chapter-search" class="s-input" placeholder="Search chapters" aria-label="Search chapters" autocomplete="off">
                </div>

                <div class="s-chgrid" id="chapter-list" role="group" aria-label="Chapters"></div>
                <p class="s-card s-muted" id="chapter-none" hidden>No chapter matches. Try another word or filter.</p>
            </div>

            <aside class="s-side">
                <?php if ($quickCount !== null && $chStats): ?>
                    <section class="s-card s-quick" id="quick" hidden>
                        <div class="s-label">Quick start</div>
                        <h2 id="quick-title"><?= $quickCount ?> questions, mixed level</h2>
                        <p class="s-small" id="quick-sub"></p>
                        <a class="s-btn block" id="quick-go" href="#">Start now</a>
                    </section>
                <?php endif; ?>

                <section class="s-card s-build">
                    <h2>Your test</h2>
                    <p class="s-small" id="chapter-count" aria-live="polite"><?= $multiOn ? 'Tick chapters on the left, up to ' . Attempt::MAX_CHAPTERS . '.' : 'Tick a chapter on the left, one at a time.' ?></p>

                    <fieldset class="s-chips">
                        <legend>Level</legend>
                        <?php foreach (['mixed' => 'Mixed', 'easy' => 'Easy', 'medium' => 'Medium', 'hard' => 'Hard'] as $v => $l): ?>
                            <label class="s-chip"><input type="radio" name="level" value="<?= $v ?>" <?= $v === 'mixed' ? 'checked' : '' ?>><span><?= $l ?></span></label>
                        <?php endforeach; ?>
                    </fieldset>

                    <fieldset class="s-chips">
                        <legend>Questions</legend>
                        <?php
                        // With a limit the full paper is cut to it anyway, so the
                        // choices are the numbers alone, the largest picked.
                        $counts = array_values(array_filter(Attempt::PRACTICE_COUNTS, static fn(int $n): bool => $maxQ === null || $n <= $maxQ));
                        $pickCount = $maxQ !== null && $counts ? max($counts) : null; ?>
                        <?php if ($pickCount === null): ?>
                            <label class="s-chip"><input type="radio" name="count" value="" checked><span>Full paper</span></label>
                        <?php endif; ?>
                        <?php foreach ($counts as $n): ?>
                            <label class="s-chip"><input type="radio" name="count" value="<?= (int)$n ?>" <?= $n === $pickCount ? 'checked' : '' ?>><span><?= (int)$n ?></span></label>
                        <?php endforeach; ?>
                        <?php if ($pickCount === null): ?>
                            <p class="s-small" style="grid-column: 1 / -1; margin: 0;">Full paper: as many questions as the exam's practice paper has.</p>
                        <?php else: ?>
                            <p class="s-small" style="grid-column: 1 / -1; margin: 0;">Up to <?= (int)$maxQ ?> questions a test <?= Student::id() === null ? 'as a guest' : 'on your account' ?>.</p>
                        <?php endif; ?>
                    </fieldset>

                    <div class="s-actionbar">
                        <button type="submit" id="btn-start" class="s-btn block" disabled>Continue</button>
                    </div>
                </section>

                <details class="s-card s-how">
                    <summary>How practice works</summary>
                    <ul class="s-small">
                        <li>Mixed gives some of each level, the way a real paper does. If a chapter is short of one level, the rest of the paper is filled from the others.</li>
                        <li>The time grows or shrinks with the number of questions.</li>
                        <li>Answers save as you pick them, so a dropped connection loses nothing.</li>
                        <li>After submitting you see every answer, and can retry the ones you missed.</li>
                    </ul>
                </details>
                <a class="s-row" href="<?= e($firstMocks) ?>">
                    <div>
                        <div class="s-row-title">Want a full paper?</div>
                        <div class="s-row-sub">Mock papers follow the real exam pattern.</div>
                    </div>
                    <span aria-hidden="true">&rsaquo;</span>
                </a>
            </aside>
        </form>

        <script>
            (function () {
                const categoriesData = <?= json_encode($categories, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
                // Chapter id => this student's accuracy, answers and last day.
                const STATS = <?= json_encode((object)$chStats, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
                const MAX = <?= $multiOn ? Attempt::MAX_CHAPTERS : 1 ?>;
                // Exam => the one chapter this person may take, where only the first is open.
                const FIRST_ONLY = <?= json_encode((object)$firstOnly) ?>;
                const QUICK = <?= json_encode($quickCount) ?>;
                const examInput = document.getElementById('exam-type');
                const list = document.getElementById('chapter-list');
                const search = document.getElementById('chapter-search');
                const none = document.getElementById('chapter-none');
                const countLine = document.getElementById('chapter-count');
                const btnStart = document.getElementById('btn-start');
                const filters = document.getElementById('chapter-filters');
                const subjectTabs = document.getElementById('subject-tabs');
                let subject = subjectTabs ? subjectTabs.querySelector('[aria-selected="true"]').dataset.subject : null;
                let filter = 'all';

                const tone = p => p >= 70 ? 'ok' : (p >= 40 ? 'warn' : 'bad');
                function ago(day) {
                    const d = Math.round((new Date(new Date().toDateString()) - new Date(day + 'T00:00:00')) / 86400000);
                    return d <= 0 ? 'today' : d === 1 ? 'yesterday' : d < 14 ? d + ' days ago' : Math.round(d / 7) + ' weeks ago';
                }
                function ring(s) {
                    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
                    svg.setAttribute('viewBox', '0 0 40 40');
                    svg.setAttribute('aria-hidden', 'true');
                    svg.innerHTML = '<circle class="tr" cx="20" cy="20" r="16"/>'
                        + (s ? '<circle class="fi ' + tone(s.acc) + '" cx="20" cy="20" r="16" pathLength="100" stroke-dasharray="' + Math.max(2, s.acc) + ' 100"/>' : '');
                    const box = document.createElement('span');
                    box.className = 's-ring';
                    box.append(svg);
                    const b = document.createElement('b');
                    b.textContent = s ? s.acc + '%' : '–';
                    box.append(b);
                    return box;
                }

                // One card per chapter, each a tick box; a chapter with no questions is shown, greyed.
                function render() {
                    const cat = examInput.value;
                    const chapters = (categoriesData[cat] || []).filter(c => subject === null || String(c.subject_id) === subject);
                    list.innerHTML = '';
                    search.value = '';
                    chapters.forEach(chap => {
                        const n = parseInt(chap.q_count, 10);
                        const s = STATS[chap.id] || null;
                        const locked = FIRST_ONLY[cat] !== undefined && FIRST_ONLY[cat] !== null && String(FIRST_ONLY[cat]) !== String(chap.id);
                        const card = document.createElement('label');
                        card.className = 's-chc';
                        card.dataset.name = chap.name.toLowerCase();
                        card.dataset.kind = !s ? 'new' : (s.acc >= 70 ? 'strong' : (s.acc < 40 ? 'weak' : 'mid'));
                        card.dataset.closed = (n === 0 || locked) ? '1' : '';
                        const box = document.createElement('input');
                        box.type = 'checkbox';
                        box.name = 'chapter_ids[]';
                        box.value = chap.id;
                        box.disabled = card.dataset.closed === '1';
                        const top = document.createElement('span');
                        top.className = 's-chc-top';
                        const title = document.createElement('span');
                        title.className = 's-chc-name';
                        const nm = document.createElement('b');
                        nm.textContent = chap.name;
                        title.append(nm);
                        // The bank's size is not shown to students (owner's request); only why a card is closed.
                        if (n === 0 || locked) {
                            const size = document.createElement('small');
                            size.textContent = n === 0 ? 'No questions yet' : 'With an account';
                            title.append(size);
                        }
                        top.append(ring(s), title);
                        const meta = document.createElement('span');
                        meta.className = 's-chc-meta';
                        const last = document.createElement('span');
                        last.textContent = s ? 'Last practised ' + ago(s.last) : 'Not started';
                        const pick = document.createElement('span');
                        pick.className = 's-chc-pick';
                        pick.textContent = box.disabled ? '' : 'Choose';
                        meta.append(last, pick);
                        card.append(box, top, meta);
                        list.appendChild(card);
                    });
                    show();
                    update();
                    quick();
                }

                function show() {
                    const q = search.value.trim().toLowerCase();
                    let shown = 0;
                    list.querySelectorAll('.s-chc').forEach(c => {
                        const ok = (q === '' || c.dataset.name.includes(q))
                            && (filter === 'all' || c.dataset.kind === filter);
                        c.hidden = !ok;
                        if (ok) shown++;
                    });
                    none.hidden = shown > 0;
                }

                function update() {
                    const boxes = list.querySelectorAll('input[type="checkbox"]');
                    const picked = Array.from(list.querySelectorAll('input:checked'));
                    // At the limit, the rest wait until one is unticked.
                    boxes.forEach(b => {
                        const closed = b.closest('.s-chc').dataset.closed === '1';
                        b.disabled = closed || (!b.checked && picked.length >= MAX);
                        const tag = b.closest('.s-chc').querySelector('.s-chc-pick');
                        tag.textContent = b.checked ? 'Chosen' : (closed ? '' : 'Choose');
                    });
                    const names = picked.map(b => b.closest('.s-chc').querySelector('.s-chc-name b').textContent);
                    countLine.textContent = !picked.length
                        ? (MAX > 1 ? 'Tick chapters on the left, up to ' + MAX + '.' : 'Tick a chapter on the left, one at a time.')
                        : names.join(', ') + (picked.length > 1 ? '. Questions are shared equally between them.' : '.')
                          + (picked.length >= MAX && MAX > 1 ? ' That is the most one test can take.' : '');
                    btnStart.disabled = !(examInput.value && picked.length > 0);
                }

                // Ten mixed questions from the chapters practised most lately,
                // or the one open chapter where only the first is open.
                function quick() {
                    const card = document.getElementById('quick');
                    if (!card || !QUICK) return;
                    const cat = examInput.value;
                    let pool = (categoriesData[cat] || []).filter(c => parseInt(c.q_count, 10) > 0 && STATS[c.id]);
                    if (FIRST_ONLY[cat] !== undefined && FIRST_ONLY[cat] !== null) pool = pool.filter(c => String(c.id) === String(FIRST_ONLY[cat]));
                    pool.sort((a, b) => STATS[b.id].last.localeCompare(STATS[a.id].last));
                    pool = pool.slice(0, Math.min(3, MAX));
                    card.hidden = !pool.length;
                    if (!pool.length) return;
                    const q = new URLSearchParams({ mode: 'practice', category: cat, level: 'mixed', count: QUICK });
                    pool.forEach(c => q.append('chapter_ids[]', c.id));
                    document.getElementById('quick-go').href = 'instructions.php?' + q.toString();
                    document.getElementById('quick-sub').textContent = 'From ' + pool.map(c => c.name).join(', ') + ', the chapters you practised last.';
                }

                function tabs(id, onPick) {
                    const t = document.getElementById(id);
                    if (!t) return;
                    t.addEventListener('click', ev => {
                        const b = ev.target.closest('button');
                        if (!b) return;
                        t.querySelectorAll('button').forEach(x => x.setAttribute('aria-selected', String(x === b)));
                        onPick(b);
                        render();
                    });
                }
                tabs('exam-tabs', b => { examInput.value = b.dataset.exam; });
                tabs('subject-tabs', b => { subject = b.dataset.subject; });
                if (filters) {
                    filters.addEventListener('click', ev => {
                        const b = ev.target.closest('button');
                        if (!b) return;
                        filter = b.dataset.f;
                        filters.querySelectorAll('button').forEach(x => x.setAttribute('aria-pressed', String(x === b)));
                        show();
                    });
                }
                search.addEventListener('input', show);
                list.addEventListener('change', update);
                render();
            })();
        </script>
    <?php endif; ?>

<?php else:
    $x = $exam !== '' ? Exams::key($exam) : 'grey';
    // Each paper with what this student can do with it now.
    $cards = [];
    foreach ($patterns as $p) {
        $why  = Pattern::closedReason($p, $_SESSION['student']['phone'] ?? null, Student::id());
        $done = $mine[(int)$p['id']] ?? [];
        $closed = !empty($p['closes_at']) && time() >= strtotime((string)$p['closes_at']);
        $state = Exams::isSoon($p) ? 'soon' : ($closed ? 'closed' : ($done ? 'done' : (Exams::isLive($p) ? 'live' : 'open')));
        $best = null;
        foreach ($done as $a) {
            if ((float)$a['max_score'] > 0) {
                $pc = (int)round(100 * (float)$a['score'] / (float)$a['max_score']);
                if ($best === null || $pc > $best['pct']) {
                    $best = ['pct' => $pc, 'score' => (float)$a['score'], 'max' => (float)$a['max_score']];
                }
            }
        }
        $cards[] = [
            'p' => $p, 'why' => $why, 'done' => $done, 'state' => $state, 'best' => $best,
            'subjects' => Pattern::subjectNames($p),
            'q' => array_sum(array_map(static fn($s) => (int)$s['question_count'], Pattern::sections((int)$p['id']))),
            'href' => url('student/instructions.php?mode=mock&pattern_id=' . (int)$p['id'] . '&category=' . urlencode($exam)),
        ];
    }
    // What stops this person from starting any paper (their plan, or today's
    // tests used): the cards then say so instead of offering Start.
    $personBlock = $mockBlock ?? ($testsLeft !== null && $testsLeft <= 0 ? Access::noTestsNote(null, $exam) : null);
    $blockLink = null;
    if ($personBlock !== null) {
        $blockLink = Student::id() === null
            ? (Student::signupOpen() ? ['Create a free account', url('signup.php')] : ['Sign in', url('signin.php')])
            : (Plans::all(true) && Features::on('plans') ? ['See plans', url('student/plans.php')] : null);
    }
    foreach ($cards as &$card) {
        $card['go'] = $card['why'] === null && $personBlock === null;
    }
    unset($card);
    $ready = count(array_filter($cards, static fn($c) => $c['go']));
    $taken = count(array_filter($cards, static fn($c) => (bool)$c['done']));
    $bestPct = array_reduce($cards, static fn($b, $c) => $c['best'] !== null && ($b === null || $c['best']['pct'] > $b) ? $c['best']['pct'] : $b, null);
    $liveNow = count(array_filter($cards, static fn($c) => $c['state'] === 'live'));
    $tone = static fn(int $pc): string => $pc < 0 ? 'bad' : ($pc < 40 ? 'warn' : 'ok');
?>
    <?php if ($exam === ''): ?>
        <div class="s-card"><p class="s-muted">No exams are open for mock papers yet.</p></div>
    <?php else: ?>
    <section class="s-xhero x-<?= e($x) ?>">
        <span class="s-xb lg x-<?= e($x) ?>" aria-hidden="true"><?= e(Exams::badge($exam)) ?></span>
        <div class="s-xhero-tx">
            <h1><?= e(Exams::label($exam)) ?> full mock tests</h1>
            <p>Full papers in the <?= e(Exams::label($exam)) ?> pattern, timed like the real exam. The clock starts when you press Start and cannot be paused.</p>
            <div class="s-xfacts">
                <span class="s-pill"><?= count($cards) ?> paper<?= count($cards) === 1 ? '' : 's' ?></span>
                <span class="s-pill">Marked as in the real exam</span>
                <?php if ($liveNow): ?><span class="s-pill warn"><?= $liveNow ?> live now</span><?php endif; ?>
            </div>
        </div>
    </section>

    <?php if ($mockBlock !== null): ?>
        <div class="s-note bad"><strong><?= e($mockBlock) ?></strong> The papers below show what is waiting.<?php if ($blockLink): ?> <a href="<?= e($blockLink[1]) ?>"><?= e($blockLink[0]) ?></a><?php endif; ?></div>
    <?php endif; ?>

    <?php if (!$cards): ?>
        <div class="s-card s-empty">
            <span class="s-xb lg x-<?= e($x) ?>" aria-hidden="true"><?= e(Exams::badge($exam)) ?></span>
            <h2>No <?= e(Exams::label($exam)) ?> papers yet</h2>
            <p class="s-muted">Your institute adds full mock tests here. Until then, practise chapter by chapter.</p>
            <a class="s-btn" href="<?= e(url('student/select.php?mode=practice')) ?>">Chapter practice</a>
        </div>
    <?php else: ?>
        <div class="s-xsum">
            <div><b><?= $ready ?></b><span>Ready to take</span></div>
            <div><b><?= $taken ?> / <?= count($cards) ?></b><span>Taken</span></div>
            <?php if ($showScores && Student::id() !== null): ?>
                <div><b><?= $bestPct !== null ? $bestPct . '%' : '—' ?></b><span>Best score</span></div>
            <?php endif; ?>
        </div>

        <div class="s-filters" id="x-filters" role="group" aria-label="Show papers">
            <button type="button" aria-pressed="true" data-f="all">All <?= count($cards) ?></button>
            <button type="button" aria-pressed="false" data-f="todo">Not taken</button>
            <?php if (Student::id() !== null): ?><button type="button" aria-pressed="false" data-f="done">Taken</button><?php endif; ?>
            <button type="button" aria-pressed="false" data-f="soon">Upcoming</button>
        </div>

        <div class="s-xgrid x-<?= e($x) ?>" id="x-grid">
            <?php foreach ($cards as $c):
                $p = $c['p']; $st = $c['state'];
                $last = $c['done'] ? end($c['done']) : null; ?>
                <article class="s-xc<?= $st === 'soon' || $st === 'closed' ? ' is-quiet' : '' ?>" data-st="<?= e($st) ?>">
                    <?php if ($st === 'done'): ?>
                        <span class="s-pill ok">Taken<?= count($c['done']) > 1 ? ' ' . count($c['done']) . ' times' : '' ?> · <?= e(date('j M', strtotime((string)$last['started_at']))) ?></span>
                    <?php elseif ($st === 'live'): ?>
                        <span class="s-pill warn">Live · closes <?= e(fmt_datetime($p['closes_at'])) ?></span>
                    <?php elseif ($st === 'soon'): ?>
                        <span class="s-pill">Opens <?= e(fmt_datetime($p['opens_at'])) ?></span>
                    <?php elseif ($st === 'closed'): ?>
                        <span class="s-pill">Closed</span>
                    <?php else: ?>
                        <span class="s-pill live">Open any time</span>
                    <?php endif; ?>

                    <h3><?= e($p['name']) ?></h3>
                    <?php if ($c['subjects']): ?>
                        <ul class="s-xsubj" aria-label="Subjects in this paper">
                            <?php foreach ($c['subjects'] as $sn): ?><li><?= e($sn) ?></li><?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <p class="s-small" style="margin: 0;">
                        <?= (int)$p['duration_min'] ?> min<?= $c['q'] > 0 ? ' · ' . $c['q'] . ' questions' : '' ?>
                        <?= (int)$p['max_attempts'] > 0 ? ' · ' . ((int)$p['max_attempts'] === 1 ? 'one attempt' : (int)$p['max_attempts'] . ' attempts') : '' ?>
                    </p>
                    <?php if ($p['description']): ?><p class="s-small" style="margin: 0;"><?= e($p['description']) ?></p><?php endif; ?>

                    <?php if ($c['best'] !== null && $showScores): ?>
                        <div class="s-xscore"><b><?= e((string)(float)$c['best']['score']) ?></b><span class="s-small">/ <?= e((string)(float)$c['best']['max']) ?></span>
                            <span class="s-pill <?= $tone($c['best']['pct']) ?>"><?= $c['best']['pct'] ?>%</span><?= count($c['done']) > 1 ? '<span class="s-small">best</span>' : '' ?></div>
                    <?php endif; ?>
                    <?php if ($c['why'] !== null && $personBlock === null && $st !== 'soon' && $st !== 'closed' && !($st === 'done' && count($c['done']) >= (int)$p['max_attempts'] && (int)$p['max_attempts'] > 0)): ?>
                        <p class="s-small" style="margin: 0;"><?= e($c['why']) ?></p>
                    <?php endif; ?>

                    <div class="s-xacts">
                        <?php if ($last): ?>
                            <form method="post" action="open_attempt.php" class="inline">
                                <?= csrf_field() ?>
                                <input type="hidden" name="id" value="<?= (int)$last['id'] ?>">
                                <button type="submit" class="s-btn sm <?= $c['why'] === null ? 'quiet' : '' ?>">See result</button>
                            </form>
                        <?php endif; ?>
                        <?php if ($c['go']): ?>
                            <a class="s-btn sm <?= $st === 'live' || !$last ? '' : 'outline' ?>" href="<?= e($c['href']) ?>"><?= $last ? 'Take again' : 'Start the paper' ?></a>
                        <?php elseif ($personBlock !== null && $blockLink && $st !== 'closed' && $st !== 'soon'): ?>
                            <a class="s-btn sm quiet" href="<?= e($blockLink[1]) ?>"><?= e($blockLink[0]) ?></a>
                        <?php elseif (!$last && $st !== 'closed'): ?>
                            <a class="s-btn sm quiet" href="<?= e($c['href']) ?>">Details</a>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
        <div class="s-card s-empty" id="x-none" hidden><h2>Nothing here</h2><p class="s-muted">No paper matches this filter.</p></div>
        <script>
            (function () {
                var f = document.getElementById('x-filters');
                f.addEventListener('click', function (ev) {
                    var b = ev.target.closest('button'); if (!b) return;
                    var want = b.getAttribute('data-f'), shown = 0;
                    f.querySelectorAll('button').forEach(function (x) { x.setAttribute('aria-pressed', String(x === b)); });
                    document.querySelectorAll('#x-grid .s-xc').forEach(function (c) {
                        var st = c.getAttribute('data-st');
                        var ok = want === 'all' || (want === 'done' && st === 'done') || (want === 'soon' && st === 'soon')
                              || (want === 'todo' && (st === 'open' || st === 'live'));
                        c.hidden = !ok; if (ok) shown++;
                    });
                    document.getElementById('x-none').hidden = shown > 0;
                });
            })();
        </script>
    <?php endif; ?>
    <?php endif; ?>
<?php endif; ?>
</main>
<?php student_shell_end(); ?>
