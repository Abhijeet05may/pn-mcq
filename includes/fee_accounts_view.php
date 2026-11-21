<?php
/**
 * A student's fee accounts as the student and their parents see them
 * (student/fees.php, parent/index.php): what is paid and left, each
 * instalment, and the receipts. Expects $feeAccounts (Fees::accountsOf())
 * and $feeReceiptPage ('student/fee_receipt.php').
 */
$feeState = ['paid' => ['ok', 'Paid'], 'part' => ['warn', 'Part paid'], 'due' => ['', 'Due'], 'overdue' => ['bad', 'Overdue']];
?>
<?php foreach ($feeAccounts as $fa): ?>
    <section class="s-card fee-acc">
        <div class="fee-acc-top">
            <div><div class="s-label"><?= e((string)$fa['title']) ?></div>
                <div class="s-small s-muted"><?= e(Fees::money($fa['paid'])) ?> paid of <?= e(Fees::money($fa['payable'])) ?><?= (int)$fa['discount_paise'] > 0 ? ' (after a discount of ' . e(Fees::money((int)$fa['discount_paise'])) . ')' : '' ?></div></div>
            <div class="fee-acc-left"><?= $fa['balance'] > 0 ? e(Fees::money($fa['balance'])) . '<small>left</small>' : '<span class="s-pill ok">Paid in full</span>' ?></div>
        </div>
        <?php if ($fa['overdue'] > 0): ?><div class="s-note bad" style="margin: 0;"><?= e(Fees::money($fa['overdue'])) ?> is overdue. Please pay at the institute office.</div><?php endif; ?>
        <ul class="fee-list">
            <?php foreach ($fa['installments'] as $i): $st = $feeState[$i['state']]; ?>
                <li><span><?= e((string)$i['label']) ?><br><span class="s-small s-muted">Due <?= e(date('j M Y', (int)strtotime((string)$i['due_on']))) ?> · <?= e(Fees::money($i['payable'])) ?></span></span>
                    <span class="s-pill <?= $st[0] ?>"><?= e($st[1]) ?><?= $i['state'] === 'part' ? ': ' . e(Fees::money($i['owed'])) . ' left' : '' ?></span></li>
            <?php endforeach; ?>
        </ul>
        <?php if ($fa['payments']): ?>
            <div class="s-label" style="margin-top: 4px;">Receipts</div>
            <ul class="fee-list">
                <?php foreach ($fa['payments'] as $p): ?>
                    <li><span><?= e(date('j M Y', (int)strtotime((string)$p['paid_on']))) ?> · <?= e((string)$p['receipt_no']) ?><?= (int)$p['amount_paise'] < 0 ? ' <span class="s-small s-muted">(a correction)</span>' : '' ?></span>
                        <span><b><?= e(Fees::money((int)$p['amount_paise'])) ?></b> <a class="s-small" href="<?= e(url($feeReceiptPage . '?id=' . (int)$p['id'])) ?>" target="_blank" rel="noopener">Receipt</a></span></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
<?php endforeach; ?>
<style>
    .fee-acc { display: grid; gap: 10px; }
    .fee-acc-top { display: flex; justify-content: space-between; gap: 10px; align-items: flex-start; }
    .fee-acc-left { font-size: 22px; font-weight: 800; color: var(--s-primary); text-align: right; font-variant-numeric: tabular-nums; }
    .fee-acc-left small { display: block; font-size: 12px; font-weight: 600; color: var(--s-ink-dim); }
    .fee-list { list-style: none; margin: 0; padding: 0; display: grid; gap: 8px; }
    .fee-list li { display: flex; justify-content: space-between; gap: 10px; align-items: baseline; border-bottom: 1px solid var(--s-line); padding-bottom: 8px; }
    .fee-list li:last-child { border-bottom: 0; padding-bottom: 0; }
</style>
