<?php
/**
 * A teacher user agrees to a changed Privacy Policy before going on
 * (lib/Tutor.php; Tutor::requireTutor() sends them here).
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/tutor_shell.php';

$tutor = Tutor::requireTutor(true);
if ($tutor['consent_version'] === Privacy::VERSION) {
    redirect('tutor/index.php');
}
$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (!empty($_POST['consent'])) {
        Tutor::agree((int)$tutor['id']);
        redirect('tutor/index.php');
    }
    $error = 'Tick the box to agree, or sign out.';
}
tutor_open('Our Privacy Policy has changed', $tutor, '');
?>
<h1 style="margin: 0;">Our Privacy Policy has changed</h1>
<section class="s-card">
    <p>Please read the <a href="<?= e(url('privacy.php')) ?>" target="_blank" rel="noopener">Privacy Policy</a> and the <a href="<?= e(url('terms.php')) ?>" target="_blank" rel="noopener">Terms</a> as they are now, and agree to go on.</p>
    <?php if ($error): ?><div class="notice notice-error" role="alert"><?= e($error) ?></div><?php endif; ?>
    <form method="post" action="<?= e(url('tutor/consent.php')) ?>">
        <?= csrf_field() ?>
        <label style="display: flex; gap: 8px; align-items: flex-start; margin-bottom: 12px;"><input type="checkbox" name="consent" value="1"> <span>I have read them and I agree.</span></label>
        <button type="submit" class="s-btn">Agree and go on</button>
    </form>
</section>
<?php tutor_close(); ?>
