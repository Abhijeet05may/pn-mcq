<?php
require_once __DIR__ . '/../config/config.php';

Student::requireStudent();

$mode = $_GET['mode'] ?? 'practice';
// One chapter or several: chapter_ids[] from the practice form, "chapters"
// (a comma list) from the Exam Center pages and links, chapter_id from older links.
$chapterIds = Attempt::chapterList($_GET['chapter_ids'] ?? $_GET['chapters'] ?? $_GET['chapter_id'] ?? []);
$patternId = isset($_GET['pattern_id']) ? (int)$_GET['pattern_id'] : null;
$category  = $_GET['category'] ?? '';
$level = isset($_GET['level']) ? trim($_GET['level']) : null;
// Practice only; a mock is always the full paper.
$count = $mode === 'practice' && in_array((int)($_GET['count'] ?? 0), Attempt::PRACTICE_COUNTS, true)
    ? (int)$_GET['count'] : null;

$pattern = null;
$chapter = null;
$group = null;
$ttest = null;
$startLabel = 'Start test';

if ($mode === 'teacher') {
    // A class test or a DPP (lib/TeacherTest.php): a sent one, for a batch the
    // student is in, not yet started. Why it may not start yet is said below.
    $ttest = Student::id() !== null ? TeacherTest::find((int)($_GET['t'] ?? 0)) : null;
    if (!$ttest || !Features::on(TeacherTest::feature($ttest)) || $ttest['status'] !== 'sent' || !TeacherTest::forBatchOf($ttest, (int)Student::id())
        || TeacherTest::attemptOf((int)$ttest['id'], (int)Student::id())) {
        redirect($ttest ? TeacherTest::listPage($ttest) : 'student/tests.php');
    }
    $pattern = Pattern::find((int)$ttest['pattern_id']);
} elseif ($mode === 'group') {
    // A group test (lib/GroupTest.php): only a member, and only through its code.
    $group = GroupTest::byCode((string)($_GET['g'] ?? ''));
    $member = $group && Student::id() !== null ? GroupTest::member($group, (int)Student::id()) : null;
    if (!$member) {
        redirect('student/groups.php');
    }
    if (!empty($member['attempt_id'])) {
        redirect(GroupTest::path($group));
    }
    $pattern = Pattern::find((int)$group['pattern_id']);
} elseif ($mode === 'practice') {
    if (!$chapterIds) redirect('student/select.php');
    $chapter = Db::one('SELECT * FROM chapters WHERE id = ?', [$chapterIds[0]]);
    if (!$chapter) redirect('student/select.php');
    // The exam chosen, when it offers this chapter (ExamBank: NEET offers
    // the JEE Mains chapters); else the chapter's own exam, as before.
    $category = Course::exists($category, true) && ExamBank::offers($category, (string)$chapter['category'])
        ? $category : (string)$chapter['category'];
    // Every chapter must be a visible one this exam offers; others are dropped.
    $in = implode(',', array_fill(0, count($chapterIds), '?'));
    $params = $chapterIds;
    $ok = array_map('intval', array_column(Db::all("SELECT id FROM chapters WHERE id IN ($in) AND " . ExamBank::sqlIn($category, 'category', $params) . ' AND is_visible = 1',
        $params), 'id'));
    $chapterIds = array_values(array_filter($chapterIds, static fn(int $id): bool => in_array($id, $ok, true)));
    if (!$chapterIds) redirect('student/select.php');
    $chapterNames = array_map(static fn(int $id): string => (string)Db::value('SELECT name FROM chapters WHERE id = ?', [$id]), $chapterIds);
    $pattern = Pattern::resolvePracticePattern($category) ?? Pattern::byCode(Pattern::PRACTICE_CODE);
} else {
    if (!$patternId || !$category) redirect('student/select.php');
    $pattern = Pattern::find($patternId);
    // An address is easy to edit. Only a mock pattern that is switched
    // on may be opened this way.
    if ($pattern && (empty($pattern['is_active']) || $pattern['mode'] !== 'mock')) {
        $pattern = null;
    }
    if ($pattern && !empty($pattern['category']) && $pattern['category'] !== $category) {
        $pattern = null;
    }
}

if (!$pattern) {
    redirect('student/select.php');
}

$patternSections = Pattern::sections((int)$pattern['id']);
// A practice paper no longer than this person's limit (lib/Access.php).
if ($mode === 'practice') {
    $count = Access::clampCount($count, array_sum(array_map(static fn(array $s): int => (int)$s['question_count'], $patternSections)), null, (string)$category);
}
// A group test's sections are its own paper's, picked when it was made.
$sections = $group ? GroupTest::sections($group) : ($ttest ? TeacherTest::sections($ttest) : Attempt::scaleSections($patternSections, $count));
$totalQ = 0;
foreach ($sections as $s) {
    $totalQ += $s['question_count'];
}
if ($count !== null) {
    $totalQ = min($totalQ, $count);
}
// Sat section by section (migration 035): only the paper as the pattern
// sets it out, never a practice paper of another length or a group test.
$bySection = !$group && !$ttest && $count === null && SectionClock::timed((int)$pattern['id']);

if ($group) {
    $category = (string)$group['category'];
    $closedReason = GroupTest::startBlock($group, Student::id());
    $availableQ = $totalQ;
    // Everyone's paper ends at the group's end: a late start has less time.
    $durationMin = GroupTest::state($group) === 'live'
        ? max(1, (int)ceil((strtotime((string)$group['ends_at']) - time()) / 60))
        : (int)$group['duration_min'];
    $testName = (string)$group['title'];
} elseif ($ttest) {
    $category = (string)($pattern['category'] ?? '');
    $closedReason = TeacherTest::startBlock($ttest, Student::id());
    $availableQ = $totalQ;
    // The paper's time, or until the close when that comes sooner.
    $durationMin = TeacherTest::minutesNow($ttest);
    $testName = (string)$ttest['title'];
    // A DPP with no time limit (migration 097): handed in by its closing time.
    $untimed = TeacherTest::untimed($ttest);
    $isDpp = TeacherTest::kindOf($ttest) === 'dpp';
    $startLabel = $isDpp ? 'Start the DPP' : 'Start test';
} else {
    // Not open yet, already closed, or this student has had their turn.
    $closedReason = Pattern::closedReason($pattern, $_SESSION['student']['phone'] ?? null, Student::id())
        // Or not open to this person: tests left, mock papers, chapters (lib/Access.php).
        ?? Access::startBlock($mode, $mode === 'practice' ? $chapterIds : [], $category);

    // What the bank can actually supply for this choice. A pattern that
    // asks for more is dealt short, and the student should learn that
    // here rather than part-way through a paper with the clock running.
    $practiceLevel = in_array($level, ['easy', 'medium', 'hard', 'mixed'], true) ? $level : null;
    $availableQ = $mode === 'practice'
        ? Attempt::countAvailable((int)$pattern['id'], $chapterIds, $category, $practiceLevel, $count)
        : Attempt::countAvailable((int)$pattern['id'], null, $category, null);
    // The clock is set from the questions actually dealt, so a short
    // chapter gives a short paper and the time to match.
    $durationMin = $count === null
        ? (int)$pattern['duration_min']
        : Attempt::minutesFor($pattern, $patternSections, min($availableQ, $count));
    $testName = $mode === 'practice'
        ? Attempt::chapterLabel($chapterNames[0], count($chapterIds) > 1 ? implode(',', $chapterIds) : null) . ' practice'
        : $pattern['name'];
}
$canStart = $availableQ > 0 && $closedReason === null;
$levelNames = ['easy' => 'Easy', 'medium' => 'Medium', 'hard' => 'Hard', 'mixed' => 'Mixed'];

// The test screen: a choice when the pattern allows both. Exam Center
// has its own two instruction pages, shown before the paper starts.
$uiAllowed = Access::allows('exam_center', null, (string)$category) ? ExamUi::allowed($pattern) : [ExamUi::MODERN];
// ?ui=modern is the way back from the Exam Center pages on a phone.
$uiPick    = ExamUi::choose($pattern, ($_GET['ui'] ?? '') === ExamUi::MODERN ? ExamUi::MODERN : null, Student::id(), (string)$category);
$startFields = $group ? ['mode' => 'group', 'g' => (string)$group['code']] : ($ttest ? ['mode' => 'teacher', 't' => (int)$ttest['id']] : ($mode === 'practice'
    ? array_filter(['mode' => $mode, 'chapters' => implode(',', $chapterIds), 'level' => $level, 'count' => $count, 'category' => $category],
        static fn($v): bool => $v !== null && $v !== '')
    : ['mode' => $mode, 'pattern_id' => $patternId, 'category' => $category]));
if ($canStart && in_array(ExamUi::EXAM_CENTER, $uiAllowed, true)
    && (($_GET['ui'] ?? '') === ExamUi::EXAM_CENTER || $uiAllowed === [ExamUi::EXAM_CENTER])) {
    require __DIR__ . '/../includes/ec_instructions.php';
    exit;
}

require_once __DIR__ . '/../includes/student_shell.php';
student_shell_start('Instructions', $group ? 'groups' : ($ttest ? ($isDpp ? 'dpp' : 'class-tests') : ($mode === 'practice' ? 'practice' : 'mock')));
?>
<main class="s-main">
    <div class="s-head">
        <?php if ($group): ?>
            <a class="s-back" href="<?= e(url(GroupTest::path($group))) ?>">&lsaquo; Back to the group test</a>
        <?php elseif ($ttest): ?>
            <a class="s-back" href="<?= e(url(TeacherTest::listPage($ttest))) ?>">&lsaquo; Back to <?= $isDpp ? 'DPPs' : 'class tests' ?></a>
        <?php else: ?>
            <a class="s-back" href="<?= e(url('student/select.php?mode=' . ($mode === 'practice' ? 'practice' : 'mock'))) ?>">&lsaquo; Choose a different test</a>
        <?php endif; ?>
        <h1><?= e($testName) ?></h1>
        <?php if ($mode === 'practice' && count($chapterIds) > 1): ?>
            <p class="s-small" style="margin: 4px 0 0;">Chapters: <?= e(implode(', ', $chapterNames)) ?></p>
        <?php endif; ?>
        <p><?= !empty($untimed) ? 'Read these before you start. There is no clock: hand it in before it closes.' : 'Read these before you start. The clock starts when you press Start.' ?></p>
    </div>

    <form method="post" action="start.php" class="s-cols" id="start-form">
        <?= csrf_field() ?>
        <input type="hidden" name="mode" value="<?= e($mode) ?>">
        <?php if ($mode === 'practice'): ?>
            <input type="hidden" name="chapters" value="<?= e(implode(',', $chapterIds)) ?>">
            <?php if ($level): ?>
                <input type="hidden" name="level" value="<?= e($level) ?>">
            <?php endif; ?>
            <?php if ($count !== null): ?>
                <input type="hidden" name="count" value="<?= (int)$count ?>">
            <?php endif; ?>
        <?php elseif ($group): ?>
            <input type="hidden" name="g" value="<?= e((string)$group['code']) ?>">
        <?php elseif ($ttest): ?>
            <input type="hidden" name="t" value="<?= (int)$ttest['id'] ?>">
        <?php else: ?>
            <input type="hidden" name="pattern_id" value="<?= $patternId ?>">
        <?php endif; ?>
        <input type="hidden" name="category" value="<?= e($category) ?>">

        <div class="s-grid">
            <div class="s-stats">
                <?php if (!empty($untimed)): ?>
                    <div class="s-stat"><div class="s-stat-val"><?= e(date('j M', strtotime((string)$ttest['closes_at']))) ?></div><div class="s-stat-lbl">Hand in by</div></div>
                <?php else: ?>
                    <div class="s-stat"><div class="s-stat-val"><?= (int)$durationMin ?> <small>min</small></div><div class="s-stat-lbl">Duration</div></div>
                <?php endif; ?>
                <div class="s-stat"><div class="s-stat-val"><?= (int)min($availableQ, $totalQ) ?></div><div class="s-stat-lbl">Questions</div></div>
                <div class="s-stat"><div class="s-stat-val"><?= count($sections) ?></div><div class="s-stat-lbl">Section<?= count($sections) === 1 ? '' : 's' ?></div></div>
            </div>

            <?php if ($closedReason !== null): ?>
                <div class="s-note bad">
                    <strong><?= e($closedReason) ?></strong>
                    <?php if (Student::id() === null): ?>
                        <a href="<?= e(url('student/info.php')) ?>">Change my details</a> ·
                    <?php endif; ?>
                    <a href="<?= e(url('student/select.php')) ?>">Choose a different test</a>
                </div>
            <?php elseif ($group): ?>
                <div class="s-note">
                    Group test: everyone has the same questions, each in their own order. It ends for everyone at
                    <?= e(date('g:i a', strtotime((string)$group['ends_at']))) ?>, so the clock is shorter if you start late.
                </div>
            <?php elseif ($ttest && $isDpp): ?>
                <div class="s-note">
                    DPP from your teacher: you can do it once<?= $untimed ? ', with no time limit' : '' ?>. Hand it in before <?= e(fmt_datetime((string)$ttest['closes_at'])) ?>.
                    Your marks and the solutions show as soon as you hand it in.
                </div>
            <?php elseif ($ttest): ?>
                <div class="s-note">
                    Class test from your teacher: you can sit it once. It closes on <?= e(fmt_datetime((string)$ttest['closes_at'])) ?>, so the clock is shorter if you start late.
                    Your marks show when your teacher publishes the result.
                </div>
            <?php elseif (Pattern::scheduleLabel($pattern) !== null): ?>
                <div class="s-note">
                    <?= e(Pattern::scheduleLabel($pattern)) ?>.<?php if (!empty($pattern['closes_at'])): ?> The test ends for everyone at the closing time, even if you started late.<?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if ($availableQ === 0): ?>
                <div class="s-note bad">
                    <strong>There are no questions for this selection yet.</strong>
                    <a href="<?= e(url('student/select.php')) ?>">Choose a different test</a>
                </div>
            <?php elseif ($availableQ < $totalQ): ?>
                <div class="s-note warn">
                    <strong>This paper will have <?= (int)$availableQ ?> questions, not <?= (int)$totalQ ?>.</strong>
                    The question bank does not hold enough for the full paper yet. Marks are counted out of the questions you are given.
                </div>
            <?php endif; ?>

            <?php if ($canStart && count($uiAllowed) > 1): ?>
                <section class="s-card">
                    <h2>Test screen</h2>
                    <div class="s-uichoice" role="radiogroup" aria-label="Test screen">
                        <label class="s-uicard">
                            <input type="radio" name="ui_mode" value="modern" <?= $uiPick === ExamUi::MODERN ? 'checked' : '' ?>>
                            <span class="s-uicard-body">
                                <svg class="s-uithumb" viewBox="0 0 120 70" aria-hidden="true" focusable="false">
                                    <rect x="38" y="2" width="44" height="66" rx="6" class="t-frame"/>
                                    <rect x="42" y="8" width="36" height="5" class="t-bar"/>
                                    <rect x="42" y="17" width="34" height="3" class="t-line"/><rect x="42" y="23" width="28" height="3" class="t-line"/>
                                    <rect x="42" y="31" width="36" height="6" rx="2" class="t-opt"/><rect x="42" y="40" width="36" height="6" rx="2" class="t-pick"/>
                                    <rect x="42" y="56" width="36" height="7" rx="2" class="t-btn"/>
                                </svg>
                                <b>Modern</b>
                                <span class="s-small">For phone and computer. Every answer is saved the moment you choose it.</span>
                            </span>
                        </label>
                        <label class="s-uicard">
                            <input type="radio" name="ui_mode" value="exam_center" <?= $uiPick === ExamUi::EXAM_CENTER ? 'checked' : '' ?>>
                            <span class="s-uicard-body">
                                <svg class="s-uithumb" viewBox="0 0 120 70" aria-hidden="true" focusable="false">
                                    <rect x="2" y="2" width="116" height="66" rx="3" class="t-frame"/>
                                    <rect x="2" y="2" width="116" height="6" class="t-dark"/>
                                    <rect x="6" y="12" width="12" height="4" class="t-btn"/><rect x="20" y="12" width="12" height="4" class="t-line"/><rect x="34" y="12" width="12" height="4" class="t-line"/>
                                    <rect x="2" y="19" width="88" height="5" class="t-band"/>
                                    <rect x="6" y="28" width="60" height="16" class="t-box"/>
                                    <rect x="6" y="48" width="40" height="3" class="t-line"/><rect x="6" y="54" width="40" height="3" class="t-line"/>
                                    <rect x="90" y="8" width="28" height="60" class="t-panel"/>
                                    <rect x="94" y="30" width="5" height="5" class="t-ok"/><rect x="101" y="30" width="5" height="5" class="t-no"/><rect x="108" y="30" width="5" height="5" class="t-line"/>
                                    <rect x="74" y="61" width="13" height="5" class="t-btn"/>
                                </svg>
                                <b>Exam Center</b>
                                <span class="s-small"><b>Computer only.</b> Same layout as the real computer-based exam. Answers count only when you press Save &amp; Next<?= ExamUi::strictSave() ? '' : ' (here every answer is also saved at once)' ?>.</span>
                            </span>
                        </label>
                    </div>
                    <p class="s-note warn" id="ui-phone-note" hidden>Exam Center opens on a computer only. On a phone, take this test in the Modern view.</p>
                    <label class="s-check-row">
                        <input type="checkbox" name="remember_ui" value="1" id="remember-ui">
                        <span>Remember my choice</span>
                    </label>
                </section>
            <?php elseif ($canStart): ?>
                <div class="s-note">This test opens in the <?= e(ExamUi::label($uiAllowed[0])) ?> screen.</div>
            <?php endif; ?>

            <?php if (!empty($pattern['instructions'])): ?>
                <section class="s-card">
                    <h2>About this paper</h2>
                    <div class="s-muted" style="color: var(--s-ink);"><?= nl2br(e($pattern['instructions'])) ?></div>
                </section>
            <?php endif; ?>

            <section class="s-card">
                <h2>Marking</h2>
                <?php if ($bySection): ?>
                    <p class="s-muted" style="margin-bottom: 12px;">Each section has its own time. They open one after another in this order: when a section's time is up the next one opens, and you cannot go back to it.<?= !empty($pattern['section_early_next']) ? ' You may also end a section early with Next section.' : '' ?> The paper is submitted from the last section.</p>
                <?php endif; ?>
                <ul class="s-list">
                    <?php foreach ($sections as $s): ?>
                        <li>
                            <div>
                                <div class="s-row-title"><?= e($s['name']) ?></div>
                                <div class="s-row-sub"><?= e(Scorer::describe($s)) ?></div>
                            </div>
                            <span class="s-pill"><?= (int)$s['question_count'] ?> Q<?= $bySection ? ' · ' . (int)$s['time_limit_min'] . ' min' : '' ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>

            <section class="s-card">
                <h2>The question palette</h2>
                <p class="s-muted" style="margin-bottom: 12px;">Each question number shows where you are with it:</p>
                <div class="s-legend">
                    <span><i class="nv">1</i> Not visited</span>
                    <span><i class="na">2</i> Not answered</span>
                    <span><i class="an">3</i> Answered</span>
                    <span><i class="mk">4</i> Marked for review</span>
                    <span><i class="ma">5</i> Marked and answered</span>
                </div>
            </section>

            <section class="s-card">
                <h2>Good to know</h2>
                <ul class="s-small" style="margin: 0; padding-left: 18px; display: grid; gap: 6px; color: var(--s-ink);">
                    <li>Your answer is saved the moment you pick it. If the internet drops, it is kept on your phone and sent when the connection returns.</li>
                    <?php if (!empty($untimed)): ?>
                        <li>There is no time limit. If you close the page, come back any time before it closes and carry on where you left it.</li>
                        <li>Press Submit when you are done. If you have not by <?= e(fmt_datetime((string)$ttest['closes_at'])) ?>, it is handed in for you, with every answer you have given.</li>
                    <?php else: ?>
                        <li>If you close the page, come back and the test resumes where you left it. The clock keeps running meanwhile.</li>
                        <li>When time runs out the test is submitted for you, with every answer you have given.</li>
                    <?php endif; ?>
                    <?php if (Attempt::strictReady() && !empty($pattern['strict_mode'])): ?>
                        <li><b>Strict mode:</b> the test is sat in full screen. Leaving it covers the paper until you go back, and is counted for your teacher to see; the clock keeps running. Copying the paper is off.</li>
                    <?php endif; ?>
                </ul>
            </section>
        </div>

        <aside class="s-side">
            <div class="s-card" style="display: flex; flex-direction: column; gap: 14px;">
                <div>
                    <div class="s-label">You are about to start</div>
                    <div class="s-row-title"><?= e($testName) ?></div>
                    <div class="s-row-sub">
                        <?= (int)min($availableQ, $totalQ) ?> questions · <?= !empty($untimed) ? 'no time limit' : (int)$durationMin . ' min' ?>
                        <?= $mode === 'practice' && isset($levelNames[$level]) ? ' · ' . $levelNames[$level] : '' ?>
                    </div>
                </div>
                <label class="s-check" id="agree-box">
                    <input type="checkbox" id="agree-check" <?= $canStart ? 'required' : 'disabled' ?>>
                    <span><?= !empty($untimed) ? 'I have read the instructions. I understand it is handed in automatically when it closes.' : 'I have read the instructions. I understand the test is submitted automatically when time runs out.' ?></span>
                </label>
                <div class="s-actionbar">
                    <button type="submit" class="s-btn block" id="start-btn" disabled>
                        <?= $canStart ? $startLabel : 'Not available' ?>
                    </button>
                </div>
            </div>
        </aside>
    </form>
</main>
<script>
    (function () {
        var agree = document.getElementById('agree-check');
        var btn = document.getElementById('start-btn');
        var radios = document.querySelectorAll('input[name="ui_mode"]');
        var note = document.getElementById('ui-phone-note');
        var canStart = <?= $canStart ? 'true' : 'false' ?>;

        // A guest's "Remember my choice" lives on this device only; a
        // signed-in student's is saved with their account by start.php.
        <?php if (Student::id() === null): ?>
        try {
            var saved = window.localStorage.getItem('pnq_ui_choice');
            radios.forEach(function (r) { if (r.value === saved) r.checked = true; });
        } catch (e) { }
        document.getElementById('start-form').addEventListener('submit', function () {
            var keep = document.getElementById('remember-ui');
            var r = document.querySelector('input[name="ui_mode"]:checked');
            if (keep && keep.checked && r) {
                try { window.localStorage.setItem('pnq_ui_choice', r.value); } catch (e) { }
            }
        });
        <?php endif; ?>

        function examCenter() {
            var r = document.querySelector('input[name="ui_mode"]:checked');
            return !!r && r.value === 'exam_center';
        }
        // Exam Center has its own instructions and declaration, so this
        // page's tick box is not asked for on the way there.
        function update() {
            // Exam Center needs a computer screen: on a phone it cannot be
            // picked, and a remembered Exam Center choice falls back to Modern.
            var ecInput = document.querySelector('input[name="ui_mode"][value="exam_center"]');
            var phone = window.innerWidth < 900;
            if (ecInput) {
                ecInput.disabled = phone;
                if (phone && ecInput.checked) document.querySelector('input[name="ui_mode"][value="modern"]').checked = true;
            }
            if (note) note.hidden = !(phone && ecInput);
            var ec = examCenter();
            document.getElementById('agree-box').hidden = ec;
            agree.required = canStart && !ec;
            btn.textContent = !canStart ? 'Not available' : (ec ? 'Continue to the Exam Center instructions' : <?= json_encode($startLabel) ?>);
            btn.disabled = !canStart || (!ec && !agree.checked);
        }
        agree.addEventListener('change', update);
        radios.forEach(function (r) { r.addEventListener('change', update); });
        window.addEventListener('resize', update);
        update();
    })();
</script>
<?php student_shell_end(); ?>
