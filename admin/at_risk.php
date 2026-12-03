<?php
/**
 * Students at risk (lib/AtRisk.php, release 1.65.0; decision F70): the
 * students of the admin's branches who need a look, each with the reasons,
 * and the limits that decide it. Reads only; the limits are the whole
 * institute's, so only an admin of every branch changes them. A fee reason
 * shows only to an admin who may open Institute fees.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('at_risk');
require_once __DIR__ . '/../includes/at_risk_view.php';

$me = Auth::user();
$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        AtRisk::saveLimits($me, $_POST);
        flash('Saved. The list follows the new limits.');
        redirect('admin/at_risk.php');
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    }
}

$batches = Db::all('SELECT b.id, b.name FROM batches b WHERE b.is_active = 1' . Branch::andIn('b') . ' ORDER BY b.name');
$batchId = (int)($_GET['batch'] ?? 0);
if (!in_array($batchId, array_map('intval', array_column($batches, 'id')), true)) {
    $batchId = 0;
}
$reason = (string)($_GET['reason'] ?? '');
$fees = Features::on('fees') && StaffAccess::allows('money.fees');
$reasons = array_values(array_filter(array_keys(AtRisk::REASONS), static fn($k) => $k !== 'fees' || $fees));
if (!in_array($reason, $reasons, true)) {
    $reason = '';
}
$list = AtRisk::forAdmin($me, $batchId);
$lim = AtRisk::limits();
$may = AtRisk::mayChange($me);

$pageTitle = 'Students at risk';
$area      = AREA_ADMIN;
$navKey    = 'at-risk';
require __DIR__ . '/../includes/header.php';
?>
<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<?php at_risk_render($list, $batches, $batchId, $reason, 'admin/at_risk.php', 'admin/student_edit.php', $reasons); ?>

<form method="post" action="at_risk.php" class="panel" id="limits"><div class="panel-body">
    <h2 style="font-size: 16px; margin: 0 0 var(--space-3);">Limits</h2>
    <?= csrf_field() ?>
    <div class="field-row" style="align-items: flex-end; flex-wrap: wrap;">
        <?php foreach (AtRisk::LIMITS as $k => [, , $lo, $hi, $label]):
            if ($k === 'fee_days' && !$fees) { ?><input type="hidden" name="fee_days" value="<?= (int)$lim['fee_days'] ?>"><?php continue; } ?>
            <div class="form-group"><label class="form-label" for="l-<?= e($k) ?>"><?= e($label) ?></label>
                <input type="number" id="l-<?= e($k) ?>" name="<?= e($k) ?>" class="form-control" min="<?= $lo ?>" max="<?= $hi ?>" value="<?= (int)$lim[$k] ?>" required <?= $may ? '' : 'disabled' ?>></div>
        <?php endforeach; ?>
    </div>
    <div class="form-group"><label class="check-inline"><input type="checkbox" name="weekly" value="1" <?= AtRisk::weeklyOn() ? 'checked' : '' ?> <?= $may ? '' : 'disabled' ?>>
        <span>Email the week's counts each Monday to admins and teachers who have an email on their account (no names in the email)</span></label></div>
    <?php if ($may): ?>
        <button type="submit" class="btn">Save limits</button>
    <?php endif; ?>
    <p class="cell-sub" style="margin-bottom: 0;">0 switches a reason off. Attendance counts once <?= AtRisk::MIN_CLASSES ?> classes are marked in those days; an average needs <?= AtRisk::MIN_PAPERS ?> papers; falling marks compare the last three papers with the three before. A student new to their batches is not held to "no test" before that many days.
        <?php if (!$may): ?> Only an admin of every branch changes the limits.<?php endif; ?></p>
</div></form>
<?php require __DIR__ . '/../includes/footer.php'; ?>
