<?php
/**
 * A teacher user's own account (lib/Tutor.php): a copy of what is kept about
 * them, and deleting the account (type DELETE).
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/tutor_shell.php';

$tutor = Tutor::requireTutor();
$id = (int)$tutor['id'];
$error = null;

if (($_GET['download'] ?? '') === '1') {
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="my-teacher-account.json"');
    header('Cache-Control: private, no-store');
    echo json_encode(Tutor::export($id), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (trim((string)($_POST['confirm'] ?? '')) === 'DELETE') {
        Tutor::deleteSelf($id);
        session_regenerate_id(true);
        flash('Your teacher account is deleted.');
        redirect('tutor/login.php');
    }
    $error = 'Type DELETE in capitals to delete your account.';
}
tutor_open('My account', $tutor, 'account');
?>
<h1 style="margin: 0;">My account</h1>
<div class="t-two">
<section class="s-card">
    <div class="s-label">Your details</div>
    <ul class="t-list" style="margin-top: 8px;">
        <li><span>Name</span><b><?= e((string)$tutor['name']) ?></b></li>
        <li><span>Email</span><b><?= e((string)$tutor['email']) ?></b></li>
        <?php if ($tutor['phone']): ?><li><span>Mobile</span><b><?= e((string)$tutor['phone']) ?></b></li><?php endif; ?>
        <li><span>Since</span><b><?= e(date('j M Y', (int)strtotime((string)$tutor['created_at']))) ?></b></li>
    </ul>
    <a class="s-btn quiet" href="<?= e(url('tutor/account.php?download=1')) ?>" style="margin-top: 10px;">Download what is kept about me</a>
</section>
<section class="s-card">
    <div class="s-label">Delete my teacher account</div>
    <p class="s-small">Your account and logo are deleted at once. A student account with the same email is not touched.</p>
    <?php if ($error): ?><div class="notice notice-error" role="alert"><?= e($error) ?></div><?php endif; ?>
    <form method="post" action="<?= e(url('tutor/account.php')) ?>" style="display: flex; gap: 8px; flex-wrap: wrap; align-items: center;">
        <?= csrf_field() ?>
        <input type="text" name="confirm" class="s-input" placeholder="Type DELETE" style="max-width: 180px;" aria-label="Type DELETE to confirm">
        <button type="submit" class="s-btn danger">Delete my account</button>
    </form>
</section>
</div>
<?php tutor_close(); ?>
