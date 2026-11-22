<?php
/**
 * A staff member's own salary slips (lib/Payroll.php, migration 077): the
 * final months, newest first, each to print. Shared by teacher/my_salary.php
 * and qbank/my_salary.php (editors and admins), which set $self (that
 * page's real path), $area and $navKey. Only one's own slips, ever.
 */
$me = Auth::user();
$sid = (int)$me['id'];
if (isset($_GET['slip'])) {
    $slip = Payroll::mySlip($sid, (int)$_GET['slip']);
    if (!$slip) {
        http_response_code(404);
        exit('That slip is not there.');
    }
    $back = url($self);
    require __DIR__ . '/salary_slip_doc.php';
    exit;
}
$slips = Payroll::mine($sid);
$pageTitle = 'My salary slips';
require __DIR__ . '/header.php';
?>
<div class="panel">
    <?php if (!$slips): ?>
        <div class="panel-body"><span class="cell-sub">No salary slips yet. Each month's slip shows here once the office makes the month final.</span></div>
    <?php else: ?>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Month</th><th>Net pay</th><th>Paid</th><th class="actions"></th></tr></thead>
            <tbody>
            <?php foreach ($slips as $s): ?>
                <tr><td class="cell-main"><?= e(date('F Y', (int)strtotime($s['month'] . '-01'))) ?></td>
                    <td><b><?= e(Fees::money((int)$s['net_paise'])) ?></b></td>
                    <td class="cell-sub"><?= $s['paid_on'] ? e(date('j M Y', (int)strtotime((string)$s['paid_on']))) : 'Not yet' ?></td>
                    <td class="actions"><a class="btn btn-sm" href="<?= e(url($self . '?slip=' . (int)$s['id'])) ?>" target="_blank" rel="noopener">Slip</a></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/footer.php'; ?>
