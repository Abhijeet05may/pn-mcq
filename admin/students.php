<?php

/**
 * Institute students: the accounts staff made or assigned (Student::type()
 * 'student'). People who made their own account are on admin/users.php.
 * Search, filter by batch, and the way in to adding, editing and importing.
 *
 * Admin only, like everything else that carries a phone number. The
 * password is shown here once, after it was set in the Add / Edit window
 * (1.92.0: includes/student_account_form.php; admin/student_edit.php saves it
 * and sends the person back here).
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/popup.php';
require_once __DIR__ . '/../includes/student_account_form.php';

Auth::require(AREA_ADMIN);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $id = (int)($_POST['id'] ?? 0);
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'toggle' && $id > 0) {
        Db::run('UPDATE students SET is_active = 1 - is_active WHERE id = ?', [$id]);
        flash('Account updated.');
    }
    if ($action === 'delete' && $id > 0) {
        // Results stay, under the name copied onto each attempt; they
        // simply stop belonging to an account.
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
        flash('Account deleted. Its test results are kept.');
    }
    $back = $_POST['back'] ?? '';
    redirect('admin/students.php' . (is_string($back) && str_starts_with($back, '?') ? $back : ''));
}

$qSearch = trim($_GET['q'] ?? '');
$qBatch  = (string)($_GET['batch'] ?? '');
$qState  = (string)($_GET['state'] ?? '');

$sortColumn = safe_sort($_GET['sort'] ?? 'roll_no', ['roll_no', 'name', 'last_login_at', 'created_at', 'tests'], 'roll_no');
$sortDir    = safe_dir($_GET['dir'] ?? 'asc');

$page   = max(1, (int)($_GET['page'] ?? 1));
$limit  = 50;
$offset = ($page - 1) * $limit;

// An admin kept to some branches sees only theirs (lib/Branch.php); others may filter by branch.
$where  = [Student::typeSql(Student::TYPE_STUDENT) . Branch::andIn('s')];
$qBranch = Branch::on() ? (int)($_GET['branch'] ?? 0) : 0;
if ($qBranch > 0 && isset(Branch::options(null, false)[$qBranch])) {
    $where[] = 's.branch_id = ' . $qBranch;
}
$params = [];
if ($qSearch !== '') {
    $where[] = '(s.roll_no LIKE ? OR s.name LIKE ? OR s.phone LIKE ? OR s.email LIKE ?)';
    $like = '%' . $qSearch . '%';
    array_push($params, $like, $like, $like, $like);
}
// Any of a student's batches counts (migration 042).
if ($qBatch === 'none') {
    $where[] = Batch::inNoneSql('s');
} elseif ((int)$qBatch > 0) {
    $where[]  = Batch::memberSql('s');
    $params[] = (int)$qBatch;
}
if ($qState === 'active') {
    $where[] = 's.is_active = 1';
} elseif ($qState === 'off') {
    $where[] = 's.is_active = 0';
}
$whereClause = implode(' AND ', $where);

$total      = (int)Db::value("SELECT COUNT(*) FROM students s WHERE $whereClause", $params);
$totalPages = max(1, (int)ceil($total / $limit));

$orderBy = $sortColumn === 'tests' ? 'tests' : 's.' . $sortColumn;
$students = Db::all(
    "SELECT s.id, s.roll_no, s.name, s.phone, s.email, s.is_active, s.last_login_at, s.created_at,
            s.signup_source, s.account_type, b.name AS batch_name, " . (Branch::ready() ? 's.branch_id,' : '') . "
            " . (Batch::ready() ? '(SELECT COUNT(*) FROM student_batches sb WHERE sb.student_id = s.id AND sb.left_at IS NULL AND sb.batch_id <> COALESCE(s.batch_id, 0))' : '0') . " AS other_batches,
            (SELECT COUNT(*) FROM quiz_attempts a WHERE a.student_id = s.id) AS tests
       FROM students s
       LEFT JOIN batches b ON b.id = s.batch_id
      WHERE $whereClause
   ORDER BY $orderBy $sortDir, s.id
      LIMIT ? OFFSET ?",
    array_merge($params, [$limit, $offset])
);

$batches   = Student::batchOptions();
$loginMode = Student::loginMode();

function student_sort_link(string $col, string $label, string $current, string $dir): string
{
    $qs = $_GET;
    $qs['sort'] = $col;
    $qs['dir']  = ($current === $col && $dir === 'ASC') ? 'desc' : 'asc';
    unset($qs['page']);
    $arrow = $current === $col ? ($dir === 'ASC' ? ' ↑' : ' ↓') : '';
    return '<a class="sort-link" href="?' . e(http_build_query($qs)) . '">' . e($label) . $arrow . '</a>';
}

// Where a toggle or delete returns to, so the filters survive it.
$back = ($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : '';

// A window that came back (a refusal from admin/student_edit.php), and a password just set.
$stuBack = $_SESSION['_student_form'] ?? null;
unset($_SESSION['_student_form']);
$stuPass = $_SESSION['_student_pass'] ?? null;
unset($_SESSION['_student_pass']);
$stuPassRow = $stuPass ? Student::find((int)$stuPass['id']) : null;
$stuEdit = $stuBack && (int)$stuBack['id'] > 0 ? Student::find((int)$stuBack['id']) : null;

$pageTitle = 'Students';
$area      = AREA_ADMIN;
$navKey    = 'students';
require __DIR__ . '/../includes/header.php';
?>
<?php require __DIR__ . '/../includes/student_view_dialog.php'; ?>
<?= pp_assets() ?>

<?php if ($stuPass && $stuPassRow): ?>
    <div class="notice notice-info">
        Password for <strong><?= e((string)$stuPassRow['name']) ?></strong> (<?= e((string)$stuPassRow['roll_no']) ?>):
        <code style="font-size: 1.15em; user-select: all;"><?= e((string)$stuPass['password']) ?></code>
        — give it to the student now. It will not be shown again.
    </div>
<?php endif; ?>

<?php if ($loginMode === Student::LOGIN_OFF): ?>
    <div class="notice notice-warn">
        Student sign-in is switched off, so these accounts cannot be used yet.
        <?php if (Auth::isSuper()): ?>
            Turn it on under <a href="<?= e(url('admin/settings.php')) ?>">Settings</a>.
        <?php else: ?>
            The super admin can turn it on.
        <?php endif; ?>
    </div>
<?php endif; ?>

<div class="panel">
    <div class="panel-body">
        <div class="row" style="margin-bottom: var(--space-4); gap: var(--space-2); display: flex; flex-wrap: wrap;">
            <a class="btn btn-primary" href="<?= e(url('admin/student_edit.php')) ?>" data-pp="pp-stu-add">Add a student</a>
            <a class="btn" href="<?= e(url('admin/student_import.php')) ?>">Import from CSV</a>
            <?php if (StaffAccess::allows('people.batches')): ?><a class="btn" href="<?= e(url('admin/batches.php')) ?>">Batches</a><?php endif; ?>
            <a class="btn" href="<?= e(url('admin/users.php')) ?>">Users with their own account</a>
        </div>
        <form method="get" action="students.php" class="filter-bar">
            <div class="form-group">
                <label class="form-label" for="f-q">Search</label>
                <input type="text" name="q" id="f-q" class="form-control" value="<?= e($qSearch) ?>" placeholder="Roll no., name, phone or email">
            </div>
            <div class="form-group">
                <label class="form-label" for="f-batch">Batch</label>
                <select name="batch" id="f-batch" class="form-control">
                    <option value="">Any</option>
                    <option value="none" <?= $qBatch === 'none' ? 'selected' : '' ?>>No batch</option>
                    <?php foreach ($batches as $bid => $bname): ?>
                        <option value="<?= (int)$bid ?>" <?= (int)$qBatch === $bid ? 'selected' : '' ?>><?= e($bname) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php if (Branch::on() && count(Branch::options(null, false)) > 1): ?>
                <div class="form-group">
                    <label class="form-label" for="f-branch">Branch</label>
                    <select name="branch" id="f-branch" class="form-control">
                        <option value="">Any</option>
                        <?php foreach (Branch::options(null, false) as $brId => $brName): ?>
                            <option value="<?= (int)$brId ?>" <?= $qBranch === $brId ? 'selected' : '' ?>><?= e($brName) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>
            <div class="form-group">
                <label class="form-label" for="f-state">Account</label>
                <select name="state" id="f-state" class="form-control">
                    <option value="">Any</option>
                    <option value="active" <?= $qState === 'active' ? 'selected' : '' ?>>Active</option>
                    <option value="off" <?= $qState === 'off' ? 'selected' : '' ?>>Switched off</option>
                </select>
            </div>
            <div class="filter-actions">
                <button type="submit" class="btn btn-primary">Filter</button>
                <a href="students.php" class="btn">Clear</a>
            </div>
        </form>
    </div>
</div>

<div class="panel">
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th><?= student_sort_link('roll_no', 'Roll no.', $sortColumn, $sortDir) ?></th>
                    <th><?= student_sort_link('name', 'Student', $sortColumn, $sortDir) ?></th>
                    <th>Batch</th>
                    <th class="num"><?= student_sort_link('tests', 'Tests', $sortColumn, $sortDir) ?></th>
                    <th><?= student_sort_link('last_login_at', 'Last sign-in', $sortColumn, $sortDir) ?></th>
                    <th>Status</th>
                    <th class="actions">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($students === []): ?>
                    <tr>
                        <td colspan="7">
                            <div class="empty-state">
                                <strong>No students found</strong>
                                <?= $total === 0 && $qSearch === '' && $qBatch === '' && $qState === ''
                                    ? 'Add one, or import a class list from a CSV file.'
                                    : 'Nothing matches these filters.' ?>
                            </div>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($students as $s): ?>
                        <tr>
                            <td class="num-strong"><?= e($s['roll_no']) ?></td>
                            <td>
                                <div class="cell-main"><?= e($s['name']) ?></div>
                                <div class="cell-sub"><?= e($s['phone'] ?: '—') ?> · <?= e($s['email'] ?: '—') ?></div>
                            </td>
                            <td><?= e($s['batch_name'] ?: '—') ?><?php if ((int)$s['other_batches'] > 0): ?> <span class="cell-sub">+<?= (int)$s['other_batches'] ?> more</span><?php endif; ?><?php if (Branch::on() && !empty($s['branch_id'])): ?><span class="cell-sub" style="display: block;"><?= e(Branch::name((int)$s['branch_id'])) ?></span><?php endif; ?></td>
                            <td class="num">
                                <?php if ((int)$s['tests'] > 0): ?>
                                    <a href="<?= e(url('admin/attempts.php?student_id=' . (int)$s['id'])) ?>"><?= (int)$s['tests'] ?></a>
                                <?php else: ?>0<?php endif; ?>
                            </td>
                            <td><?= e($s['last_login_at'] ? fmt_datetime($s['last_login_at']) : 'Never') ?></td>
                            <td>
                                <?php if ($s['is_active']): ?>
                                    <span class="pill pill-ok">Active</span>
                                <?php else: ?>
                                    <span class="pill pill-warn">Switched off</span>
                                <?php endif; ?>
                            </td>
                            <td class="actions">
                                <div class="actions-wrap">
                                    <?= sv_eye_button((int)$s['id'], (string)$s['name']) ?>
                                    <a class="btn btn-sm" href="<?= e(url('admin/student_edit.php?id=' . (int)$s['id'])) ?>" data-stu-edit="<?= (int)$s['id'] ?>">Edit</a>
                                    <form method="post" action="students.php" class="inline-form">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="toggle">
                                        <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                                        <input type="hidden" name="back" value="<?= e($back) ?>">
                                        <button type="submit" class="btn btn-sm"><?= $s['is_active'] ? 'Switch off' : 'Switch on' ?></button>
                                    </form>
                                    <form method="post" action="students.php" class="inline-form"
                                          onsubmit="return confirm('Delete this account? Its test results are kept, but the student can no longer sign in.');">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                                        <input type="hidden" name="back" value="<?= e($back) ?>">
                                        <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ($totalPages > 1): ?>
        <div class="pager">
            <?php
            $prev = null;
            foreach (page_window($page, $totalPages) as $p):
                if ($prev !== null && $p > $prev + 1): ?>
                    <span class="pager-gap">…</span>
                <?php endif;
                $qs = $_GET;
                $qs['page'] = $p; ?>
                <a class="btn btn-sm <?= $p === $page ? 'btn-primary' : '' ?>" href="?<?= e(http_build_query($qs)) ?>"><?= $p ?></a>
            <?php $prev = $p;
            endforeach; ?>
            <span class="pager-count"><?= $total ?> student<?= $total === 1 ? '' : 's' ?></span>
        </div>
    <?php endif; ?>
</div>

<?php // The Add window is drawn here; the Edit window is fetched for the student pressed (admin/student_edit.php?part=1). ?>
<dialog class="pp pp-stu" id="pp-stu-add" aria-labelledby="pp-stu-title"<?= $stuBack && (int)$stuBack['id'] === 0 ? ' open' : '' ?>>
    <?php student_account_window($stuBack && (int)$stuBack['id'] === 0 ? $stuBack['form'] : ['roll_no' => '', 'name' => '', 'phone' => '', 'email' => '', 'batch_ids' => [], 'is_active' => 1],
        null, $stuBack && (int)$stuBack['id'] === 0 ? (string)$stuBack['choice'] : 'generate', $stuBack && (int)$stuBack['id'] === 0 ? $stuBack['errors'] : [], $back); ?>
</dialog>
<dialog class="pp pp-stu" id="pp-stu-edit" aria-labelledby="pp-stu-title"<?= $stuEdit ? ' open' : '' ?>>
    <?php if ($stuEdit) { student_account_window($stuBack['form'] + ['batch_ids' => []], $stuEdit, (string)$stuBack['choice'], $stuBack['errors'], $back); } ?>
</dialog>
<script>
  // Edit opens the student's own form in the window; without script, or if it
  // cannot be fetched, the link opens the full page as before.
  (function () {
    var dlg = document.getElementById('pp-stu-edit');
    if (!dlg || typeof dlg.showModal !== 'function') return;
    var back = <?= json_encode($back) ?>;
    document.addEventListener('click', function (e) {
      var a = e.target.closest('[data-stu-edit]');
      if (!a || e.ctrlKey || e.metaKey || e.shiftKey) return;
      e.preventDefault();
      var src = <?= json_encode(url('admin/student_edit.php')) ?> + '?part=1&id=' + encodeURIComponent(a.getAttribute('data-stu-edit')) + '&back=' + encodeURIComponent(back);
      fetch(src, { credentials: 'same-origin', headers: { 'Accept': 'text/html' } })
        .then(function (r) { return r.ok ? r.text() : ''; })
        .catch(function () { return ''; })
        .then(function (html) {
          if (html.indexOf('class="sa-form"') === -1) { location.href = a.href; return; }
          dlg.innerHTML = html;
          if (dlg.open) dlg.close();
          dlg.showModal();
          var first = dlg.querySelector('input[name=roll_no]');
          if (first) first.focus();
        });
    });
  })();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
