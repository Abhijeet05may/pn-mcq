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
    foreach (CATEGORIES as $exam) {
        $list = [];
        foreach (ExamBank::sources($exam) as $bank) {
            array_push($list, ...($byBank[$bank] ?? []));
        }
        if ($list) {
            $categories[$exam] = $list;
        }
    }
} else {
    // One exam's full mock tests at a time, chosen in the sidebar.
    $categories = Exams::offered();
    $exam = (string)($_GET['exam'] ?? '');
    if (!in_array($exam, $categories, true)) {
        $exam = $categories[0] ?? '';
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
if ((int)Access::value('first_chapter_only') === 1) {
    foreach (array_keys($categories) as $exam) {
        $firstOnly[$exam] = Access::firstChapter((string)$exam);
    }
}
$mockBlock = $mode === 'mock' && !Access::allows('mock_papers') ? Access::why('Mock papers are') : null;

require_once __DIR__ . '/../includes/poster_carousel.php';
student_shell_start(
    $mode === 'practice' ? 'Chapter practice' : ($exam !== '' ? Exams::label($exam) . ' mock tests' : 'Mock papers'),
    $mode === 'practice' ? 'practice' : ($exam !== '' ? 'exam:' . $exam : 'mock')
);
?>
<main class="s-main">
<?= poster_carousel() ?>
<?php if ($testsLeft !== null): ?>
    <div class="s-note <?= $testsLeft > 0 ? '' : 'bad' ?>" style="margin-bottom: 12px;">
        <?= $testsLeft > 0
            ? e($testsLeft . ' test' . ($testsLeft === 1 ? '' : 's') . ' left' . (Student::id() !== null ? ' today' : '') . '.')
            : e(Access::noTestsNote()) ?>
    </div>
<?php endif; ?>
<?php if ($mode === 'practice'): ?>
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
        <div class="s-cols">
            <form class="s-card" action="instructions.php" method="GET" id="practice-form" style="display: flex; flex-direction: column; gap: 18px;">
                <input type="hidden" name="mode" value="practice">

                <?php if (count($practiceSubjects) > 1): ?>
                    <div class="s-field">
                        <label for="subject-select">Subject</label>
                        <select id="subject-select" class="s-select">
                            <option value="">Choose a subject</option>
                            <?php foreach ($practiceSubjects as $subId => $subName): ?>
                                <option value="<?= (int)$subId ?>"><?= e($subName) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>

                <div class="s-field">
                    <label for="exam-type">Exam</label>
                    <?php // Sent on: the exam the student chose decides the marking and where the paper is counted. ?>
                    <select id="exam-type" name="category" class="s-select">
                        <?php if (count($categories) > 1): ?>
                            <option value="">Choose an exam</option>
                        <?php endif; ?>
                        <?php foreach (array_keys($categories) as $cat): ?>
                            <option value="<?= e($cat) ?>"><?= e($cat) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="s-field">
                    <div class="s-field-label" id="chapter-label"><?= $multiOn ? 'Chapters' : 'Chapter' ?> <span class="s-small" style="font-weight: 400;">· <?= $multiOn ? 'one or more, up to ' . Attempt::MAX_CHAPTERS : 'one at a time' ?></span></div>
                    <input type="search" id="chapter-search" class="s-input" placeholder="Search chapters" aria-label="Search chapters" autocomplete="off" disabled>
                    <div class="s-chaplist" id="chapter-list" role="group" aria-labelledby="chapter-label">
                        <p class="s-small s-muted" style="margin: 0; padding: 12px;">Choose the exam first</p>
                    </div>
                    <p class="s-small" id="chapter-count" aria-live="polite" style="margin: 0;"></p>
                </div>

                <fieldset class="s-chips">
                    <legend>Level</legend>
                    <?php foreach (['mixed' => 'Mixed', 'easy' => 'Easy', 'medium' => 'Medium', 'hard' => 'Hard'] as $v => $l): ?>
                        <label class="s-chip"><input type="radio" name="level" value="<?= $v ?>" <?= $v === 'mixed' ? 'checked' : '' ?>><span><?= $l ?></span></label>
                    <?php endforeach; ?>
                </fieldset>

                <fieldset class="s-chips">
                    <legend>Questions</legend>
                    <label class="s-chip"><input type="radio" name="count" value="" checked><span>Standard</span></label>
                    <?php foreach (Attempt::PRACTICE_COUNTS as $n): if ($maxQ !== null && $n > $maxQ) continue; ?>
                        <label class="s-chip"><input type="radio" name="count" value="<?= (int)$n ?>"><span><?= (int)$n ?></span></label>
                    <?php endforeach; ?>
                    <?php if ($maxQ !== null): ?>
                        <p class="s-small" style="grid-column: 1 / -1; margin: 0;">Up to <?= (int)$maxQ ?> questions a test on your account.</p>
                    <?php endif; ?>
                </fieldset>

                <div class="s-actionbar">
                    <button type="submit" id="btn-start" class="s-btn block" disabled>Continue</button>
                </div>
            </form>

            <aside class="s-side">
                <div class="s-card">
                    <h2>How practice works</h2>
                    <ul class="s-small" style="margin: 0; padding-left: 18px; display: grid; gap: 6px;">
                        <li>Mixed gives some of each level, the way a real paper does. If a chapter is short of one level, the rest of the paper is filled from the others.</li>
                        <li>The time grows or shrinks with the number of questions.</li>
                        <li>Answers save as you pick them, so a dropped connection loses nothing.</li>
                        <li>After submitting you see every answer, and can retry the ones you missed.</li>
                    </ul>
                </div>
                <a class="s-row" href="<?= e(url('student/select.php?mode=mock')) ?>">
                    <div>
                        <div class="s-row-title">Want a full paper?</div>
                        <div class="s-row-sub">Mock papers follow the real exam pattern.</div>
                    </div>
                    <span aria-hidden="true">&rsaquo;</span>
                </a>
            </aside>
        </div>

        <script>
            (function () {
                const categoriesData = <?= json_encode($categories, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
                const MAX = <?= $multiOn ? Attempt::MAX_CHAPTERS : 1 ?>;
                // Exam => the one chapter this person may take, where only the first is open.
                const FIRST_ONLY = <?= json_encode((object)$firstOnly) ?>;
                const examSelect = document.getElementById('exam-type');
                const list = document.getElementById('chapter-list');
                const search = document.getElementById('chapter-search');
                const countLine = document.getElementById('chapter-count');
                const btnStart = document.getElementById('btn-start');
                // Present only when there is more than one subject.
                const subjectSelect = document.getElementById('subject-select');

                function chaptersFor(cat) {
                    const all = categoriesData[cat] || [];
                    if (!subjectSelect) return all;
                    return all.filter(chap => String(chap.subject_id) === subjectSelect.value);
                }

                function note(text) {
                    const p = document.createElement('p');
                    p.className = 's-small s-muted';
                    p.style.cssText = 'margin: 0; padding: 12px;';
                    p.textContent = text;
                    return p;
                }

                // One tick box per chapter; a chapter with no questions is shown, greyed.
                function fillChapters() {
                    const cat = examSelect.value;
                    const chapters = cat ? chaptersFor(cat) : [];
                    list.innerHTML = '';
                    search.value = '';
                    search.disabled = chapters.length < 2;
                    if (!chapters.length) {
                        list.appendChild(note(!cat ? 'Choose the exam first' : 'No chapters for this subject here'));
                    }
                    chapters.forEach(chap => {
                        const n = parseInt(chap.q_count, 10);
                        const row = document.createElement('label');
                        row.className = 's-chaprow';
                        row.dataset.name = chap.name.toLowerCase();
                        const box = document.createElement('input');
                        box.type = 'checkbox';
                        box.name = 'chapter_ids[]';
                        box.value = chap.id;
                        const locked = FIRST_ONLY[cat] !== undefined && FIRST_ONLY[cat] !== null && String(FIRST_ONLY[cat]) !== String(chap.id);
                        row.dataset.closed = (n === 0 || locked) ? '1' : '';
                        box.disabled = row.dataset.closed === '1';
                        const name = document.createElement('span');
                        name.textContent = chap.name;
                        const size = document.createElement('small');
                        size.textContent = n === 0 ? 'no questions yet' : (locked ? 'with an account' : n + ' questions');
                        row.append(box, name, size);
                        list.appendChild(row);
                    });
                    update();
                }

                function update() {
                    const boxes = list.querySelectorAll('input[type="checkbox"]');
                    const ticked = list.querySelectorAll('input:checked').length;
                    // At the limit, the rest wait until one is unticked.
                    boxes.forEach(b => {
                        const closed = b.closest('.s-chaprow').dataset.closed === '1';
                        b.disabled = closed || (!b.checked && ticked >= MAX);
                    });
                    countLine.textContent = ticked === 0 ? ''
                        : (ticked === 1 ? '1 chapter chosen' : ticked + ' chapters chosen. Questions are shared equally between them.')
                          + (ticked >= MAX && MAX > 1 ? ' That is the most one test can take.' : '');
                    btnStart.disabled = !(examSelect.value && ticked > 0);
                }

                search.addEventListener('input', function () {
                    const q = this.value.trim().toLowerCase();
                    list.querySelectorAll('.s-chaprow').forEach(r => { r.hidden = q !== '' && !r.dataset.name.includes(q); });
                });
                if (subjectSelect) {
                    examSelect.disabled = true;
                    subjectSelect.addEventListener('change', function () {
                        examSelect.disabled = !this.value;
                        fillChapters();
                    });
                }
                examSelect.addEventListener('change', fillChapters);
                list.addEventListener('change', update);
                fillChapters();
            })();
        </script>
    <?php endif; ?>

<?php else:
    $x = $exam !== '' ? Exams::key($exam) : 'other';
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
            'q' => array_sum(array_map(static fn($s) => (int)$s['question_count'], Pattern::sections((int)$p['id']))),
            'href' => url('student/instructions.php?mode=mock&pattern_id=' . (int)$p['id'] . '&category=' . urlencode($exam)),
        ];
    }
    $ready = count(array_filter($cards, static fn($c) => $c['why'] === null));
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
        <div class="s-note bad"><strong><?= e($mockBlock) ?></strong> The papers below show what is waiting.</div>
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
                    <p class="s-small" style="margin: 0;">
                        <?= (int)$p['duration_min'] ?> min<?= $c['q'] > 0 ? ' · ' . $c['q'] . ' questions' : '' ?>
                        <?= (int)$p['max_attempts'] > 0 ? ' · ' . ((int)$p['max_attempts'] === 1 ? 'one attempt' : (int)$p['max_attempts'] . ' attempts') : '' ?>
                    </p>
                    <?php if ($p['description']): ?><p class="s-small" style="margin: 0;"><?= e($p['description']) ?></p><?php endif; ?>

                    <?php if ($c['best'] !== null && $showScores): ?>
                        <div class="s-xscore"><b><?= e((string)(float)$c['best']['score']) ?></b><span class="s-small">/ <?= e((string)(float)$c['best']['max']) ?></span>
                            <span class="s-pill <?= $tone($c['best']['pct']) ?>"><?= $c['best']['pct'] ?>%</span><?= count($c['done']) > 1 ? '<span class="s-small">best</span>' : '' ?></div>
                    <?php endif; ?>
                    <?php if ($c['why'] !== null && $st !== 'soon' && $st !== 'closed' && !($st === 'done' && count($c['done']) >= (int)$p['max_attempts'] && (int)$p['max_attempts'] > 0)): ?>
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
                        <?php if ($c['why'] === null): ?>
                            <a class="s-btn sm <?= $st === 'live' || !$last ? '' : 'outline' ?>" href="<?= e($c['href']) ?>"><?= $last ? 'Take again' : 'Start the paper' ?></a>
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
