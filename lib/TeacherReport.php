<?php

/**
 * A teacher's month in one place (Phase 10.3, institute_teacher_role.md
 * part 12): classes planned, taught, cancelled and missed, punches late or
 * early, teaching and covering, leave, study material, homework set and
 * checked, doubts answered and how fast, notes on students and tests sent.
 *
 * Read only: each number comes from the table that already holds it, through
 * the lib that owns it where one decides (Timetable, Attendance, Leave,
 * Doubts). A part whose table an older copy lacks reads as nothing.
 * The teacher sees their own (teacher/my_report.php); an admin sees any
 * teacher they may see (admin/attendance.php, tab "Teacher report").
 */

declare(strict_types=1);

final class TeacherReport
{
    /**
     * @return array{month:string,from:string,to:string,classes:array<string,int>,hours:array<string,int|float>,
     *               work:array<string,int|float|null>}
     */
    public static function month(int $tid, string $month): array
    {
        [$from, $to] = Attendance::monthRange($month);
        $month = substr($from, 0, 7);
        $today = date('Y-m-d');
        $out = [
            'month' => $month, 'from' => $from, 'to' => $to,
            'classes' => ['planned' => 0, 'taught' => 0, 'cancelled' => 0, 'missed' => 0, 'extra' => 0, 'covered' => 0],
            'hours' => ['minutes' => 0, 'no_punch' => 0, 'late' => 0, 'early' => 0, 'work_minutes' => 0, 'days' => 0, 'leave_days' => 0.0],
            'work' => ['materials' => 0, 'materials_waiting' => 0, 'homework_set' => 0, 'homework_checked' => 0, 'doubts' => 0, 'doubt_hours' => null,
                'feedback' => 0, 'tests_sent' => 0, 'offline_tests' => 0],
        ];
        $safe = static function (callable $f): void {
            try {
                $f();
            } catch (PDOException $e) {
                error_log('teacher report: ' . $e->getMessage());
            }
        };

        if (Timetable::ready()) {
            $safe(static function () use (&$out, $tid, $from, $to, $today): void {
                // A weekly slot with no first day reaches back over every week; a class
                // before the slot was put in the timetable was never planned, so not missed.
                $madeOn = array_column(Db::all('SELECT id, DATE(created_at) AS d FROM class_slots'), 'd', 'id');
                foreach (Timetable::forTeacher($tid, $from, $to) as $c) {
                    if ($c['session_id'] === null && $c['slot_id'] !== null && isset($madeOn[$c['slot_id']]) && $c['date'] < $madeOn[$c['slot_id']]) {
                        continue;
                    }
                    // A holiday's classes were never to be taught (lib/Calendar.php).
                    if (!empty($c['holiday'])) {
                        continue;
                    }
                    $out['classes']['planned']++;
                    if ($c['status'] === 'cancelled') {
                        $out['classes']['cancelled']++;
                    } elseif ($c['status'] === 'scheduled' && $c['date'] < $today) {
                        // A class whose day has passed with nothing marked.
                        $out['classes']['missed']++;
                    }
                    if ($c['extra'] && ($c['created_by'] ?? null) === $tid) {
                        $out['classes']['extra']++;
                    }
                    if (($c['cover_id'] ?? null) === $tid) {
                        $out['classes']['covered']++;
                    }
                }
            });
        }
        if (Attendance::ready()) {
            $safe(static function () use (&$out, $tid, $month): void {
                $h = Attendance::hours($tid, $month);
                $out['classes']['taught'] = $h['classes'];
                $out['hours'] = ['minutes' => $h['class_minutes'], 'no_punch' => $h['no_punch'], 'late' => $h['late'], 'early' => $h['early'],
                    'work_minutes' => $h['work_minutes'], 'days' => count(array_filter($h['days'], static fn($d) => $d['in'] !== null)),
                    'leave_days' => $h['leave_days']];
            });
        } elseif (Timetable::ready()) {
            $out['classes']['taught'] = (int)Db::value("SELECT COUNT(*) FROM class_sessions WHERE status = 'done' AND marked_by_id = ? AND class_date BETWEEN ? AND ?", [$tid, $from, $to]);
        }
        $end = $to . ' 23:59:59';
        $safe(static function () use (&$out, $tid, $from, $end): void {
            if (self::hasColumn('notes', 'uploaded_by_id')) {
                $r = Db::one("SELECT COUNT(*) AS n, SUM(status = 'pending') AS w FROM notes WHERE uploaded_by_id = ? AND created_at BETWEEN ? AND ?", [$tid, $from, $end]);
                $out['work']['materials'] = (int)($r['n'] ?? 0);
                $out['work']['materials_waiting'] = (int)($r['w'] ?? 0);
            }
        });
        if (Homework::ready()) {
            $safe(static function () use (&$out, $tid, $from, $end): void {
                $out['work']['homework_set'] = (int)Db::value('SELECT COUNT(*) FROM homework WHERE created_by_id = ? AND created_at BETWEEN ? AND ?', [$tid, $from, $end]);
                $out['work']['homework_checked'] = (int)Db::value('SELECT COUNT(*) FROM homework_submissions WHERE checked_by_id = ? AND checked_at BETWEEN ? AND ?', [$tid, $from, $end]);
            });
        }
        $safe(static function () use (&$out, $tid, $from, $end): void {
            if (self::hasColumn('doubts', 'replied_by_id')) {
                $r = Db::one('SELECT COUNT(*) AS n, AVG(TIMESTAMPDIFF(MINUTE, created_at, replied_at)) / 60 AS h FROM doubts
                               WHERE replied_by_id = ? AND replied_at BETWEEN ? AND ?', [$tid, $from, $end]);
                $out['work']['doubts'] = (int)($r['n'] ?? 0);
                $out['work']['doubt_hours'] = isset($r['h']) && $r['h'] !== null ? (float)$r['h'] : null;
            }
        });
        $safe(static function () use (&$out, $tid, $from, $end): void {
            if (self::hasColumn('teacher_feedback', 'admin_user_id')) {
                $out['work']['feedback'] = (int)Db::value('SELECT COUNT(*) FROM teacher_feedback WHERE admin_user_id = ? AND created_at BETWEEN ? AND ?', [$tid, $from, $end]);
            }
        });
        if (TeacherTest::ready()) {
            $safe(static function () use (&$out, $tid, $from, $end): void {
                $out['work']['tests_sent'] = (int)Db::value("SELECT COUNT(*) FROM teacher_tests WHERE teacher_id = ? AND sent_at BETWEEN ? AND ?", [$tid, $from, $end]);
            });
        }
        if (OfflineTest::ready()) {
            $safe(static function () use (&$out, $tid, $from, $end): void {
                $out['work']['offline_tests'] = (int)Db::value('SELECT COUNT(*) FROM offline_tests WHERE created_by_id = ? AND created_at BETWEEN ? AND ?', [$tid, $from, $end]);
            });
        }
        return $out;
    }

    private static array $cols = [];

    private static function hasColumn(string $table, string $column): bool
    {
        $k = "$table.$column";
        if (!isset(self::$cols[$k])) {
            try {
                self::$cols[$k] = (bool)Db::value('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $column]);
            } catch (PDOException $e) {
                self::$cols[$k] = false;
            }
        }
        return self::$cols[$k];
    }
}
