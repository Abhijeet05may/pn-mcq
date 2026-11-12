<?php
/**
 * Which features each kind of student gets (lib/Access.php): one column
 * per kind (guest, free user, institute student; each paid plan once plans
 * exist), one row per feature. The admin decides; nothing is fixed in code
 * but the starting values. One student's own values are on their Edit page.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

$audiences = Access::BASE;
// Each paid plan is a column of its own (admin/plans.php).
foreach (Plans::all() as $p) {
    $audiences['plan:' . (int)$p['id']] = $p['name'] . ' (' . Plans::money(Plans::price($p)) . ')' . ($p['is_active'] ? '' : ' · off');
}
$who = (string)(Auth::user()['name'] ?? 'Admin');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'save') {
        foreach (array_keys($audiences) as $aud) {
            // Only a column the form sent: a plan added in another tab since
            // this page was opened must not be wiped by a form without it.
            if (!isset($_POST['v'][$aud]) || !is_array($_POST['v'][$aud])) {
                continue;
            }
            $values = (array)$_POST['v'][$aud];
            // Every feature of a column is written, so what the page showed is what is saved.
            $full = [];
            foreach (Access::FEATURES as $f => [, $kind, $accountsOnly]) {
                if ($aud === 'guest' && $accountsOnly) {
                    continue;
                }
                $full[$f] = $kind === 'bool' ? (($values[$f] ?? '0') === '1' ? '1' : '0') : (string)($values[$f] ?? '');
            }
            Access::save($aud, $full, $who);
        }
        flash('Saved. Students see the change on their next page.');
    } elseif ($action === 'defaults' && isset($audiences[$_POST['audience'] ?? ''])) {
        // A plan starts again from what an institute student has.
        Access::save((string)$_POST['audience'], [], $who);
        flash($audiences[$_POST['audience']] . ': back to the starting values.');
    }
    redirect('admin/access.php');
}

// Each column as its own audience: what is saved, else the starting value.
$values = [];
foreach (array_keys($audiences) as $aud) {
    foreach (array_keys(Access::FEATURES) as $f) {
        $values[$aud][$f] = Access::audienceValue($aud, $f);
    }
}

$pageTitle = 'Feature access';
$area      = AREA_ADMIN;
$navKey    = 'access';
require __DIR__ . '/../includes/header.php';
?>
<style>
    .access-table td, .access-table th { vertical-align: middle; }
    .access-table input[type="number"] { width: 100px; }
    .access-table select { min-width: 90px; }
    .access-table .na { color: var(--text-faint); }
</style>

<div class="panel">
    <div class="panel-head">What each kind of student gets</div>
    <div class="panel-body">
        <p>Each column is a kind of student: a <strong>guest</strong> (no account), a <strong>free user</strong> (made their own account), an <strong>institute student</strong> (one you assign), and each <a href="<?= e(url('admin/plans.php')) ?>">paid plan</a>. A free user who buys a plan gets that plan's column while it lasts. For a number, leave the box empty for no limit, or type 0 to switch it off.</p>
        <p class="hint">These are checked on the server every time, so a switched-off feature cannot be reached by typing its address. To give one student something different, open them under Students.</p>
        <form method="post" action="access.php">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <div class="table-wrap">
                <table class="table access-table">
                    <thead>
                        <tr><th>Feature</th><?php foreach ($audiences as $label): ?><th><?= e($label) ?></th><?php endforeach; ?></tr>
                    </thead>
                    <tbody>
                    <?php foreach (Access::FEATURES as $f => [$label, $kind, $accountsOnly]): ?>
                        <tr>
                            <td><?= e($label) ?></td>
                            <?php foreach (array_keys($audiences) as $aud): $v = $values[$aud][$f]; $id = 'a-' . $aud . '-' . $f; ?>
                                <td>
                                    <?php if ($aud === 'guest' && $accountsOnly): ?>
                                        <span class="na" title="Needs an account">—</span>
                                    <?php elseif ($kind === 'bool'): ?>
                                        <select id="<?= e($id) ?>" name="v[<?= e($aud) ?>][<?= e($f) ?>]" class="form-control" aria-label="<?= e($label . ': ' . $audiences[$aud]) ?>">
                                            <option value="1" <?= $v ? 'selected' : '' ?>>On</option>
                                            <option value="0" <?= $v ? '' : 'selected' ?>>Off</option>
                                        </select>
                                    <?php else: ?>
                                        <input type="number" id="<?= e($id) ?>" name="v[<?= e($aud) ?>][<?= e($f) ?>]" class="form-control" min="0" max="100000"
                                               value="<?= $v === null ? '' : (int)$v ?>" placeholder="No limit" aria-label="<?= e($label . ': ' . $audiences[$aud]) ?>">
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="row" style="margin-top: var(--space-3);">
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>

<div class="panel">
    <div class="panel-head">Start again</div>
    <div class="panel-body">
        <p class="hint">Puts one column back to the values it started with.</p>
        <div style="display: flex; gap: var(--space-2); flex-wrap: wrap;">
            <?php foreach ($audiences as $aud => $label): ?>
                <form method="post" action="access.php" onsubmit="return confirm('Put <?= e($label) ?> back to the starting values?');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="defaults">
                    <input type="hidden" name="audience" value="<?= e($aud) ?>">
                    <button type="submit" class="btn btn-sm"><?= e($label) ?></button>
                </form>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
