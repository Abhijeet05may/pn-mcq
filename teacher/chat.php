<?php
/**
 * A teacher's conversations (lib/Chat.php, migration 071, decision F32):
 * with the students of their batches and those students' parents. No mobile
 * number or email is shown; the admin may read every conversation.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/chat_page.php';

Auth::require(AREA_TEACHER);
Features::guard('chat');

$v = Chat::staffViewer(Auth::user());
$state = chat_handle($v, 'teacher/chat.php');

$pageTitle = 'Messages';
$area      = AREA_TEACHER;
$navKey    = 'teacher-chat';
require __DIR__ . '/../includes/header.php';
chat_render($v, $state, 'teacher/chat.php');
require __DIR__ . '/../includes/footer.php';
