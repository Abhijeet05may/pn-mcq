<?php
/**
 * One group test for staff (lib/GroupTest.php): its questions with their
 * answers, who is invited, the time, and the results once it is over.
 * A test made by staff can be changed until it starts; one made by a
 * student is shown for staff to see, not to change. An admin kept to some
 * branches opens only their own tests and their students' (GroupTest::staffMayOpen())
 * and sees only their own students by name.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('group_tests');

$g = GroupTest::find((int)($_GET['id'] ?? $_POST['id'] ?? 0));
if (!$g || !GroupTest::staffMayOpen($g)) {
    flash('That group test was not found.', 'error');
    redirect('admin/group_tests.php');
}
$id = (int)$g['id'];
$isStaffTest = $g['made_by'] === 'staff';
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        if (!$isStaffTest) {
            throw new RuntimeException('Only the student who made this test can change it.');
        }
        switch ($_POST['action'] ?? '') {
            case 'details':
                GroupTest::updateDetails($g, $_POST);
                flash('Saved.' . ($g['status'] === 'scheduled' ? ' Invited students with an email are told the new time.' : ''));
                break;
            case 'invite':
                // Only the students shown in the list are changed; others stay as they were.
                $shown = array_map('intval', (array)($_POST['shown'] ?? []));
                $ticked = array_map('intval', (array)($_POST['students'] ?? []));
                $now = array_map('intval', array_column(Db::all("SELECT student_id FROM group_test_members WHERE group_test_id = ? AND role = 'invited'", [$id]), 'student_id'));
                $n = GroupTest::setInvited($g, array_values(array_unique(array_merge(array_diff($now, $shown), array_intersect($ticked, $shown)))));
                flash($n . ' student' . ($n === 1 ? '' : 's') . ' invited.' . ($g['status'] === 'scheduled' ? ' New ones get the email.' : ''));
                break;
            case 'swap':
                GroupTest::swap($g, (int)($_POST['question'] ?? 0));
                flash('Question swapped.');
                break;
            case 'send':
                $n = GroupTest::send($g);
                flash('Sent. ' . $n . ' email' . ($n === 1 ? '' : 's') . ' queued with the link; reminders go 30 and 15 minutes before.');
                break;
            case 'cancel':
                GroupTest::cancel($g);
                flash('The group test is cancelled.');
                break;
        }
    } catch (RuntimeException $e) {
        flash(error_text($e), 'error');
    }
    redirect('admin/group_test.php?id=' . $id . (isset($_POST['back']) && preg_match('/^#[a-z-]+$/', (string)$_POST['back']) ? $_POST['back'] : ''));
}

$state = GroupTest::state($g);
$editable = $isStaffTest && in_array($state, ['draft', 'waiting'], true);
$members = GroupTest::members($g);
$over = $state === 'over';
$standings = $over ? GroupTest::standings($g) : [];
// An admin kept to some branches sees only their own students by name (ranks stay as for everyone).
if (Branch::limited()) {
    $ours = static fn(array $m): bool => Branch::allowsStudent((int)$m['student_id']);
    $members = array_values(array_filter($members, $ours));
    $standings = array_values(array_filter($standings, $ours));
}
$paper = GroupTest::paperForStaff($g);
$invited = array_map('intval', array_column(array_filter($members, static fn(array $m): bool => $m['role'] === 'invited'), 'student_id'));
$batches = Db::all('SELECT b.id, b.name FROM batches b WHERE 1=1' . Branch::andIn('b') . ' ORDER BY b.name');
$batchPick = (int)($_GET['batch'] ?? 0);
$q = trim((string)($_GET['q'] ?? ''));
$pool = $editable ? GroupTest::invitable($batchPick ?: null, $q) : [];
$noEmail = count(array_filter($members, static fn(array $m): bool => $m['role'] === 'invited' && trim((string)$m['email']) === ''));
$stateLabel = ['draft' => ['Draft: not sent', 'pill-warn'], 'waiting' => ['Sent, upcoming', ''], 'live' => ['Live now', 'pill-ok'],
               'over' => ['Over', ''], 'cancelled' => ['Cancelled', 'pill-danger']];
$num = static fn($v): string => rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.');

$pageTitle = $g['title'];
$area      = AREA_ADMIN;
$navKey    = 'group-tests';
require __DIR__ . '/../includes/header.php';
?>
<style>
    .gt-facts { display: flex; flex-wrap: wrap; gap: var(--space-2) var(--space-5); }
    .gt-facts div { display: flex; flex-direction: column; }
    .gt-pool { max-height: 360px; overflow-y: auto; border: 1px solid var(--border); border-radius: var(--radius); }
    .gt-pool label { display: grid; grid-template-columns: auto 1fr auto; gap: var(--space-2); align-items: center; padding: 7px var(--space-3);
                     border-bottom: 1px solid var(--border); font-size: 14px; cursor: pointer; }
    .gt-pool label:last-child { border-bottom: 0; }
    .gt-q { border-top: 1px solid var(--border); padding: var(--space-4) 0; }
    .gt-q:first-child { border-top: 0; padding-top: 0; }
    .gt-q-head { display: flex; justify-content: space-between; gap: var(--space-3); align-items: flex-start; margin-bottom: var(--space-2); }
    .gt-q img { max-width: min(100%, 420px); }
</style>

<?php foreach ($errors as $err): ?><div class="notice notice-error"><?= e($err) ?></div><?php endforeach; ?>

<p><a class="btn btn-sm" href="<?= e(url('admin/group_tests.php' . ($isStaffTest ? '' : '?who=student'))) ?>">← All group tests</a></p>

<div class="panel">
    <div class="panel-head">
        <span><?= e($g['title']) ?> <span class="pill <?= e($stateLabel[$state][1]) ?>"><?= e($stateLabel[$state][0]) ?></span></span>
        <?php if ($editable): ?>
            <span style="display: inline-flex; gap: var(--space-2);">
                <?php if ($state === 'draft'): ?>
                    <form method="post" class="inline-form"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="send">
                        <button type="submit" class="btn btn-primary btn-sm" <?= $invited ? '' : 'disabled title="Invite students first"' ?>>Send to <?= count($invited) ?> student<?= count($invited) === 1 ? '' : 's' ?></button></form>
                <?php endif; ?>
                <form method="post" class="inline-form" onsubmit="return confirm('Cancel this group test for everyone?');"><?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="cancel">
                    <button type="submit" class="btn btn-sm btn-danger">Cancel the test</button></form>
            </span>
        <?php endif; ?>
    </div>
    <div class="panel-body">
        <div class="gt-facts">
            <div><span class="hint">Made by</span><?= $isStaffTest ? 'The institute' : e((string)(Db::value('SELECT name FROM students WHERE id = ?', [(int)$g['owner_student_id']]) ?: 'A student')) ?></div>
            <div><span class="hint">Exam</span><?= e(Exams::label((string)$g['category'])) ?></div>
            <div><span class="hint">Chapters</span><?= e(GroupTest::chapterLabel($g)) ?></div>
            <div><span class="hint">Questions</span><?= (int)$g['question_count'] ?><?= $g['level'] ? ' · ' . e(GroupTest::LEVELS[$g['level']] ?? '') : '' ?></div>
            <div><span class="hint">Starts</span><?= e(GroupTest::when((string)$g['starts_at'])) ?></div>
            <div><span class="hint">Ends for everyone</span><?= e(date('g:i a', strtotime((string)$g['ends_at']))) ?> (<?= (int)$g['duration_min'] ?> min)</div>
            <div><span class="hint">Students</span><?= count($members) ?></div>
        </div>
        <?php if ($g['status'] !== 'draft'): ?>
            <p class="hint" style="margin-top: var(--space-3);">Link: <code><?= e(public_url(GroupTest::path($g))) ?></code></p>
        <?php endif; ?>
        <?php if ($noEmail > 0 && $editable): ?>
            <div class="notice notice-warn" style="margin-top: var(--space-3);"><?= $noEmail ?> invited student<?= $noEmail === 1 ? ' has' : 's have' ?> no email, so will not get the link or reminders by email. They see the test on their dashboard and Group tests page.</div>
        <?php endif; ?>
        <?php if ($editable && !Notify::canLink()): ?>
            <div class="notice notice-warn" style="margin-top: var(--space-3);">Emails with links wait until the site address is saved on Super admin → Sign-in &amp; email.</div>
        <?php endif; ?>
    </div>
</div>

<?php if ($over): ?>
    <div class="panel" id="results">
        <div class="panel-head">Results</div>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>#</th><th>Student</th><th>Score</th><th>Right</th><th>Wrong</th><th>Skipped</th><th>Time</th><th class="actions"></th></tr></thead>
                <tbody>
                <?php foreach ($standings as $r): ?>
                    <tr>
                        <td><?= $r['rank'] !== null ? (int)$r['rank'] : '–' ?></td>
                        <td><span class="cell-main"><?= e((string)$r['name']) ?></span><?php if (Student::showsRoll($r)): ?><div class="cell-sub"><?= e((string)$r['roll_no']) ?></div><?php endif; ?></td>
                        <?php if ($r['sat']): ?>
                            <td><strong><?= e($num($r['score'])) ?></strong> / <?= e($num($r['max_score'])) ?></td>
                            <td><?= (int)$r['correct_count'] ?></td>
                            <td><?= (int)$r['wrong_count'] + (int)$r['partial_count'] ?></td>
                            <td><?= max(0, (int)$r['total_questions'] - (int)$r['attempted_count']) ?></td>
                            <td><?= $r['taken'] !== null ? (int)floor($r['taken'] / 60) . 'm ' . ((int)$r['taken'] % 60) . 's' : '–' ?></td>
                            <td class="actions"><a class="btn btn-sm" href="<?= e(url('admin/attempt_view.php?id=' . (int)$r['attempt_id'])) ?>">Answers</a></td>
                        <?php else: ?>
                            <td colspan="6" class="hint">Did not sit</td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<?php if ($editable): ?>
    <div class="panel" id="details">
        <div class="panel-head">Name and time</div>
        <div class="panel-body">
            <form method="post"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="details"><input type="hidden" name="back" value="#details">
                <div class="field-row">
                    <div class="form-group grow-2"><label class="form-label" for="d-title">Name</label>
                        <input class="form-control" id="d-title" name="title" required maxlength="120" value="<?= e((string)$g['title']) ?>"></div>
                    <div class="form-group"><label class="form-label" for="d-starts">Starts at</label>
                        <input class="form-control" type="datetime-local" id="d-starts" name="starts" required value="<?= e(date('Y-m-d\TH:i', strtotime((string)$g['starts_at']))) ?>"></div>
                    <div class="form-group"><label class="form-label" for="d-min">Minutes</label>
                        <input class="form-control" type="number" id="d-min" name="minutes" min="5" max="240" required value="<?= (int)$g['duration_min'] ?>"></div>
                </div>
                <button type="submit" class="btn">Save</button>
            </form>
        </div>
    </div>

    <div class="panel" id="invite">
        <div class="panel-head">Invite students <span class="hint" style="font-weight: normal;"><?= count($invited) ?> invited</span></div>
        <div class="panel-body">
            <form method="get" class="field-row" style="align-items: flex-end;">
                <input type="hidden" name="id" value="<?= $id ?>">
                <div class="form-group"><label class="form-label" for="i-batch">Batch</label>
                    <select class="form-control" id="i-batch" name="batch"><option value="0">Every batch</option>
                        <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= $batchPick === (int)$b['id'] ? 'selected' : '' ?>><?= e($b['name']) ?></option><?php endforeach; ?>
                    </select></div>
                <div class="form-group grow-2"><label class="form-label" for="i-q">Name or roll number</label>
                    <input class="form-control" id="i-q" name="q" value="<?= e($q) ?>"></div>
                <div class="form-group"><button type="submit" class="btn">Show</button></div>
            </form>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="invite"><input type="hidden" name="back" value="#invite">
                <?php if (!$pool): ?>
                    <p class="hint">No institute student matches. Only institute students can be invited (Students list).</p>
                <?php else: ?>
                    <p class="hint"><label><input type="checkbox" id="i-all"> Tick every student shown (<?= count($pool) ?>)</label></p>
                    <div class="gt-pool">
                        <?php foreach ($pool as $s): ?>
                            <input type="hidden" name="shown[]" value="<?= (int)$s['id'] ?>">
                            <label><input type="checkbox" name="students[]" value="<?= (int)$s['id'] ?>" <?= in_array((int)$s['id'], $invited, true) ? 'checked' : '' ?>>
                                <span><?= e($s['name']) ?> <span class="hint"><?= e((string)$s['roll_no']) ?></span></span>
                                <span class="hint"><?= e((string)($s['batch_name'] ?? '')) ?><?= trim((string)$s['email']) === '' ? ' · no email' : '' ?></span></label>
                        <?php endforeach; ?>
                    </div>
                    <p style="margin-top: var(--space-3);"><button type="submit" class="btn btn-primary">Save who is invited</button>
                        <span class="hint">Students not shown by the filter keep their invitation.</span></p>
                <?php endif; ?>
            </form>
        </div>
    </div>
<?php elseif (!$over && $members): ?>
    <div class="panel">
        <div class="panel-head">Students</div>
        <div class="table-wrap"><table class="table"><thead><tr><th>Student</th><th>How</th><th>Paper</th></tr></thead><tbody>
            <?php foreach ($members as $m): ?>
                <tr><td><?= e((string)$m['name']) ?></td><td class="hint"><?= e(['owner' => 'Made it', 'invited' => 'Invited', 'joined' => 'Joined by link'][$m['role']]) ?></td>
                    <td><?= $m['attempt_id'] ? ($m['attempt_status'] === 'in_progress' ? 'Sitting it' : 'Handed in') : '–' ?></td></tr>
            <?php endforeach; ?>
        </tbody></table></div>
    </div>
<?php endif; ?>

<div class="panel" id="questions">
    <div class="panel-head">Questions <span class="hint" style="font-weight: normal;">with answers; students see them only from the start, each in their own order</span></div>
    <div class="panel-body">
        <?php foreach ($paper as $i => $qn):
            $inFigure = (int)$qn['options_in_figure'] === 1;
            $correct = parse_options($qn['correct_options'] ?? null);
            $count = $qn['question_type'] === 'numerical' ? 0 : ($inFigure ? MIN_OPTIONS : max(MIN_OPTIONS, count(question_options($qn)))); ?>
            <div class="gt-q">
                <div class="gt-q-head">
                    <div><strong>Q<?= $i + 1 ?>.</strong> <span class="hint"><?= e((string)$qn['chapter_name']) ?> · <?= e(ucfirst((string)$qn['difficulty'])) ?> · <?= e(QUESTION_TYPES[$qn['question_type']] ?? $qn['question_type']) ?> · #<?= (int)$qn['id'] ?></span></div>
                    <?php if ($editable && $qn['question_type'] !== 'passage'): ?>
                        <form method="post" class="inline-form"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="swap">
                            <input type="hidden" name="question" value="<?= (int)$qn['id'] ?>"><input type="hidden" name="back" value="#questions">
                            <button type="submit" class="btn btn-sm" title="Another question of the same chapter, kind and level">Swap</button></form>
                    <?php endif; ?>
                </div>
                <div class="tex"><?= rich($qn['question'], true) ?></div>
                <?php if (!empty($qn['image'])): ?><img src="<?= e(image_url($qn['image'])) ?>" alt="Figure"><?php endif; ?>
                <?php if ($qn['question_type'] === 'numerical'): ?>
                    <p><span class="tag tag-ok">Answer: <?= e((string)$qn['numerical_answer']) ?></span></p>
                <?php else: ?>
                    <ol class="review-options" style="list-style: none; padding: 0;">
                        <?php for ($n = 1; $n <= $count; $n++):
                            $text = trim((string)($qn["option$n"] ?? ''));
                            $img = $inFigure ? null : ($qn["option{$n}_image"] ?? null); ?>
                            <li class="review-option<?= in_array($n, $correct, true) ? ' is-correct' : '' ?>">
                                <span class="opt-letter"><?= e(strtoupper(option_letter($n))) ?></span>
                                <span class="opt-body">
                                    <?php if ($text !== '' && !$inFigure): ?><span class="tex"><?= rich($text, true) ?></span><?php endif; ?>
                                    <?php if ($img): ?><img class="opt-img" src="<?= e(image_url($img)) ?>" alt="Option <?= e(strtoupper(option_letter($n))) ?>"><?php endif; ?>
                                </span>
                                <span class="opt-tags"><?php if (in_array($n, $correct, true)): ?><span class="tag tag-ok">Correct answer</span><?php endif; ?></span>
                            </li>
                        <?php endfor; ?>
                    </ol>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
<script>
    document.querySelectorAll('.tex').forEach(function (el) {
        try { renderMathInElement(el, { delimiters: [{ left: '$', right: '$', display: false }], throwOnError: false }); } catch (e) { }
    });
    (function () {
        var all = document.getElementById('i-all');
        if (all) all.addEventListener('change', function () {
            document.querySelectorAll('.gt-pool input[type="checkbox"]').forEach(function (c) { c.checked = all.checked; });
        });
    })();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
