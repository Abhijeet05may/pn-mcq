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
$form = ['username' => '', 'display_name' => '', 'email' => '', 'role' => ROLE_ADMIN];

$limitForm = [
    'admins'  => (string)get_setting(StaffLimit::ROLES[ROLE_ADMIN]),
    'editors' => (string)get_setting(StaffLimit::ROLES[ROLE_EDITOR]),
    'teachers' => (string)get_setting(StaffLimit::ROLES[ROLE_TEACHER]),
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'limits') {
    csrf_check();
    $limitForm = ['admins' => trim((string)($_POST['max_admins'] ?? '')), 'editors' => trim((string)($_POST['max_editors'] ?? '')),
        'teachers' => trim((string)($_POST['max_teachers'] ?? ''))];
    $errors = StaffLimit::save($limitForm['admins'], $limitForm['editors'], $limitForm['teachers']);
    if (!$errors) {
        flash('Staff limits saved.', 'success');
        redirect('super/admins.php');
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $form = [
        'username'     => trim((string)($_POST['username'] ?? '')),
        'display_name' => trim((string)($_POST['display_name'] ?? '')),
        'email'        => mb_strtolower(trim((string)($_POST['email'] ?? ''))),
        // Only these two can be made here; editors are added on the Staff page.
        'role'         => ($_POST['role'] ?? '') === ROLE_SUPER ? ROLE_SUPER : ROLE_ADMIN,
    ];
    $password = (string)($_POST['password'] ?? '');

    if ($form['username'] === '') {
        $errors[] = 'A username is required.';
    } elseif (!preg_match('/^[A-Za-z0-9._@\-]{3,60}$/', $form['username'])) {
        $errors[] = 'Use 3 to 60 letters, digits, dots, dashes, underscores or @ for the username.';
    }
    if ($form['email'] !== '' && (mb_strlen($form['email']) > 190 || !filter_var($form['email'], FILTER_VALIDATE_EMAIL))) {
        $errors[] = 'That email address does not look right.';
    } elseif ($form['email'] === '' && StaffLogin::twoStepOn()) {
        $errors[] = 'An email is needed: staff sign in with a code sent to it.';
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
                'email'         => $form['email'] !== '' ? $form['email'] : null,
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
$lastSeen = StaffLogin::lastSignIns();
$supers = count(array_filter($admins, static fn($a) => $a['role'] === ROLE_SUPER && (int)$a['is_active']));
$currentId = (int)(Auth::user()['id'] ?? 0);
$failed = $errors ? ((($_POST['action'] ?? '') === 'limits') ? 'limits' : 'add') : '';
$limitText = static function (string $role): string {
    $max = StaffLimit::max($role);
    return $max === null ? 'No limit' : 'Up to ' . $max;
};

$pageTitle = 'Admins';
$area      = AREA_SUPER;
$navKey    = 'super-admins';
require __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/popup.php';
?>
<?= pp_assets() ?>
<style>
    .ad-who { display: flex; align-items: center; gap: var(--space-3); }
    .ad-av { flex: 0 0 auto; display: grid; place-items: center; width: 36px; height: 36px; border-radius: 50%; background: var(--accent-soft); color: var(--accent); font-weight: 700; }
    .ad-av.is-super { background: var(--state-warning-soft); color: var(--state-warning); }
    .ad-who b { display: block; color: var(--text-primary); font-weight: 600; }
    .ad-who small { display: block; font-size: 12px; color: var(--text-muted); font-family: var(--font-mono); }
    .ad-off td { opacity: .6; }
    .ad-off td.actions { opacity: 1; }
    .ps-fig.is-full { border-color: var(--state-warning); }
    .ad-roles { display: grid; gap: var(--space-2); }
    .ad-role { position: relative; display: block; margin: 0; cursor: pointer; font-weight: 400; }
    .ad-role input { position: absolute; opacity: 0; width: 1px; height: 1px; }
    .ad-role > span { display: block; padding: var(--space-3) var(--space-4); border: 1px solid var(--border); border-radius: var(--radius); }
    .ad-role b { display: block; color: var(--text-primary); font-size: 14px; }
    .ad-role small { color: var(--text-muted); font-size: 13px; }
    .ad-role input:checked + span { border-color: var(--accent); box-shadow: 0 0 0 1px var(--accent); background: var(--accent-soft); }
    .ad-role input:focus-visible + span { outline: 2px solid var(--accent); outline-offset: 2px; }
</style>

<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<div class="ps-head">
    <div class="grow">
        <h2>Admins and super admins</h2>
        <p>Add an admin here. Editing an account (its password, role or switching it off) is on the Staff page, where the rules about who may change whom are kept.</p>
    </div>
    <div class="ps-actions">
        <?= pp_button('limits', 'Staff limits', 'btn') ?>
        <?= pp_button('add', '+ Add an admin', 'btn btn-primary') ?>
    </div>
</div>

<div class="ps-figs">
    <div class="ps-fig"><b><?= $supers ?></b><span>Active super <?= $supers === 1 ? 'admin' : 'admins' ?> · never limited</span></div>
    <div class="ps-fig<?= StaffLimit::full(ROLE_ADMIN) ? ' is-full' : '' ?>"><b><?= StaffLimit::active(ROLE_ADMIN) ?></b><span>Admins: <?= e(StaffLimit::usage(ROLE_ADMIN)) ?><?= StaffLimit::full(ROLE_ADMIN) ? ' — full' : '' ?></span></div>
    <div class="ps-fig<?= StaffLimit::full(ROLE_EDITOR) ? ' is-full' : '' ?>"><b><?= StaffLimit::active(ROLE_EDITOR) ?></b><span>Editors: <?= e(StaffLimit::usage(ROLE_EDITOR)) ?><?= StaffLimit::full(ROLE_EDITOR) ? ' — full' : '' ?></span></div>
    <div class="ps-fig<?= StaffLimit::full(ROLE_TEACHER) ? ' is-full' : '' ?>"><b><?= StaffLimit::active(ROLE_TEACHER) ?></b><span>Teachers: <?= e(StaffLimit::usage(ROLE_TEACHER)) ?><?= StaffLimit::full(ROLE_TEACHER) ? ' — full' : '' ?></span></div>
</div>

<div class="panel">
    <div class="panel-head panel-head-split">
        <span>Admins and super admins · <?= count($admins) ?></span>
        <a class="btn btn-sm" href="<?= e(url('admin/staff.php')) ?>">All staff, including <?= $editors ?> editor<?= $editors === 1 ? '' : 's' ?></a>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Account</th><th>Role</th><th>Status</th><th>Added</th><th>Last signed in</th><th class="actions"></th></tr></thead>
            <tbody>
            <?php foreach ($admins as $a): $name = (string)($a['display_name'] ?: $a['username']); ?>
                <tr class="<?= $a['is_active'] ? '' : 'ad-off' ?>">
                    <td>
                        <div class="ad-who">
                            <span class="ad-av<?= $a['role'] === ROLE_SUPER ? ' is-super' : '' ?>" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($name, 0, 1))) ?></span>
                            <span><b><?= e($name) ?><?php if ((int)$a['id'] === $currentId): ?> <span class="pill">You</span><?php endif; ?></b><small><?= e($a['username']) ?></small></span>
                        </div>
                    </td>
                    <td><span class="pill <?= $a['role'] === ROLE_SUPER ? 'pill-warn' : 'pill-live' ?>"><?= $a['role'] === ROLE_SUPER ? 'Super admin' : 'Admin' ?></span></td>
                    <td><span class="pill <?= $a['is_active'] ? 'pill-ok' : 'pill-warn' ?>"><?= $a['is_active'] ? 'Active' : 'Disabled' ?></span></td>
                    <td><?= e(fmt_datetime($a['created_at'])) ?></td>
                    <td>
                        <?= $a['last_login_at'] ? e(fmt_datetime($a['last_login_at'])) : '<span class="cell-sub">Never</span>' ?>
                        <?php if (isset($lastSeen[(int)$a['id']]) && $lastSeen[(int)$a['id']]['ip'] !== ''): $lip = $lastSeen[(int)$a['id']]['ip']; ?>
                            <div class="cell-sub">from <a href="<?= e(url('super/staff_logins.php?ip=' . rawurlencode($lip))) ?>" style="font-family: var(--font-mono);"><?= e($lip) ?></a></div>
                        <?php endif; ?>
                    </td>
                    <td class="actions"><a class="btn btn-sm" href="<?= e(url('super/staff_logins.php?u=' . (int)$a['id'])) ?>">Sign-ins</a><?php if ($a['role'] === ROLE_ADMIN): ?> <a class="btn btn-sm" href="<?= e(url('admin/control_access.php?person=' . (int)$a['id'] . '#person')) ?>">Access</a><?php endif; ?> <a class="btn btn-sm" href="<?= e(url('admin/staff.php?edit=' . (int)$a['id'])) ?>">Edit</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?= pp_open('add', 'Add an admin', 'They sign in with this username and password; give it to them privately.', $failed === 'add') ?>
<form method="post" action="admins.php" autocomplete="off">
    <?= csrf_field() ?>
    <div class="pp-body">
        <div class="pp-grid">
            <div class="form-group">
                <label class="form-label" for="a-user">Username</label>
                <input type="text" id="a-user" name="username" class="form-control" value="<?= e($form['username']) ?>" required placeholder="for example sanjeev@pn.com">
                <span class="pp-sub">3 to 60 letters, digits, dots, dashes, underscores or @.</span>
            </div>
            <div class="form-group">
                <label class="form-label" for="a-name">Display name</label>
                <input type="text" id="a-name" name="display_name" class="form-control" value="<?= e($form['display_name']) ?>" placeholder="Optional">
            </div>
        </div>
        <div class="form-group">
            <label class="form-label" for="a-email">Email</label>
            <input type="email" id="a-email" name="email" class="form-control" value="<?= e($form['email']) ?>" maxlength="190" autocomplete="off" placeholder="Their own address"<?= StaffLogin::twoStepOn() ? ' required' : '' ?>>
            <span class="pp-sub"><?= StaffLogin::twoStepOn() ? 'Needed: every sign-in sends a code here.' : 'Where their sign-in code goes once sign-in codes are on (Staff security).' ?></span>
        </div>
        <div>
            <span class="form-label">Role</span>
            <div class="ad-roles" role="radiogroup" aria-label="Role">
                <label class="ad-role"><input type="radio" name="role" value="<?= e(ROLE_ADMIN) ?>"<?= $form['role'] === ROLE_ADMIN ? ' checked' : '' ?>><span><b>Admin</b><small>Results, marking, students and their details. Signs in at login.php. <?= e(StaffLimit::usage(ROLE_ADMIN)) ?><?= StaffLimit::full(ROLE_ADMIN) ? ' — full; a new super admin can still be added' : '' ?>.</small></span></label>
                <label class="ad-role"><input type="radio" name="role" value="<?= e(ROLE_SUPER) ?>"<?= $form['role'] === ROLE_SUPER ? ' checked' : '' ?>><span><b>Super admin</b><small>Everything, including app details, backups and other admins. Signs in at super/login.php.</small></span></label>
            </div>
        </div>
        <div class="pp-grid">
            <div class="form-group">
                <label class="form-label" for="a-pass">Password</label>
                <input type="password" id="a-pass" name="password" class="form-control" required minlength="<?= ADMIN_MIN_PASSWORD ?>" autocomplete="new-password">
                <span class="pp-sub">At least <?= ADMIN_MIN_PASSWORD ?> characters; they can change it later.</span>
            </div>
            <div class="form-group">
                <label class="form-label" for="a-pass2">Password again</label>
                <input type="password" id="a-pass2" name="password_again" class="form-control" required autocomplete="new-password">
            </div>
        </div>
        <p class="hint" style="margin: 0;">Editors are added on the <a href="<?= e(url('admin/staff.php')) ?>">Staff page</a>.</p>
    </div>
    <div class="pp-foot"><?= pp_cancel() ?><button type="submit" class="btn btn-primary">Add admin</button></div>
</form>
<?= pp_close() ?>

<?= pp_open('limits', 'Staff limits', 'For a client whose package includes a set number of staff.', $failed === 'limits', 'small') ?>
<form method="post" action="admins.php">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="limits">
    <div class="pp-body">
        <div class="form-group">
            <label class="form-label" for="l-admins">Most active admins</label>
            <input type="number" id="l-admins" name="max_admins" class="form-control" min="0" max="<?= StaffLimit::MAX_VALUE ?>" step="1" value="<?= e($limitForm['admins']) ?>" placeholder="No limit">
            <span class="pp-sub">Now <?= e(StaffLimit::usage(ROLE_ADMIN)) ?>.</span>
        </div>
        <div class="form-group">
            <label class="form-label" for="l-editors">Most active editors</label>
            <input type="number" id="l-editors" name="max_editors" class="form-control" min="0" max="<?= StaffLimit::MAX_VALUE ?>" step="1" value="<?= e($limitForm['editors']) ?>" placeholder="No limit">
            <span class="pp-sub">Now <?= e(StaffLimit::usage(ROLE_EDITOR)) ?>.</span>
        </div>
        <div class="form-group">
            <label class="form-label" for="l-teachers">Most active teachers</label>
            <input type="number" id="l-teachers" name="max_teachers" class="form-control" min="0" max="<?= StaffLimit::MAX_VALUE ?>" step="1" value="<?= e($limitForm['teachers']) ?>" placeholder="No limit">
            <span class="pp-sub">Now <?= e(StaffLimit::usage(ROLE_TEACHER)) ?>.</span>
        </div>
        <p class="hint" style="margin: 0;">Empty means no limit. Super admins are never counted. Lowering a limit switches nobody off; it only stops new accounts until enough are disabled.</p>
    </div>
    <div class="pp-foot"><?= pp_cancel() ?><button type="submit" class="btn btn-primary">Save limits</button></div>
</form>
<?= pp_close() ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
