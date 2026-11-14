<?php
/**
 * Super admin: the admins under the super admin, in one place. Add an
 * admin, and see every admin and super admin account with when it was
 * made and when it was last used.
 *
 * Editing an account (password, role, disabling it) stays on
 * admin/staff.php, where the rules about who may change whom live; this
 * page links there rather than keeping a second copy of them.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_SUPER);

const ADMIN_MIN_PASSWORD = 8;

$errors = [];
$form = ['username' => '', 'display_name' => '', 'role' => ROLE_ADMIN];

$limitForm = [
    'admins'  => (string)get_setting(StaffLimit::ROLES[ROLE_ADMIN]),
    'editors' => (string)get_setting(StaffLimit::ROLES[ROLE_EDITOR]),
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'limits') {
    csrf_check();
    $limitForm = ['admins' => trim((string)($_POST['max_admins'] ?? '')), 'editors' => trim((string)($_POST['max_editors'] ?? ''))];
    $errors = StaffLimit::save($limitForm['admins'], $limitForm['editors']);
    if (!$errors) {
        flash('Staff limits saved.', 'success');
        redirect('super/admins.php');
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $form = [
        'username'     => trim((string)($_POST['username'] ?? '')),
        'display_name' => trim((string)($_POST['display_name'] ?? '')),
        // Only these two can be made here; editors are added on the Staff page.
        'role'         => ($_POST['role'] ?? '') === ROLE_SUPER ? ROLE_SUPER : ROLE_ADMIN,
    ];
    $password = (string)($_POST['password'] ?? '');

    if ($form['username'] === '') {
        $errors[] = 'A username is required.';
    } elseif (!preg_match('/^[A-Za-z0-9._@\-]{3,60}$/', $form['username'])) {
        $errors[] = 'Use 3 to 60 letters, digits, dots, dashes, underscores or @ for the username.';
    }
    if (strlen($password) < ADMIN_MIN_PASSWORD) {
        $errors[] = 'The password needs at least ' . ADMIN_MIN_PASSWORD . ' characters. An admin can read every student\'s phone number.';
    }
    if ($password !== (string)($_POST['password_again'] ?? '')) {
        $errors[] = 'The two passwords are not the same.';
    }
    if ($form['role'] === ROLE_ADMIN && ($limitError = StaffLimit::blocked(ROLE_ADMIN, true)) !== null) {
        $errors[] = $limitError;
    }

    if (!$errors) {
        try {
            Db::insert('admin_users', [
                'username'      => $form['username'],
                'display_name'  => $form['display_name'] !== '' ? mb_substr($form['display_name'], 0, 120) : null,
                'role'          => $form['role'],
                'is_active'     => 1,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            ]);
            flash(($form['role'] === ROLE_SUPER ? 'Super admin' : 'Admin') . ' "' . $form['username'] . '" added. They sign in at '
                . ($form['role'] === ROLE_SUPER ? 'super/login.php' : 'login.php') . '.');
            redirect('super/admins.php');
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                $errors[] = 'That username is already taken.';
            } else {
                error_log('Adding an admin failed: ' . $e->getMessage());
                $errors[] = 'Saving failed.';
            }
        }
    }
}

$admins = Db::all(
    'SELECT id, username, display_name, role, is_active, last_login_at, created_at FROM admin_users
      WHERE role IN (?, ?) ORDER BY role = ? DESC, is_active DESC, username',
    [ROLE_SUPER, ROLE_ADMIN, ROLE_SUPER]
);
$editors = (int)Db::value('SELECT COUNT(*) FROM admin_users WHERE role = ?', [ROLE_EDITOR]);
$currentId = (int)(Auth::user()['id'] ?? 0);

$pageTitle = 'Admins';
$area      = AREA_SUPER;
$navKey    = 'super-admins';
require __DIR__ . '/../includes/header.php';
?>

<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<div class="panel">
    <div class="panel-head">Add an admin</div>
    <div class="panel-body">
        <form method="post" action="admins.php" autocomplete="off">
            <?= csrf_field() ?>
            <div class="field-row">
                <div class="form-group">
                    <label class="form-label" for="a-user">Username</label>
                    <input type="text" id="a-user" name="username" class="form-control" value="<?= e($form['username']) ?>" required
                           placeholder="for example sanjeev@pn.com">
                </div>
                <div class="form-group">
                    <label class="form-label" for="a-name">Display name</label>
                    <input type="text" id="a-name" name="display_name" class="form-control" value="<?= e($form['display_name']) ?>" placeholder="Optional">
                </div>
                <div class="form-group">
                    <label class="form-label" for="a-role">Role</label>
                    <select id="a-role" name="role" class="form-control">
                        <option value="<?= e(ROLE_ADMIN) ?>" <?= $form['role'] === ROLE_ADMIN ? 'selected' : '' ?>>Admin — results, marking, students</option>
                        <option value="<?= e(ROLE_SUPER) ?>" <?= $form['role'] === ROLE_SUPER ? 'selected' : '' ?>>Super admin — everything</option>
                    </select>
                </div>
            </div>
            <div class="field-row">
                <div class="form-group">
                    <label class="form-label" for="a-pass">Password</label>
                    <input type="password" id="a-pass" name="password" class="form-control" required minlength="<?= ADMIN_MIN_PASSWORD ?>" autocomplete="new-password">
                    <p class="hint">At least <?= ADMIN_MIN_PASSWORD ?> characters. Give it to them privately; they can change it later.</p>
                </div>
                <div class="form-group">
                    <label class="form-label" for="a-pass2">Password again</label>
                    <input type="password" id="a-pass2" name="password_again" class="form-control" required autocomplete="new-password">
                </div>
            </div>
            <p class="hint">Admins: <?= e(StaffLimit::usage(ROLE_ADMIN)) ?><?= StaffLimit::full(ROLE_ADMIN) ? ' — full; a new super admin can still be added' : '' ?>.</p>
            <button type="submit" class="btn btn-primary">Add admin</button>
        </form>
    </div>
</div>

<div class="panel" id="limits">
    <div class="panel-head">Staff limits</div>
    <div class="panel-body">
        <form method="post" action="admins.php">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="limits">
            <div class="field-row">
                <div class="form-group">
                    <label class="form-label" for="l-admins">Most active admins</label>
                    <input type="number" id="l-admins" name="max_admins" class="form-control" min="0" max="<?= StaffLimit::MAX_VALUE ?>" step="1"
                           value="<?= e($limitForm['admins']) ?>" placeholder="No limit">
                    <p class="hint">Now <?= e(StaffLimit::usage(ROLE_ADMIN)) ?>.</p>
                </div>
                <div class="form-group">
                    <label class="form-label" for="l-editors">Most active editors</label>
                    <input type="number" id="l-editors" name="max_editors" class="form-control" min="0" max="<?= StaffLimit::MAX_VALUE ?>" step="1"
                           value="<?= e($limitForm['editors']) ?>" placeholder="No limit">
                    <p class="hint">Now <?= e(StaffLimit::usage(ROLE_EDITOR)) ?>.</p>
                </div>
            </div>
            <p class="hint">For a client whose package includes a set number of staff. Empty means no limit. Super admins are never counted. Lowering a limit switches nobody off; it only stops new accounts until enough are disabled.</p>
            <button type="submit" class="btn">Save limits</button>
        </form>
    </div>
</div>

<div class="panel">
    <div class="panel-head panel-head-split">
        <span>Admins and super admins · <?= count($admins) ?></span>
        <a class="btn btn-sm" href="<?= e(url('admin/staff.php')) ?>">All staff, including <?= $editors ?> editor<?= $editors === 1 ? '' : 's' ?></a>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Username</th><th>Display name</th><th>Role</th><th>Status</th><th>Added</th><th>Last signed in</th><th class="actions"></th></tr></thead>
            <tbody>
            <?php foreach ($admins as $a): ?>
                <tr>
                    <td>
                        <span class="cell-main"><?= e($a['username']) ?></span>
                        <?php if ((int)$a['id'] === $currentId): ?><span class="pill">You</span><?php endif; ?>
                    </td>
                    <td><?= e($a['display_name'] ?: '—') ?></td>
                    <td><span class="pill <?= $a['role'] === ROLE_SUPER ? 'pill-warn' : 'pill-live' ?>"><?= $a['role'] === ROLE_SUPER ? 'Super admin' : 'Admin' ?></span></td>
                    <td><span class="pill <?= $a['is_active'] ? 'pill-ok' : 'pill-warn' ?>"><?= $a['is_active'] ? 'Active' : 'Disabled' ?></span></td>
                    <td><?= e(fmt_datetime($a['created_at'])) ?></td>
                    <td><?= $a['last_login_at'] ? e(fmt_datetime($a['last_login_at'])) : '<span class="cell-sub">Never</span>' ?></td>
                    <td class="actions"><a class="btn btn-sm" href="<?= e(url('admin/staff.php?edit=' . (int)$a['id'])) ?>">Edit</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
