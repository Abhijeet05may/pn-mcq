<?php

/**
 * The owner's "Institute at a glance" (admin/institute.php; Phase 17, decision
 * F81): admissions, money, attendance and results for a month on one page.
 *
 * It writes nothing and keeps no figure of its own: each part reads the
 * tables its own library keeps (or that library's reader: Fees, Ledger,
 * Revenue, Enquiry, Timetable), kept to the signed-in admin's branches with
 * the same Branch helpers those pages use. A part is there only while its
 * feature is on and the person may open the page it links to, so the
 * figures never show more than the pages behind them. Plans sold are the
 * whole site's, so only for an admin of every branch.
 */

declare(strict_types=1);

final class Glance
{
    /** Months in the results trend. */
    public const TREND_MONTHS = 6;
    /** Batches listed under attendance and results. */
    public const BATCHES = 8;
    /** The share of classes below which a batch's attendance is flagged. */
    public const LOW_ATTENDANCE = 75;

    /** 'Y-m' from the address, or this month. Never a month to come. */
    public static function month(?string $in): string
    {
        $in = (string)$in;
        if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $in) && $in <= date('Y-m') && $in >= '2020-01') {
            return $in;
        }
        return date('Y-m');
    }

    /** First and last day of a month, the last no later than today. */
    public static function span(string $month): array
    {
        $from = $month . '-01';
        $to = min(date('Y-m-t', (int)strtotime($from)), date('Y-m-d'));
        return [$from, $to];
    }

    /** Every part the person may see, for one month. */
    public static function build(string $month): array
    {
        [$from, $to] = self::span($month);
        $out = ['month' => $month, 'from' => $from, 'to' => $to];
        $out['admission'] = StaffAccess::allowsPage('admin/students.php') ? self::admission($from, $to) : null;
        $out['money'] = self::money($month, $from, $to);
        $out['attendance'] = Features::on('attendance') && Attendance::ready() && StaffAccess::allowsPage('admin/attendance.php')
            ? self::attendance($from, $to) : null;
        $out['results'] = StaffAccess::allowsPage('admin/attempts.php') ? self::results($month, $from, $to) : null;
        return $out;
    }

    private static function admission(string $from, string $to): array
    {
        $type = Student::typeSql(Student::TYPE_STUDENT, 's');
        $a = [
            'students' => (int)Db::value("SELECT COUNT(*) FROM students s WHERE s.deleted_at IS NULL AND s.is_active = 1 AND $type" . Branch::andIn('s')),
            'new_students' => (int)Db::value("SELECT COUNT(*) FROM students s WHERE s.deleted_at IS NULL AND $type AND s.created_at BETWEEN ? AND ?" . Branch::andIn('s'),
                [$from . ' 00:00:00', $to . ' 23:59:59']),
            'users' => null, 'new_users' => null, 'enquiries' => null,
        ];
        // People who made their own account have no branch: the whole institute's.
        if (Branch::scope() === null && StaffAccess::allowsPage('admin/users.php')) {
            $user = Student::typeSql(Student::TYPE_USER, 's');
            $a['users'] = (int)Db::value("SELECT COUNT(*) FROM students s WHERE s.deleted_at IS NULL AND $user");
            $a['new_users'] = (int)Db::value("SELECT COUNT(*) FROM students s WHERE s.deleted_at IS NULL AND $user AND s.created_at BETWEEN ? AND ?",
                [$from . ' 00:00:00', $to . ' 23:59:59']);
        }
        if (Features::on('crm') && Enquiry::ready() && StaffAccess::allowsPage('admin/enquiries.php')) {
            $a['enquiries'] = Enquiry::funnel($from, $to) + ['due' => Enquiry::dueCount()];
        }
        return $a;
    }

    private static function money(string $month, string $from, string $to): ?array
    {
        $m = ['fees' => null, 'book' => null, 'plans' => null];
        if (Features::on('fees') && Fees::ready() && StaffAccess::allowsPage('admin/fees.php')) {
            $prevFrom = date('Y-m-01', (int)strtotime($from . ' -1 month'));
            $owed = 0;
            $overdue = 0;
            $late = 0;
            foreach (Fees::overview() as $acc) {
                if ($acc['status'] === 'open' && $acc['balance'] > 0) {
                    $owed += (int)$acc['balance'];
                }
                if ($acc['overdue'] > 0) {
                    $overdue += (int)$acc['overdue'];
                    $late++;
                }
            }
            $m['fees'] = ['received' => Fees::receivedTotals($from, $to), 'prev' => Fees::receivedTotals($prevFrom, date('Y-m-t', (int)strtotime($prevFrom))),
                'owed' => $owed, 'overdue' => $overdue, 'late_accounts' => $late];
        }
        if (Features::on('ledger') && Ledger::ready() && StaffAccess::allowsPage('admin/ledger.php')) {
            $s = Ledger::statement($month);
            $m['book'] = ['income' => $s['income'], 'expense' => $s['expense'], 'net' => $s['net'], 'prev_net' => $s['prev']['net'],
                'expense_lines' => array_slice($s['expense_lines'], 0, 5)];
        }
        if (Features::on('plans') && Branch::scope() === null && StaffAccess::allowsPage('admin/payments.php')) {
            $r = Revenue::summary($from, $to);
            $m['plans'] = ['income' => (int)$r['income'], 'sales' => (int)$r['sales'], 'payers' => (int)$r['payers']];
        }
        return array_filter($m) ? $m : null;
    }

    private static function attendance(string $from, string $to): array
    {
        $rows = Db::all("SELECT b.id, b.name, SUM(sa.status <> 'excused') AS marked, SUM(sa.status IN ('present','late')) AS attended
                           FROM student_attendance sa JOIN class_sessions cs ON cs.id = sa.session_id JOIN batches b ON b.id = cs.batch_id
                          WHERE cs.class_date BETWEEN ? AND ?" . Branch::andIn('b') . '
                          GROUP BY b.id, b.name HAVING marked > 0', [$from, $to]);
        foreach ($rows as &$r) {
            $r['pct'] = (int)round(100 * (int)$r['attended'] / (int)$r['marked']);
        }
        unset($r);
        usort($rows, static fn($a, $b) => [$a['pct'], $a['name']] <=> [$b['pct'], $b['name']]);
        $marked = (int)array_sum(array_column($rows, 'marked'));
        $out = ['pct' => $marked > 0 ? (int)round(100 * array_sum(array_column($rows, 'attended')) / $marked) : null,
            'marked' => $marked, 'batches' => array_slice($rows, 0, self::BATCHES), 'low' => count(array_filter($rows, static fn($r) => $r['pct'] < self::LOW_ATTENDANCE)),
            'teachers' => null, 'classes' => null];
        // Today, whatever month is shown.
        $teachers = array_map(static fn($t) => (int)$t['id'], Attendance::teachers());
        if ($teachers) {
            $in = implode(',', $teachers);
            $out['teachers'] = ['all' => count($teachers), 'in' => (int)Db::value("SELECT COUNT(DISTINCT staff_id) FROM staff_punches
                WHERE kind = 'in' AND session_id IS NULL AND punched_at >= CURDATE() AND staff_id IN ($in)")];
        }
        if (Features::on('timetable') && Timetable::ready()) {
            $batchIds = array_map('intval', array_column(Db::all('SELECT b.id FROM batches b WHERE b.is_active = 1' . Branch::andIn('b')), 'id'));
            $today = date('Y-m-d');
            $c = ['all' => 0, 'taught' => 0, 'cancelled' => 0];
            foreach (Timetable::classes($batchIds, $today, $today) as $cl) {
                $c['all']++;
                $c['taught'] += $cl['status'] === 'taught' ? 1 : 0;
                $c['cancelled'] += $cl['status'] === 'cancelled' ? 1 : 0;
            }
            $out['classes'] = $c;
        }
        return $out;
    }

    private static function results(string $month, string $from, string $to): array
    {
        $closed = "a.status <> 'in_progress' AND a.mode <> 'daily'" . Branch::andStudentIn('a.student_id');
        $m = Db::one("SELECT COUNT(*) AS tests, COUNT(DISTINCT a.student_id) AS students,
                             AVG(CASE WHEN a.max_score > 0 THEN 100 * a.score / a.max_score END) AS pct
                        FROM quiz_attempts a WHERE $closed AND a.submitted_at BETWEEN ? AND ?", [$from . ' 00:00:00', $to . ' 23:59:59']);
        $trend = [];
        for ($i = self::TREND_MONTHS - 1; $i >= 0; $i--) {
            $mf = date('Y-m-01', (int)strtotime($month . '-01 -' . $i . ' month'));
            $mt = date('Y-m-t', (int)strtotime($mf));
            $r = Db::one("SELECT COUNT(*) AS tests, AVG(CASE WHEN a.max_score > 0 THEN 100 * a.score / a.max_score END) AS pct
                            FROM quiz_attempts a WHERE $closed AND a.submitted_at BETWEEN ? AND ?", [$mf . ' 00:00:00', $mt . ' 23:59:59']);
            $trend[] = ['month' => substr($mf, 0, 7), 'tests' => (int)$r['tests'], 'pct' => $r['pct'] !== null ? (int)round((float)$r['pct']) : null];
        }
        $batches = [];
        if (Batch::ready()) {
            $batches = Db::all("SELECT b.id, b.name, COUNT(*) AS tests, AVG(100 * a.score / a.max_score) AS pct
                                  FROM quiz_attempts a JOIN student_batches sb ON sb.student_id = a.student_id AND sb.left_at IS NULL
                                  JOIN batches b ON b.id = sb.batch_id AND b.is_active = 1
                                 WHERE $closed AND a.max_score > 0 AND a.submitted_at BETWEEN ? AND ?" . Branch::andIn('b') . '
                                 GROUP BY b.id, b.name ORDER BY pct ASC, b.name LIMIT ' . self::BATCHES, [$from . ' 00:00:00', $to . ' 23:59:59']);
            foreach ($batches as &$b) {
                $b['pct'] = (int)round((float)$b['pct']);
            }
            unset($b);
        }
        $waiting = null;
        if (Features::on('class_tests') && TeacherTest::ready() && StaffAccess::allowsPage('admin/teacher_tests.php')) {
            $branch = Branch::scope() === null ? '' : ' AND EXISTS (SELECT 1 FROM teacher_test_batches tb JOIN batches b ON b.id = tb.batch_id WHERE tb.test_id = t.id' . Branch::andIn('b') . ')';
            $waiting = (int)Db::value("SELECT COUNT(*) FROM teacher_tests t WHERE t.status = 'sent' AND t.results_at IS NULL AND t.closes_at <= NOW()$branch");
        }
        return ['tests' => (int)$m['tests'], 'students' => (int)$m['students'], 'pct' => $m['pct'] !== null ? (int)round((float)$m['pct']) : null,
            'trend' => $trend, 'batches' => $batches, 'waiting' => $waiting];
    }
}
