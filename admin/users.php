<?php

/**
 * Users: people who made their own account (sign-up or Google), so
 * Student::type() 'user'. They live on the free limits or a paid plan.
 * Institute students, whom staff made or assigned, are on admin/students.php.
 *
 * "Make institute student" turns a user into a student (account_type), who
 * then moves to the Students list and needs no plan. Their own sign-in
 * number stays the system's; the student side never shows it to a user.
 *
 * Admin only: names, emails and phone numbers. Edit opens the account in a
 * window over the list (1.92.1, includes/student_account_form.php).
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
    // Only a user is acted on here, read again from the database.
    $user = $id > 0 ? Db::one('SELECT * FROM students s WHERE s.id = ? AND ' . Student::typeSql(Student::TYPE_USER), [$id]) : null;

    if ($user && $action === 'make_student') {
        Db::update('students', ['account_type' => Student::TYPE_STUDENT], 'id = ?', [$id]);
        Access::forget();
        flash($user['name'] . ' is now an institute student and has moved to the Students list. Give them a roll number and batch on their Edit page.');
    } elseif ($user && $action === 'toggle') {
        Db::run('UPDATE students SET is_active = 1 - is_active WHERE id = ?', [$id]);
        flash('Account updated.');
    } elseif ($user && $action === 'delete') {
        // Results stay, under the name copied onto each attempt.
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
        flash('Account deleted. Its test results are kept.');
    }
    $back = $_POST['back'] ?? '';
    redirect('admin/users.php' . (is_string($back) && str_starts_with($back, '?') ? $back : ''));
}

$qSearch = trim((string)($_GET['q'] ?? ''));
$qPlan   = (string)($_GET['plan'] ?? '');
// Users whose plan running now is for this course (Plans::covers(), in SQL).
$qCourse = Course::exists((string)($_GET['course'] ?? '')) ? (string)$_GET['course'] : '';
$qJoined = (string)($_GET['joined'] ?? '');
$qState  = (string)($_GET['state'] ?? '');

$sortColumn = safe_sort($_GET['sort'] ?? 'created_at', ['name', 'last_login_at', 'created_at', 'tests'], 'created_at');
$sortDir    = safe_dir($_GET['dir'] ?? 'desc');

$page   = max(1, (int)($_GET['page'] ?? 1));
$limit  = 50;
$offset = ($page - 1) * $limit;

// The plan running now, if any, for each row (the same rule as Plans::active()).
$planNow = "(SELECT pp.id FROM plan_purchases pp WHERE pp.student_id = s.id AND pp.starts_at <= NOW() AND pp.ends_at > NOW()
              ORDER BY pp.ends_at DESC, pp.id DESC LIMIT 1)";

$where  = [Student::typeSql(Student::TYPE_USER)];
$params = [];
if ($qSearch !== '') {
    $where[] = '(s.name LIKE ? OR s.phone LIKE ? OR s.email LIKE ?)';
    $like = '%' . $qSearch . '%';
    array_push($params, $like, $like, $like);
}
if ($qPlan === 'paid') {
    $where[] = "$planNow IS NOT NULL";
} elseif ($qPlan === 'free') {
    $where[] = "$planNow IS NULL";
}
if ($qCourse !== '') {
    $where[] = "$planNow IS NOT NULL AND (NOT EXISTS (SELECT 1 FROM plan_courses pc JOIN plan_purchases pq ON pq.plan_id = pc.plan_id WHERE pq.id = $planNow)
                 OR EXISTS (SELECT 1 FROM plan_courses pc JOIN plan_purchases pq ON pq.plan_id = pc.plan_id JOIN courses c ON c.id = pc.course_id
                             WHERE pq.id = $planNow AND c.name = ?))";
    $params[] = $qCourse;
}
if (in_array($qJoined, ['self', 'google', 'staff'], true)) {
    $where[]  = 's.signup_source = ?';
    $params[] = $qJoined;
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
$users = Db::all(
    "SELECT s.id, s.name, s.phone, s.email, s.is_active, s.last_login_at, s.created_at, s.signup_source,
            (SELECT COUNT(*) FROM quiz_attempts a WHERE a.student_id = s.id AND a.mode <> 'daily') AS tests,
            (SELECT COUNT(*) FROM quiz_attempts a WHERE a.student_id = s.id AND a.started_at >= CURDATE() AND " . Access::accountTestSql('a') . ") AS today,
            (SELECT p.name FROM plan_purchases pp JOIN plans p ON p.id = pp.plan_id WHERE pp.id = $planNow) AS plan_name,
            (SELECT pp.plan_id FROM plan_purchases pp WHERE pp.id = $planNow) AS plan_id,
            (SELECT pp.ends_at FROM plan_purchases pp WHERE pp.id = $planNow) AS plan_ends
       FROM students s
      WHERE $whereClause
   ORDER BY $orderBy $sortDir, s.id
      LIMIT ? OFFSET ?",
    array_merge($params, [$limit, $offset])
);

// At a glance, whatever the filters.
$userSql = Student::typeSql(Student::TYPE_USER);
$all     = (int)Db::value("SELECT COUNT(*) FROM students s WHERE $userSql");
$paid    = (int)Db::value("SELECT COUNT(*) FROM students s WHERE $userSql AND $planNow IS NOT NULL");
$newWeek = (int)Db::value("SELECT COUNT(*) FROM students s WHERE $userSql AND s.created_at >= NOW() - INTERVAL 7 DAY");

function user_sort_link(string $col, string $label, string $current, string $dir): string
{
    $qs = $_GET;
    $qs['sort'] = $col;
    $qs['dir']  = ($current === $col && $dir === 'ASC') ? 'desc' : 'asc';
    unset($qs['page']);
    $arrow = $current === $col ? ($dir === 'ASC' ? ' ↑' : ' ↓') : '';
    return '<a class="sort-link" href="?' . e(http_build_query($qs)) . '">' . e($label) . $arrow . '</a>';
}

$back = ($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : '';
$joinedLabel = ['self' => 'Signed up', 'google' => 'Google', 'staff' => 'Made by staff'];

$pageTitle = 'Users';
$area      = AREA_ADMIN;
$navKey    = 'users';
require __DIR__ . '/../includes/header.php';
?>
<?php require __DIR__ . '/../includes/student_view_dialog.php'; ?>
<?php student_window_top(); ?>

<div class="stat-row" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: var(--space-3); margin-bottom: var(--space-4);">
    <div class="panel" style="margin: 0;"><div class="panel-body"><div class="hint">Users</div><div style="font-size: 26px; font-weight: 700;"><?= $all ?></div></div></div>
    <div class="panel" style="margin: 0;"><div class="panel-body"><div class="hint">On a paid plan now</div><div style="font-size: 26px; font-weight: 700;"><?= $paid ?></div></div></div>
    <div class="panel" style="margin: 0;"><div class="panel-body"><div class="hint">Joined in the last 7 days</div><div style="font-size: 26px; font-weight: 700;"><?= $newWeek ?></div></div></div>
</div>

<div class="panel">
    <div class="panel-body">
        <div class="row" style="margin-bottom: var(--space-4); gap: var(--space-2); display: flex; flex-wrap: wrap;">
            <a class="btn" href="<?= e(url('admin/students.php')) ?>">Institute students</a>
            <a class="btn" href="<?= e(url('admin/plans.php')) ?>">Plans</a>
        </div>
        <form method="get" action="users.php" class="filter-bar">
            <div class="form-group">
                <label class="form-label" for="f-q">Search</label>
                <input type="text" name="q" id="f-q" class="form-control" value="<?= e($qSearch) ?>" placeholder="Name, phone or email">
            </div>
            <div class="form-group">
                <label class="form-label" for="f-plan">Plan</label>
                <select name="plan" id="f-plan" class="form-control">
                    <option value="">Any</option>
                    <option value="paid" <?= $qPlan === 'paid' ? 'selected' : '' ?>>On a paid plan</option>
                    <option value="free" <?= $qPlan === 'free' ? 'selected' : '' ?>>Free</option>
                </select>
            </div>
            <?php if (count(Course::all()) > 1): ?>
            <div class="form-group">
                <label class="form-label" for="f-course">Plan is for</label>
                <select name="course" id="f-course" class="form-control">
                    <option value="">Any course</option>
                    <?php foreach (Course::all() as $co): ?>
                        <option value="<?= e($co['name']) ?>" <?= $qCourse === $co['name'] ? 'selected' : '' ?>><?= e(Course::pickerLabel($co)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <div class="form-group">
                <label class="form-label" for="f-joined">Joined by</label>
                <select name="joined" id="f-joined" class="form-control">
                    <option value="">Any</option>
                    <?php foreach ($joinedLabel as $k => $l): ?>
                        <option value="<?= e($k) ?>" <?= $qJoined === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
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
                <a href="users.php" class="btn">Clear</a>
            </div>
        </form>
    </div>
</div>

<div class="panel">
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th><?= user_sort_link('name', 'User', $sortColumn, $sortDir) ?></th>
                    <th><?= user_sort_link('created_at', 'Joined', $sortColumn, $sortDir) ?></th>
                    <th>Plan</th>
                    <th class="num"><?= user_sort_link('tests', 'Tests', $sortColumn, $sortDir) ?></th>
                    <th><?= user_sort_link('last_login_at', 'Last sign-in', $sortColumn, $sortDir) ?></th>
                    <th>Status</th>
                    <th class="actions">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($users === []): ?>
                    <tr>
                        <td colspan="7">
                            <div class="empty-state">
                                <strong>No users found</strong>
                                <?= $all === 0 ? 'People who create their own account, or sign in with Google, appear here.' : 'Nothing matches these filters.' ?>
                            </div>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($users as $u): ?>
                        <tr>
                            <td>
                                <div class="cell-main"><?= e($u['name']) ?></div>
                                <div class="cell-sub"><?= e($u['email'] ?: '—') ?> · <?= e($u['phone'] ?: '—') ?></div>
                            </td>
                            <td>
                                <?= e(date('j M Y', strtotime((string)$u['created_at']))) ?>
                                <div class="cell-sub"><?= e($joinedLabel[$u['signup_source']] ?? $u['signup_source']) ?></div>
                            </td>
                            <td>
                                <?php if ($u['plan_name']): ?>
                                    <span class="pill pill-ok"><?= e($u['plan_name']) ?></span>
                                    <?php if (count(Course::all()) > 1): ?><span class="cell-sub"><?= e(Plans::coverageLine((int)$u['plan_id'])) ?></span><?php endif; ?>
                                    <div class="cell-sub">until <?= e(date('j M Y', strtotime((string)$u['plan_ends']))) ?></div>
                                <?php else: ?>
                                    <span class="pill">Free</span>
                                <?php endif; ?>
                            </td>
                            <td class="num">
                                <?php if ((int)$u['tests'] > 0): ?>
                                    <a href="<?= e(url('admin/attempts.php?student_id=' . (int)$u['id'])) ?>"><?= (int)$u['tests'] ?></a>
                                <?php else: ?>0<?php endif; ?>
                                <?php if ((int)$u['today'] > 0): ?><div class="cell-sub"><?= (int)$u['today'] ?> today</div><?php endif; ?>
                            </td>
                            <td><?= e($u['last_login_at'] ? fmt_datetime($u['last_login_at']) : 'Never') ?></td>
                            <td>
                                <?php if ($u['is_active']): ?>
                                    <span class="pill pill-ok">Active</span>
                                <?php else: ?>
                                    <span class="pill pill-warn">Switched off</span>
                                <?php endif; ?>
                            </td>
                            <td class="actions">
                                <div class="actions-wrap">
                                    <?= sv_eye_button((int)$u['id'], (string)$u['name']) ?>
                                    <a class="btn btn-sm" href="<?= e(url('admin/student_edit.php?id=' . (int)$u['id'])) ?>" data-stu-edit="<?= (int)$u['id'] ?>">Edit</a>
                                    <form method="post" action="users.php" class="inline-form"
                                          onsubmit="return confirm('Make this person an institute student? They move to the Students list, have no free-plan limits and need no plan.');">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="make_student">
                                        <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                        <input type="hidden" name="back" value="<?= e($back) ?>">
                                        <button type="submit" class="btn btn-sm">Make institute student</button>
                                    </form>
                                    <form method="post" action="users.php" class="inline-form">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="toggle">
                                        <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                        <input type="hidden" name="back" value="<?= e($back) ?>">
                                        <button type="submit" class="btn btn-sm"><?= $u['is_active'] ? 'Switch off' : 'Switch on' ?></button>
                                    </form>
                                    <form method="post" action="users.php" class="inline-form"
                                          onsubmit="return confirm('Delete this account? Its test results are kept, but the person can no longer sign in.');">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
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
            <span class="pager-count"><?= $total ?> user<?= $total === 1 ? '' : 's' ?></span>
        </div>
    <?php endif; ?>
</div>

<?php // Edit is fetched for the person pressed (includes/student_account_form.php). ?>
<?php student_window_dialogs('users', $back, false); ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
