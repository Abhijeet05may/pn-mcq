<?php
/**
 * A student's inbox (lib/Inbox.php, migration 072): homework, classes
 * cancelled, class tests and their results, answered doubts, fees due,
 * notices, report cards, marks on paper and unread messages, newest first.
 * Opening it marks everything seen.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';
require_once __DIR__ . '/../includes/inbox_list.php';

Student::requireStudent();
$sid = (int)Student::id();
if ($sid === 0 || !Inbox::ready()) {
    flash('The inbox is for students with an account. Sign in to see yours.', 'error');
    redirect('student/select.php');
}
$items = Inbox::student($sid);
$seen = Inbox::seenAt('student', $sid);
Inbox::markSeen('student', $sid);

student_shell_start('Inbox', 'inbox');
?>
<main class="s-main narrow">
    <div class="s-head">
        <h1>Inbox</h1>
        <p>What is new for you in the last <?= Inbox::DAYS ?> days. Open one to go to it.</p>
    </div>
    <?php inbox_list($items, $seen, 'Nothing new. Homework, classes, tests, fees and notices for you show here.'); ?>
</main>
<?php student_shell_end(); ?>
