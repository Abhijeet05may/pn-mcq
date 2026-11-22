<?php
/**
 * A student's conversations with their teachers and the office (lib/Chat.php,
 * migration 071). Only for a signed-in account; the office can read them.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';
require_once __DIR__ . '/../includes/chat_page.php';

Student::requireStudent();
Features::guard('chat');
$sid = Student::id();
if ($sid === null || !Chat::ready()) {
    redirect('student/home.php');
}
$v = Chat::studentViewer($sid);
$state = chat_handle($v, 'student/chat.php');

student_shell_start('Messages', 'messages');
?>
<main class="s-main">
    <div class="s-head">
        <h1>Messages</h1>
        <p>Write to your teachers or the office. Your mobile number and email are never shown.</p>
    </div>
    <?php chat_render($v, $state, 'student/chat.php'); ?>
</main>
<?php student_shell_end(); ?>
