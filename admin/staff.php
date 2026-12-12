<?php

/**
 * Staff accounts.
 *
 * Accounts are disabled, never deleted. Nothing references them, but
 * last_login_at and the username are the only record of who had access
 * and when, and that is worth keeping.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/popup.php';

Auth::require(AREA_ADMIN);

// MIN_PASSWORD_LEN lives in lib/Helpers.php since 1.15.0: the teacher's profile needs it too.

$currentId = (int)($_SESSION['staff']['id'] ?? 0);
$editId    = (int)($_GET['edit'] ?? 0);
$errors    = [];

const ROLE_LABELS = [
    ROLE_EDITOR => 'Editor',
    ROLE_ADMIN  => 'Admin',
    ROLE_SUPER  => 'Super admin',
    ROLE_TEACHER => 'Teacher',
];

/**
 * Who may change which account.
 *
 * An admin looks after editors and their own sign-in. Anything that
 * touches an admin or super admin account — its password above all —
 * is the super admin's: an admin able to reset another admin's
 * password can sign in as them, and one able to hand out the admin
 * role can undo the whole arrangement.
 */
$isSuper      = Auth::isSuper();
$myRole       = (string)Auth::role();
// Teachers (migration 043) are the admin's to make, like editors.
$grantable    = $isSuper ? [ROLE_EDITOR, ROLE_TEACHER, ROLE_ADMIN, ROLE_SUPER] : [ROLE_EDITOR, ROLE_TEACHER];
$profileCols  = Batch::teachersReady();
// Branches (migration 045): an admin kept to some branches sees and sets only theirs.
$branchesOn   = Branch::on();
$myScope      = Branch::scope();
$brOptions    = $branchesOn ? Branch::options() : [];
$inMyBranches = static fn(int $uid): bool => $myScope === null || (bool)array_intersect(Branch::ofStaff($uid), $myScope);
$mayEdit      = static fn(array $u): bool =>
    $isSuper || (int)$u['id'] === $currentId
    || ($u['role'] === ROLE_EDITOR || ($u['role'] === ROLE_TEACHER && $inMyBranches((int)$u['id'])));

$editUser = $editId > 0
    ? Db::one('SELECT * FROM admin_users WHERE id = ?', [$editId])
    : null;

if ($editUser && !$mayEdit($editUser)) {
    flash('Only the super admin can change an admin account.', 'error');
    redirect('admin/staff.php');
}

// What the form shows: the account being edited, or whatever was just
// typed and rejected.
$form = [
    'id'           => (int)($editUser['id'] ?? 0),
    'username'     => (string)($editUser['username'] ?? ''),
    'display_name' => (string)($editUser['display_name'] ?? ''),
    'email'        => (string)($editUser['email'] ?? ''),
    'phone'        => (string)($editUser['phone'] ?? ''),
    'about'        => (string)($editUser['about'] ?? ''),
    'branch_ids'   => $editUser ? Branch::ofStaff((int)$editUser['id']) : ($myScope ?? []),
    'staff_code'   => (string)($editUser['staff_code'] ?? ''),
    'qualification' => (string)($editUser['qualification'] ?? ''),
    'joined_on'    => (string)($editUser['joined_on'] ?? ''),
    'employment'   => (string)($editUser['employment'] ?? ''),
    'role'         => (string)($editUser['role'] ?? ROLE_EDITOR),
    'is_active'    => (int)($editUser['is_active'] ?? 1),
];

// A teacher's batches (2.6.0): the batch page's own Batch::addTeacher() / removeTeacher(),
// so a teacher is joined to a batch the same way from either side.
$mayBatches = Batch::teachersReady() && StaffAccess::allows('people.batches');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['tb_add', 'tb_remove'], true)) {
    csrf_check();
    $tbId = (int)($_POST['staff_id'] ?? 0);
    $tbUser = Db::one('SELECT * FROM admin_users WHERE id = ?', [$tbId]);
    try {
        if (!$mayBatches) {
            throw new InvalidArgumentException('Putting teachers on batches is locked for you under Control access.');
        }
        if (!$tbUser || $tbUser['role'] !== ROLE_TEACHER || !$mayEdit($tbUser)) {
            throw new InvalidArgumentException('That teacher is not one you look after.');
        }
        $tbBatch = Batch::find((int)($_POST['batch_id'] ?? 0));
        if (!$tbBatch || !Branch::allows(isset($tbBatch['branch_id']) ? (int)$tbBatch['branch_id'] : null)) {
            throw new InvalidArgumentException('Choose one of your batches.');
        }
        $tbSubject = (int)($_POST['subject_id'] ?? 0);
        if ($_POST['action'] === 'tb_add' && $tbSubject > 0 && !isset(Subject::forBatch($tbBatch)[$tbSubject])) {
            throw new InvalidArgumentException($tbBatch['name'] . '\'s course does not teach that subject. Choose one it teaches, or every subject.');
        }
        if ($_POST['action'] === 'tb_add') {
            Batch::addTeacher((int)$tbBatch['id'], $tbId, (int)($_POST['subject_id'] ?? 0), Auth::user());
            flash('Added to ' . $tbBatch['name'] . '. They see its students on their next page.');
        } else {
            Batch::removeTeacher((int)$tbBatch['id'], $tbId, (int)($_POST['subject_id'] ?? 0), Auth::user());
            flash('Taken off ' . $tbBatch['name'] . '.');
        }
    } catch (InvalidArgumentException $e) {
        flash($e->getMessage(), 'error');
    }
    redirect('admin/staff.php?open=tb-' . $tbId);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    $id       = (int)($_POST['id'] ?? 0);
    $username = trim($_POST['username'] ?? '');
    $display  = trim($_POST['display_name'] ?? '');
    $email    = mb_strtolower(trim((string)($_POST['email'] ?? '')));
    $isActive = (int)($_POST['is_active'] ?? 1) === 1 ? 1 : 0;
    $password = (string)($_POST['password'] ?? '');
    $phone    = trim((string)($_POST['phone'] ?? ''));
    $about    = trim((string)preg_replace('/\s+/u', ' ', (string)($_POST['about'] ?? '')));

    $target = $id > 0 ? Db::one('SELECT * FROM admin_users WHERE id = ?', [$id]) : null;

    // The role is decided here, not by the form. Your own stays what it
    // is; anyone else's must be one you are allowed to hand out.
    $posted = (string)($_POST['role'] ?? '');
    if ($id === $currentId) {
        $role = $myRole;
    } else {
        $role = in_array($posted, $grantable, true) ? $posted : ROLE_EDITOR;
    }

    $form = [
        'id' => $id,
        'username' => $username,
        'display_name' => $display,
        'email' => $email,
        'phone' => $phone,
        'about' => $about,
        'branch_ids' => array_values(array_filter(array_map('intval', (array)($_POST['branch_ids'] ?? [])), static fn($b) => isset($brOptions[$b]))),
        'staff_code' => (string)($_POST['staff_code'] ?? ''),
        'qualification' => (string)($_POST['qualification'] ?? ''),
        'joined_on' => (string)($_POST['joined_on'] ?? ''),
        'employment' => (string)($_POST['employment'] ?? ''),
        'role' => $role,
        'is_active' => $isActive,
    ];

    if ($username === '') {
        $errors[] = 'A username is required.';
    }
    // Where the sign-in code goes (StaffLogin). Needed once codes are on.
    if ($email !== '' && (mb_strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
        $errors[] = 'That email address does not look right.';
    } elseif ($email === '' && $isActive === 1 && StaffLogin::twoStepOn()) {
        $errors[] = 'An email is needed: staff sign in with a code sent to it.';
    }

    try {
        $phone = (string)Validate::phone($phone);
    } catch (RuntimeException $e) {
        $errors[] = $e->getMessage();
    }
    if (mb_strlen($about) > 255) {
        $errors[] = 'The line about them can be up to 255 characters.';
    }
    // The institute's own details (migration 046).
    $extraCols = [];
    if (StaffProfile::ready()) {
        try {
            $extraCols = StaffProfile::adminFields($form);
        } catch (InvalidArgumentException $e) {
            $errors[] = $e->getMessage();
        }
    }
    if ($branchesOn && $myScope !== null && $role !== ROLE_SUPER && $form['branch_ids'] === [] && $id !== $currentId) {
        $errors[] = 'Choose at least one of your branches for them.';
    }

    if ($id > 0 && !$target) {
        $errors[] = 'That account no longer exists.';
    }
    if ($target && !$mayEdit($target)) {
        $errors[] = 'Only the super admin can change an admin account.';
    }

    // Locking yourself out of the only admin account is a support call
    // nobody can answer without database access.
    if ($id === $currentId && $isActive !== 1) {
        $errors[] = 'You cannot disable your own account.';
    }

    // The same, for the last super admin standing: demoted or disabled
    // by a colleague, nobody could reach maintenance mode or backups.
    if ($target && $target['role'] === ROLE_SUPER && ($role !== ROLE_SUPER || $isActive !== 1)) {
        $others = (int)Db::value(
            'SELECT COUNT(*) FROM admin_users WHERE role = ? AND is_active = 1 AND id <> ?',
            [ROLE_SUPER, $id]
        );
        if ($others === 0) {
            $errors[] = 'This is the only active super admin. Make another one first.';
        }
    }

    // The client's package may cap active admins and editors.
    if ($role !== ROLE_SUPER) {
        $limitError = StaffLimit::blocked($role, $isActive === 1, $id);
        if ($limitError !== null) {
            $errors[] = $limitError;
        }
    }

    if ($id === 0 && $password === '') {
        $errors[] = 'A new account needs a password.';
    }
    if ($password !== '' && strlen($password) < MIN_PASSWORD_LEN) {
        $errors[] = 'The password needs at least ' . MIN_PASSWORD_LEN . ' characters. '
            . 'This account can read every student\'s phone number.';
    }

    if ($errors === []) {
        $data = [
            'username'     => $username,
            'display_name' => $display !== '' ? $display : null,
            'email'        => $email !== '' ? $email : null,
            'role'         => $role,
            'is_active'    => $isActive,
        ];
        if ($profileCols) {
            $data['phone'] = $phone !== '' ? $phone : null;
            $data['about'] = $about !== '' ? $about : null;
        }
        $data += $extraCols;
        if ($password !== '') {
            $data['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
        }

        try {
            if ($id > 0) {
                Db::update('admin_users', $data, 'id = ?', [$id]);
                $savedId = $id;
                flash('Account updated.', 'success');
            } else {
                $savedId = Db::insert('admin_users', $data);
                StaffAudit::log('staff.add', $username, ['username' => $username, 'role' => strtolower(StaffLogin::roleLabel($role))]);
                flash($role === ROLE_TEACHER ? ($mayBatches ? 'Teacher account created. Now choose the batches they teach.' : 'Teacher account created. Put them on their batches under Classes > Batches.') : 'Account created.', 'success');
            }
            // Their branches: only the ones this admin may set change; the rest are kept.
            if ($branchesOn && $role !== ROLE_SUPER && $savedId !== $currentId) {
                $kept = $myScope === null ? [] : array_diff(Branch::ofStaff($savedId), $myScope);
                Branch::setStaff($savedId, array_merge($kept, $form['branch_ids']));
            }
            // A new teacher goes straight to "Their batches" (2.6.0).
            redirect($id === 0 && $role === ROLE_TEACHER && $mayBatches ? 'admin/staff.php?open=tb-' . $savedId : 'admin/staff.php');
        } catch (PDOException $e) {
            // 23000 is the integrity constraint family; here it is the
            // unique index on username.
            $errors[] = $e->getCode() === '23000'
                ? 'That username is already taken.'
                : 'Saving failed.';
            if ($e->getCode() !== '23000') {
                error_log('Staff save failed: ' . $e->getMessage());
            }
        }
    }
}

// ---- the list: search, role, status, a page at a time ---------------------------------
$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 60);
$fRole = in_array($_GET['role'] ?? '', [ROLE_SUPER, ROLE_ADMIN, ROLE_EDITOR, ROLE_TEACHER], true) ? (string)$_GET['role'] : '';
$fStatus = in_array($_GET['status'] ?? '', ['active', 'off'], true) ? (string)$_GET['status'] : '';
$where = ['1=1'];
$params = [];
if ($q !== '') {
    $where[] = '(username LIKE ? OR display_name LIKE ?)';
    $like = '%' . addcslashes($q, '%_\\') . '%';
    array_push($params, $like, $like);
}
if ($fRole !== '') {
    $where[] = 'role = ?';
    $params[] = $fRole;
}
// An admin kept to some branches lists only the teachers of those branches.
if ($myScope !== null) {
    $where[] = "(role <> 'teacher' OR id IN (SELECT admin_user_id FROM staff_branches WHERE branch_id IN (" . implode(',', array_map('intval', $myScope)) . ")))";
}
if ($fStatus !== '') {
    $where[] = 'is_active = ?';
    $params[] = $fStatus === 'active' ? 1 : 0;
}
$whereSql = implode(' AND ', $where);
$perPage = 10;
$total = (int)Db::value("SELECT COUNT(*) FROM admin_users WHERE $whereSql", $params);
$pages = max(1, (int)ceil($total / $perPage));
$page = min(max(1, (int)($_GET['page'] ?? 1)), $pages);
$users = Db::all(
    "SELECT * FROM admin_users WHERE $whereSql
      ORDER BY is_active DESC, FIELD(role, 'superadmin', 'admin', 'teacher', 'editor'), username ASC
      LIMIT $perPage OFFSET " . (($page - 1) * $perPage),
    $params
);
$counts = ['all' => 0, ROLE_SUPER => 0, ROLE_ADMIN => 0, ROLE_EDITOR => 0, ROLE_TEACHER => 0, 'active' => 0];
foreach (Db::all('SELECT role, is_active, COUNT(*) AS n FROM admin_users GROUP BY role, is_active') as $r) {
    $counts['all'] += (int)$r['n'];
    $counts[(string)$r['role']] = ($counts[(string)$r['role']] ?? 0) + (int)$r['n'];
    if ((int)$r['is_active']) {
        $counts['active'] += (int)$r['n'];
    }
}
$query = array_filter(['q' => $q, 'role' => $fRole, 'status' => $fStatus]);
$link = static fn(array $change): string => 'staff.php' . (($qs = http_build_query(array_filter($change + $query))) !== '' ? '?' . $qs : '');

/** "3 hours ago", "2 days ago". */
$ago = static function (string $at): string {
    $s = max(0, time() - (int)strtotime($at));
    return match (true) {
        $s < 90    => 'just now',
        $s < 3600  => round($s / 60) . ' min ago',
        $s < 86400 => ($h = (int)round($s / 3600)) . ($h === 1 ? ' hour ago' : ' hours ago'),
        default    => ($d = (int)round($s / 86400)) . ($d === 1 ? ' day ago' : ' days ago'),
    };
};

// The form opens by itself: to edit, after a refusal, or from the button without script.
$formOpen = $form['id'] > 0 || $errors !== [] || isset($_GET['new']);

// "Their batches" (2.6.0): one teacher's window, opened by ?open=tb-<id>, and each teacher's batches on the list.
$tbFor = null;
$tbDuties = [];
if ($mayBatches && preg_match('/^tb-(\d+)$/', (string)($_GET['open'] ?? ''), $tbM) && ($tbAsk = (int)$tbM[1]) > 0) {
    $tbFor = Db::one('SELECT * FROM admin_users WHERE id = ?', [$tbAsk]);
    if ($tbFor && $tbFor['role'] === ROLE_TEACHER && $mayEdit($tbFor)) {
        $tbDuties = Batch::dutiesOf($tbAsk);
    } else {
        $tbFor = null;
    }
}
$dutiesOnPage = [];
if (Batch::teachersReady()) {
    foreach ($users as $u) {
        if ($u['role'] === ROLE_TEACHER) {
            $dutiesOnPage[(int)$u['id']] = array_values(array_filter(Batch::dutiesOf((int)$u['id']), static fn($d) => (int)$d['on_duty'] === 1 && (int)$d['batch_active'] === 1));
        }
    }
}

$pageTitle = 'Staff accounts';
$area      = AREA_ADMIN;
$navKey    = 'staff';
require __DIR__ . '/../includes/header.php';

$isSelf = $form['id'] > 0 && $form['id'] === $currentId;
$roleHelp = [
    ROLE_EDITOR => ['Editor', 'Question bank only. Never sees a student\'s name, phone number or marks.'],
    ROLE_TEACHER => ['Teacher', 'Their own batches: students\' names, roll numbers and marks, never a mobile or an email. More under Control access.'],
    ROLE_ADMIN  => ['Admin', 'Results, marking, students and their details.'],
    ROLE_SUPER  => ['Super admin', 'Everything, including app details, backups and other admins.'],
];
// Your own role is shown but fixed; otherwise only the roles you may hand out are offered.
$offered = $isSelf ? [$form['role']] : $grantable;
?>
<style>
    .sf-top { display: flex; align-items: center; gap: var(--space-3); flex-wrap: wrap; margin-bottom: var(--space-4); }
    .sf-top .stat-grid { flex: 1; margin-bottom: 0; min-width: 300px; }
    .stat-of { font-size: 15px; font-weight: 500; color: var(--text-muted); }
    .stat-card.is-full { border-color: var(--state-warning); }
    .sf-bar { display: flex; flex-wrap: wrap; gap: var(--space-3); align-items: center; justify-content: space-between; padding: var(--space-3) var(--space-4); border-bottom: 1px solid var(--border); }
    .sf-tabs { display: flex; flex-wrap: wrap; gap: var(--space-2); }
    .sf-tab { padding: 5px 12px; border-radius: var(--radius-pill); border: 1px solid var(--border); color: var(--text-secondary); text-decoration: none; font-size: 13px; background: var(--surface-raised); }
    .sf-tab b { font-weight: 600; color: var(--text-muted); margin-left: 4px; }
    .sf-tab:hover { border-color: var(--accent); color: var(--text-primary); }
    .sf-tab.is-on { background: var(--accent-soft); border-color: var(--accent); color: var(--accent); }
    .sf-tab.is-on b { color: var(--accent); }
    .sf-find { display: flex; gap: var(--space-2); flex-wrap: wrap; align-items: center; }
    .sf-find .form-control { width: auto; min-width: 150px; }
    .sf-who { display: flex; align-items: center; gap: var(--space-3); min-width: 0; }
    .sf-av { flex: 0 0 auto; display: grid; place-items: center; width: 36px; height: 36px; border-radius: 50%; background: var(--accent-soft); color: var(--accent); font-weight: 700; font-size: 14px; }
    .sf-who b { display: block; color: var(--text-primary); font-weight: 600; }
    .sf-who small { display: block; font-size: 12px; color: var(--text-muted); font-family: var(--font-mono); }
    .sf-who small.sf-teaches { font-family: inherit; color: var(--text-secondary); margin-top: 2px; white-space: normal; }
    .sf-who small.sf-teaches.is-none { color: var(--state-warning); }
    .tb-list { list-style: none; margin: 0; padding: 0; }
    .tb-list li { display: flex; gap: var(--space-3); align-items: center; justify-content: space-between; padding: 8px 0; border-top: 1px solid var(--border); }
    .tb-list li:first-child { border-top: 0; }
    .sf-off td { opacity: .6; }
    .sf-off td.actions { opacity: 1; }
    .sf-empty { text-align: center; padding: var(--space-6) var(--space-4); color: var(--text-muted); }

    .sf-dialog { width: min(640px, calc(100vw - 32px)); max-height: calc(100vh - 48px); padding: 0; border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface-raised); color: var(--text-primary); box-shadow: var(--shadow-md, var(--shadow-sm)); }
    .sf-dialog::backdrop { background: var(--overlay-scrim); }
    .sf-dialog:not([open]) { display: none; }
    .sf-dialog[open]:not(:modal) { position: relative; margin: 0 auto var(--space-4); width: 100%; max-width: 760px; }
    .sf-dialog-head { display: flex; justify-content: space-between; align-items: center; gap: var(--space-2); padding: var(--space-4) var(--space-5); border-bottom: 1px solid var(--border); }
    .sf-dialog-head h2 { margin: 0; font-size: 18px; }
    .sf-dialog-head p { margin: 2px 0 0; font-size: 13px; color: var(--text-muted); }
    .sf-dialog-body { padding: var(--space-4) var(--space-5); display: grid; gap: var(--space-4); }
    .sf-dialog-foot { display: flex; justify-content: flex-end; gap: var(--space-2); padding: var(--space-3) var(--space-5); border-top: 1px solid var(--border); background: var(--surface-sunken); }
    .sf-grid2 { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: var(--space-3) var(--space-4); }
    .sf-roles { display: grid; gap: var(--space-2); }
    .sf-role { position: relative; display: block; margin: 0; cursor: pointer; font-weight: 400; }
    .sf-role input { position: absolute; opacity: 0; width: 1px; height: 1px; }
    .sf-role > span { display: block; padding: var(--space-3) var(--space-4); border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface-raised); }
    .sf-role b { display: block; color: var(--text-primary); font-size: 14px; }
    .sf-role small { display: block; color: var(--text-muted); font-size: 13px; }
    .sf-role input:checked + span { border-color: var(--accent); box-shadow: 0 0 0 1px var(--accent); background: var(--accent-soft); }
    .sf-role input:focus-visible + span { outline: 2px solid var(--accent); outline-offset: 2px; }
    .sf-role input:disabled + span { opacity: .6; cursor: default; }
    .sf-pass { display: flex; gap: var(--space-2); }
    .sf-pass .form-control { flex: 1; min-width: 0; }
    .sf-limits { margin: 0; font-size: 13px; color: var(--text-muted); }
    .sf-col { display: grid; gap: var(--space-4); align-content: start; min-width: 0; }
    @media (min-width: 1000px) {
        .sf-dialog { width: min(1180px, calc(100vw - 48px)); }
        .sf-dialog-body { grid-template-columns: minmax(0, 3fr) minmax(0, 2fr); column-gap: var(--space-6); align-items: start; }
        .sf-col + .sf-col { padding-left: var(--space-6); border-left: 1px solid var(--border); }
        .sf-col:first-child .sf-grid2 { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        .sf-col + .sf-col .sf-grid2 { grid-template-columns: minmax(0, 1fr); }
        .sf-dialog-body .hint { font-size: 12px; }
    }
</style>

<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<div class="sf-top">
    <div class="stat-grid">
        <a class="stat-card stat-link" href="<?= e($link(['status' => null, 'role' => null, 'page' => null])) ?>"><div class="stat-val"><?= $counts['active'] ?> <span class="stat-of">of <?= $counts['all'] ?></span></div><div class="stat-label">Active accounts</div></a>
        <?php if ($isSuper): ?>
            <a class="stat-card stat-link<?= StaffLimit::full(ROLE_ADMIN) ? ' is-full' : '' ?>" href="<?= e($link(['role' => ROLE_ADMIN, 'page' => null])) ?>"><div class="stat-val"><?= StaffLimit::active(ROLE_ADMIN) ?><?= StaffLimit::max(ROLE_ADMIN) !== null ? ' <span class="stat-of">of ' . StaffLimit::max(ROLE_ADMIN) . '</span>' : '' ?></div><div class="stat-label">Active admins<?= StaffLimit::max(ROLE_ADMIN) === null ? ' · no limit' : (StaffLimit::full(ROLE_ADMIN) ? ' · full' : '') ?></div></a>
        <?php endif; ?>
        <a class="stat-card stat-link<?= StaffLimit::full(ROLE_EDITOR) ? ' is-full' : '' ?>" href="<?= e($link(['role' => ROLE_EDITOR, 'page' => null])) ?>"><div class="stat-val"><?= StaffLimit::active(ROLE_EDITOR) ?><?= StaffLimit::max(ROLE_EDITOR) !== null ? ' <span class="stat-of">of ' . StaffLimit::max(ROLE_EDITOR) . '</span>' : '' ?></div><div class="stat-label">Active editors<?= StaffLimit::max(ROLE_EDITOR) === null ? ' · no limit' : (StaffLimit::full(ROLE_EDITOR) ? ' · full' : '') ?></div></a>
        <a class="stat-card stat-link<?= StaffLimit::full(ROLE_TEACHER) ? ' is-full' : '' ?>" href="<?= e($link(['role' => ROLE_TEACHER, 'page' => null])) ?>"><div class="stat-val"><?= StaffLimit::active(ROLE_TEACHER) ?><?= StaffLimit::max(ROLE_TEACHER) !== null ? ' <span class="stat-of">of ' . StaffLimit::max(ROLE_TEACHER) . '</span>' : '' ?></div><div class="stat-label">Active teachers<?= StaffLimit::max(ROLE_TEACHER) === null ? ' · no limit' : (StaffLimit::full(ROLE_TEACHER) ? ' · full' : '') ?></div></a>
    </div>
    <a class="btn btn-primary" href="<?= e($link(['new' => 1, 'page' => null])) ?>" id="sf-new">+ <?= $isSuper ? 'Add teacher, editor or admin' : 'Add teacher or editor' ?></a>
</div>

<dialog class="sf-dialog" id="sf-dialog" aria-labelledby="sf-dialog-title"<?= $formOpen ? ' open' : '' ?>>
    <form method="post" action="staff.php" id="sf-form">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= (int)$form['id'] ?>">
        <div class="sf-dialog-head">
            <div>
                <h2 id="sf-dialog-title"><?= $form['id'] > 0 ? 'Edit account' : 'Add an account' ?></h2>
                <p><?= $form['id'] > 0 ? 'Change the details, role or password of ' . e($form['username']) . '.' : 'A new staff account. Tell them the username and password yourself.' ?></p>
            </div>
            <a class="btn btn-sm sf-close" href="staff.php" aria-label="Close">Close</a>
        </div>
        <div class="sf-dialog-body">
          <div class="sf-col">
            <div class="sf-grid2">
                <div class="form-group" style="margin: 0;">
                    <label class="form-label" for="s-user">Username</label>
                    <input type="text" id="s-user" name="username" class="form-control" value="<?= e($form['username']) ?>" required autocomplete="off" maxlength="60" placeholder="e.g. priya">
                    <span class="hint">What they type to sign in.</span>
                </div>
                <div class="form-group" style="margin: 0;">
                    <label class="form-label" for="s-name">Display name</label>
                    <input type="text" id="s-name" name="display_name" class="form-control" value="<?= e($form['display_name']) ?>" maxlength="120" placeholder="e.g. Priya Verma">
                    <span class="hint">Optional. Shown in the header.</span>
                </div>
                <div class="form-group" style="margin: 0;">
                    <label class="form-label" for="s-email">Email<?= StaffLogin::twoStepOn() ? '' : ' (for sign-in codes)' ?></label>
                    <input type="email" id="s-email" name="email" class="form-control" value="<?= e($form['email']) ?>" maxlength="190" autocomplete="off" placeholder="e.g. priya@gmail.com"<?= StaffLogin::twoStepOn() ? ' required' : '' ?>>
                    <span class="hint"><?= StaffLogin::twoStepOn() ? 'Needed: the sign-in code is sent here every time.' : 'Their own. Once sign-in codes are on, each sign-in sends a code here.' ?></span>
                </div>
                <?php if ($profileCols): ?>
                <div class="form-group" style="margin: 0;">
                    <label class="form-label" for="s-phone">Mobile <span class="cell-sub">optional</span></label>
                    <input type="tel" id="s-phone" name="phone" class="form-control" value="<?= e($form['phone']) ?>" maxlength="10" inputmode="numeric" placeholder="10 digits">
                    <span class="hint">For the institute only. Never shown to students.</span>
                </div>
                <div class="form-group" style="margin: 0;">
                    <label class="form-label" for="s-about">About <span class="cell-sub">optional</span></label>
                    <input type="text" id="s-about" name="about" class="form-control" value="<?= e($form['about']) ?>" maxlength="255" placeholder="e.g. Physics, 8 years">
                    <span class="hint">One line, for staff lists.</span>
                </div>
                <?php endif; ?>
                <?php if (StaffProfile::ready()): ?>
                <div class="form-group" style="margin: 0;">
                    <label class="form-label" for="s-code">Staff ID <span class="cell-sub">optional</span></label>
                    <input type="text" id="s-code" name="staff_code" class="form-control" maxlength="30" placeholder="e.g. T-014" value="<?= e($form['staff_code']) ?>">
                </div>
                <div class="form-group" style="margin: 0;">
                    <label class="form-label" for="s-qual">Qualification <span class="cell-sub">optional</span></label>
                    <input type="text" id="s-qual" name="qualification" class="form-control" maxlength="190" value="<?= e($form['qualification']) ?>">
                </div>
                <div class="form-group" style="margin: 0;">
                    <label class="form-label" for="s-joined">Joined on <span class="cell-sub">optional</span></label>
                    <input type="date" id="s-joined" name="joined_on" class="form-control" value="<?= e($form['joined_on']) ?>">
                </div>
                <div class="form-group" style="margin: 0;">
                    <label class="form-label" for="s-emp">Employment</label>
                    <select id="s-emp" name="employment" class="form-control">
                        <option value="">Not said</option>
                        <?php foreach (StaffProfile::EMPLOYMENT as $ek => $el): ?><option value="<?= e($ek) ?>" <?= $form['employment'] === $ek ? 'selected' : '' ?>><?= e($el) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
            </div>

            <?php if ($branchesOn && $brOptions && !$isSelf): ?>
                <fieldset class="form-group" style="border: 0; padding: 0; margin: 0 0 var(--space-3); min-width: 0;">
                    <legend class="form-label">Branches</legend>
                    <div style="display: flex; flex-wrap: wrap; gap: var(--space-3);">
                        <?php foreach ($brOptions as $brId => $brName): ?>
                            <label class="check-inline"><input type="checkbox" name="branch_ids[]" value="<?= (int)$brId ?>" <?= in_array($brId, $form['branch_ids'], true) ? 'checked' : '' ?>> <span><?= e($brName) ?></span></label>
                        <?php endforeach; ?>
                    </div>
                    <span class="hint"><?= $myScope === null ? 'None ticked: every branch. An admin with branches ticked sees only those branches\' students and batches.' : 'Only your branches are offered.' ?></span>
                </fieldset>
            <?php endif; ?>
          </div>

          <div class="sf-col">
            <div>
                <span class="form-label">Role</span>
                <div class="sf-roles" role="radiogroup" aria-label="Role">
                    <?php foreach ($offered as $roleKey): [$rl, $rh] = $roleHelp[$roleKey] ?? [$roleKey, '']; ?>
                        <label class="sf-role"><input type="radio" name="role" value="<?= e($roleKey) ?>"<?= $form['role'] === $roleKey ? ' checked' : '' ?><?= $isSelf ? ' disabled' : '' ?>><span><b><?= e($rl) ?></b><small><?= e($rh) ?></small></span></label>
                    <?php endforeach; ?>
                </div>
                <?php if ($isSelf): ?>
                    <p class="hint">You cannot change your own role.</p>
                <?php elseif (!$isSuper): ?>
                    <p class="hint">Only the super admin can create an admin.</p>
                <?php endif; ?>
                <?php if (!$isSelf): ?>
                    <p class="sf-limits">
                        Editors: <?= e(StaffLimit::usage(ROLE_EDITOR)) ?><?= StaffLimit::full(ROLE_EDITOR) ? ' — full' : '' ?>.
                        Teachers: <?= e(StaffLimit::usage(ROLE_TEACHER)) ?><?= StaffLimit::full(ROLE_TEACHER) ? ' — full' : '' ?>.
                        <?php if ($isSuper): ?>Admins: <?= e(StaffLimit::usage(ROLE_ADMIN)) ?><?= StaffLimit::full(ROLE_ADMIN) ? ' — full' : '' ?>.<?php endif; ?>
                    </p>
                <?php endif; ?>
            </div>

            <div class="sf-grid2">
                <div class="form-group" style="margin: 0;">
                    <label class="form-label" for="s-pass">Password<?= $form['id'] > 0 ? ' (blank keeps the current one)' : '' ?></label>
                    <div class="sf-pass">
                        <input type="password" id="s-pass" name="password" class="form-control" autocomplete="new-password" minlength="<?= MIN_PASSWORD_LEN ?>"<?= $form['id'] > 0 ? '' : ' required' ?>>
                        <button type="button" class="btn btn-sm" id="sf-show" aria-pressed="false">Show</button>
                    </div>
                    <span class="hint">At least <?= MIN_PASSWORD_LEN ?> characters. <button type="button" class="btn btn-sm" id="sf-suggest" style="margin-left: 4px;">Suggest one</button></span>
                </div>
                <div class="form-group" style="margin: 0;">
                    <label class="form-label" for="s-active">Status</label>
                    <select id="s-active" name="is_active" class="form-control"<?= $isSelf ? ' disabled' : '' ?>>
                        <option value="1"<?= $form['is_active'] === 1 ? ' selected' : '' ?>>Active</option>
                        <option value="0"<?= $form['is_active'] === 0 ? ' selected' : '' ?>>Disabled</option>
                    </select>
                    <?php if ($isSelf): ?>
                        <input type="hidden" name="is_active" value="1">
                        <span class="hint">You cannot disable your own account.</span>
                    <?php else: ?>
                        <span class="hint">Disabled takes effect on their next page.</span>
                    <?php endif; ?>
                </div>
            </div>
          </div>
        </div>
        <div class="sf-dialog-foot">
            <a class="btn sf-close" href="staff.php">Cancel</a>
            <button type="submit" class="btn btn-primary"><?= $form['id'] > 0 ? 'Update account' : 'Create account' ?></button>
        </div>
    </form>
</dialog>

<?php if ($tbFor):
    $tbName = (string)($tbFor['display_name'] ?: $tbFor['username']);
    $tbOptions = Batch::options(true);
    // Which batches each subject is for (its course teaches it), so the list follows the batch chosen,
    // as on the batch's own page (Subject::forBatch()).
    $tbSubjectFor = [];
    foreach (array_keys($tbOptions) as $tbBid) {
        foreach (array_keys(Subject::forBatch((int)$tbBid)) as $sjId) {
            $tbSubjectFor[$sjId][] = (int)$tbBid;
        }
    }
    $tbBack = $link([]); ?>
    <?= pp_assets() ?>
    <?= pp_open('tb-' . (int)$tbFor['id'], 'Batches of ' . $tbName, 'They see the students of these batches: name, roll number and marks, never a mobile or an email.', true, 'wide') ?>
      <div class="pp-body">
        <?php if ($tbDuties): ?>
            <ul class="tb-list">
                <?php foreach ($tbDuties as $d):
                    $mine = Branch::allows(isset($d['branch_id']) ? (int)$d['branch_id'] : null); ?>
                    <li>
                        <span>
                            <b><?= e((string)$d['batch_name']) ?></b> · <?= (int)$d['subject_id'] === 0 ? 'Every subject' : e((string)($d['subject_name'] ?? 'A removed subject')) ?>
                            <?php if (!(int)$d['batch_active']): ?><span class="cell-sub">· batch switched off</span><?php endif; ?>
                            <?php if ($d['starts_on'] || $d['ends_on']): ?><span class="cell-sub">· substitute <?= e($d['starts_on'] ? date('j M', (int)strtotime((string)$d['starts_on'])) : 'now') ?> to <?= e($d['ends_on'] ? date('j M Y', (int)strtotime((string)$d['ends_on'])) : 'open') ?><?= (int)$d['on_duty'] ? '' : ' (not today)' ?></span><?php endif; ?>
                        </span>
                        <?php if ($mine): ?>
                            <form method="post" action="staff.php" class="inline-form" data-confirm="Take <?= e($tbName) ?> off <?= e((string)$d['batch_name']) ?>?">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="tb_remove">
                                <input type="hidden" name="staff_id" value="<?= (int)$tbFor['id'] ?>">
                                <input type="hidden" name="batch_id" value="<?= (int)$d['batch_id'] ?>">
                                <input type="hidden" name="subject_id" value="<?= (int)$d['subject_id'] ?>">
                                <button type="submit" class="btn btn-sm btn-danger">Take off</button>
                            </form>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <p class="cell-sub" style="margin: 0;">No batch yet. Choose one below.</p>
        <?php endif; ?>
        <?php if ($tbOptions): ?>
            <form method="post" action="staff.php" class="pp-grid" style="margin-top: var(--space-4); align-items: end;">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="tb_add">
                <input type="hidden" name="staff_id" value="<?= (int)$tbFor['id'] ?>">
                <div class="form-group">
                    <label class="form-label" for="tb-batch">Batch</label>
                    <select id="tb-batch" name="batch_id" class="form-control" required>
                        <option value="">Choose…</option>
                        <?php foreach ($tbOptions as $bid => $bname): ?><option value="<?= (int)$bid ?>"><?= e($bname) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="tb-subject">Subject</label>
                    <select id="tb-subject" name="subject_id" class="form-control">
                        <option value="0">Every subject</option>
                        <?php foreach (Subject::options() as $sid => $sname): ?><option value="<?= (int)$sid ?>" data-for="<?= e(implode(',', $tbSubjectFor[(int)$sid] ?? [])) ?>"><?= e($sname) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <script>
                    // Only the subjects the chosen batch's course teaches.
                    (function () {
                        var batch = document.getElementById('tb-batch'), subj = document.getElementById('tb-subject');
                        if (!batch || !subj) return;
                        function sync() {
                            [].forEach.call(subj.options, function (o) {
                                if (o.value === '0') return;
                                var on = batch.value === '' || (o.getAttribute('data-for') || '').split(',').indexOf(batch.value) !== -1;
                                o.hidden = !on;
                                o.disabled = !on;
                            });
                            var cur = subj.options[subj.selectedIndex];
                            if (cur && cur.disabled) subj.value = '0';
                        }
                        batch.addEventListener('change', sync);
                        sync();
                    })();
                </script>
                <div class="form-group"><button type="submit" class="btn btn-primary">Add to batch</button></div>
            </form>
            <p class="cell-sub" style="margin: var(--space-2) 0 0;">A substitute for some days only is added from the batch's own page, with the dates.</p>
        <?php else: ?>
            <p class="cell-sub">No active batch yet. Add one under <a href="<?= e(url('admin/batches.php')) ?>">Batches</a>.</p>
        <?php endif; ?>
      </div>
      <div class="pp-foot"><a class="btn pp-close" href="<?= e($tbBack) ?>">Done</a></div>
    <?= pp_close() ?>
<?php endif; ?>

<div class="panel">
    <div class="sf-bar">
        <div class="sf-tabs" aria-label="Role">
            <a class="sf-tab<?= $fRole === '' ? ' is-on' : '' ?>" href="<?= e($link(['role' => null, 'page' => null])) ?>">All<b><?= $counts['all'] ?></b></a>
            <?php foreach ([ROLE_SUPER => 'Super admins', ROLE_ADMIN => 'Admins', ROLE_TEACHER => 'Teachers', ROLE_EDITOR => 'Editors'] as $rk => $rl): if (!($counts[$rk] ?? 0)) continue; ?>
                <a class="sf-tab<?= $fRole === $rk ? ' is-on' : '' ?>" href="<?= e($link(['role' => $rk, 'page' => null])) ?>"><?= e($rl) ?><b><?= (int)$counts[$rk] ?></b></a>
            <?php endforeach; ?>
        </div>
        <form method="get" action="staff.php" class="sf-find">
            <?php if ($fRole !== ''): ?><input type="hidden" name="role" value="<?= e($fRole) ?>"><?php endif; ?>
            <select name="status" class="form-control" aria-label="Status">
                <option value="">Any status</option>
                <option value="active"<?= $fStatus === 'active' ? ' selected' : '' ?>>Active</option>
                <option value="off"<?= $fStatus === 'off' ? ' selected' : '' ?>>Disabled</option>
            </select>
            <input type="search" name="q" class="form-control" value="<?= e($q) ?>" placeholder="Username or name" aria-label="Find staff">
            <button type="submit" class="btn">Find</button>
            <?php if ($query): ?><a class="btn" href="staff.php">Clear</a><?php endif; ?>
        </form>
    </div>
    <?php if (!$users): ?>
        <div class="sf-empty"><?= $query ? 'No account matches.' : 'No staff accounts yet.' ?></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr><th>Staff</th><th>Role</th><th>Status</th><th>Last signed in</th><th class="actions">Actions</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($users as $u): $name = (string)($u['display_name'] ?: $u['username']); ?>
                        <tr class="<?= $u['is_active'] ? '' : 'sf-off' ?>">
                            <td>
                                <div class="sf-who">
                                    <span class="sf-av" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($name, 0, 1))) ?></span>
                                    <span><b><?= e($name) ?><?php if ((int)$u['id'] === $currentId): ?> <span class="pill">You</span><?php endif; ?></b><small><?= e((string)$u['username']) ?><?= !empty($u['email']) ? ' · ' . e((string)$u['email']) : '' ?></small>
                                    <?php if (isset($dutiesOnPage[(int)$u['id']])): $uDuties = $dutiesOnPage[(int)$u['id']]; ?>
                                        <?php if ($uDuties): ?>
                                            <small class="sf-teaches">Teaches <?= e(implode(', ', array_map(static fn($d) => $d['batch_name'] . ' (' . ((int)$d['subject_id'] === 0 ? 'every subject' : (string)($d['subject_name'] ?? 'a removed subject')) . ')', $uDuties))) ?></small>
                                        <?php elseif ($u['is_active']): ?>
                                            <small class="sf-teaches is-none">No batch yet</small>
                                        <?php endif; ?>
                                    <?php endif; ?></span>
                                </div>
                            </td>
                            <td><span class="pill <?= $u['role'] !== ROLE_EDITOR ? 'pill-live' : '' ?>"><?= e(ROLE_LABELS[$u['role']] ?? $u['role']) ?></span></td>
                            <td><?= $u['is_active'] ? '<span class="pill pill-ok">Active</span>' : '<span class="pill pill-warn">Disabled</span>' ?></td>
                            <td>
                                <?php if ($u['last_login_at']): ?>
                                    <span title="<?= e(fmt_datetime($u['last_login_at'])) ?>"><?= e($ago((string)$u['last_login_at'])) ?></span>
                                    <div class="cell-sub"><?= e(fmt_datetime($u['last_login_at'])) ?></div>
                                <?php else: ?>
                                    <span class="cell-sub">Never</span>
                                <?php endif; ?>
                            </td>
                            <td class="actions">
                                <?php if ($mayEdit($u)): ?>
                                    <a class="btn btn-sm sf-edit" href="<?= e($link(['edit' => (int)$u['id'], 'page' => $page > 1 ? $page : null])) ?>">Edit</a>
                                    <?php if ($u['role'] === ROLE_TEACHER && $mayBatches): ?>
                                        <a class="btn btn-sm" href="<?= e($link(['open' => 'tb-' . (int)$u['id'], 'page' => $page > 1 ? $page : null])) ?>" data-pp="pp-tb-<?= (int)$u['id'] ?>">Batches</a>
                                    <?php endif; ?>
                                    <?php if ((in_array($u['role'], [ROLE_EDITOR, ROLE_TEACHER], true) || ($u['role'] === ROLE_ADMIN && Auth::isSuper())) && StaffAccess::allows('admin.control')): ?>
                                        <a class="btn btn-sm" href="<?= e(url('admin/control_access.php?person=' . (int)$u['id'] . '#person')) ?>">Access</a>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="cell-sub">Super admin only</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($pages > 1): ?>
            <div class="pager">
                <?php if ($page > 1): ?><a class="btn btn-sm" href="<?= e($link(['page' => $page - 1])) ?>">&lsaquo; Previous</a><?php endif;
                $prev = null;
                foreach (page_window($page, $pages) as $p):
                    if ($prev !== null && $p > $prev + 1): ?><span class="pager-gap">…</span><?php endif; ?>
                    <a class="btn btn-sm <?= $p === $page ? 'btn-primary' : '' ?>" href="<?= e($link(['page' => $p > 1 ? $p : null])) ?>"<?= $p === $page ? ' aria-current="page"' : '' ?>><?= $p ?></a>
                <?php $prev = $p; endforeach;
                if ($page < $pages): ?><a class="btn btn-sm" href="<?= e($link(['page' => $page + 1])) ?>">Next &rsaquo;</a><?php endif; ?>
                <span class="pager-count">Page <?= $page ?> of <?= $pages ?> · <?= number_format($total) ?> <?= $total === 1 ? 'account' : 'accounts' ?></span>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>
<p class="hint">Accounts are disabled, never deleted: the username and last sign-in are the record of who had access and when. A role is read again on every page, so a change applies at once.</p>

<script>
(function () {
    'use strict';
    var dialog = document.getElementById('sf-dialog');
    if (!dialog || typeof dialog.showModal !== 'function') return;
    // Opened by the page (edit, a refusal): make it a proper window.
    if (dialog.hasAttribute('open')) { dialog.close(); dialog.showModal(); }
    var fresh = <?= $form['id'] > 0 || $errors !== [] ? 'false' : 'true' ?>;
    document.getElementById('sf-new').addEventListener('click', function (e) {
        if (!fresh) return; // an edit form is on the page: follow the link to a blank one
        e.preventDefault();
        dialog.showModal();
        document.getElementById('s-user').focus();
    });
    dialog.querySelectorAll('.sf-close').forEach(function (c) {
        c.addEventListener('click', function (e) {
            if (!fresh) return; // leaving an edit: the link clears ?edit=
            e.preventDefault();
            dialog.close();
        });
    });
    dialog.addEventListener('click', function (e) { if (e.target === dialog && fresh) dialog.close(); });
    var pass = document.getElementById('s-pass'), show = document.getElementById('sf-show');
    show.addEventListener('click', function () {
        var on = pass.type === 'password';
        pass.type = on ? 'text' : 'password';
        show.textContent = on ? 'Hide' : 'Show';
        show.setAttribute('aria-pressed', String(on));
    });
    document.getElementById('sf-suggest').addEventListener('click', function () {
        // Letters and digits that cannot be mistaken for each other when read out.
        var chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789', out = '';
        var bytes = new Uint32Array(14);
        crypto.getRandomValues(bytes);
        bytes.forEach(function (b) { out += chars[b % chars.length]; });
        pass.value = out;
        pass.type = 'text';
        show.textContent = 'Hide';
        show.setAttribute('aria-pressed', 'true');
        pass.focus();
        pass.select();
    });
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
