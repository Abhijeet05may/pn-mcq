<?php
/**
 * One teacher's month (lib/TeacherReport.php), drawn the same for the
 * teacher (teacher/my_report.php) and the admin (admin/attendance.php,
 * tab "Teacher report"). Markup only.
 */
function teacher_report_view(array $r): void
{
    $c = $r['classes'];
    $h = $r['hours'];
    $w = $r['work'];
    $num = static fn($v): string => rtrim(rtrim(number_format((float)$v, 1), '0'), '.');
    $groups = [
        'Classes' => [
            ['In the timetable', $c['planned'], ''],
            ['Taught', $c['taught'], ''],
            ['Cancelled', $c['cancelled'], ''],
            ['Day passed, not marked', $c['missed'], $c['missed'] ? 'warn' : ''],
            ['Extra classes added', $c['extra'], ''],
            ['Covered as substitute', $c['covered'], ''],
        ],
        'Time' => [
            ['Teaching hours', Attendance::duration((int)$h['minutes']), ''],
            ['Taught without a class punch', $h['no_punch'], ''],
            ['Started late', $h['late'], $h['late'] ? 'warn' : ''],
            ['Ended early', $h['early'], $h['early'] ? 'warn' : ''],
            ['Days punched in', $h['days'], ''],
            ['Time at work', Attendance::duration((int)$h['work_minutes']), ''],
            ['Days on leave', $num($h['leave_days']), ''],
        ],
        'Work' => [
            ['Study material uploaded', $w['materials'] . ($w['materials_waiting'] ? ' (' . $w['materials_waiting'] . ' waiting)' : ''), ''],
            ['Homework set', $w['homework_set'], ''],
            ['Homework checked', $w['homework_checked'], ''],
            ['Doubts answered', $w['doubts'], ''],
            ['Average time to answer', Doubts::hours($w['doubt_hours']), ''],
            ['Notes on students', $w['feedback'], ''],
            ['Class tests sent', $w['tests_sent'], ''],
            ['Tests on paper added', $w['offline_tests'], ''],
        ],
    ];
    foreach ($groups as $title => $rows): ?>
        <div class="panel">
            <div class="panel-head"><?= e($title) ?></div>
            <div class="panel-body tr-grid">
                <?php foreach ($rows as [$label, $value, $tone]): ?>
                    <div class="tr-cell"><div class="cell-sub"><?= e($label) ?></div>
                        <b class="tr-num"><?php if ($tone === 'warn'): ?><span class="pill pill-warn"><?= e((string)$value) ?></span><?php else: ?><?= e((string)$value) ?><?php endif; ?></b></div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endforeach; ?>
    <style>
        .tr-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(170px, 1fr)); gap: 14px 18px; }
        .tr-num { font-size: 20px; }
    </style>
    <?php
}
