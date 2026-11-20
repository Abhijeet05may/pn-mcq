<?php
/**
 * An institute teacher's own profile (migration 043): name, mobile, one
 * line about them, and their password. The email (where sign-in codes go)
 * and the role are the admin's to change; the batches are shown, not set.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);

$me = Auth::user();
$id = (int)$me['id'];
$row = Db::one('SELECT username, display_name, email, phone, about FROM admin_users WHERE id = ?', [$id]);
$errors = [];
$form = ['display_name' => (string)($row['display_name'] ?? ''), 'phone' => (string)($row['phone'] ?? ''), 'about' => (string)($row['about'] ?? '')];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'details') {
        $form = [
            'display_name' => trim((string)preg_replace('/\s+/u', ' ', (string)($_POST['display_name'] ?? ''))),
            'phone' => trim((string)($_POST['phone'] ?? '')),
            'about' => trim((string)preg_replace('/\s+/u', ' ', (string)($_POST['about'] ?? ''))),
        ];
        if ($form['display_name'] === '' || mb_strlen($form['display_name']) > 120) {
            $errors[] = 'Give your name, up to 120 characters.';
        }
        try {
            $form['phone'] = (string)Validate::phone($form['phone']);
        } catch (RuntimeException $e) {
            $errors[] = $e->getMessage();
        }
        if (mb_strlen($form['about']) > 255) {
            $errors[] = 'The line about you can be up to 255 characters.';
        }
        if (!$errors) {
            Db::update('admin_users', [
                'display_name' => $form['display_name'],
                'phone' => $form['phone'] !== '' ? $form['phone'] : null,
                'about' => $form['about'] !== '' ? $form['about'] : null,
            ], 'id = ?', [$id]);
            flash('Your details are saved.');
            redirect('teacher/profile.php');
        }
    } elseif ($action === 'password') {
        $hash = (string)Db::value('SELECT password_hash FROM admin_users WHERE id = ?', [$id]);
        $new = (string)($_POST['new_password'] ?? '');
        if (!password_verify((string)($_POST['current_password'] ?? ''), $hash)) {
            $errors[] = 'Your current password is not right.';
        } elseif (strlen($new) < MIN_PASSWORD_LEN) {
            $errors[] = 'The new password needs at least ' . MIN_PASSWORD_LEN . ' characters.';
        } elseif ($new !== (string)($_POST['confirm_password'] ?? '')) {
            $errors[] = 'The two new passwords are not the same.';
        } else {
            Db::update('admin_users', ['password_hash' => password_hash($new, PASSWORD_DEFAULT)], 'id = ?', [$id]);
            flash('Your password is changed. Use it next time you sign in.');
            redirect('teacher/profile.php');
        }
    }
}

$batches = Batch::ofTeacher($id);

$pageTitle = 'My profile';
$area      = AREA_TEACHER;
$navKey    = 'teacher-profile';
require __DIR__ . '/../includes/header.php';
?>
<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<div class="panel">
    <div class="panel-head">Your details</div>
    <div class="panel-body">
        <form method="post" action="profile.php">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="details">
            <div class="field-row">
                <div class="form-group grow-2">
                    <label class="form-label" for="p-name">Name</label>
                    <input type="text" id="p-name" name="display_name" class="form-control" maxlength="120" required value="<?= e($form['display_name']) ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="p-phone">Mobile <span class="cell-sub">optional</span></label>
                    <input type="tel" id="p-phone" name="phone" class="form-control" maxlength="10" inputmode="numeric" placeholder="10 digits" value="<?= e($form['phone']) ?>">
                </div>
            </div>
            <div class="form-group">
                <label class="form-label" for="p-about">About you <span class="cell-sub">optional, one line for staff</span></label>
                <input type="text" id="p-about" name="about" class="form-control" maxlength="255" placeholder="e.g. Physics, 8 years" value="<?= e($form['about']) ?>">
            </div>
            <p class="hint">Username: <b><?= e((string)$row['username']) ?></b> · Email: <b><?= e((string)($row['email'] ?: 'none')) ?></b>. The admin changes these. Students never see your mobile or email.</p>
            <button type="submit" class="btn btn-primary">Save details</button>
        </form>
    </div>
</div>

<div class="panel">
    <div class="panel-head">Change your password</div>
    <div class="panel-body">
        <form method="post" action="profile.php" autocomplete="off">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="password">
            <div class="field-row">
                <div class="form-group">
                    <label class="form-label" for="p-cur">Current password</label>
                    <input type="password" id="p-cur" name="current_password" class="form-control" required autocomplete="current-password">
                </div>
                <div class="form-group">
                    <label class="form-label" for="p-new">New password</label>
                    <input type="password" id="p-new" name="new_password" class="form-control" required minlength="<?= MIN_PASSWORD_LEN ?>" autocomplete="new-password">
                </div>
                <div class="form-group">
                    <label class="form-label" for="p-conf">New password again</label>
                    <input type="password" id="p-conf" name="confirm_password" class="form-control" required minlength="<?= MIN_PASSWORD_LEN ?>" autocomplete="new-password">
                </div>
            </div>
            <button type="submit" class="btn">Change password</button>
        </form>
    </div>
</div>

<div class="panel">
    <div class="panel-head">Your batches</div>
    <div class="panel-body">
        <?php if (!$batches): ?>
            <span class="cell-sub">None yet. The admin puts you on your batches.</span>
        <?php else: ?>
            <ul style="margin: 0; padding-left: 18px;">
                <?php foreach ($batches as $b): ?>
                    <li><?= e((string)$b['name']) ?> · <?= e((string)$b['subjects']) ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
