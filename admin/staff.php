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

Auth::require(AREA_ADMIN);

const MIN_PASSWORD_LEN = 8;

$currentId = (int)($_SESSION['staff']['id'] ?? 0);
$editId    = (int)($_GET['edit'] ?? 0);
$errors    = [];

const ROLE_LABELS = [
    ROLE_EDITOR => 'Editor',
    ROLE_ADMIN  => 'Admin',
    ROLE_SUPER  => 'Super admin',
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
$grantable    = $isSuper ? [ROLE_EDITOR, ROLE_ADMIN, ROLE_SUPER] : [ROLE_EDITOR];
$mayEdit      = static fn(array $u): bool =>
    $isSuper || (int)$u['id'] === $currentId || $u['role'] === ROLE_EDITOR;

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
    'role'         => (string)($editUser['role'] ?? ROLE_EDITOR),
    'is_active'    => (int)($editUser['is_active'] ?? 1),
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    $id       = (int)($_POST['id'] ?? 0);
    $username = trim($_POST['username'] ?? '');
    $display  = trim($_POST['display_name'] ?? '');
    $isActive = (int)($_POST['is_active'] ?? 1) === 1 ? 1 : 0;
    $password = (string)($_POST['password'] ?? '');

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
        'role' => $role,
        'is_active' => $isActive,
    ];

    if ($username === '') {
        $errors[] = 'A username is required.';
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
            'role'         => $role,
            'is_active'    => $isActive,
        ];
        if ($password !== '') {
            $data['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
        }

        try {
            if ($id > 0) {
                Db::update('admin_users', $data, 'id = ?', [$id]);
                flash('Account updated.', 'success');
            } else {
                Db::insert('admin_users', $data);
                flash('Account created.', 'success');
            }
            redirect('admin/staff.php');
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

$users = Db::all('SELECT * FROM admin_users ORDER BY role DESC, username ASC');

$pageTitle = 'Staff accounts';
$area      = AREA_ADMIN;
$navKey    = 'staff';
require __DIR__ . '/../includes/header.php';

$isSelf = $form['id'] > 0 && $form['id'] === $currentId;
?>

<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<div class="panel">
    <div class="panel-head"><?= $form['id'] > 0 ? 'Edit account' : 'Add an account' ?></div>
    <div class="panel-body">
        <form method="post" action="staff.php">
            <?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= (int)$form['id'] ?>">

            <div class="field-row">
                <div class="form-group">
                    <label class="form-label" for="s-user">Username</label>
                    <input type="text" id="s-user" name="username" class="form-control"
                        value="<?= e($form['username']) ?>" required autocomplete="off">
                </div>
                <div class="form-group">
                    <label class="form-label" for="s-name">Display name</label>
                    <input type="text" id="s-name" name="display_name" class="form-control"
                        value="<?= e($form['display_name']) ?>">
                    <p class="hint">Optional. Shown in the header.</p>
                </div>
            </div>

            <div class="field-row">
                <div class="form-group">
                    <label class="form-label" for="s-role">Role</label>
                    <?php
                    $roleHelp = [
                        ROLE_EDITOR => 'Editor — question bank only',
                        ROLE_ADMIN  => 'Admin — results, marking and student details',
                        ROLE_SUPER  => 'Super admin — everything, including app details, backups and other admins',
                    ];
                    // Your own role is shown but fixed; otherwise only
                    // the roles you may hand out are offered.
                    $offered = $isSelf ? [$form['role']] : $grantable;
                    ?>
                    <select id="s-role" name="role" class="form-control" <?= $isSelf ? 'disabled' : '' ?>>
                        <?php foreach ($offered as $roleKey): ?>
                            <option value="<?= e($roleKey) ?>" <?= $form['role'] === $roleKey ? 'selected' : '' ?>>
                                <?= e($roleHelp[$roleKey] ?? $roleKey) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($isSelf): ?>
                        <p class="hint">You cannot change your own role.</p>
                    <?php elseif (!$isSuper): ?>
                        <p class="hint">An editor never sees a student's name, phone number or marks. Only the super admin can create an admin.</p>
                    <?php else: ?>
                        <p class="hint">An editor never sees a student's name, phone number or marks.</p>
                    <?php endif; ?>
                    <?php if (!$isSelf): ?>
                        <p class="hint">
                            Editors: <?= e(StaffLimit::usage(ROLE_EDITOR)) ?><?= StaffLimit::full(ROLE_EDITOR) ? ' — full' : '' ?>.
                            <?php if ($isSuper): ?>Admins: <?= e(StaffLimit::usage(ROLE_ADMIN)) ?><?= StaffLimit::full(ROLE_ADMIN) ? ' — full' : '' ?>.<?php endif; ?>
                        </p>
                    <?php endif; ?>
                </div>

                <div class="form-group">
                    <label class="form-label" for="s-active">Status</label>
                    <select id="s-active" name="is_active" class="form-control" <?= $isSelf ? 'disabled' : '' ?>>
                        <option value="1" <?= $form['is_active'] === 1 ? 'selected' : '' ?>>Active</option>
                        <option value="0" <?= $form['is_active'] === 0 ? 'selected' : '' ?>>Disabled</option>
                    </select>
                    <?php if ($isSelf): ?>
                        <input type="hidden" name="is_active" value="1">
                        <p class="hint">You cannot disable your own account.</p>
                    <?php endif; ?>
                </div>
            </div>

            <div class="form-group">
                <label class="form-label" for="s-pass">
                    Password<?= $form['id'] > 0 ? ' — leave blank to keep the current one' : '' ?>
                </label>
                <input type="password" id="s-pass" name="password" class="form-control"
                    autocomplete="new-password" <?= $form['id'] > 0 ? '' : 'required' ?>>
                <p class="hint">At least <?= MIN_PASSWORD_LEN ?> characters.</p>
            </div>

            <div class="row">
                <button type="submit" class="btn btn-primary">
                    <?= $form['id'] > 0 ? 'Update account' : 'Create account' ?>
                </button>
                <?php if ($form['id'] > 0): ?>
                    <a class="btn" href="staff.php">Cancel</a>
                <?php endif; ?>
            </div>

            <p class="hint">
                Disabling an account takes effect on that person's next page load —
                the role is re-read from the database on every request, not taken
                from whatever their session was given at sign-in.
            </p>
        </form>
    </div>
</div>

<div class="panel">
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th>Username</th>
                    <th>Display name</th>
                    <th>Role</th>
                    <th>Status</th>
                    <th>Last signed in</th>
                    <th class="actions">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($users as $u): ?>
                    <tr>
                        <td>
                            <span class="cell-main"><?= e($u['username']) ?></span>
                            <?php if ((int)$u['id'] === $currentId): ?>
                                <span class="pill">You</span>
                            <?php endif; ?>
                        </td>
                        <td><?= e($u['display_name'] ?: '—') ?></td>
                        <td>
                            <span class="pill <?= $u['role'] !== ROLE_EDITOR ? 'pill-live' : '' ?>">
                                <?= e(ROLE_LABELS[$u['role']] ?? $u['role']) ?>
                            </span>
                        </td>
                        <td>
                            <?php if ($u['is_active']): ?>
                                <span class="pill pill-ok">Active</span>
                            <?php else: ?>
                                <span class="pill pill-warn">Disabled</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($u['last_login_at']): ?>
                                <?= e(fmt_datetime($u['last_login_at'])) ?>
                            <?php else: ?>
                                <span class="cell-sub">Never</span>
                            <?php endif; ?>
                        </td>
                        <td class="actions">
                            <?php if ($mayEdit($u)): ?>
                                <a class="btn btn-sm" href="?edit=<?= (int)$u['id'] ?>">Edit</a>
                            <?php else: ?>
                                <span class="cell-sub">Super admin only</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>