<?php
/**
 * The Students at risk list (lib/AtRisk.php), drawn the same for the admin
 * (admin/at_risk.php) and a teacher (teacher/at_risk.php): counts by reason,
 * a batch and reason filter, and each student with their reasons.
 */
declare(strict_types=1);

/**
 * @param list<array> $list      AtRisk::forAdmin() / forTeacher(), before the reason filter
 * @param list<array{id:int|string,name:string}> $batches the batches to choose from
 * @param string $page           the page, for the filter form and the counts' links
 * @param string $studentPage    a page that takes ?id=<student>
 * @param list<string> $reasons  the reasons this person can be shown
 */
function at_risk_render(array $list, array $batches, int $batchId, string $reason, string $page, string $studentPage, array $reasons): void
{
    $counts = AtRisk::counts($list);
    $shown = AtRisk::only($list, $reason);
    $base = $page . ($batchId ? '?batch=' . $batchId : '');
    $join = $batchId ? '&' : '?';
    ?>
    <div class="stat-grid">
        <a class="stat-card stat-link<?= $reason === '' ? ' is-full' : '' ?>" href="<?= e(url($base)) ?>"><div class="stat-val"><?= count($list) ?></div><div class="stat-label">Need a look</div></a>
        <?php foreach ($reasons as $k): ?>
            <a class="stat-card stat-link<?= $reason === $k ? ' is-full' : '' ?>" href="<?= e(url($base . $join . 'reason=' . $k)) ?>"><div class="stat-val"><?= (int)$counts[$k] ?></div><div class="stat-label"><?= e(AtRisk::REASONS[$k]) ?></div></a>
        <?php endforeach; ?>
    </div>

    <form method="get" action="<?= e(basename($page)) ?>" class="panel"><div class="panel-body">
        <div class="field-row" style="align-items: flex-end;">
            <div class="form-group"><label class="form-label" for="r-batch">Batch</label>
                <select id="r-batch" name="batch" class="form-control"><option value="0">Every batch</option>
                    <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= $batchId === (int)$b['id'] ? 'selected' : '' ?>><?= e((string)$b['name']) ?></option><?php endforeach; ?>
                </select></div>
            <div class="form-group"><label class="form-label" for="r-reason">Reason</label>
                <select id="r-reason" name="reason" class="form-control"><option value="">Any</option>
                    <?php foreach ($reasons as $k): ?><option value="<?= e($k) ?>" <?= $reason === $k ? 'selected' : '' ?>><?= e(AtRisk::REASONS[$k]) ?></option><?php endforeach; ?>
                </select></div>
            <div class="form-group"><button type="submit" class="btn">Show</button></div>
        </div>
    </div></form>

    <div class="panel">
        <div class="panel-head">Students <span class="cell-sub">most reasons first</span></div>
        <?php if (!$shown): ?>
            <div class="panel-body"><div class="empty-state"><strong>Nobody here</strong>No student <?= $reason !== '' ? 'has this reason' : 'needs a look' ?> by the limits in force.</div></div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Student</th><th>Batch</th><th>Reasons</th></tr></thead>
                    <tbody>
                    <?php foreach ($shown as $r): ?>
                        <tr>
                            <td class="cell-main"><a href="<?= e(url($studentPage . '?id=' . (int)$r['id'])) ?>"><?= e($r['name']) ?></a><span class="cell-sub" style="display: block;">Roll <?= e($r['roll_no']) ?></span></td>
                            <td class="cell-sub"><?= e($r['batches']) ?></td>
                            <td>
                                <?php foreach ($r['reasons'] as $k => $text): ?>
                                    <div><span class="pill pill-warn"><?= e(AtRisk::REASONS[$k]) ?></span> <?= e($text) ?></div>
                                <?php endforeach; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
    <?php
}
