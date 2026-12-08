<?php
/**
 * Group tests (lib/GroupTest.php): the ones this student made, joined or
 * was invited to, and the form that makes a new one. Making one picks its
 * paper at once and leads to its page, where the link is shared.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';

Student::requireStudent();
Features::guard('group_tests');
$sid = Student::id();
if ($sid === null) {
    // Group tests need an account: reminders, and standings with names.
    student_shell_start('Group tests', 'groups');
    ?>
    <main class="s-main">
        <div class="s-head"><h1>Group tests</h1><p>Sit the same test with friends at the same time.</p></div>
        <div class="s-card s-empty">
            <p class="s-muted">Group tests are for students with an account: everyone in one gets a reminder by email and sees the standings at the end.</p>
            <a class="s-btn" href="<?= e(url('student/login.php')) ?>">Sign in</a>
            <?php if (Student::signupOpen()): ?><a class="s-btn quiet" href="<?= e(url('student/signup.php')) ?>">Create a free account</a><?php endif; ?>
        </div>
    </main>
    <?php
    student_shell_end();
    exit;
}

$error = null;
$old = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $old = $_POST;
    try {
        $g = GroupTest::create($_POST, $sid);
        flash('Your group test is ready. Share its link with your friends.');
        redirect(GroupTest::path($g));
    } catch (RuntimeException $e) {
        $error = error_text($e);
    }
}

$mine = GroupTest::forStudent($sid);
$upcoming = array_values(array_filter($mine, static fn(array $g): bool => in_array(GroupTest::state($g), ['waiting', 'live'], true)));
$past = array_values(array_filter($mine, static fn(array $g): bool => !in_array(GroupTest::state($g), ['waiting', 'live'], true)));

$block = GroupTest::makeBlock();
$exams = Exams::offered();
$examPick = (string)($old['category'] ?? ($_SESSION['student']['course'] ?? '') ?: ($exams[0] ?? ''));
if (!in_array($examPick, $exams, true)) {
    $examPick = $exams[0] ?? '';
}
$maxQ = Access::value('max_questions');
$counts = array_values(array_filter(GroupTest::COUNTS, static fn(int $n): bool => $maxQ === null || $n <= max(1, $maxQ)));
$countPick = (int)($old['count'] ?? 20);
$picked = Attempt::chapterList($old['chapters'] ?? []);
// A start time on the hour after the earliest allowed one.
$earliest = time() + GroupTest::MIN_LEAD_MIN * 60;
$suggest = (int)(ceil(($earliest + 600) / 1800) * 1800);
$startsVal = (string)($old['starts'] ?? date('Y-m-d\TH:i', $suggest));

$stateLabel = ['waiting' => ['Upcoming', ''], 'live' => ['Live now', 'live'], 'over' => ['Ended', ''], 'cancelled' => ['Cancelled', 'bad']];

ob_start(); ?>
<link rel="stylesheet" href="<?= e(asset_url('assets/css/student-group.css')) ?>">
<?php
student_shell_start('Group tests', 'groups', ['head' => ob_get_clean()]);
?>
<main class="s-main">
    <div class="s-head">
        <h1>Group tests</h1>
        <p>Sit the same test with friends at the same time. Everyone gets the same questions, each in their own order, and sees the standings at the end.</p>
    </div>

    <div class="s-cols">
        <div class="s-grid">
            <section class="s-card">
                <h2>Coming up</h2>
                <?php if (!$upcoming): ?>
                    <p class="s-muted">Nothing coming up. Make a test and share its link, or open a link a friend sent you.</p>
                <?php else: ?>
                    <ul class="s-list gt-list">
                        <?php foreach ($upcoming as $g): $st = GroupTest::state($g); ?>
                            <li>
                                <a class="gt-row" href="<?= e(url(GroupTest::path($g))) ?>">
                                    <span>
                                        <span class="s-row-title"><?= e($g['title']) ?></span>
                                        <span class="s-row-sub"><?= e(GroupTest::when((string)$g['starts_at'])) ?> · <?= (int)$g['question_count'] ?> questions · <?= (int)$g['duration_min'] ?> min · <?= (int)$g['members'] ?> in it<?= $g['made_by'] === 'staff' ? ' · from your institute' : '' ?></span>
                                    </span>
                                    <span class="s-pill <?= e($stateLabel[$st][1]) ?>"><?= e($stateLabel[$st][0]) ?></span>
                                </a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>

            <?php if ($past): ?>
                <section class="s-card">
                    <h2>Earlier</h2>
                    <ul class="s-list gt-list">
                        <?php foreach ($past as $g): $st = GroupTest::state($g); ?>
                            <li>
                                <a class="gt-row" href="<?= e(url(GroupTest::path($g))) ?>">
                                    <span>
                                        <span class="s-row-title"><?= e($g['title']) ?></span>
                                        <span class="s-row-sub"><?= e(GroupTest::when((string)$g['starts_at'])) ?> · <?= (int)$g['members'] ?> in it</span>
                                    </span>
                                    <?php if ($st === 'over' && $g['attempt_status'] !== null && $g['attempt_status'] !== 'in_progress'): ?>
                                        <span class="s-pill ok"><?= e(rtrim(rtrim(number_format((float)$g['score'], 2), '0'), '.')) ?> / <?= e(rtrim(rtrim(number_format((float)$g['max_score'], 2), '0'), '.')) ?></span>
                                    <?php elseif ($st === 'over'): ?>
                                        <span class="s-pill">Not sat</span>
                                    <?php else: ?>
                                        <span class="s-pill <?= e($stateLabel[$st][1] ?? '') ?>"><?= e($stateLabel[$st][0] ?? $st) ?></span>
                                    <?php endif; ?>
                                </a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </section>
            <?php endif; ?>
        </div>

        <aside class="s-side">
            <section class="s-card" id="make">
                <h2>Make a group test</h2>
                <?php if ($error !== null): ?><div class="s-note bad"><?= e($error) ?></div><?php endif; ?>
                <?php if ($block !== null): ?>
                    <p class="s-muted"><?= e($block) ?></p>
                    <?php if (($_SESSION['student']['type'] ?? '') === Student::TYPE_USER && Plans::all(true)): ?>
                        <a class="s-btn quiet sm" href="<?= e(url('student/plans.php')) ?>">See plans</a>
                    <?php endif; ?>
                <?php elseif (!$exams): ?>
                    <p class="s-muted">No exam has chapters yet.</p>
                <?php else: ?>
                    <form method="post" class="gt-form">
                        <?= csrf_field() ?>
                        <div class="s-field">
                            <label for="gt-title">Name</label>
                            <input class="s-input" id="gt-title" name="title" required minlength="3" maxlength="120" value="<?= e((string)($old['title'] ?? '')) ?>" placeholder="Sunday revision battle">
                        </div>
                        <div class="s-field">
                            <label for="gt-exam">Exam (sets the marking)</label>
                            <select class="s-select" id="gt-exam" name="category">
                                <?php foreach ($exams as $x): ?>
                                    <option value="<?= e($x) ?>" <?= $x === $examPick ? 'selected' : '' ?>><?= e(Exams::label($x)) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <fieldset class="s-field gt-chapters">
                            <legend class="s-field-label">Chapters <span class="s-small">(none ticked: every chapter)</span></legend>
                            <?php foreach ($exams as $x): ?>
                                <div class="gt-chlist" data-exam="<?= e($x) ?>" <?= $x === $examPick ? '' : 'hidden' ?>>
                                    <?php $gtSub = null; $gtRows = GroupTest::chapterRows($x); $gtMany = count(array_unique(array_column($gtRows, 'subject_id'))) > 1;
                                    foreach ($gtRows as $gtRow): $cid = (int)$gtRow['id']; $cname = (string)$gtRow['name'];
                                        if ($gtMany && $gtRow['subject_name'] !== $gtSub): $gtSub = $gtRow['subject_name']; ?><p class="gt-subj"><?= e((string)$gtSub) ?></p><?php endif; ?>
                                        <label class="s-check"><input type="checkbox" name="chapters[]" value="<?= (int)$cid ?>" <?= in_array((int)$cid, $picked, true) && $x === $examPick ? 'checked' : '' ?> <?= $x === $examPick ? '' : 'disabled' ?>><span><?= e($cname) ?></span></label>
                                    <?php endforeach; ?>
                                </div>
                            <?php endforeach; ?>
                            <p class="s-small gt-chcount" aria-live="polite"></p>
                        </fieldset>
                        <div class="gt-two">
                            <div class="s-field">
                                <label for="gt-level">Level</label>
                                <select class="s-select" id="gt-level" name="level">
                                    <?php foreach (GroupTest::LEVELS as $k => $label): ?>
                                        <option value="<?= e($k) ?>" <?= ($old['level'] ?? 'mixed') === $k ? 'selected' : '' ?>><?= e($label) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="s-field">
                                <label for="gt-count">Questions</label>
                                <select class="s-select" id="gt-count" name="count">
                                    <?php foreach ($counts as $n): ?>
                                        <option value="<?= $n ?>" <?= $n === $countPick ? 'selected' : '' ?>><?= $n ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="s-field">
                            <label for="gt-starts">Starts at</label>
                            <input class="s-input" type="datetime-local" id="gt-starts" name="starts" required value="<?= e($startsVal) ?>"
                                   min="<?= e(date('Y-m-d\TH:i', $earliest)) ?>" max="<?= e(date('Y-m-d\TH:i', time() + GroupTest::MAX_AHEAD_DAYS * 86400)) ?>">
                            <span class="s-small">At least <?= GroupTest::MIN_LEAD_MIN ?> minutes from now. Everyone gets an email 30 and 15 minutes before.</span>
                        </div>
                        <button type="submit" class="s-btn block">Make the test and get its link</button>
                        <p class="s-small" style="margin: 0;">The questions stay hidden from everyone, you too, until the start.</p>
                    </form>
                <?php endif; ?>
            </section>
        </aside>
    </div>
</main>
<script>
    (function () {
        var exam = document.getElementById('gt-exam');
        if (!exam) return;
        var lists = document.querySelectorAll('.gt-chlist');
        var count = document.querySelector('.gt-chcount');
        function sync() {
            lists.forEach(function (l) {
                var on = l.dataset.exam === exam.value;
                l.hidden = !on;
                l.querySelectorAll('input').forEach(function (i) { i.disabled = !on; });
            });
            var n = document.querySelectorAll('.gt-chlist:not([hidden]) input:checked').length;
            count.textContent = n === 0 ? 'Every chapter' : n + ' chapter' + (n === 1 ? '' : 's') + ' ticked (up to <?= Attempt::MAX_CHAPTERS ?>)';
        }
        exam.addEventListener('change', sync);
        document.querySelectorAll('.gt-chlist input').forEach(function (i) { i.addEventListener('change', sync); });
        sync();
    })();
</script>
<?php student_shell_end(); ?>
