<?php
/**
 * One of the teacher's students (lib/Teacher.php): their finished papers,
 * marks over time and weakest chapters. Name and roll number only, never a
 * mobile or an email (F8). Each paper opens question by question when the
 * teacher has "Attempts in detail".
 *
 * Since 1.41.0 the student's photo shows (the only part of their record a
 * teacher sees), and opening the page is logged for the super admin.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);

$tid = (int)Auth::user()['id'];
$sid = (int)($_GET['id'] ?? 0);
$student = Teacher::student($tid, $sid);
if (!$student) {
    flash('That student is not in your batches.', 'error');
    redirect('teacher/index.php');
}
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    StudentRecord::viewed(Auth::user(), $sid, 'teacher/student.php');
}
// A note on the student (Phase 1.3), the teacher's own.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    StaffAccess::guard('teach.feedback');
    try {
        if (($_POST['action'] ?? '') === 'feedback') {
            Teacher::addFeedback($tid, $sid, (string)($_POST['body'] ?? ''), !empty($_POST['show_student']));
            flash('Note saved.');
        } elseif (($_POST['action'] ?? '') === 'feedback_delete') {
            Teacher::deleteFeedback($tid, (int)($_POST['id'] ?? 0));
            flash('Note deleted.');
        }
    } catch (InvalidArgumentException $e) {
        flash($e->getMessage(), 'error');
    }
    redirect('teacher/student.php?id=' . $sid . '#feedback');
}
$attempts = Teacher::attemptsOf($sid);
// Chapters of the subjects this teacher teaches them (all, when they teach every subject).
$chapters = Teacher::chapters($sid, null, 15, Teacher::subjects($tid));
$canFeedback = StaffAccess::allows('teach.feedback');
$notes = $canFeedback ? Teacher::feedback($tid, $sid) : [];
$canDetail = StaffAccess::allows('teach.attempts');
$recent = array_reverse(array_slice(array_values(array_filter($attempts, static fn($a) => $a['pct'] !== null)), 0, 12));
// Tests on paper of this teacher's own batches only, published or not.
$offline = [];
if (Features::on('offline_tests') && StaffAccess::allows('teach.offline') && OfflineTest::ready()) {
    $mine = Teacher::batchIds($tid);
    $offline = array_values(array_filter(OfflineTest::forStudent($sid, true, 30), static fn($o) => in_array((int)$o['batch_id'], $mine, true)));
}
$modes = ['practice' => 'Practice', 'mock' => 'Mock paper', 'group' => 'Group test', 'daily' => 'Daily revision', 'teacher' => 'Class test'];

$pageTitle = (string)$student['name'];
$area      = AREA_TEACHER;
$navKey    = 'teacher-home';
require __DIR__ . '/../includes/header.php';
?>
<style>
    .ts-sub { display: block; font-size: 12px; color: var(--text-muted); }
    .ts-grid { display: grid; grid-template-columns: minmax(0, 3fr) minmax(0, 2fr); gap: var(--space-4); align-items: start; }
    @media (max-width: 1000px) { .ts-grid { grid-template-columns: 1fr; } }
    .ts-bars { display: flex; align-items: flex-end; gap: 6px; height: 140px; padding: var(--space-3) var(--space-4) 0; border-bottom: 1px solid var(--border); }
    .ts-bar { flex: 1; min-width: 10px; max-width: 36px; background: var(--accent); border-radius: 4px 4px 0 0; position: relative; }
    .ts-bar span { position: absolute; top: -18px; left: 50%; transform: translateX(-50%); font-size: 11px; color: var(--text-muted); white-space: nowrap; }
    .ts-axis { display: flex; gap: 6px; padding: 4px var(--space-4) var(--space-3); font-size: 11px; color: var(--text-muted); }
    .ts-axis span { flex: 1; min-width: 10px; max-width: 36px; text-align: center; overflow: hidden; }
    .ts-meter { height: 6px; border-radius: 3px; background: var(--border); overflow: hidden; margin-top: 4px; }
    .ts-meter i { display: block; height: 100%; background: var(--accent); }
</style>

<p>
    <?php if (StudentRecord::hasPhoto($sid)): ?><img src="<?= e(url('teacher/student_photo.php?id=' . $sid)) ?>" alt="Photo of <?= e((string)$student['name']) ?>" style="width: 56px; height: 70px; object-fit: cover; border-radius: var(--radius); vertical-align: middle; margin-right: var(--space-2); border: 1px solid var(--border);"><?php endif; ?>
    <a class="btn btn-sm" href="<?= e(url('teacher/index.php')) ?>">← My batches</a>
    <span class="cell-sub" style="margin-left: var(--space-2);">Roll <?= e((string)$student['roll_no']) ?> · <?= e(implode(', ', $student['batches'])) ?><?= $student['is_active'] ? '' : ' · account switched off' ?></span>
</p>
<?php $badgeTitles = Badges::titles($sid); if ($badgeTitles): ?>
    <p class="cell-sub">Badges: <?php foreach ($badgeTitles as $bt): ?><span class="pill"><?= e($bt) ?></span> <?php endforeach; ?></p>
<?php endif; ?>

<div class="ts-grid">
    <div>
        <?php if ($recent): ?>
            <div class="panel">
                <div class="panel-head">Marks, last <?= count($recent) ?> papers <span class="cell-sub">percent of the paper's marks</span></div>
                <div class="ts-bars" role="img" aria-label="<?= e(implode(', ', array_map(static fn($a) => date('j M', (int)strtotime((string)$a['started_at'])) . ': ' . $a['pct'] . '%', $recent))) ?>">
                    <?php foreach ($recent as $a): $h = max(2, min(100, (float)$a['pct'])); ?>
                        <div class="ts-bar" style="height: <?= $h ?>%;" title="<?= e($a['title'] . ' · ' . $a['pct'] . '%') ?>"><span><?= e((string)round((float)$a['pct'])) ?></span></div>
                    <?php endforeach; ?>
                </div>
                <div class="ts-axis" aria-hidden="true">
                    <?php foreach ($recent as $a): ?><span><?= e(date('j/n', (int)strtotime((string)$a['started_at']))) ?></span><?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

        <div class="panel">
            <div class="panel-head">Finished papers</div>
            <?php if (!$attempts): ?>
                <div class="panel-body"><span class="cell-sub">No finished paper yet.</span></div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Paper</th><th>Date</th><th class="num">Score</th><th class="num">Correct / wrong</th></tr></thead>
                        <tbody>
                        <?php foreach ($attempts as $a): ?>
                            <tr>
                                <td>
                                    <?php if ($canDetail): ?><a href="<?= e(url('teacher/attempt.php?id=' . (int)$a['id'])) ?>"><?= e((string)$a['title']) ?></a><?php else: ?><?= e((string)$a['title']) ?><?php endif; ?>
                                    <span class="ts-sub"><?= e($modes[$a['mode']] ?? ucfirst((string)$a['mode'])) ?><?= $a['status'] === 'expired' ? ' · time ran out' : '' ?></span>
                                </td>
                                <td><?= e(date('j M Y', (int)strtotime((string)$a['started_at']))) ?></td>
                                <td class="num"><?= e((string)(float)$a['score']) ?> / <?= e((string)(float)$a['max_score']) ?><?= $a['pct'] !== null ? '<span class="ts-sub">' . e((string)$a['pct']) . '%</span>' : '' ?></td>
                                <td class="num"><span class="tally-correct"><?= (int)$a['correct_count'] ?></span> / <span class="tally-wrong"><?= (int)$a['wrong_count'] ?></span><span class="ts-sub"><?= (int)$a['attempted_count'] ?> of <?= (int)$a['total_questions'] ?> tried</span></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <?php if ($offline): ?>
            <div class="panel">
                <div class="panel-head">Tests on paper <span class="cell-sub">your batches' offline tests</span></div>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Test</th><th>Held on</th><th class="num">Marks</th><th class="num">Rank</th></tr></thead>
                        <tbody>
                        <?php foreach ($offline as $o): ?>
                            <tr>
                                <td>
                                    <a href="<?= e(url('teacher/offline_test.php?id=' . (int)$o['id'])) ?>"><?= e((string)$o['title']) ?></a>
                                    <span class="ts-sub"><?= e(implode(' · ', array_filter([(string)($o['subject_name'] ?? ''), $o['results_at'] === null ? 'not published' : '', (string)($o['remark'] ?? '')]))) ?></span>
                                </td>
                                <td><?= e(date('j M Y', (int)strtotime((string)$o['held_on']))) ?></td>
                                <td class="num"><?= $o['absent'] ? 'Absent' : e(OfflineTest::num((float)$o['marks'])) . ' / ' . e(OfflineTest::num((float)$o['max_marks'])) ?></td>
                                <td class="num"><?= $o['rank_no'] !== null ? (int)$o['rank_no'] . ' of ' . (int)$o['sat'] : '—' ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <div class="panel">
        <div class="panel-head">Weakest chapters <span class="cell-sub">last <?= Teacher::DAYS ?> days</span></div>
        <div class="panel-body">
            <?php if (!$chapters): ?>
                <span class="cell-sub">Not enough answers yet (a chapter needs three).</span>
            <?php else: ?>
                <?php foreach ($chapters as $c): ?>
                    <div style="margin-bottom: var(--space-3);">
                        <div style="display: flex; justify-content: space-between; gap: 8px;"><span><?= e((string)$c['name']) ?></span><b><?= e((string)$c['pct']) ?>%</b></div>
                        <div class="ts-meter" aria-hidden="true"><i style="width: <?= max(0, min(100, (float)$c['pct'])) ?>%;"></i></div>
                        <span class="ts-sub"><?= (int)$c['correct'] ?> right of <?= (int)$c['attempted'] ?> tried</span>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php if ($canFeedback): ?>
    <div class="panel" id="feedback">
        <div class="panel-head">Your notes on <?= e((string)$student['name']) ?> <span class="cell-sub">the admin sees them; the student only when you tick the box</span></div>
        <div class="panel-body">
            <form method="post" action="student.php?id=<?= $sid ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="feedback">
                <div class="form-group"><label class="visually-hidden" for="fb-body">Note</label><textarea id="fb-body" name="body" class="form-control" rows="3" maxlength="2000" placeholder="Strong in vectors; loses marks on units. Practise dimensional analysis."></textarea></div>
                <label class="check-inline"><input type="checkbox" name="show_student" value="1"> <span>Show this to the student (as from their teacher)</span></label>
                <p style="margin: var(--space-2) 0 0;"><button type="submit" class="btn btn-primary btn-sm">Save note</button></p>
            </form>
            <?php foreach ($notes as $n): ?>
                <div style="border-top: 1px solid var(--border); margin-top: var(--space-3); padding-top: var(--space-3);">
                    <div style="white-space: pre-wrap;"><?= e((string)$n['body']) ?></div>
                    <span class="ts-sub"><?= e(fmt_datetime((string)$n['created_at'])) ?> · <?= $n['show_student'] ? 'shown to the student' : 'staff only' ?></span>
                    <form method="post" action="student.php?id=<?= $sid ?>" class="inline-form" onsubmit="return confirm('Delete this note?');">
                        <?= csrf_field() ?><input type="hidden" name="action" value="feedback_delete"><input type="hidden" name="id" value="<?= (int)$n['id'] ?>">
                        <button type="submit" class="btn btn-sm">Delete</button>
                    </form>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
