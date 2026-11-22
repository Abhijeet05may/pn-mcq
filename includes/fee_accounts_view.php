<?php
/**
 * A student's fee accounts as the student and their parents see them
 * (student/fees.php, parent/index.php): what is paid and left, each
 * instalment, and the receipts. Expects $feeAccounts (Fees::accountsOf())
 * and $feeReceiptPage ('student/fee_receipt.php'); $feePayPage ('student/fee_pay.php')
 * shows the online choices while fees may be paid online (migration 074), and
 * $feePayerPhone says whether PayU must ask for a mobile number.
 */
$feeOnline = !empty($feePayPage) && Fees::onlineOn();
$feeState = ['paid' => ['ok', 'Paid'], 'part' => ['warn', 'Part paid'], 'due' => ['', 'Due'], 'overdue' => ['bad', 'Overdue']];
?>
<?php foreach ($feeAccounts as $fa): ?>
    <section class="s-card fee-acc">
        <div class="fee-acc-top">
            <div><div class="s-label"><?= e((string)$fa['title']) ?></div>
                <div class="s-small s-muted"><?= e(Fees::money($fa['paid'])) ?> paid of <?= e(Fees::money($fa['payable'])) ?><?= (int)$fa['discount_paise'] > 0 ? ' (after a discount of ' . e(Fees::money((int)$fa['discount_paise'])) . ')' : '' ?></div></div>
            <div class="fee-acc-left"><?= $fa['balance'] > 0 ? e(Fees::money($fa['balance'])) . '<small>left</small>' : '<span class="s-pill ok">Paid in full</span>' ?></div>
        </div>
        <?php if ($fa['overdue'] > 0): ?><div class="s-note bad" style="margin: 0;"><?= e(Fees::money($fa['overdue'])) ?> is overdue. <?= $feeOnline ? 'Pay online below, or at the institute office.' : 'Please pay at the institute office.' ?></div><?php endif; ?>
        <?php if ($fa['overpaid'] > 0): ?><div class="s-note" style="margin: 0;"><?= e(Fees::money($fa['overpaid'])) ?> more than was due has been received. The institute office will return it.</div><?php endif; ?>
        <?php $feeChoices = $feeOnline ? Fees::payChoices($fa) : []; if ($feeChoices): $fid = (int)$fa['id']; ?>
            <form method="post" action="<?= e(url($feePayPage)) ?>" class="fee-pay">
                <?= csrf_field() ?><input type="hidden" name="fee" value="<?= $fid ?>">
                <div class="s-label">Pay online</div>
                <?php $first = true; foreach ($feeChoices as $k => $paise): ?>
                    <label class="s-check" for="fp-<?= $fid ?>-<?= e($k) ?>"><input type="radio" id="fp-<?= $fid ?>-<?= e($k) ?>" name="choice" value="<?= e($k) ?>" <?= $first ? 'checked' : '' ?>>
                        <span><?= e(Fees::PAY_CHOICES[$k]) ?><?= $k === 'next' && $fa['next'] ? ' (' . e((string)$fa['next']['label']) . ')' : '' ?>: <b><?= e(Fees::money($paise)) ?></b></span></label>
                <?php $first = false; endforeach; ?>
                <?php if (Payments::gateway() === 'payu' && !preg_match('/^[6-9]\d{9}$/', (string)($feePayerPhone ?? ''))): ?>
                    <div class="s-field"><label for="fp-phone-<?= $fid ?>">Mobile number (PayU asks for one)</label>
                        <input type="tel" id="fp-phone-<?= $fid ?>" name="phone" class="s-input" required maxlength="10" inputmode="numeric" pattern="[6-9][0-9]{9}" data-rule="phone"></div>
                <?php endif; ?>
                <button type="submit" class="s-btn">Pay with <?= e(Payments::GATEWAYS[Payments::gateway() ?? 'razorpay']) ?></button>
                <p class="s-small s-muted" style="margin: 0;">You pay on the payment company's own page. The receipt comes by email once the payment is confirmed, and shows here.</p>
            </form>
        <?php endif; ?>
        <ul class="fee-list">
            <?php foreach ($fa['installments'] as $i): $st = $feeState[$i['state']]; ?>
                <li><span><?= e((string)$i['label']) ?><br><span class="s-small s-muted">Due <?= e(date('j M Y', (int)strtotime((string)$i['due_on']))) ?> · <?= e(Fees::money($i['payable'])) ?></span></span>
                    <span class="s-pill <?= $st[0] ?>"><?= e($st[1]) ?><?= $i['state'] === 'part' ? ': ' . e(Fees::money($i['owed'])) . ' left' : '' ?></span></li>
            <?php endforeach; ?>
            <?php foreach (($fa['charges'] ?? []) as $c): $st = $c['waived'] ? ['', 'Waived'] : $feeState[$c['state']]; ?>
                <li><span><?= e((string)$c['label']) ?><br><span class="s-small s-muted">Added <?= e(date('j M Y', (int)strtotime((string)$c['charged_on']))) ?> · <?= e(Fees::money((int)$c['amount_paise'])) ?></span></span>
                    <span class="s-pill <?= $st[0] ?>"><?= e($st[1]) ?></span></li>
            <?php endforeach; ?>
        </ul>
        <?php if ($lateRule = Fees::lateRuleText($fa)): ?><p class="s-small s-muted" style="margin: 0;">Late fee: <?= e($lateRule) ?>.</p><?php endif; ?>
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
    .fee-pay { display: grid; gap: 8px; padding: 12px; border: 1px solid var(--s-line); border-radius: var(--s-radius, 10px); background: var(--s-sunken); }
    .fee-pay .s-btn { justify-self: start; }
</style>
