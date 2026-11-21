<?php
/**
 * The instalment rows of a fee form (lib/Fees.php): label, due date and
 * amount, as parallel lists label[], due[], amount[]. Expects $feeRows
 * (rows to show, each label / due_on / amount_paise) and draws at least
 * three, with a button to add more (works without script: three are there).
 */
$feeRows = $feeRows ?? [];
while (count($feeRows) < 3) {
    $feeRows[] = ['label' => '', 'due_on' => '', 'amount_paise' => null];
}
?>
<div class="fee-rows" data-fee-rows>
    <div class="fee-row fee-row-head cell-sub"><span>Instalment</span><span>Due on</span><span>Amount (₹)</span></div>
    <?php foreach ($feeRows as $i => $r): ?>
        <div class="fee-row">
            <input type="text" name="label[]" class="form-control" maxlength="80" placeholder="Instalment <?= $i + 1 ?>" value="<?= e((string)$r['label']) ?>" aria-label="Instalment name">
            <input type="date" name="due[]" class="form-control" value="<?= e((string)$r['due_on']) ?>" aria-label="Due on">
            <input type="text" name="amount[]" class="form-control" inputmode="decimal" placeholder="0" value="<?= $r['amount_paise'] !== null ? e(rtrim(rtrim(number_format((int)$r['amount_paise'] / 100, 2, '.', ''), '0'), '.')) : '' ?>" aria-label="Amount in rupees">
        </div>
    <?php endforeach; ?>
</div>
<button type="button" class="btn btn-sm" data-fee-add hidden>Add an instalment</button>
<p class="cell-sub" style="margin: 6px 0 0;">The instalments must add up to the total. Leave them empty for one payment of the whole total, due today.</p>
<script>
  (function () {
    var btn = document.querySelector('[data-fee-add]');
    var box = document.querySelector('[data-fee-rows]');
    if (!btn || !box) return;
    btn.hidden = false;
    btn.addEventListener('click', function () {
      var rows = box.querySelectorAll('.fee-row:not(.fee-row-head)');
      if (rows.length >= <?= Fees::MAX_INSTALLMENTS ?>) return;
      var copy = rows[rows.length - 1].cloneNode(true);
      copy.querySelectorAll('input').forEach(function (i) { i.value = ''; });
      copy.querySelector('input[name="label[]"]').placeholder = 'Instalment ' + (rows.length + 1);
      box.appendChild(copy);
    });
  })();
</script>
<style>
  .fee-rows { display: grid; gap: 6px; }
  .fee-row { display: grid; grid-template-columns: 2fr 1.2fr 1fr; gap: 8px; }
  @media (max-width: 600px) { .fee-row { grid-template-columns: 1fr 1fr; } .fee-row input:first-child { grid-column: 1 / -1; } .fee-row-head { display: none; } }
</style>
