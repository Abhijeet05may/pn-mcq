<?php
/**
 * Offer codes (typed at checkout) and redeem codes (a plan for free), as
 * the owner asked (lib/Coupons.php). Redeem codes are shown once, when
 * made: only their hashes are kept.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/popup.php';

Auth::require(AREA_ADMIN);
Features::guard('coupons');

$by = (string)(Auth::user()['name'] ?? 'Admin');
$editId = (int)($_GET['edit'] ?? $_POST['id'] ?? 0);
$errors = [];

// The codes just made, kept in the session for this page and its CSV
// download only, then dropped.
if (($_GET['download'] ?? '') === '1' && !empty($_SESSION['_redeem_dl']) && (int)$_SESSION['_redeem_dl']['until'] > time()) {
    $made = $_SESSION['_redeem_dl'];
    unset($_SESSION['_redeem_dl']);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="redeem-codes-' . date('Y-m-d') . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['code', 'plan', 'days', 'batch']);
    foreach ($made['codes'] as $c) {
        fputcsv($out, [$c, $made['plan'], $made['days'], $made['label']]);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'coupon') {
            // Always a plan code here; teacher products' codes are the super admin's.
            Coupons::save($editId, ['for_kind' => 'plans', 'product_ids' => []] + $_POST, $by);
            flash('Code saved.');
            redirect('admin/coupons.php');
        }
        if ($action === 'redeem') {
            $planId = (int)($_POST['plan_id'] ?? 0);
            $days = (int)($_POST['days'] ?? 0) ?: null;
            $until = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_POST['expires'] ?? '')) ? $_POST['expires'] . ' 23:59:59' : null;
            $label = trim((string)($_POST['label'] ?? '')) ?: 'Batch ' . date('j M Y');
            $codes = Coupons::makeRedeem($planId, (int)($_POST['count'] ?? 1), $days, $label, $until, $by);
            $plan = Plans::find($planId);
            $_SESSION['_redeem_made'] = ['codes' => $codes, 'plan' => $plan['name'], 'days' => $days ?? (int)$plan['days'], 'label' => $label];
            redirect('admin/coupons.php#made');
        }
        if ($action === 'revoke') {
            Db::run('UPDATE redeem_codes SET revoked_at = NOW() WHERE batch_label <=> ? AND used_at IS NULL AND revoked_at IS NULL',
                [($_POST['label'] ?? '') === '' ? null : (string)$_POST['label']]);
            flash('The unused codes of that batch are cancelled.');
            redirect('admin/coupons.php');
        }
    } catch (RuntimeException $e) {
        $errors[] = error_text($e);
    }
}

$plans = Plans::all();
$planNames = array_column($plans, 'name', 'id');
// Plan codes only: teacher products' codes are on admin/tutor_products.php (migration 083; the super admin's until 1.82.0).
$coupons = Db::all('SELECT c.*, (SELECT COUNT(*) FROM coupon_uses u WHERE u.coupon_id = c.id) AS used FROM coupons c WHERE 1=1' . Coupons::kindSql('plans', 'c') . ' ORDER BY c.id DESC');
$edit = $editId > 0 ? Db::one('SELECT * FROM coupons c WHERE c.id = ?' . Coupons::kindSql('plans', 'c'), [$editId]) : null;
$f = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'coupon' ? $_POST : ($edit ? [
    'code' => $edit['code'], 'kind' => $edit['kind'],
    'value' => $edit['kind'] === 'flat' ? rtrim(rtrim(number_format($edit['value'] / 100, 2, '.', ''), '0'), '.') : $edit['value'],
    'plan_ids' => $edit['plan_ids'] ? explode(',', (string)$edit['plan_ids']) : [], 'starts' => $edit['starts_at'] ? substr((string)$edit['starts_at'], 0, 10) : '',
    'ends' => $edit['ends_at'] ? substr((string)$edit['ends_at'], 0, 10) : '', 'max_uses' => $edit['max_uses'], 'per_student' => $edit['per_student'],
    'is_active' => $edit['is_active'], 'note' => $edit['note'],
] : ['code' => '', 'kind' => 'percent', 'value' => '', 'plan_ids' => [], 'starts' => '', 'ends' => '', 'max_uses' => '', 'per_student' => 1, 'is_active' => 1, 'note' => '']);
$batches = Db::all('SELECT batch_label, plan_id, COUNT(*) total, SUM(used_at IS NOT NULL) used, SUM(revoked_at IS NOT NULL) revoked, MIN(created_at) made
                      FROM redeem_codes GROUP BY batch_label, plan_id ORDER BY made DESC');
// Shown on this one page; the CSV can be fetched for ten minutes after.
$made = $_SESSION['_redeem_made'] ?? null;
unset($_SESSION['_redeem_made'], $_SESSION['_redeem_dl']);
if ($made) {
    $_SESSION['_redeem_dl'] = $made + ['until' => time() + 600];
}

// Both forms are windows (1.93.0): the offer code's open while one is being changed or its save
// came back refused; the redeem codes' when theirs did.
$postAction = (string)($_POST['action'] ?? '');
$formOpen = ($errors && $postAction === 'coupon') || ($_SERVER['REQUEST_METHOD'] === 'GET' && $edit !== null);
$redeemOpen = $errors && $postAction === 'redeem';
$typed = $redeemOpen ? $_POST : [];

$pageTitle = 'Offer and redeem codes';
$area      = AREA_ADMIN;
$navKey    = 'payments';
require __DIR__ . '/../includes/header.php';
?>

<?= pp_assets() ?>
<p><a class="btn btn-sm" href="<?= e(url('admin/payments.php')) ?>">← Payments</a></p>
<?php if (!$formOpen && !$redeemOpen): foreach ($errors as $err): ?><div class="notice notice-error"><?= e($err) ?></div><?php endforeach; endif; ?>

<?php if ($made): ?>
    <div class="panel" id="made">
        <div class="panel-head">The codes just made: <?= count($made['codes']) ?> for <?= e($made['plan']) ?></div>
        <div class="panel-body">
            <div class="notice notice-warn">Copy or download them now. They are not shown again: only a fingerprint of each is kept.</div>
            <pre style="white-space: pre-wrap; background: var(--surface-sunken); padding: var(--space-3); border-radius: var(--radius);"><?= e(implode("\n", $made['codes'])) ?></pre>
            <a class="btn btn-primary" href="<?= e(url('admin/coupons.php?download=1')) ?>">Download as CSV</a>
        </div>
    </div>
<?php endif; ?>

<div class="panel">
    <div class="panel-head panel-head-split"><span>Offer codes</span><a class="btn btn-sm btn-primary" href="coupons.php?open=coupon#pp-coupon"<?= $edit ? '' : ' data-pp="pp-coupon"' ?>>+ Add an offer code</a></div>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Code</th><th>Off</th><th>Plans</th><th>Dates</th><th class="num">Used</th><th>Status</th><th class="actions"></th></tr></thead>
            <tbody>
            <?php if (!$coupons): ?><tr><td colspan="7"><div class="empty-state"><strong>No offer codes yet</strong>Press Add an offer code.</div></td></tr><?php endif; ?>
            <?php foreach ($coupons as $c): ?>
                <tr>
                    <td><code><?= e($c['code']) ?></code><?= $c['note'] ? '<div class="cell-sub">' . e($c['note']) . '</div>' : '' ?></td>
                    <td><?= $c['kind'] === 'percent' ? (int)$c['value'] . '%' : e(Plans::money((int)$c['value'])) ?></td>
                    <td><?= $c['plan_ids'] ? e(implode(', ', array_map(static fn($id) => $planNames[(int)$id] ?? '#' . $id, explode(',', (string)$c['plan_ids'])))) : 'All' ?></td>
                    <td class="hint"><?= $c['starts_at'] ? e(date('j M', strtotime((string)$c['starts_at']))) : 'Now' ?> – <?= $c['ends_at'] ? e(date('j M Y', strtotime((string)$c['ends_at']))) : 'no end' ?></td>
                    <td class="num"><?= (int)$c['used'] ?><?= $c['max_uses'] !== null ? ' / ' . (int)$c['max_uses'] : '' ?></td>
                    <td><?= $c['is_active'] ? '<span class="pill pill-ok">On</span>' : '<span class="pill">Off</span>' ?></td>
                    <td class="actions"><a class="btn btn-sm" href="<?= e(url('admin/coupons.php?edit=' . (int)$c['id'])) ?>">Edit</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?= pp_open('coupon', $edit ? 'Edit ' . $edit['code'] : 'Add an offer code', 'Typed at checkout for money off. A use is counted only once the payment comes in.', $formOpen, 'wide') ?>
        <form method="post" action="coupons.php<?= $edit ? '?edit=' . (int)$edit['id'] : '' ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="coupon">
            <input type="hidden" name="id" value="<?= $edit ? (int)$edit['id'] : 0 ?>">
          <div class="pp-body">
            <?php if ($formOpen): foreach ($errors as $err): ?><div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div><?php endforeach; endif; ?>
            <div class="pp-grid">
                <div class="form-group"><label class="form-label" for="c-code">Code</label>
                    <input type="text" id="c-code" name="code" class="form-control" maxlength="30" required value="<?= e((string)$f['code']) ?>" placeholder="DIWALI25" style="text-transform: uppercase;"></div>
                <div class="form-group"><label class="form-label" for="c-kind">Kind</label>
                    <select id="c-kind" name="kind" class="form-control">
                        <option value="percent" <?= $f['kind'] !== 'flat' ? 'selected' : '' ?>>Percentage off</option>
                        <option value="flat" <?= $f['kind'] === 'flat' ? 'selected' : '' ?>>Amount off (₹)</option>
                    </select></div>
                <div class="form-group"><label class="form-label" for="c-val">How much</label>
                    <input type="text" id="c-val" name="value" class="form-control" inputmode="decimal" required value="<?= e((string)$f['value']) ?>" placeholder="25"></div>
            </div>
            <div class="form-group"><label class="form-label">For plans</label>
                <?php foreach ($plans as $p): ?>
                    <label class="check-inline" style="margin-right: var(--space-3);"><input type="checkbox" name="plan_ids[]" value="<?= (int)$p['id'] ?>" <?= in_array((string)$p['id'], array_map('strval', (array)$f['plan_ids']), true) ? 'checked' : '' ?>> <span><?= e($p['name']) ?></span></label>
                <?php endforeach; ?>
                <p class="hint" style="margin: 0;">None ticked: every plan.</p></div>
            <div class="pp-grid">
                <div class="form-group"><label class="form-label" for="c-s">From (optional)</label><input type="date" id="c-s" name="starts" class="form-control" value="<?= e((string)$f['starts']) ?>"></div>
                <div class="form-group"><label class="form-label" for="c-e">Until (optional)</label><input type="date" id="c-e" name="ends" class="form-control" value="<?= e((string)$f['ends']) ?>"></div>
                <div class="form-group"><label class="form-label" for="c-max">Uses in all (optional)</label><input type="number" id="c-max" name="max_uses" class="form-control" min="1" value="<?= e((string)$f['max_uses']) ?>" placeholder="No limit"></div>
                <div class="form-group"><label class="form-label" for="c-per">Uses per student</label><input type="number" id="c-per" name="per_student" class="form-control" min="1" max="100" value="<?= (int)$f['per_student'] ?>"></div>
            </div>
            <div class="form-group"><label class="form-label" for="c-note">Note for staff (optional)</label><input type="text" id="c-note" name="note" class="form-control" maxlength="255" value="<?= e((string)$f['note']) ?>"></div>
            <label class="check-inline"><input type="checkbox" name="is_active" value="1" <?= !empty($f['is_active']) ? 'checked' : '' ?>> <span>Code works for students</span></label>
          </div>
          <div class="pp-foot"><a class="btn pp-close" href="<?= e(url('admin/coupons.php')) ?>">Cancel</a><button type="submit" class="btn btn-primary">Save</button></div>
        </form>
<?= pp_close() ?>

<div class="panel">
    <div class="panel-head panel-head-split"><span>Redeem codes</span><a class="btn btn-sm btn-primary" href="coupons.php?open=redeem#pp-redeem" data-pp="pp-redeem">+ Make redeem codes</a></div>
    <div class="panel-body">
        <p class="hint">Each code gives one plan, once, for free: a gift, a scholarship, or a plan paid for at the office. Students type it under Plans → Redeem.</p>
        <?= pp_open('redeem', 'Make redeem codes', 'Shown once when made: copy or download them then. Only a fingerprint of each is kept.', $redeemOpen, 'wide') ?>
        <form method="post" action="coupons.php">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="redeem">
          <div class="pp-body">
            <?php if ($redeemOpen): foreach ($errors as $err): ?><div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div><?php endforeach; endif; ?>
          <div class="pp-grid">
            <div class="form-group"><label class="form-label" for="r-plan">Plan</label>
                <select id="r-plan" name="plan_id" class="form-control"><?php foreach ($plans as $p): ?><option value="<?= (int)$p['id'] ?>"<?= (int)($typed['plan_id'] ?? 0) === (int)$p['id'] ? ' selected' : '' ?>><?= e($p['name']) ?></option><?php endforeach; ?></select></div>
            <div class="form-group"><label class="form-label" for="r-n">How many</label><input type="number" id="r-n" name="count" class="form-control" min="1" max="500" value="<?= (int)($typed['count'] ?? 10) ?>"></div>
            <div class="form-group"><label class="form-label" for="r-d">Days (optional)</label><input type="number" id="r-d" name="days" class="form-control" min="1" max="3650" placeholder="As the plan" value="<?= e((string)($typed['days'] ?? '')) ?>"></div>
            <div class="form-group"><label class="form-label" for="r-x">Use by (optional)</label><input type="date" id="r-x" name="expires" class="form-control" value="<?= e((string)($typed['expires'] ?? '')) ?>"></div>
          </div>
            <div class="form-group"><label class="form-label" for="r-l">Batch name</label><input type="text" id="r-l" name="label" class="form-control" maxlength="80" placeholder="Scholarship Nov 2026" value="<?= e((string)($typed['label'] ?? '')) ?>"></div>
          </div>
          <div class="pp-foot"><a class="btn pp-close" href="<?= e(url('admin/coupons.php')) ?>">Cancel</a><button type="submit" class="btn btn-primary">Make codes</button></div>
        </form>
        <?= pp_close() ?>
        <?php if ($batches): ?>
            <div class="table-wrap" style="margin-top: var(--space-3);">
                <table class="table">
                    <thead><tr><th>Batch</th><th>Plan</th><th class="num">Made</th><th class="num">Used</th><th class="num">Cancelled</th><th class="actions"></th></tr></thead>
                    <tbody>
                    <?php foreach ($batches as $bt): ?>
                        <tr>
                            <td><?= e($bt['batch_label'] ?? '—') ?><div class="cell-sub"><?= e(fmt_datetime($bt['made'])) ?></div></td>
                            <td><?= e($planNames[(int)$bt['plan_id']] ?? '#' . $bt['plan_id']) ?></td>
                            <td class="num"><?= (int)$bt['total'] ?></td>
                            <td class="num"><?= (int)$bt['used'] ?></td>
                            <td class="num"><?= (int)$bt['revoked'] ?></td>
                            <td class="actions">
                                <?php if ((int)$bt['total'] > (int)$bt['used'] + (int)$bt['revoked']): ?>
                                    <form method="post" action="coupons.php" class="inline-form" onsubmit="return confirm('Cancel every unused code of this batch?');">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="revoke">
                                        <input type="hidden" name="label" value="<?= e((string)$bt['batch_label']) ?>">
                                        <button type="submit" class="btn btn-sm btn-danger">Cancel unused</button>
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
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
