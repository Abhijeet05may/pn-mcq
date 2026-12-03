<?php
/**
 * A teacher's own ratings from feedback surveys (lib/Survey.php, migration
 * 086; decision F71). Their own data only, so open to every teacher
 * (StaffAccess::OPEN_PAGES). The count always; the average and spread only
 * from Survey::MIN_SHOW answers. Never who rated, and never a written answer.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);
Features::guard('surveys');

$rows = Survey::forTeacher((int)Auth::user()['id']);

$pageTitle = 'My feedback';
$area      = AREA_TEACHER;
$navKey    = 'teacher-feedback';
require __DIR__ . '/../includes/header.php';
?>
<?php if (!$rows): ?>
    <div class="panel"><div class="panel-body empty-state">No survey has asked about you yet. When the institute asks your batch to rate its teachers, your average shows here once <?= Survey::MIN_SHOW ?> have answered.</div></div>
<?php endif; ?>
<?php foreach ($rows as $r): ?>
    <div class="panel"><div class="panel-body">
        <h2 style="font-size: 15px; margin: 0 0 var(--space-2);"><?= e((string)$r['title']) ?>
            <span class="cell-sub"><?= e($r['batch_name'] ? (string)$r['batch_name'] : 'Every batch') ?> · <?= e(Survey::STATUS[$r['status']]) ?></span></h2>
        <?php if (!$r['shown']): ?>
            <p class="cell-sub" style="margin: 0;"><?= (int)$r['n'] ?> answer<?= (int)$r['n'] === 1 ? '' : 's' ?> so far. Your average shows from <?= Survey::MIN_SHOW ?>, so that no one answer can be told apart.</p>
        <?php else:
            $max = max(1, (int)$r['n']); ?>
            <p style="margin: 0 0 var(--space-2);">Average <strong><?= e(number_format((float)$r['avg'], 1)) ?></strong> of 5 <span class="cell-sub">from <?= (int)$r['n'] ?> answers</span></p>
            <ul class="istat-bars" aria-label="How many gave each number">
                <?php foreach ($r['dist'] as $val => $cnt): $pct = (int)round(100 * $cnt / $max); ?>
                    <li><span class="istat-label"><?= (int)$val ?></span><span class="istat-track"><span class="istat-fill" style="width: <?= $pct ?>%"></span></span><span class="istat-num"><?= (int)$cnt ?> · <?= $pct ?>%</span></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div></div>
<?php endforeach; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
