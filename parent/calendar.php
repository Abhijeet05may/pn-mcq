<?php
/**
 * A child's calendar for their parent (lib/Calendar.php, migration 073): the
 * holidays, exams and events the child sees. Never another student's.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/parent_shell.php';
require_once __DIR__ . '/../includes/calendar_view.php';

$parent = Guardian::requireParent();
Features::guard('calendar');
$children = Guardian::children((int)$parent['id']);
$child = Guardian::child((int)$parent['id'], (int)($_GET['child'] ?? ($children[0]['id'] ?? 0)));
if (!$child || !Calendar::ready()) {
    redirect('parent/index.php');
}
$sid = (int)$child['id'];
$month = calendar_month();
$events = Calendar::forStudent($sid, $month . '-01', date('Y-m-t', strtotime($month . '-01')));

parent_open('Calendar', $parent, $children, $sid, 'calendar');
?>
<h1 style="margin: 0;">Calendar<?= count($children) > 1 ? ': ' . e((string)$child['name']) : '' ?></h1>
<?php if (count($children) > 1): ?>
    <p class="s-muted" style="margin: 0;">
        <?php foreach ($children as $c): ?>
            <a class="s-btn quiet sm" href="<?= e(url('parent/calendar.php?child=' . (int)$c['id'])) ?>" <?= (int)$c['id'] === $sid ? 'aria-current="page"' : '' ?>><?= e((string)$c['name']) ?></a>
        <?php endforeach; ?>
    </p>
<?php endif; ?>
<p class="s-muted" style="margin: 0;">Holidays, exams and events. On a holiday there are no classes.</p>
<?php calendar_view($events, $month, 'parent/calendar.php?child=' . $sid); ?>
<?php parent_close(); ?>
