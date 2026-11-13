<?php
/**
 * Group tests (lib/GroupTest.php): the ones staff make for institute
 * students, and the ones students make for their friends, with the form
 * that makes a new one. A staff test starts as a draft; it is checked and
 * sent on admin/group_test.php.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

$errors = [];
$old = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $old = $_POST;
    try {
        $g = GroupTest::create($_POST, null, (int)(Auth::user()['id'] ?? 0));
        flash('Group test made as a draft. Check its questions, invite students, then send it.');
        redirect('admin/group_test.php?id=' . (int)$g['id']);
    } catch (RuntimeException $e) {
        $errors[] = error_text($e);
    }
}

$who = in_array($_GET['who'] ?? '', ['staff', 'student'], true) ? $_GET['who'] : 'staff';
$rows = Db::all(
    "SELECT g.*, (SELECT COUNT(*) FROM group_test_members m WHERE m.group_test_id = g.id) AS members,
            (SELECT COUNT(*) FROM group_test_members m WHERE m.group_test_id = g.id AND m.attempt_id IS NOT NULL) AS started,
            s.name AS owner_name, u.display_name AS staff_name
       FROM group_tests g
       LEFT JOIN students s ON s.id = g.owner_student_id
       LEFT JOIN admin_users u ON u.id = g.staff_id
      WHERE g.made_by = ?
      ORDER BY (g.ends_at > NOW()) DESC, CASE WHEN g.ends_at > NOW() THEN g.starts_at END ASC, g.starts_at DESC
      LIMIT 200",
    [$who]
);
$exams = Exams::offered();
$examPick = (string)($old['category'] ?? ($exams[0] ?? ''));
$picked = Attempt::chapterList($old['chapters'] ?? []);
$startsVal = (string)($old['starts'] ?? date('Y-m-d\TH:i', (int)(ceil((time() + 3600) / 1800) * 1800)));
$stateLabel = ['draft' => ['Draft', 'pill-warn'], 'waiting' => ['Sent, upcoming', ''], 'live' => ['Live now', 'pill-ok'],
               'over' => ['Over', ''], 'cancelled' => ['Cancelled', 'pill-danger']];

$pageTitle = 'Group tests';
$area      = AREA_ADMIN;
$navKey    = 'group-tests';
require __DIR__ . '/../includes/header.php';
?>
<style>
    .gt-chlist { max-height: 220px; overflow-y: auto; display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
                 gap: 2px var(--space-3); padding: var(--space-2) var(--space-3); border: 1px solid var(--border); border-radius: var(--radius); }
    .gt-chlist label { display: flex; gap: 8px; align-items: center; font-size: 14px; padding: 3px 0; }
</style>

<?php foreach ($errors as $err): ?><div class="notice notice-error"><?= e($err) ?></div><?php endforeach; ?>

<div class="panel">
    <div class="panel-head">
        Group tests
        <span style="display: inline-flex; gap: var(--space-2);">
            <a class="btn btn-sm <?= $who === 'staff' ? 'btn-primary' : '' ?>" href="?who=staff">Made by the institute</a>
            <a class="btn btn-sm <?= $who === 'student' ? 'btn-primary' : '' ?>" href="?who=student">Made by students</a>
        </span>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Test</th><th>Starts</th><th>Questions</th><th>Students</th><th>Status</th><th class="actions"></th></tr></thead>
            <tbody>
            <?php if (!$rows): ?>
                <tr><td colspan="6"><div class="empty-state"><strong>None yet</strong><?= $who === 'staff' ? 'Make one with the form below.' : 'Tests students make for their friends appear here.' ?></div></td></tr>
            <?php endif; ?>
            <?php foreach ($rows as $g): [$label, $cls] = $stateLabel[GroupTest::state($g)]; ?>
                <tr>
                    <td>
                        <span class="cell-main"><?= e($g['title']) ?></span>
                        <div class="cell-sub"><?= e(Exams::label((string)$g['category'])) ?> · <?= e(GroupTest::chapterLabel($g)) ?>
                            · <?= $g['made_by'] === 'staff' ? 'by ' . e((string)($g['staff_name'] ?? 'staff')) : 'by ' . e((string)($g['owner_name'] ?? 'a student')) ?></div>
                    </td>
                    <td style="white-space: nowrap;"><?= e(GroupTest::when((string)$g['starts_at'])) ?><div class="cell-sub"><?= (int)$g['duration_min'] ?> min</div></td>
                    <td><?= (int)$g['question_count'] ?><?= $g['level'] ? '<div class="cell-sub">' . e(GroupTest::LEVELS[$g['level']] ?? $g['level']) . '</div>' : '' ?></td>
                    <td><?= (int)$g['members'] ?><?= (int)$g['started'] ? '<div class="cell-sub">' . (int)$g['started'] . ' started</div>' : '' ?></td>
                    <td><span class="pill <?= e($cls) ?>"><?= e($label) ?></span></td>
                    <td class="actions"><a class="btn btn-sm" href="<?= e(url('admin/group_test.php?id=' . (int)$g['id'])) ?>">Open</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="panel" id="new">
    <div class="panel-head">Make a group test for your students</div>
    <div class="panel-body">
        <?php if (!$exams): ?>
            <p class="hint">No exam has chapters yet.</p>
        <?php else: ?>
        <form method="post" action="group_tests.php">
            <?= csrf_field() ?>
            <div class="field-row">
                <div class="form-group grow-2">
                    <label class="form-label" for="gt-title">Name</label>
                    <input class="form-control" id="gt-title" name="title" required minlength="3" maxlength="120" value="<?= e((string)($old['title'] ?? '')) ?>" placeholder="Weekly test: Mechanics">
                </div>
                <div class="form-group">
                    <label class="form-label" for="gt-exam">Exam (sets the marking)</label>
                    <select class="form-control" id="gt-exam" name="category">
                        <?php foreach ($exams as $x): ?>
                            <option value="<?= e($x) ?>" <?= $x === $examPick ? 'selected' : '' ?>><?= e(Exams::label($x)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="form-group">
                <span class="form-label">Chapters <span class="hint">(none ticked: every chapter; up to <?= Attempt::MAX_CHAPTERS ?>)</span></span>
                <?php foreach ($exams as $x): ?>
                    <div class="gt-chlist" data-exam="<?= e($x) ?>" <?= $x === $examPick ? '' : 'hidden' ?>>
                        <?php foreach (GroupTest::chapters($x) as $cid => $cname): ?>
                            <label><input type="checkbox" name="chapters[]" value="<?= (int)$cid ?>" <?= in_array((int)$cid, $picked, true) && $x === $examPick ? 'checked' : '' ?> <?= $x === $examPick ? '' : 'disabled' ?>> <?= e($cname) ?></label>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="field-row">
                <div class="form-group">
                    <label class="form-label" for="gt-level">Level</label>
                    <select class="form-control" id="gt-level" name="level">
                        <?php foreach (GroupTest::LEVELS as $k => $label): ?>
                            <option value="<?= e($k) ?>" <?= ($old['level'] ?? 'mixed') === $k ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="gt-count">Questions (5 to 90)</label>
                    <input class="form-control" type="number" id="gt-count" name="count" min="5" max="90" required value="<?= (int)($old['count'] ?? 30) ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="gt-starts">Starts at</label>
                    <input class="form-control" type="datetime-local" id="gt-starts" name="starts" required value="<?= e($startsVal) ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="gt-min">Minutes <span class="hint">(empty: the exam's pace)</span></label>
                    <input class="form-control" type="number" id="gt-min" name="minutes" min="5" max="240" value="<?= e((string)($old['minutes'] ?? '')) ?>">
                </div>
            </div>
            <button type="submit" class="btn btn-primary">Make the draft and pick its questions</button>
            <p class="hint">Nothing is sent yet. On the next page you check the questions, invite students and send it.</p>
        </form>
        <?php endif; ?>
    </div>
</div>
<script>
    (function () {
        var exam = document.getElementById('gt-exam');
        if (!exam) return;
        function sync() {
            document.querySelectorAll('.gt-chlist').forEach(function (l) {
                var on = l.dataset.exam === exam.value;
                l.hidden = !on;
                l.querySelectorAll('input').forEach(function (i) { i.disabled = !on; });
            });
        }
        exam.addEventListener('change', sync);
        sync();
    })();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
