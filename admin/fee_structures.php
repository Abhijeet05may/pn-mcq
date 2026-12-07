<?php
/**
 * A batch's fees (lib/Fees.php, Phase 6): a title, a total and its
 * instalments, applied to the batch's students to make their accounts.
 * Kept to the admin's branches.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/popup.php';

Auth::require(AREA_ADMIN);
Features::guard('fees');

$me = Auth::user();
$errors = [];
$editId = (int)($_GET['edit'] ?? $_POST['id'] ?? 0);
$editing = $editId ? Fees::structure($editId) : null;
$form = $editing
    ? ['batch_id' => (int)$editing['batch_id'], 'title' => (string)$editing['title'], 'total' => rtrim(rtrim(number_format((int)$editing['total_paise'] / 100, 2, '.', ''), '0'), '.'), 'inactive' => (int)$editing['is_active'] ? 0 : 1]
    : ['batch_id' => (int)($_GET['batch'] ?? 0), 'title' => '', 'total' => '', 'inactive' => 0];
// The late-fee rule (migration 075), in rupees as typed.
$rupeesOf = static fn($p): string => $p !== null && (int)$p > 0 ? rtrim(rtrim(number_format((int)$p / 100, 2, '.', ''), '0'), '.') : '';
$form += ['late_fee' => $rupeesOf($editing['late_fee_paise'] ?? null), 'late_days' => (string)(int)($editing['late_grace_days'] ?? 0), 'late_cap' => $rupeesOf($editing['late_cap_paise'] ?? null)];
$feeRows = $editing ? $editing['rows'] : [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'save') {
            $id = Fees::saveStructure($me, $_POST, $editing ? $editId : null);
            flash($editing ? 'Fee structure saved. Accounts already made keep their own figures.' : 'Fee structure made. Apply it to give the batch\'s students their accounts.');
            redirect('admin/fee_structures.php#s' . $id);
        }
        if ($action === 'apply') {
            $n = Fees::applyStructure($me, (int)($_POST['id'] ?? 0));
            flash($n ? $n . ' student' . ($n === 1 ? '' : 's') . ' given this fee.' : 'Every student now in the batch already has this fee.');
            redirect('admin/fee_structures.php');
        }
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
        $form = array_merge($form, array_intersect_key($_POST, $form), ['inactive' => empty($_POST['inactive']) ? 0 : 1]);
        $feeRows = [];
        foreach ((array)($_POST['amount'] ?? []) as $i => $a) {
            $p = Plans::paise((string)$a);
            $feeRows[] = ['label' => (string)($_POST['label'][$i] ?? ''), 'due_on' => (string)($_POST['due'][$i] ?? ''), 'amount_paise' => $p];
        }
    }
}

$list = Fees::structures();
$batches = Db::all('SELECT b.id, b.name FROM batches b WHERE b.is_active = 1' . Branch::andIn('b') . ' ORDER BY b.name');

// The form is a window (1.93.0): open while a fee is being changed (or one is asked for a batch),
// or a save came back refused.
$formOpen = ($errors && ($_POST['action'] ?? '') === 'save') || ($_SERVER['REQUEST_METHOD'] === 'GET' && ($editing !== null || (int)($_GET['batch'] ?? 0) > 0));

$pageTitle = 'Fee structures';
$navKey    = 'fee-structures';
require __DIR__ . '/../includes/header.php';
?>
<?= pp_assets() ?>
<?php if (!$formOpen): foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; endif; ?>

<div class="panel">
    <div class="panel-head panel-head-split"><span>Batches' fees</span><?php if ($batches): ?><a class="btn btn-sm btn-primary" href="fee_structures.php?open=fee#pp-fee"<?= $editing ? '' : ' data-pp="pp-fee"' ?>>+ New fee for a batch</a><?php else: ?><span class="cell-sub">Make a batch first, under Classes &gt; Batches.</span><?php endif; ?></div>
    <?php if (!$list): ?>
        <div class="panel-body"><span class="cell-sub">None yet. Make one below.</span></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Fee</th><th>Batch</th><th>Total</th><th>Instalments</th><th>Students given it</th><th class="actions"></th></tr></thead>
                <tbody>
                <?php foreach ($list as $s):
                    $rows = json_decode((string)$s['installments'], true) ?: []; ?>
                    <tr id="s<?= (int)$s['id'] ?>" class="<?= (int)$s['is_active'] ? '' : 'row-muted' ?>">
                        <td class="cell-main"><?= e((string)$s['title']) ?><?= (int)$s['is_active'] ? '' : ' <span class="pill">off</span>' ?></td>
                        <td><?= e((string)$s['batch_name']) ?></td>
                        <td><?= e(Fees::money((int)$s['total_paise'])) ?></td>
                        <td class="cell-sub"><?= e(implode(' · ', array_map(static fn($r) => $r['label'] . ' ' . Fees::money((int)$r['amount_paise']) . ' by ' . date('j M Y', (int)strtotime($r['due_on'])), $rows))) ?></td>
                        <td><?= (int)$s['applied'] ?></td>
                        <td class="actions">
                            <?php if ((int)$s['is_active']): ?>
                                <form method="post" action="fee_structures.php" class="inline-form" onsubmit="return confirm('Give this fee to every student now in <?= e((string)$s['batch_name']) ?> who does not have it yet?');">
                                    <?= csrf_field() ?><input type="hidden" name="action" value="apply"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-primary">Apply to the batch</button>
                                </form>
                            <?php endif; ?>
                            <a class="btn btn-sm" href="<?= e(url('admin/fee_structures.php?edit=' . (int)$s['id'])) ?>">Change</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php if ($batches): ?>
<?= pp_open('fee', $editing ? 'Change: ' . $editing['title'] : 'New fee for a batch', 'Its total and instalments, which must add up. Apply it to give the batch\'s students their accounts.', $formOpen, 'xwide') ?>
            <form method="post" action="fee_structures.php<?= $editing ? '?edit=' . $editId : '' ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="id" value="<?= $editing ? $editId : 0 ?>">
              <div class="pp-body">
                <?php if ($formOpen): foreach ($errors as $err): ?><div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div><?php endforeach; endif; ?>
              <div class="pp-cols"><div class="pp-col">
                <div class="pp-grid">
                    <div class="form-group">
                        <label class="form-label" for="fs-batch">Batch</label>
                        <select id="fs-batch" name="batch_id" class="form-control" required>
                            <option value="">Choose</option>
                            <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= (int)$form['batch_id'] === (int)$b['id'] ? 'selected' : '' ?>><?= e((string)$b['name']) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="fs-title">Title</label>
                        <input type="text" id="fs-title" name="title" class="form-control" maxlength="120" required placeholder="Annual fee 2026-27" value="<?= e((string)$form['title']) ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="fs-total">Total (₹)</label>
                        <input type="text" id="fs-total" name="total" class="form-control" inputmode="decimal" required value="<?= e((string)$form['total']) ?>">
                    </div>
                </div>
                <?php if (Fees::lateReady()): ?>
                    <fieldset style="border: 1px solid var(--border); border-radius: var(--radius); padding: 8px 12px; margin: 0;">
                        <legend class="cell-sub">Late fee (optional)</legend>
                        <div class="pp-grid">
                            <div class="form-group"><label class="form-label" for="fs-lf">Late fee per instalment (₹)</label>
                                <input type="text" id="fs-lf" name="late_fee" class="form-control" inputmode="decimal" value="<?= e((string)$form['late_fee']) ?>" placeholder="None"></div>
                            <div class="form-group"><label class="form-label" for="fs-ld">Days after the due date</label>
                                <input type="number" id="fs-ld" name="late_days" class="form-control" min="0" max="365" value="<?= e((string)$form['late_days']) ?>"></div>
                            <div class="form-group"><label class="form-label" for="fs-lc">At most per account (₹)</label>
                                <input type="text" id="fs-lc" name="late_cap" class="form-control" inputmode="decimal" value="<?= e((string)$form['late_cap']) ?>" placeholder="No limit"></div>
                        </div>
                        <span class="cell-sub">Charged once on each instalment still unpaid that many days after its due date, every morning. Leave the fee empty for none. Accounts already made keep their own rule.</span>
                    </fieldset>
                <?php endif; ?>
              </div><div class="pp-col">
                <?php require __DIR__ . '/../includes/fee_installments_field.php'; ?>
                <?php if ($editing): ?>
                    <label class="check-inline" style="margin-top: 10px;"><input type="checkbox" name="inactive" value="1" <?= $form['inactive'] ? 'checked' : '' ?>> <span>Switched off: not applied to new students</span></label>
                    <p class="cell-sub" style="margin: 0;">Changing this changes nothing on accounts already made; change a student's own account on their fee page.</p>
                <?php endif; ?>
              </div></div>
              </div>
              <div class="pp-foot"><a class="btn pp-close" href="<?= e(url('admin/fee_structures.php')) ?>">Cancel</a><button type="submit" class="btn btn-primary"><?= $editing ? 'Save changes' : 'Make the fee' ?></button></div>
            </form>
<?= pp_close() ?>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
