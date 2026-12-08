<?php
/**
 * A teacher's leave (lib/Leave.php, decision F28): ask for it, see the
 * answer, withdraw a request still waiting or a leave not yet begun. The
 * admin puts a substitute on each class in those days.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/popup.php';

Auth::require(AREA_TEACHER);
Features::guard('leave');

$me = Auth::user();
$tid = (int)$me['id'];
$errors = [];
$form = ['kind' => 'casual', 'starts_on' => date('Y-m-d', strtotime('+1 day')), 'ends_on' => '', 'half_day' => 0, 'reason' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        if (($_POST['action'] ?? '') === 'withdraw') {
            Leave::withdraw($tid, (int)($_POST['id'] ?? 0));
            flash('Withdrawn.');
        } else {
            $form = array_merge($form, array_intersect_key($_POST, $form));
            Leave::ask($me, $form);
            flash('Sent to the admin.');
        }
        redirect('teacher/leave.php');
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    }
}

$mine = Leave::of($tid);
$today = date('Y-m-d');

// The request form is a window (1.94.0), open again with what was typed when it came back refused.
$formOpen = $errors && ($_POST['action'] ?? '') !== 'withdraw';

$pageTitle = 'Leave';
$area      = AREA_TEACHER;
$navKey    = 'teacher-leave';
require __DIR__ . '/../includes/header.php';
?>
<?= pp_assets() ?>
<?php if (!$formOpen): foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; endif; ?>

<?= pp_open('leave', 'Ask for leave', 'The admin decides. You can withdraw a request still waiting, or a leave not yet begun.', $formOpen, 'wide') ?>
        <form method="post" action="leave.php">
            <?= csrf_field() ?>
          <div class="pp-body">
            <?php if ($formOpen): foreach ($errors as $err): ?><div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div><?php endforeach; endif; ?>
            <div class="pp-grid">
                <div class="form-group">
                    <label class="form-label" for="l-kind">Kind</label>
                    <select id="l-kind" name="kind" class="form-control">
                        <?php foreach (Leave::KINDS as $k => $label): ?><option value="<?= $k ?>" <?= $form['kind'] === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="l-from">First day</label>
                    <input type="date" id="l-from" name="starts_on" class="form-control" required value="<?= e((string)$form['starts_on']) ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="l-to">Last day <span class="cell-sub">empty: one day</span></label>
                    <input type="date" id="l-to" name="ends_on" class="form-control" value="<?= e((string)$form['ends_on']) ?>">
                </div>
            </div>
            <div class="form-group">
                <label class="form-label" for="l-reason">Reason</label>
                <input type="text" id="l-reason" name="reason" class="form-control" maxlength="500" required value="<?= e((string)$form['reason']) ?>" placeholder="Family wedding in Jaipur">
            </div>
            <label class="check-inline"><input type="checkbox" name="half_day" value="1" <?= !empty($form['half_day']) ? 'checked' : '' ?>> <span>Half a day (one day only)</span></label>
          </div>
          <div class="pp-foot"><a class="btn pp-close" href="<?= e(url('teacher/leave.php')) ?>">Cancel</a><button type="submit" class="btn btn-primary">Ask for leave</button></div>
        </form>
<?= pp_close() ?>

<div class="panel">
    <div class="panel-head panel-head-split"><span>My leave</span><a class="btn btn-sm btn-primary" href="leave.php?open=leave#pp-leave" data-pp="pp-leave">+ Ask for leave</a></div>
    <?php if (!$mine): ?>
        <div class="panel-body"><span class="cell-sub">None yet.</span></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Days</th><th>Kind</th><th>Reason</th><th>Answer</th><th class="actions"></th></tr></thead>
                <tbody>
                <?php foreach ($mine as $l): ?>
                    <tr>
                        <td class="cell-main"><?= e(Leave::when($l)) ?><span class="cell-sub" style="display: block;"><?= e(Leave::length($l)) ?></span></td>
                        <td><?= e(Leave::KINDS[$l['kind']] ?? '') ?></td>
                        <td><?= e((string)$l['reason']) ?></td>
                        <td><span class="pill<?= match ($l['status']) { 'approved' => ' pill-ok', 'rejected' => ' pill-danger', default => '' } ?>"><?= e(Leave::STATUS[$l['status']] ?? '') ?></span>
                            <?php if ($l['decision_note']): ?><span class="cell-sub" style="display: block;"><?= e((string)$l['decision_note']) ?></span><?php endif; ?></td>
                        <td class="actions">
                            <?php if ($l['status'] === 'pending' || ($l['status'] === 'approved' && $l['starts_on'] > $today)): ?>
                                <form method="post" action="leave.php" class="inline-form" onsubmit="return confirm('Withdraw this leave?');">
                                    <?= csrf_field() ?><input type="hidden" name="action" value="withdraw"><input type="hidden" name="id" value="<?= (int)$l['id'] ?>">
                                    <button type="submit" class="btn btn-sm">Withdraw</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
