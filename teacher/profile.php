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
$row = Db::one('SELECT * FROM admin_users WHERE id = ?', [$id]);
unset($row['password_hash']);
$extras = StaffProfile::ready();
$errors = [];
$form = ['display_name' => (string)($row['display_name'] ?? ''), 'phone' => (string)($row['phone'] ?? ''), 'about' => (string)($row['about'] ?? ''),
    'qualification' => (string)($row['qualification'] ?? '')];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'details') {
        $form = [
            'display_name' => trim((string)preg_replace('/\s+/u', ' ', (string)($_POST['display_name'] ?? ''))),
            'phone' => trim((string)($_POST['phone'] ?? '')),
            'about' => trim((string)preg_replace('/\s+/u', ' ', (string)($_POST['about'] ?? ''))),
            'qualification' => trim((string)preg_replace('/\s+/u', ' ', (string)($_POST['qualification'] ?? ''))),
        ];
        if (mb_strlen($form['qualification']) > 190) {
            $errors[] = 'The qualification can be up to 190 characters.';
        }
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
            ] + ($extras ? ['qualification' => $form['qualification'] !== '' ? $form['qualification'] : null] : []), 'id = ?', [$id]);
            if ($extras) {
                try {
                    if (!empty($_POST['photo_remove'])) {
                        StaffProfile::removePhoto($id);
                    } else {
                        StaffProfile::setPhoto($id, $_FILES['photo'] ?? null);
                    }
                } catch (InvalidArgumentException $e) {
                    flash($e->getMessage(), 'error');
                    redirect('teacher/profile.php');
                }
            }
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
        <form method="post" action="profile.php" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="details">
            <?php if ($extras): ?>
                <div style="display: flex; gap: var(--space-4); align-items: center; flex-wrap: wrap; margin-bottom: var(--space-3);">
                    <?php if (!empty($row['photo'])): ?><img src="<?= e(image_url((string)$row['photo'])) ?>" alt="Your photo" style="width: 72px; height: 72px; object-fit: cover; border-radius: 50%; border: 1px solid var(--border);"><?php endif; ?>
                    <div class="form-group" style="margin: 0;">
                        <label class="form-label" for="p-photo">Photo <span class="cell-sub">JPG, PNG or WEBP, up to 2 MB; staff only</span></label>
                        <input type="file" id="p-photo" name="photo" class="form-control" accept="image/jpeg,image/png,image/webp">
                        <?php if (!empty($row['photo'])): ?><label class="check-inline"><input type="checkbox" name="photo_remove" value="1"> <span>Remove my photo</span></label><?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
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
            <?php if ($extras): ?>
                <div class="form-group">
                    <label class="form-label" for="p-qual">Qualification <span class="cell-sub">optional</span></label>
                    <input type="text" id="p-qual" name="qualification" class="form-control" maxlength="190" placeholder="e.g. M.Sc. Physics, B.Ed." value="<?= e($form['qualification']) ?>">
                </div>
                <p class="hint">
                    Staff ID: <b><?= e((string)($row['staff_code'] ?: 'not set')) ?></b>
                    · Joined: <b><?= !empty($row['joined_on']) ? e(date('j M Y', (int)strtotime((string)$row['joined_on']))) : 'not set' ?></b>
                    · <?= e(StaffProfile::EMPLOYMENT[$row['employment'] ?? ''] ?? 'Employment not set') ?>
                    <?php if (Branch::on() && ($brs = Branch::ofStaff($id))): ?> · Branch: <b><?= e(implode(', ', array_map(static fn($b) => Branch::name($b), $brs))) ?></b><?php endif; ?>
                </p>
            <?php endif; ?>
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
