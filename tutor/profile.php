<?php
/**
 * A teacher user's own details (lib/Tutor.php): name, the institute and logo
 * printed on their papers, mobile and a line about what they teach. The
 * email is their sign-in and is not changed here.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/tutor_shell.php';

$tutor = Tutor::requireTutor();
$id = (int)$tutor['id'];
$form = array_intersect_key($tutor, array_flip(['name', 'institute_name', 'phone', 'about']));
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        if (($_POST['action'] ?? '') === 'remove_logo') {
            Tutor::removeLogo($id);
            flash('Logo removed.');
            redirect('tutor/profile.php');
        }
        $form = array_merge($form, array_intersect_key($_POST, $form));
        Tutor::update($id, $form);
        Tutor::setLogo($id, $_FILES['logo'] ?? null);
        flash('Saved.');
        redirect('tutor/profile.php');
    } catch (RuntimeException | InvalidArgumentException $e) {
        $error = error_text($e);
    }
}
tutor_open('My profile', $tutor, 'profile');
?>
<h1 style="margin: 0;">My profile</h1>
<div class="s-split">
<aside class="s-split-side stick" aria-label="On your papers">
    <section class="s-card">
        <div class="s-label">On your papers</div>
        <p class="th-note" style="margin: 4px 0 12px;">The name and logo here print at the top of every paper you make.</p>
        <?= tutor_paper_preview($tutor) ?>
    </section>
</aside>
<div class="s-split-main">
<section class="s-card">
    <?php if ($error): ?><div class="notice notice-error" role="alert"><?= e($error) ?></div><?php endif; ?>
    <form method="post" action="<?= e(url('tutor/profile.php')) ?>" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <div class="t-grid2">
        <div class="t-field"><label for="p-name">Your name</label><input type="text" id="p-name" name="name" class="s-input" maxlength="80" required data-rule="name" value="<?= e((string)$form['name']) ?>"></div>
        <div class="t-field"><label for="p-inst">Institute or school <span class="s-small s-muted">printed at the top of your papers</span></label><input type="text" id="p-inst" name="institute_name" class="s-input" maxlength="160" value="<?= e((string)$form['institute_name']) ?>"></div>
        <div class="t-field"><label for="p-phone">Mobile <span class="s-small s-muted">optional</span></label><input type="tel" id="p-phone" name="phone" class="s-input" maxlength="10" inputmode="numeric" data-rule="mobile" value="<?= e((string)$form['phone']) ?>"></div>
        <div class="t-field"><label for="p-about">What you teach <span class="s-small s-muted">optional</span></label><input type="text" id="p-about" name="about" class="s-input" maxlength="500" value="<?= e((string)$form['about']) ?>"></div>
        </div>
        <div class="t-field">
            <label for="p-logo">Logo <span class="s-small s-muted">JPG, PNG or WEBP, up to 1 MB</span></label>
            <?php if ($tutor['logo_path']): ?><img src="<?= e((string)image_url((string)$tutor['logo_path'])) ?>" alt="Your logo" style="max-height: 56px; max-width: 200px;"><?php endif; ?>
            <input type="file" id="p-logo" name="logo" class="s-input" accept=".jpg,.jpeg,.png,.webp">
        </div>
        <p class="s-small s-muted">Email: <?= e((string)$tutor['email']) ?> (your sign-in; it cannot be changed here).</p>
        <button type="submit" class="s-btn">Save</button>
    </form>
    <?php if ($tutor['logo_path']): ?>
        <form method="post" action="<?= e(url('tutor/profile.php')) ?>" style="margin-top: 10px;">
            <?= csrf_field() ?><input type="hidden" name="action" value="remove_logo">
            <button type="submit" class="s-btn quiet sm">Remove the logo</button>
        </form>
    <?php endif; ?>
</section>
</div>
</div>
<?php tutor_close(); ?>
