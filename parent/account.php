<?php
/**
 * A parent's own account (lib/Guardian.php): their details, a copy of what
 * is kept about them, and deleting the account (their children's accounts
 * are not touched).
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/parent_shell.php';

$parent = Guardian::requireParent();
$pid = (int)$parent['id'];
$error = null;

if (($_GET['download'] ?? '') === '1') {
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="my-parent-account.json"');
    header('Cache-Control: private, no-store');
    echo json_encode(Guardian::export($pid), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (trim((string)($_POST['confirm'] ?? '')) === 'DELETE') {
        Guardian::deleteSelf($pid);
        session_regenerate_id(true);
        flash('Your parent account is deleted. Your child\'s account is as it was.');
        redirect('parent/login.php');
    }
    $error = 'Type DELETE in capitals to delete your account.';
}

$children = Guardian::children($pid);
parent_open('My account', $parent, $children, 0, 'account');
?>
<h1 style="margin: 0;">My account</h1>
<section class="s-card">
    <div class="s-label">Your details</div>
    <ul class="p-list" style="margin-top: 8px;">
        <li><span>Name</span><b><?= e((string)$parent['name']) ?></b></li>
        <li><span>Email</span><b><?= e((string)$parent['email']) ?></b></li>
        <?php if ($parent['phone']): ?><li><span>Mobile</span><b><?= e((string)$parent['phone']) ?></b></li><?php endif; ?>
        <li><span>Children</span><b><?= e(implode(', ', array_column($children, 'name'))) ?></b></li>
    </ul>
    <p class="s-small s-muted">To correct a detail or add a child, ask the institute. You sign in with a code sent to this email each time.</p>
    <a class="s-btn quiet" href="<?= e(url('parent/account.php?download=1')) ?>">Download what is kept about me</a>
</section>
<section class="s-card">
    <div class="s-label">Delete my parent account</div>
    <p class="s-small">Your account and its links to your children are deleted at once. Your children's own accounts, marks and work stay as they are.</p>
    <?php if ($error): ?><div class="notice notice-error" role="alert"><?= e($error) ?></div><?php endif; ?>
    <form method="post" action="<?= e(url('parent/account.php')) ?>" style="display: flex; gap: 8px; flex-wrap: wrap; align-items: center;">
        <?= csrf_field() ?>
        <input type="text" name="confirm" class="s-input" placeholder="Type DELETE" style="max-width: 180px;" aria-label="Type DELETE to confirm">
        <button type="submit" class="s-btn danger">Delete my account</button>
    </form>
</section>
<?php parent_close(); ?>
