<?php
/**
 * The student's calendar (lib/Calendar.php, migration 073): holidays, exams
 * and events of the batches they are in now (or of everyone, when in none).
 * On a holiday their classes are off.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';
require_once __DIR__ . '/../includes/calendar_view.php';

Student::requireStudent();
Features::guard('calendar');
$sid = (int)Student::id();
if ($sid === 0 || !Calendar::ready()) {
    flash('The calendar is for students with an account. Sign in to see it.', 'error');
    redirect('student/select.php');
}
$month = calendar_month();
$events = Calendar::forStudent($sid, $month . '-01', date('Y-m-t', strtotime($month . '-01')));

student_shell_start('Calendar', 'calendar');
?>
<main class="s-main narrow">
    <div class="s-head">
        <h1>Calendar</h1>
        <p>Holidays, exams and events. On a holiday there are no classes.</p>
    </div>
    <?php calendar_view($events, $month, 'student/calendar.php'); ?>
</main>
<?php student_shell_end(); ?>
