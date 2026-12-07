<?php
/**
 * The institute's income and expense book (lib/Ledger.php, migration 076):
 * money spent or received outside fees and plans, with the bill; the month's
 * statement (fees, plans and products read where they are kept, plus the
 * book); the heads. An entry is never changed: a wrong one is cancelled with
 * a reason. Kept to the admin's branches.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/popup.php';

Auth::require(AREA_ADMIN);
Features::guard('ledger');

$me = Auth::user();
$tab = in_array($_GET['tab'] ?? '', ['month', 'heads'], true) ? (string)$_GET['tab'] : 'entries';
$month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string)($_GET['m'] ?? '')) ? (string)$_GET['m'] : date('Y-m');
$kind = isset(Ledger::KINDS[$_GET['kind'] ?? '']) ? (string)$_GET['kind'] : '';
$catId = (int)($_GET['cat'] ?? 0);
$branchId = (int)($_GET['branch'] ?? 0);
$branches = Branch::on() ? Branch::options() : [];
if ($branchId > 0 && !array_key_exists($branchId, $branches)) {
    $branchId = 0;
}
$errors = [];
$form = ['category_id' => 0, 'amount' => '', 'entry_date' => date('Y-m-d'), 'method' => 'cash', 'party' => '', 'reference' => '', 'note' => '', 'branch_id' => 0];

if (!Ledger::ready()) {
    $errors[] = 'Run migration 076 first (pn_db_update.php).';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'add') {
            $form = array_merge($form, array_intersect_key($_POST, $form));
            $cat = Db::value('SELECT kind FROM ledger_categories WHERE id = ?', [(int)($_POST['category_id'] ?? 0)]);
            Ledger::add($me, ['kind' => (string)$cat] + $_POST, $_FILES['bill'] ?? null);
            flash('Entered.');
            redirect('admin/ledger.php?m=' . substr((string)$_POST['entry_date'], 0, 7));
        } elseif ($action === 'cancel') {
            Ledger::cancel($me, (int)($_POST['id'] ?? 0), (string)($_POST['reason'] ?? ''));
            flash('Cancelled. It stays on the book, struck out.');
            redirect('admin/ledger.php?m=' . $month);
        } elseif ($action === 'head') {
            Ledger::saveCategory($me, (int)($_POST['id'] ?? 0), (string)($_POST['kind'] ?? ''), (string)($_POST['name'] ?? ''));
            flash('Head saved.');
            redirect('admin/ledger.php?tab=heads');
        } elseif ($action === 'head_on' || $action === 'head_off') {
            Ledger::setCategoryActive($me, (int)($_POST['id'] ?? 0), $action === 'head_on');
            redirect('admin/ledger.php?tab=heads');
        }
    } catch (InvalidArgumentException | RuntimeException $e) {
        $errors[] = error_text($e);
    }
}

$from = $month . '-01';
$to = date('Y-m-t', (int)strtotime($from));
$heads = Ledger::categories(null, false);
$active = array_values(array_filter($heads, static fn($c) => (int)$c['is_active'] === 1));
if ($tab === 'entries') {
    $rows = Ledger::entries($from, $to, $kind, $catId, $branchId);
    if (($_GET['csv'] ?? '') === '1') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="book-' . $month . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Date', 'Kind', 'Head', 'Amount', 'How', 'To or from', 'Reference', 'Note', 'Branch', 'Cancelled', 'Why cancelled']);
        foreach ($rows as $r) {
            fputcsv($out, [$r['entry_date'], Ledger::KINDS[$r['kind']], $r['category'], $r['amount_paise'] / 100, Ledger::METHODS[$r['method']] ?? $r['method'], $r['party'], $r['reference'],
                $r['note'], $r['branch_name'], $r['cancelled_at'] ? 'yes' : '', $r['cancel_reason']]);
        }
        exit;
    }
    $sum = ['income' => 0, 'expense' => 0];
    foreach ($rows as $r) {
        if (!$r['cancelled_at']) {
            $sum[$r['kind']] += (int)$r['amount_paise'];
        }
    }
} elseif ($tab === 'month') {
    $st = Ledger::statement($month, $branchId);
    if (($_GET['csv'] ?? '') === '1') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="statement-' . $month . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Section', 'Head', 'Amount']);
        foreach ($st['income_lines'] as $l) {
            fputcsv($out, ['Income', $l['head'], $l['paise'] / 100]);
        }
        foreach ($st['expense_lines'] as $l) {
            fputcsv($out, ['Expense', $l['head'], $l['paise'] / 100]);
        }
        fputcsv($out, ['Total', 'Income', $st['income'] / 100]);
        fputcsv($out, ['Total', 'Expense', $st['expense'] / 100]);
        fputcsv($out, ['Total', 'Net', $st['net'] / 100]);
        exit;
    }
}
$q = static fn(array $over): string => url('admin/ledger.php?' . http_build_query(array_filter(array_merge(['tab' => $tab === 'entries' ? null : $tab, 'm' => $month,
    'kind' => $kind ?: null, 'cat' => $catId ?: null, 'branch' => $branchId ?: null], $over), static fn($v) => $v !== null && $v !== '')));
$prevM = date('Y-m', (int)strtotime($from . ' -1 month'));
$nextM = date('Y-m', (int)strtotime($from . ' +1 month'));

// The entry form is a window (1.93.0), open again when its save came back refused.
$formOpen = $errors && ($_POST['action'] ?? '') === 'add';

$pageTitle = 'Income & expenses';
$area      = AREA_ADMIN;
$navKey    = 'ledger';
require __DIR__ . '/../includes/header.php';
?>
<?= pp_assets() ?>
<?php if (!$formOpen): foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; endif; ?>
<div class="tabs" role="tablist" style="margin-bottom: var(--space-4); display: flex; gap: 8px; flex-wrap: wrap;">
    <a class="btn <?= $tab === 'entries' ? 'btn-primary' : '' ?>" href="<?= e(url('admin/ledger.php?m=' . $month)) ?>">Entries</a>
    <a class="btn <?= $tab === 'month' ? 'btn-primary' : '' ?>" href="<?= e(url('admin/ledger.php?tab=month&m=' . $month)) ?>">Month's statement</a>
    <a class="btn <?= $tab === 'heads' ? 'btn-primary' : '' ?>" href="<?= e(url('admin/ledger.php?tab=heads')) ?>">Heads</a>
    <?php if ($tab === 'entries' && Ledger::ready()): ?><span style="flex: 1;"></span><a class="btn btn-primary" href="<?= e(url('admin/ledger.php?m=' . $month . '&open=entry')) ?>#pp-entry" data-pp="pp-entry">+ Enter money spent or received</a><?php endif; ?>
</div>

<?php if ($tab !== 'heads'): ?>
    <div class="panel"><div class="panel-body field-row" style="align-items: center; justify-content: space-between;">
        <span style="display: flex; gap: 8px; align-items: center;">
            <a class="btn btn-sm" href="<?= e($q(['m' => $prevM])) ?>">← <?= e(date('M', (int)strtotime($prevM . '-01'))) ?></a>
            <b><?= e(date('F Y', (int)strtotime($from))) ?></b>
            <?php if ($month < date('Y-m')): ?><a class="btn btn-sm" href="<?= e($q(['m' => $nextM])) ?>"><?= e(date('M', (int)strtotime($nextM . '-01'))) ?> →</a><?php endif; ?>
        </span>
        <form method="get" action="ledger.php" class="field-row" style="align-items: flex-end; margin: 0;">
            <?php if ($tab === 'month'): ?><input type="hidden" name="tab" value="month"><?php endif; ?>
            <input type="hidden" name="m" value="<?= e($month) ?>">
            <?php if ($tab === 'entries'): ?>
                <div class="form-group"><label class="form-label" for="lg-k">Kind</label><select id="lg-k" name="kind" class="form-control"><option value="">Both</option>
                    <?php foreach (Ledger::KINDS as $k => $label): ?><option value="<?= e($k) ?>" <?= $kind === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
                <div class="form-group"><label class="form-label" for="lg-c">Head</label><select id="lg-c" name="cat" class="form-control"><option value="0">Every head</option>
                    <?php foreach ($heads as $h): ?><option value="<?= (int)$h['id'] ?>" <?= $catId === (int)$h['id'] ? 'selected' : '' ?>><?= e($h['name']) ?></option><?php endforeach; ?></select></div>
            <?php endif; ?>
            <?php if ($branches): ?>
                <div class="form-group"><label class="form-label" for="lg-b">Branch</label><select id="lg-b" name="branch" class="form-control"><option value="0">Every branch of yours</option>
                    <?php foreach ($branches as $bid => $bn): ?><option value="<?= (int)$bid ?>" <?= $branchId === (int)$bid ? 'selected' : '' ?>><?= e($bn) ?></option><?php endforeach; ?></select></div>
            <?php endif; ?>
            <div class="form-group"><button type="submit" class="btn">Show</button></div>
            <div class="form-group"><a class="btn" href="<?= e($q(['csv' => 1])) ?>">Download CSV</a></div>
        </form>
    </div></div>
<?php endif; ?>

<?php if ($tab === 'entries' && Ledger::ready()): ?>
    <?= pp_open('entry', 'Enter money spent or received', 'Rent, bills, salaries, books sold: money outside fees and plans. An entry is never changed; a wrong one is cancelled.', $formOpen, 'wide') ?>
        <form method="post" action="ledger.php?m=<?= e($month) ?>" enctype="multipart/form-data">
          <div class="pp-body">
            <?= csrf_field() ?><input type="hidden" name="action" value="add">
            <?php if ($formOpen): foreach ($errors as $err): ?><div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div><?php endforeach; endif; ?>
            <div class="pp-grid">
                <div class="form-group"><label class="form-label" for="le-c">Head</label>
                    <select id="le-c" name="category_id" class="form-control" required>
                        <?php foreach (Ledger::KINDS as $k => $label): ?>
                            <optgroup label="<?= e($label) ?>">
                                <?php foreach ($active as $h): if ($h['kind'] !== $k) continue; ?><option value="<?= (int)$h['id'] ?>" <?= (int)$form['category_id'] === (int)$h['id'] ? 'selected' : '' ?>><?= e($h['name']) ?></option><?php endforeach; ?>
                            </optgroup>
                        <?php endforeach; ?>
                    </select></div>
                <div class="form-group"><label class="form-label" for="le-a">Amount (₹)</label><input type="text" id="le-a" name="amount" class="form-control" inputmode="decimal" required value="<?= e((string)$form['amount']) ?>"></div>
                <div class="form-group"><label class="form-label" for="le-d">Day</label><input type="date" id="le-d" name="entry_date" class="form-control" required max="<?= date('Y-m-d') ?>" value="<?= e((string)$form['entry_date']) ?>"></div>
                <div class="form-group"><label class="form-label" for="le-m">How</label><select id="le-m" name="method" class="form-control">
                    <?php foreach (Ledger::METHODS as $k => $label): ?><option value="<?= e($k) ?>" <?= $form['method'] === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
            </div>
            <div class="pp-grid">
                <div class="form-group"><label class="form-label" for="le-p">Paid to / received from</label><input type="text" id="le-p" name="party" class="form-control" maxlength="120" value="<?= e((string)$form['party']) ?>" placeholder="Landlord, electricity board, shop..."></div>
                <div class="form-group"><label class="form-label" for="le-r">Reference</label><input type="text" id="le-r" name="reference" class="form-control" maxlength="80" value="<?= e((string)$form['reference']) ?>" placeholder="Bill or UPI number"></div>
                <?php if ($branches): ?>
                    <div class="form-group"><label class="form-label" for="le-b">Branch</label><select id="le-b" name="branch_id" class="form-control">
                        <?php if (Branch::scope() === null): ?><option value="0">The whole institute</option><?php endif; ?>
                        <?php foreach ($branches as $bid => $bn): ?><option value="<?= (int)$bid ?>" <?= (int)$form['branch_id'] === (int)$bid ? 'selected' : '' ?>><?= e($bn) ?></option><?php endforeach; ?></select></div>
                <?php endif; ?>
            </div>
            <div class="pp-grid">
                <div class="form-group"><label class="form-label" for="le-n">Note</label><input type="text" id="le-n" name="note" class="form-control" maxlength="255" value="<?= e((string)$form['note']) ?>"></div>
                <div class="form-group"><label class="form-label" for="le-f">Bill (photo or PDF, optional)</label><input type="file" id="le-f" name="bill" class="form-control" accept="image/jpeg,image/png,image/webp,application/pdf"></div>
            </div>
            <p class="cell-sub" style="margin: 0;">Fees and plans are not entered here: the month's statement reads them where they are kept. An entry cannot be changed later; a wrong one is cancelled with a reason.</p>
          </div>
          <div class="pp-foot"><a class="btn pp-close" href="<?= e(url('admin/ledger.php?m=' . $month)) ?>">Cancel</a><button type="submit" class="btn btn-primary">Enter it</button></div>
        </form>
    <?= pp_close() ?>

    <div class="panel">
        <div class="panel-head">Entries · income <?= e(Fees::money($sum['income'])) ?> · expenses <?= e(Fees::money($sum['expense'])) ?></div>
        <?php if (!$rows): ?>
            <div class="panel-body"><span class="cell-sub">Nothing entered in <?= e(date('F Y', (int)strtotime($from))) ?>.</span></div>
        <?php else: ?>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>Day</th><th>Head</th><th>Amount</th><th>Details</th><th>Bill</th><th class="actions"></th></tr></thead>
                <tbody>
                <?php foreach ($rows as $r): $off = $r['cancelled_at'] !== null; ?>
                    <tr<?= $off ? ' style="opacity: .6;"' : '' ?>>
                        <td><?= e(date('j M', (int)strtotime((string)$r['entry_date']))) ?></td>
                        <td class="cell-main"><?= $off ? '<s>' : '' ?><?= e((string)$r['category']) ?><?= $off ? '</s>' : '' ?> <span class="pill"><?= e(Ledger::KINDS[$r['kind']]) ?></span></td>
                        <td><b><?= $off ? '<s>' : '' ?><?= e(Fees::money((int)$r['amount_paise'])) ?><?= $off ? '</s>' : '' ?></b><span class="cell-sub" style="display: block;"><?= e(Ledger::METHODS[$r['method']] ?? '') ?></span></td>
                        <td class="cell-sub"><?= e(implode(' · ', array_filter([(string)$r['party'], (string)$r['reference'], (string)$r['note'], (string)($r['branch_name'] ?? ''), 'by ' . ($r['created_name'] ?? 'staff')]))) ?>
                            <?php if ($off): ?><span style="display: block;">Cancelled by <?= e((string)($r['cancelled_name'] ?? 'staff')) ?>: <?= e((string)$r['cancel_reason']) ?></span><?php endif; ?></td>
                        <td><?php if ($r['bill_path']): ?><a href="<?= e(url('admin/ledger_bill.php?id=' . (int)$r['id'])) ?>" target="_blank" rel="noopener">Bill</a><?php endif; ?></td>
                        <td class="actions"><?php if (!$off): ?>
                            <details><summary class="btn btn-sm">Cancel</summary>
                                <form method="post" action="ledger.php?m=<?= e($month) ?>" style="margin-top: 6px; display: grid; gap: 6px;"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                    <input type="text" name="reason" class="form-control" maxlength="200" required placeholder="Why it is wrong" aria-label="Why it is wrong">
                                    <button type="submit" class="btn btn-sm btn-danger">Cancel the entry</button></form>
                            </details>
                        <?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </div>

<?php elseif ($tab === 'month'): ?>
    <div class="field-row" style="align-items: stretch;">
        <?php foreach (['income' => 'Income', 'expense' => 'Expenses', 'net' => 'Net'] as $k => $label): ?>
            <div class="panel grow-2" style="margin: 0;"><div class="panel-body"><div class="cell-sub"><?= e($label) ?></div><b style="font-size: 24px;"><?= e(Fees::money($st[$k])) ?></b>
                <div class="cell-sub"><?= e(date('M', (int)strtotime($st['prev']['month'] . '-01'))) ?>: <?= e(Fees::money($st['prev'][$k])) ?></div></div></div>
        <?php endforeach; ?>
    </div>
    <?php foreach (['income_lines' => 'Income', 'expense_lines' => 'Expenses'] as $k => $label): ?>
        <div class="panel">
            <div class="panel-head"><?= e($label) ?></div>
            <?php if (!$st[$k]): ?>
                <div class="panel-body"><span class="cell-sub">None in <?= e(date('F Y', (int)strtotime($from))) ?>.</span></div>
            <?php else: ?>
                <div class="table-wrap"><table class="table">
                    <tbody>
                    <?php foreach ($st[$k] as $l): ?>
                        <tr><td><?= e($l['head']) ?><?= $l['from'] === 'fees' ? ' <span class="cell-sub">(from Fees)</span>' : ($l['from'] === 'plans' ? ' <span class="cell-sub">(from Payments, live only)</span>' : '') ?></td>
                            <td style="text-align: right;"><b><?= e(Fees::money($l['paise'])) ?></b></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
    <p class="cell-sub">Fees are what was received in the month, less reversals. <?= Branch::scope() === null && !$branchId ? 'Plans and teachers\' products are the whole site\'s live payments.' : 'Plans and teachers\' products are not counted for one branch.' ?></p>

<?php elseif ($tab === 'heads' && Ledger::ready()): ?>
    <?php foreach (Ledger::KINDS as $k => $label): ?>
        <div class="panel">
            <div class="panel-head"><?= e($label) ?> heads</div>
            <div class="table-wrap"><table class="table">
                <tbody>
                <?php foreach ($heads as $h): if ($h['kind'] !== $k) continue; ?>
                    <tr<?= (int)$h['is_active'] ? '' : ' style="opacity: .6;"' ?>>
                        <td><form method="post" action="ledger.php?tab=heads" class="inline-form" style="display: flex; gap: 6px;"><?= csrf_field() ?><input type="hidden" name="action" value="head"><input type="hidden" name="id" value="<?= (int)$h['id'] ?>">
                            <input type="text" name="name" class="form-control" maxlength="80" value="<?= e((string)$h['name']) ?>" aria-label="Name of the head"><button type="submit" class="btn btn-sm">Rename</button></form></td>
                        <td class="cell-sub"><?= (int)$h['used'] ?> entr<?= (int)$h['used'] === 1 ? 'y' : 'ies' ?></td>
                        <td class="actions"><form method="post" action="ledger.php?tab=heads" class="inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="<?= (int)$h['is_active'] ? 'head_off' : 'head_on' ?>"><input type="hidden" name="id" value="<?= (int)$h['id'] ?>">
                            <button type="submit" class="btn btn-sm"><?= (int)$h['is_active'] ? 'Switch off' : 'Switch on' ?></button></form></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        </div>
    <?php endforeach; ?>
    <form method="post" action="ledger.php?tab=heads" class="panel"><div class="panel-body field-row" style="align-items: flex-end;">
        <?= csrf_field() ?><input type="hidden" name="action" value="head">
        <div class="form-group"><label class="form-label" for="hd-k">Kind</label><select id="hd-k" name="kind" class="form-control"><?php foreach (Ledger::KINDS as $k => $label): ?><option value="<?= e($k) ?>"><?= e($label) ?></option><?php endforeach; ?></select></div>
        <div class="form-group grow-2"><label class="form-label" for="hd-n">New head</label><input type="text" id="hd-n" name="name" class="form-control" maxlength="80" required></div>
        <div class="form-group"><button type="submit" class="btn btn-primary">Add head</button></div>
    </div></form>
    <p class="cell-sub">A head with entries is never deleted: switch it off and it stays on old entries.</p>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
