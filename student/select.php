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
    foreach ($chapters as $c) {
        $categories[$c['category']][] = $c;
        $practiceSubjects[(int)$c['subject_id']] = $c['subject_name'];
    }
    asort($practiceSubjects);
} else {
    $patterns = Pattern::active('mock');
    $distinctCats = Db::all('SELECT DISTINCT category FROM chapters WHERE is_visible = 1 ORDER BY category');
    foreach ($distinctCats as $cat) {
        $categories[] = $cat['category'];
    }
}

student_shell_start($mode === 'practice' ? 'Chapter practice' : 'Mock papers', $mode);
?>
<main class="s-main">
<?php if ($mode === 'practice'): ?>
    <div class="s-head">
        <h1>Chapter practice</h1>
        <p>Pick a chapter and a level. The next page shows the length and time before the clock starts.</p>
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
                    <select id="exam-type" class="s-select">
                        <?php if (count($categories) > 1): ?>
                            <option value="">Choose an exam</option>
                        <?php endif; ?>
                        <?php foreach (array_keys($categories) as $cat): ?>
                            <option value="<?= e($cat) ?>"><?= e($cat) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="s-field">
                    <label for="chapter-select">Chapter</label>
                    <select id="chapter-select" name="chapter_id" class="s-select" required disabled>
                        <option value="">Choose the exam first</option>
                    </select>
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
                    <?php foreach (Attempt::PRACTICE_COUNTS as $n): ?>
                        <label class="s-chip"><input type="radio" name="count" value="<?= (int)$n ?>"><span><?= (int)$n ?></span></label>
                    <?php endforeach; ?>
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
                const examSelect = document.getElementById('exam-type');
                const chapterSelect = document.getElementById('chapter-select');
                const btnStart = document.getElementById('btn-start');
                // Present only when there is more than one subject.
                const subjectSelect = document.getElementById('subject-select');

                function chaptersFor(cat) {
                    const list = categoriesData[cat] || [];
                    if (!subjectSelect) return list;
                    return list.filter(chap => String(chap.subject_id) === subjectSelect.value);
                }

                function fillChapters() {
                    const cat = examSelect.value;
                    chapterSelect.innerHTML = '';
                    const list = cat ? chaptersFor(cat) : [];
                    const first = document.createElement('option');
                    first.value = '';
                    first.textContent = !cat ? 'Choose the exam first'
                        : (list.length ? 'Choose a chapter' : 'No chapters for this subject here');
                    chapterSelect.appendChild(first);
                    list.forEach(chap => {
                        const opt = document.createElement('option');
                        const n = parseInt(chap.q_count, 10);
                        opt.value = chap.id;
                        opt.textContent = chap.name + (n === 0 ? ' (no questions yet)' : '');
                        opt.disabled = n === 0;
                        chapterSelect.appendChild(opt);
                    });
                    chapterSelect.disabled = !list.length;
                    update();
                }

                function update() {
                    btnStart.disabled = !(examSelect.value && chapterSelect.value);
                }

                if (subjectSelect) {
                    examSelect.disabled = true;
                    subjectSelect.addEventListener('change', function () {
                        examSelect.disabled = !this.value;
                        fillChapters();
                    });
                }
                examSelect.addEventListener('change', fillChapters);
                chapterSelect.addEventListener('change', update);
                fillChapters();
            })();
        </script>
    <?php endif; ?>

<?php else: ?>
    <div class="s-head">
        <h1>Mock papers</h1>
        <p>A full, timed paper. The clock starts when you press Start and cannot be paused. A paper with opening and closing times can be taken only between them.</p>
    </div>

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
