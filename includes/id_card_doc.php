<?php
/**
 * ID cards laid out to print: eight to an A4 page, each the size of a bank
 * card (85.6 × 54 mm), always light, printed or saved as PDF from the
 * browser (no PDF library on the host). admin/id_cards.php has checked who
 * is asking and set:
 *   $cards       list of [id, name, roll_no, admission_no, emergency, photo (url or null)]
 *   $cardBatch   the batch's name; $cardCourse its course (may be empty)
 *   $valid       the last day the cards hold (Y-m-d)
 *   $back        where "Back" goes
 */
$logo = brand_logo_url();
$inst = brand_name();
$phone = (string)(get_setting('contact_phone') ?: '');
$validText = date('j M Y', (int)strtotime($valid));
?><!doctype html>
<html lang="en" data-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title><?= e($cardBatch) ?> · ID cards</title>
    <?= favicon_tag() ?>
    <link rel="stylesheet" href="<?= e(url('assets/css/tokens.css')) ?>">
    <style>
        @page { size: A4; margin: 10mm; }
        * { box-sizing: border-box; }
        html, body { margin: 0; background: var(--surface-sunken); color: var(--text-primary); }
        body { font: 9pt/1.3 "Segoe UI", Roboto, Arial, sans-serif; }
        .bar { position: sticky; top: 0; z-index: 2; display: flex; gap: 8px; flex-wrap: wrap; align-items: center; justify-content: center;
               padding: 10px 16px; background: var(--surface-raised); border-bottom: 1px solid var(--border); }
        .bar a, .bar button { font: inherit; font-size: 10pt; padding: 6px 12px; border: 1px solid var(--border-strong); border-radius: 6px; background: var(--surface-raised); color: var(--text-primary); text-decoration: none; cursor: pointer; }
        .bar .go { background: var(--accent); border-color: var(--accent); color: var(--text-on-accent); }
        .bar .hint { color: var(--text-muted); font-size: 9pt; }
        .sheet { width: 190mm; max-width: 100%; margin: 12px auto; display: grid; grid-template-columns: repeat(2, 85.6mm); gap: 6mm 8mm; justify-content: center; }
        .idc { width: 85.6mm; height: 54mm; border: 0.3mm solid var(--border-strong); border-radius: 3mm; background: var(--surface-raised); overflow: hidden;
               display: grid; grid-template-rows: 11mm 1fr 6mm; break-inside: avoid; page-break-inside: avoid; }
        .idc .top { display: flex; align-items: center; gap: 2mm; padding: 0 3mm; background: var(--accent); color: var(--text-on-accent); }
        .idc .top img { max-height: 8mm; max-width: 18mm; background: var(--surface-raised); border-radius: 1mm; padding: 0.5mm; }
        .idc .top b { font-size: 9.5pt; line-height: 1.1; }
        .idc .mid { display: grid; grid-template-columns: 22mm 1fr; gap: 3mm; padding: 2.5mm 3mm 0; }
        .idc .ph { width: 22mm; height: 27mm; border: 0.3mm solid var(--border-strong); border-radius: 1.5mm; object-fit: cover; display: flex; align-items: center; justify-content: center;
                   font-size: 14pt; font-weight: 700; color: var(--text-muted); background: var(--surface-sunken); }
        .idc .name { font-size: 10pt; font-weight: 700; line-height: 1.15; margin-bottom: 1mm; }
        .idc dl { display: grid; grid-template-columns: auto 1fr; gap: 0.3mm 2mm; margin: 0; font-size: 7.5pt; }
        .idc dt { color: var(--text-secondary); }
        .idc dd { margin: 0; font-weight: 600; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
        .idc .foot { display: flex; justify-content: space-between; align-items: center; padding: 0 3mm; font-size: 6.5pt; color: var(--text-secondary); border-top: 0.3mm solid var(--border); }
        @media print {
            html, body { background: var(--surface-raised); }
            .bar { display: none; }
            .sheet { margin: 0 auto; }
        }
    </style>
</head>
<body>
<div class="bar">
    <a href="<?= e($back) ?>">Back</a>
    <button type="button" class="go" onclick="window.print()">Print or save as PDF</button>
    <span class="hint"><?= count($cards) ?> card<?= count($cards) === 1 ? '' : 's' ?> · in the print window choose A4, no margins scaling ("Default" or 100%)</span>
</div>
<div class="sheet">
    <?php foreach ($cards as $c):
        $initials = mb_strtoupper(implode('', array_map(static fn($w) => mb_substr($w, 0, 1), array_slice(preg_split('/\s+/u', trim($c['name'])) ?: [], 0, 2)))); ?>
        <div class="idc">
            <div class="top">
                <?php if ($logo): ?><img src="<?= e($logo) ?>" alt=""><?php endif; ?>
                <b><?= e($inst) ?></b>
            </div>
            <div class="mid">
                <?php if ($c['photo']): ?>
                    <img class="ph" src="<?= e($c['photo']) ?>" alt="Photo of <?= e($c['name']) ?>">
                <?php else: ?>
                    <div class="ph" aria-hidden="true"><?= e($initials) ?></div>
                <?php endif; ?>
                <div>
                    <div class="name"><?= e($c['name']) ?></div>
                    <dl>
                        <dt>Roll</dt><dd><?= e($c['roll_no']) ?></dd>
                        <?php if ($c['admission_no'] !== ''): ?><dt>Adm. no.</dt><dd><?= e($c['admission_no']) ?></dd><?php endif; ?>
                        <dt>Batch</dt><dd><?= e($cardBatch) ?></dd>
                        <?php if ($cardCourse !== ''): ?><dt>Course</dt><dd><?= e($cardCourse) ?></dd><?php endif; ?>
                        <?php if ($c['emergency'] !== ''): ?><dt>Emergency</dt><dd><?= e($c['emergency']) ?></dd><?php endif; ?>
                    </dl>
                </div>
            </div>
            <div class="foot">
                <span>Valid until <?= e($validText) ?></span>
                <span><?= $phone !== '' ? e($phone) : 'Student ID card' ?></span>
            </div>
        </div>
    <?php endforeach; ?>
</div>
</body>
</html>
