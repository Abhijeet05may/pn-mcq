<?php
/**
 * Every parent and guardian with an account (lib/Guardian.php, migration
 * 054), kept to the admin's branches by their children's. Parents are added
 * and taken off on the student's own page.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('parents');

$q = trim((string)($_GET['q'] ?? ''));
$list = Guardian::ready() ? Guardian::all($q) : [];

$pageTitle = 'Parents';
$navKey    = 'parents';
require __DIR__ . '/../includes/header.php';
?>
<div class="panel">
    <div class="panel-body">
        <form method="get" action="parents.php" class="field-row" style="align-items: flex-end;">
            <div class="form-group grow-2">
                <label class="form-label" for="p-q">Parent or student</label>
                <input type="search" id="p-q" name="q" class="form-control" maxlength="80" value="<?= e($q) ?>" placeholder="Name, email or roll number">
            </div>
            <div class="form-group"><button type="submit" class="btn">Search</button></div>
        </form>
    </div>
</div>

<div class="panel">
    <div class="panel-head"><?= count($list) ?> parent<?= count($list) === 1 ? '' : 's' ?></div>
    <?php if (!$list): ?>
        <div class="panel-body"><span class="cell-sub"><?= $q !== '' ? 'None match.' : 'No parent has an account yet. Add one on a student\'s page, under Parents and guardians.' ?></span></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Parent</th><th>Email</th><th>Mobile</th><th>Children</th><th>Last sign-in</th></tr></thead>
                <tbody>
                <?php foreach ($list as $p): ?>
                    <tr>
                        <td class="cell-main"><?= e((string)$p['name']) ?></td>
                        <td><?= e((string)$p['email']) ?></td>
                        <td><?= $p['phone'] ? e((string)$p['phone']) : '<span class="cell-sub">—</span>' ?></td>
                        <td><?= e((string)$p['children']) ?></td>
                        <td><?= $p['last_login_at'] ? e(fmt_datetime((string)$p['last_login_at'])) : '<span class="cell-sub">Not yet</span>' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
