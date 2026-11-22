<?php
/**
 * A parent's conversations with their children's teachers and the office
 * (lib/Chat.php, migration 071, decision F32). Nobody sees their mobile
 * number or email; the office can read the conversations.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/parent_shell.php';
require_once __DIR__ . '/../includes/chat_page.php';

$parent = Guardian::requireParent();
Features::guard('chat');
if (!Chat::ready()) {
    redirect('parent/index.php');
}
$children = Guardian::children((int)$parent['id']);
$v = Chat::parentViewer($parent);
$state = chat_handle($v, 'parent/chat.php');

parent_open('Messages', $parent, $children, (int)($children[0]['id'] ?? 0), 'chat');
?>
<h1 style="margin: 0;">Messages</h1>
<p class="s-muted" style="margin: 0;">Write to your child's teachers or the office. Your mobile number and email are never shown.</p>
<?php chat_render($v, $state, 'parent/chat.php'); ?>
<?php parent_close(); ?>
