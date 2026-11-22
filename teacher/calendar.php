<?php
/**
 * The teacher's calendar (lib/Calendar.php, migration 073): holidays, exams
 * and events of the batches they are on duty in. On a holiday those
 * batches' classes are off. Open to every teacher (StaffAccess::OPEN_PAGES):
 * it shows nothing about a student.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/calendar_view.php';

Auth::require(AREA_TEACHER);
Features::guard('calendar');

$tid = (int)Auth::user()['id'];
$month = calendar_month();
$events = Calendar::forTeacher($tid, $month . '-01', date('Y-m-t', strtotime($month . '-01')));

$pageTitle = 'Calendar';
$area      = AREA_TEACHER;
$navKey    = 'teacher-calendar';
require __DIR__ . '/../includes/header.php';
?>
<div class="panel"><div class="panel-body">
    <?php calendar_view($events, $month, 'teacher/calendar.php'); ?>
</div></div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
