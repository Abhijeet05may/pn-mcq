<?php
/**
 * A fee receipt, a page of its own to print (lib/Fees.php, migration 055),
 * shared by admin/, student/ and parent/fee_receipt.php, each of which has
 * checked who is asking. Expects $receipt (Fees::receipt()). Always light,
 * on screen and on paper. A reversal prints as a credit note.
 */
$r = $receipt;
$a = $r['account'];
$neg = (int)$r['amount_paise'] < 0;
$addr = Privacy::address();
$phone = trim((string)get_setting('contact_phone'));
$email = trim((string)get_setting('contact_email'));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $neg ? 'Credit note' : 'Receipt' ?> <?= e((string)$r['receipt_no']) ?> - <?= e(brand_name()) ?></title>
    <meta name="robots" content="noindex">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/tokens.css')) ?>">
    <style>
        body { margin: 0; background: var(--s-page); color: var(--s-ink); font-family: var(--font-ui); }
        .rc { max-width: 720px; margin: 24px auto; background: var(--s-card); border: 1px solid var(--s-line); border-radius: 8px; padding: 28px 32px; box-sizing: border-box; }
        .rc-top { display: flex; justify-content: space-between; gap: 16px; flex-wrap: wrap; border-bottom: 2px solid var(--s-ink); padding-bottom: 12px; }
        .rc-top h1 { margin: 0; font-size: 22px; }
        .rc-top p { margin: 2px 0; font-size: 13px; color: var(--s-ink-dim); }
        .rc-kind { text-align: right; }
        .rc-kind b { font-size: 18px; letter-spacing: 1px; text-transform: uppercase; }
        .rc table { width: 100%; border-collapse: collapse; margin-top: 16px; font-size: 14px; }
        .rc th { text-align: left; font-weight: 600; color: var(--s-ink-dim); width: 34%; padding: 6px 0; vertical-align: top; }
        .rc td { padding: 6px 0; }
        .rc-amount { margin-top: 16px; padding: 14px 16px; border: 1px solid var(--s-line); border-radius: 6px; display: flex; justify-content: space-between; gap: 12px; flex-wrap: wrap; align-items: baseline; }
        .rc-amount b { font-size: 26px; }
        .rc-words { font-size: 13px; color: var(--s-ink-dim); }
        .rc-foot { margin-top: 24px; display: flex; justify-content: space-between; gap: 16px; font-size: 12px; color: var(--s-ink-dim); flex-wrap: wrap; }
        .rc-print { text-align: center; margin: 16px 0 32px; }
        .rc-print button { font: inherit; padding: 8px 18px; border-radius: 6px; border: 1px solid var(--s-line); background: var(--s-card); color: var(--s-ink); cursor: pointer; }
        @media print { body { background: none; } .rc { border: 0; margin: 0; max-width: none; } .rc-print { display: none; } }
    </style>
</head>
<body>
<div class="rc">
    <div class="rc-top">
        <div>
            <h1><?= e(brand_name()) ?></h1>
            <?php if ($addr !== ''): ?><p><?= nl2br(e($addr)) ?></p><?php endif; ?>
            <?php if ($phone !== '' || $email !== ''): ?><p><?= e(implode(' · ', array_filter([$phone, $email]))) ?></p><?php endif; ?>
        </div>
        <div class="rc-kind">
            <b><?= $neg ? 'Credit note' : 'Fee receipt' ?></b>
            <p>No. <?= e((string)$r['receipt_no']) ?></p>
            <p><?= e(date('j F Y', (int)strtotime((string)$r['paid_on']))) ?></p>
        </div>
    </div>
    <table>
        <tr><th>Student</th><td><?= e((string)$a['student_name']) ?><?= $a['roll_no'] ? ' (roll ' . e((string)$a['roll_no']) . ')' : '' ?></td></tr>
        <?php if ($a['batch_name']): ?><tr><th>Batch</th><td><?= e((string)$a['batch_name']) ?></td></tr><?php endif; ?>
        <tr><th>For</th><td><?= e((string)$a['title']) ?></td></tr>
        <?php if ($neg): ?>
            <tr><th>Reverses</th><td>Receipt <?= e((string)$r['reversal_of']) ?>: <?= e((string)$r['note']) ?></td></tr>
        <?php else: ?>
            <tr><th>Paid by</th><td><?= e(Fees::METHODS[$r['method']] ?? $r['method']) ?><?= $r['reference'] ? ', ref. ' . e((string)$r['reference']) : '' ?></td></tr>
            <?php if ($r['note']): ?><tr><th>Note</th><td><?= e((string)$r['note']) ?></td></tr><?php endif; ?>
        <?php endif; ?>
        <tr><th>Fee payable</th><td><?= e(Fees::money($a['payable'])) ?><?= (int)$a['discount_paise'] > 0 ? ' (after a discount of ' . e(Fees::money((int)$a['discount_paise'])) . ')' : '' ?></td></tr>
        <tr><th>Left to pay after this</th><td><?= e(Fees::money(max(0, (int)$r['balance_after']))) ?></td></tr>
    </table>
    <div class="rc-amount">
        <span><?= $neg ? 'Amount returned to the account' : 'Amount received' ?></span>
        <b><?= e(Fees::money(abs((int)$r['amount_paise']))) ?></b>
        <div class="rc-words" style="flex-basis: 100%;"><?= e(Fees::words(abs((int)$r['amount_paise']))) ?></div>
    </div>
    <div class="rc-foot">
        <span>Recorded by <?= e((string)($r['recorded_name'] ?: 'the office')) ?> on <?= e(date('j M Y, g:i a', (int)strtotime((string)$r['created_at']))) ?></span>
        <span>A computer-made receipt; no signature is needed.</span>
    </div>
</div>
<div class="rc-print"><button type="button" onclick="window.print()">Print</button></div>
</body>
</html>
