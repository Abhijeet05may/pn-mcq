<?php
/**
 * A teacher user's own details (lib/Tutor.php): their name, mobile and a line
 * about what they teach. The email is their sign-in and is not changed here.
 * What prints on their papers (institute, logo, layout) is Paper design
 * (tutor/design.php, 1.80.0).
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/tutor_shell.php';

$tutor = Tutor::requireTutor();
$id = (int)$tutor['id'];
$form = array_intersect_key($tutor, array_flip(['name', 'phone', 'about']));
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        // A logo or institute posted from an older page goes to Paper design's own savers, never lost.
        $form = array_merge($form, array_intersect_key($_POST, $form));
        Tutor::update($id, $form);
        flash('Saved.', 'success');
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
        <p class="th-note" style="margin: 4px 0 12px;">The institute's name, logo and layout of your papers are under Paper design.</p>
        <?= tutor_paper_preview($tutor) ?>
        <a class="s-btn quiet sm" href="<?= e(url('tutor/design.php')) ?>" style="margin-top: 12px;"><?= tutor_icon('design') ?> Paper design</a>
    </section>
</aside>
<div class="s-split-main">
<section class="s-card">
    <?php if ($error): ?><div class="notice notice-error" role="alert"><?= e($error) ?></div><?php endif; ?>
    <form method="post" action="<?= e(url('tutor/profile.php')) ?>">
        <?= csrf_field() ?>
        <div class="t-grid2">
        <div class="t-field"><label for="p-name">Your name</label><input type="text" id="p-name" name="name" class="s-input" maxlength="80" required data-rule="name" value="<?= e((string)$form['name']) ?>"></div>
        <div class="t-field"><label for="p-phone">Mobile <span class="s-small s-muted">optional</span></label><input type="tel" id="p-phone" name="phone" class="s-input" maxlength="10" inputmode="numeric" data-rule="mobile" value="<?= e((string)$form['phone']) ?>"></div>
        </div>
        <div class="t-field"><label for="p-about">What you teach <span class="s-small s-muted">optional</span></label><input type="text" id="p-about" name="about" class="s-input" maxlength="500" value="<?= e((string)$form['about']) ?>"></div>
        <p class="s-small s-muted">Email: <?= e((string)$tutor['email']) ?> (your sign-in; it cannot be changed here).</p>
        <button type="submit" class="s-btn">Save</button>
    </form>
</section>
</div>
</div>
<?php tutor_close(); ?>
