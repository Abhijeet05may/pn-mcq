<?php
/**
 * A written answer on a staff page that goes through a paper (teacher/
 * attempt.php, admin/attempt_view.php): the typed text, the photos, and the
 * marks and word given, or a note that it waits. Expects $q, $given,
 * $writtenFiles and $writtenChecks (TeacherTest::files() / checks() of the
 * paper) and $writtenFilePage ('teacher/answer_file.php').
 */
$wFiles = $writtenFiles[(int)$q['id']] ?? [];
$wCheck = $writtenChecks[(int)$q['id']] ?? null;
?>
<div class="written-staff">
    <div class="cell-sub">Their answer</div>
    <?php if (trim((string)$given) !== ''): ?><div class="written-staff-text"><?= nl2br(e((string)$given)) ?></div><?php endif; ?>
    <?php if ($wFiles): ?>
        <div class="written-staff-photos">
            <?php foreach ($wFiles as $i => $f): ?>
                <a href="<?= e(url($writtenFilePage . '?id=' . (int)$f['id'])) ?>" target="_blank" rel="noopener"><img src="<?= e(url($writtenFilePage . '?id=' . (int)$f['id'])) ?>" alt="Photo <?= $i + 1 ?> of their working" loading="lazy"></a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <?php if (trim((string)$given) === '' && !$wFiles): ?><div class="cell-sub">Not answered</div><?php endif; ?>
    <?php if ($wCheck): ?>
        <div><b><?= e(TeacherTest::num((float)$wCheck['marks'])) ?> of <?= e(TeacherTest::num((float)$q['marks_correct'])) ?> marks</b><?= trim((string)$wCheck['feedback']) !== '' ? ' · ' . e((string)$wCheck['feedback']) : '' ?></div>
    <?php elseif (trim((string)$given) !== '' || $wFiles): ?>
        <div><span class="pill pill-warn">Waiting for marks</span> <span class="cell-sub">Marks are given on the class test's Check written answers page.</span></div>
    <?php endif; ?>
</div>
<style>
    .written-staff { display: grid; gap: 8px; margin-top: 8px; }
    .written-staff-text { padding: 10px 12px; background: var(--surface-sunken); border-radius: var(--radius); }
    .written-staff-photos { display: flex; gap: 8px; flex-wrap: wrap; }
    .written-staff-photos img { width: 140px; height: 140px; object-fit: cover; border-radius: var(--radius); border: 1px solid var(--border); background: var(--figure-paper); }
</style>
