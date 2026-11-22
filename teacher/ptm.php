<?php
/**
 * The teacher's parent-teacher meetings (lib/Ptm.php, migration 073): each
 * day they are at, their hours and link, and who booked which time: the
 * student's name, roll number and batch. Never a parent's name, mobile
 * number or email (F8).
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);
Features::guard('ptm');

$tid = (int)Auth::user()['id'];
$days = Ptm::forTeacher($tid);

$pageTitle = 'Parent meetings';
$area      = AREA_TEACHER;
$navKey    = 'teacher-ptm';
require __DIR__ . '/../includes/header.php';
?>
<?php if (!$days): ?>
    <div class="panel"><div class="panel-body"><span class="cell-sub">No parent-teacher meeting with you on it. When the office adds you to one, your list shows here.</span></div></div>
<?php endif; ?>
<?php foreach ($days as $d): ?>
    <div class="panel">
        <div class="panel-head"><?= e((string)$d['title']) ?> · <?= e(date('l j M Y', (int)strtotime((string)$d['held_on']))) ?>
            <?php if ($d['status'] === 'cancelled'): ?><span class="pill pill-danger">Called off</span><?php endif; ?></div>
        <div class="panel-body">
            <p class="cell-sub" style="margin-top: 0;">Your hours: <?= e(Timetable::time(substr((string)$d['starts_at'], 0, 5)) . ' – ' . Timetable::time(substr((string)$d['ends_at'], 0, 5))) ?>
                · <?= (int)$d['slot_min'] ?> minutes each · <?= e(Ptm::MODES[$d['mode']]) ?><?= $d['room'] ? ', room ' . e((string)$d['room']) : ($d['place'] ? ', ' . e((string)$d['place']) : '') ?></p>
            <?php if ($d['mode'] === 'online' && ($d['my_link'] ?: $d['link'])): ?>
                <p><a href="<?= e((string)($d['my_link'] ?: $d['link'])) ?>" target="_blank" rel="noopener noreferrer">Meeting link</a></p>
            <?php endif; ?>
            <?php if ($d['status'] === 'cancelled'): ?><p><?= e((string)$d['cancel_note']) ?></p><?php endif; ?>
        </div>
        <?php if ($d['bookings']): ?>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>Time</th><th>Student</th><th>Batch</th></tr></thead>
                <tbody>
                <?php foreach ($d['bookings'] as $k): ?>
                    <tr>
                        <td><?= e(Timetable::time(substr((string)$k['slot_at'], 0, 5))) ?></td>
                        <td class="cell-main"><?= e((string)$k['student_name']) ?> <span class="cell-sub"><?= e((string)$k['roll_no']) ?></span></td>
                        <td class="cell-sub"><?= e((string)($k['batches'] ?? '')) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php elseif ($d['status'] !== 'cancelled'): ?>
            <div class="panel-body" style="padding-top: 0;"><span class="cell-sub">No parent has booked yet.</span></div>
        <?php endif; ?>
    </div>
<?php endforeach; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
