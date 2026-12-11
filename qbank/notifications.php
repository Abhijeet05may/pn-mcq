<?php
/**
 * Every notification of the last Notices::DAYS days for this staff member
 * (the bell's "See all"). Opening it marks them read. What each role sees
 * is decided in Notices::forStaff().
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);
// From the teacher panel of an admin who teaches (2.7.0): the teacher's list, in that panel.
if (($_GET['as'] ?? '') === 'teacher') {
    Auth::teachAs();
}

$staff = Auth::user() ?? [];
$items = Notices::forStaff($staff, 200);
Notices::markSeen((int)($staff['id'] ?? 0));

$pageTitle = 'Notifications';
$area      = AREA_QBANK;
$navKey    = 'notifications';
require __DIR__ . '/../includes/header.php';
?>
<div class="panel">
    <div class="panel-head">The last <?= Notices::DAYS ?> days · <?= count($items) ?></div>
    <?php if (!$items): ?>
        <p class="nt-empty" style="padding: var(--space-6) var(--space-5);">Nothing new in the last <?= Notices::DAYS ?> days.</p>
    <?php else: ?>
        <ul class="nt-list nt-page">
            <?php foreach ($items as $i): ?>
                <li>
                    <a class="nt-item<?= $i['unread'] ? ' is-new' : '' ?>" href="<?= e(url($i['link'])) ?>">
                        <span class="nt-ic" aria-hidden="true"><?= Notices::icon($i['key']) ?></span>
                        <span class="nt-tx"><b><?= e($i['title']) ?></b><span><?= e($i['text']) ?></span><small title="<?= e(fmt_datetime($i['at'])) ?>"><?= e(Notices::ago($i['at'])) ?></small></span>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</div>
<p class="hint">What you see depends on your role: editors see the question bank, admins also students, doubts, messages and payments, the super admin also staff sign-ins and email.</p>

<?php require __DIR__ . '/../includes/footer.php'; ?>
