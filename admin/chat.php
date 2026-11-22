<?php
/**
 * Conversations for the admin (lib/Chat.php, migration 071, decision F32):
 * their own, those written to the office, and every conversation about a
 * student of their branches. Reading another's conversation about a student
 * is noted for the super admin; replying joins it; closing stops it.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/chat_page.php';

Auth::require(AREA_ADMIN);
Features::guard('chat');

$v = Chat::staffViewer(Auth::user());
$state = chat_handle($v, 'admin/chat.php');

$pageTitle = 'Conversations';
$area      = AREA_ADMIN;
$navKey    = 'chat';
require __DIR__ . '/../includes/header.php';
chat_render($v, $state, 'admin/chat.php');
require __DIR__ . '/../includes/footer.php';
