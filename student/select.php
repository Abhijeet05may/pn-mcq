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
    $patterns = Pattern::active('mock');
    $banks = array_column(Db::all('SELECT DISTINCT category FROM chapters WHERE is_visible = 1'), 'category');
    foreach (CATEGORIES as $exam) {
        if (array_intersect(ExamBank::sources($exam), $banks)) {
            $categories[] = $exam;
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
student_shell_start($mode === 'practice' ? 'Chapter practice' : 'Mock papers', $mode);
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

<?php else: ?>
    <div class="s-head">
        <h1>Mock papers</h1>
        <p>A full, timed paper. The clock starts when you press Start and cannot be paused. A paper with opening and closing times can be taken only between them.</p>
    </div>

    <?php if ($mockBlock !== null): ?>
        <div class="s-note bad" style="margin-bottom: 12px;"><strong><?= e($mockBlock) ?></strong> The papers below show what is waiting.</div>
    <?php endif; ?>
    <?php if (!$patterns): ?>
        <div class="s-card"><p class="s-muted">No mock papers are available yet.</p></div>
    <?php endif; ?>

    <?php foreach ($categories as $cat):
        // A paper tied to an exam type is listed under that one only;
        // an untied one under every type, as before.
        $catPatterns = array_filter($patterns, static fn(array $p): bool =>
            empty($p['category']) || $p['category'] === $cat);
        if (!$catPatterns) continue;
    ?>
        <section style="display: flex; flex-direction: column; gap: 10px;">
            <?php if (count($categories) > 1): ?>
                <div class="s-label" style="margin: 6px 0 0;"><?= e($cat) ?></div>
            <?php endif; ?>
            <div class="s-cards" style="display: grid; gap: 12px;">
                <?php foreach ($catPatterns as $p):
                    $schedule = Pattern::scheduleLabel($p);
                    $why = Pattern::closedReason($p, $_SESSION['student']['phone'] ?? null, Student::id());
                    $qCount = array_sum(array_map(static fn($s) => (int)$s['question_count'], Pattern::sections((int)$p['id'])));
                    $href = url('student/instructions.php?mode=mock&pattern_id=' . $p['id'] . '&category=' . urlencode($cat)); ?>
                    <article class="s-card" style="display: flex; flex-direction: column; gap: 10px;">
                        <div>
                            <div class="s-row-title" style="font-size: 16px;"><?= e($p['name']) ?></div>
                            <?php if ($p['description']): ?>
                                <div class="s-row-sub"><?= e($p['description']) ?></div>
                            <?php endif; ?>
                        </div>
                        <div style="display: flex; flex-wrap: wrap; gap: 6px;">
                            <span class="s-pill"><?= (int)$p['duration_min'] ?> min</span>
                            <?php if ($qCount > 0): ?><span class="s-pill"><?= $qCount ?> questions</span><?php endif; ?>
                            <?php if ($schedule !== null): ?><span class="s-pill <?= $why === null ? 'live' : '' ?>"><?= e($schedule) ?></span><?php endif; ?>
                        </div>
                        <?php if ($why !== null): ?>
                            <p class="s-small" style="margin: 0;"><?= e($why) ?></p>
                        <?php endif; ?>
                        <a class="s-btn <?= $why === null ? '' : 'quiet' ?>" style="margin-top: auto;" href="<?= e($href) ?>">
                            <?= $why === null ? 'View instructions' : 'Details' ?>
                        </a>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endforeach; ?>
<?php endif; ?>
</main>
<?php student_shell_end(); ?>
