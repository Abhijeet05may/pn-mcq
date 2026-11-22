<?php
/**
 * A parent's inbox (lib/Inbox.php, migration 072): for each child, what the
 * child would see (homework, classes cancelled, tests and results, fees due,
 * notices, report cards, marks on paper) and their absent marks, and the
 * parent's unread messages. Never another student's.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/parent_shell.php';
require_once __DIR__ . '/../includes/inbox_list.php';

$parent = Guardian::requireParent();
if (!Inbox::ready()) {
    redirect('parent/index.php');
}
$pid = (int)$parent['id'];
$children = Guardian::children($pid);
$items = Inbox::parent($parent);
$seen = Inbox::seenAt('parent', $pid);
Inbox::markSeen('parent', $pid);

parent_open('Inbox', $parent, $children, (int)($children[0]['id'] ?? 0), 'inbox');
?>
<h1 style="margin: 0;">Inbox</h1>
<p class="s-muted" style="margin: 0;">What is new for your <?= count($children) > 1 ? 'children' : 'child' ?> in the last <?= Inbox::DAYS ?> days.</p>
<?php inbox_list($items, $seen, 'Nothing new. Homework, classes, tests, absences, fees and notices show here.'); ?>
<?php parent_close(); ?>
