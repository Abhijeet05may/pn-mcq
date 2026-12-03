<?php

/**
 * Students at risk (Phase 15, release 1.65.0; decision F70): the students of
 * a batch who need a look, each with the reasons. Worked out on read and
 * never stored, like the institute at a glance: attendance, marks, papers,
 * homework and fees are read through their owners (Attendance::shares(),
 * Homework::missedCounts(), Fees::longOverdue()) and quiz_attempts.
 *
 * Who is listed: the active students now in an active batch, kept to the
 * admin's branches (Branch::scope() of the person asked for, so the weekly
 * email can ask for each admin); for a teacher, their own students
 * (Teacher::studentSql()). A fee reason is never given to a teacher (F8),
 * and to an admin only with Institute fees (money.fees).
 *
 * The limits are settings (risk_*), changed on admin/at_risk.php by an admin
 * of every branch; 0 switches a reason off. Marking never reads any of it.
 */

declare(strict_types=1);

final class AtRisk
{
    /** key => [setting, default, lowest, highest, label] */
    public const LIMITS = [
        'attendance'      => ['risk_attendance', 75, 0, 100, 'Attendance below (%)'],
        'attendance_days' => ['risk_attendance_days', 30, 7, 120, 'Attendance counted over (days)'],
        'average'         => ['risk_average', 40, 0, 100, 'Average of the last papers below (%)'],
        'drop'            => ['risk_drop', 10, 0, 100, 'Marks fallen by (points)'],
        'quiet_days'      => ['risk_quiet_days', 14, 0, 120, 'No test for (days)'],
        'homework'        => ['risk_homework', 2, 0, 20, 'Homework not handed in (pieces, last 30 days)'],
        'fee_days'        => ['risk_fee_days', 7, 0, 120, 'A fee overdue for (days)'],
    ];

    public const REASONS = ['attendance' => 'Attendance', 'marks' => 'Marks', 'quiet' => 'No test', 'homework' => 'Homework', 'fees' => 'Fees'];

    /** Attendance is judged only once this many classes were marked in the days counted. */
    public const MIN_CLASSES = 4;
    /** An average is judged only over at least this many papers. */
    public const MIN_PAPERS = 3;
    /** How far back homework not handed in is counted. */
    public const HOMEWORK_DAYS = 30;
    /** The weekly email goes on Monday from this hour. */
    public const WEEKLY_HOUR = 8;

    private const WEEKLY = 'risk_weekly';
    private const WEEKLY_SENT = 'risk_weekly_sent';

    // ---- limits ---------------------------------------------------------------------

    /** @return array<string,int> the limits in force */
    public static function limits(): array
    {
        $out = [];
        foreach (self::LIMITS as $k => [$setting, $default, $lo, $hi]) {
            $v = get_setting($setting);
            $out[$k] = ($v === null || $v === '' || !is_numeric($v)) ? $default : max($lo, min($hi, (int)$v));
        }
        return $out;
    }

    public static function weeklyOn(): bool
    {
        return get_setting(self::WEEKLY) === '1';
    }

    /** Whether this admin may change the limits: the whole institute's, so an admin of every branch. */
    public static function mayChange(?array $staff = null): bool
    {
        $staff ??= Auth::user();
        return in_array($staff['role'] ?? '', [ROLE_ADMIN, ROLE_SUPER], true) && !Branch::limited($staff);
    }

    /** Save the limits and the weekly email switch (a staff_audit line). */
    public static function saveLimits(array $staff, array $in): void
    {
        if (!self::mayChange($staff)) {
            throw new InvalidArgumentException('Only an admin of every branch changes the limits.');
        }
        $before = self::limits() + ['weekly' => self::weeklyOn()];
        $new = [];
        foreach (self::LIMITS as $k => [$setting, , $lo, $hi, $label]) {
            $v = trim((string)($in[$k] ?? ''));
            if (!preg_match('/^\d{1,3}$/', $v) || (int)$v < $lo || (int)$v > $hi) {
                throw new InvalidArgumentException("$label: give a whole number from $lo to $hi.");
            }
            $new[$k] = (int)$v;
        }
        foreach (self::LIMITS as $k => [$setting]) {
            set_setting($setting, (string)$new[$k]);
        }
        $new['weekly'] = !empty($in['weekly']);
        set_setting(self::WEEKLY, $new['weekly'] ? '1' : '0');
        if ($new != $before) {
            StaffAudit::log('risk.limits', 'Students at risk', ['before' => $before, 'after' => $new], $staff);
        }
    }

    // ---- the lists --------------------------------------------------------------------

    /**
     * The students of an admin's branches who need a look (batch 0: every
     * batch they may see).
     *
     * @return list<array{id:int,name:string,roll_no:string,batches:string,reasons:array<string,string>}>
     */
    public static function forAdmin(?array $staff = null, int $batchId = 0): array
    {
        $staff ??= Auth::user();
        if (!Batch::ready() || !Features::on('at_risk')) {
            return [];
        }
        $scope = Branch::scope($staff);
        $sql = 'SELECT s.id, s.name, s.roll_no, s.created_at FROM students s
                 WHERE s.deleted_at IS NULL AND s.is_active = 1
                   AND EXISTS (SELECT 1 FROM student_batches sb_r JOIN batches b_r ON b_r.id = sb_r.batch_id
                                WHERE sb_r.student_id = s.id AND sb_r.left_at IS NULL AND b_r.is_active = 1'
            . ($batchId > 0 ? ' AND sb_r.batch_id = ' . $batchId : '') . ')'
            . ($scope !== null ? ' AND s.branch_id IN (' . implode(',', array_map('intval', $scope)) . ')' : '');
        $fees = Features::on('fees') && StaffAccess::allows('money.fees', $staff);
        return self::build(Db::all($sql . ' ORDER BY s.name, s.roll_no'), $fees, null);
    }

    /** A teacher's own students who need a look; never a fee reason. */
    public static function forTeacher(int $tid, int $batchId = 0): array
    {
        if (!Batch::ready() || !Features::on('at_risk') || ($batchId > 0 && !Teacher::hasBatch($tid, $batchId))) {
            return [];
        }
        $rows = Db::all('SELECT s.id, s.name, s.roll_no, s.created_at FROM students s
                          WHERE s.deleted_at IS NULL AND s.is_active = 1 AND ' . Teacher::studentSql('s')
            . ($batchId > 0 ? ' AND EXISTS (SELECT 1 FROM student_batches sb_r WHERE sb_r.student_id = s.id AND sb_r.batch_id = ' . $batchId . ' AND sb_r.left_at IS NULL)' : '')
            . ' ORDER BY s.name, s.roll_no', [$tid]);
        return self::build($rows, false, $tid);
    }

    /** @return array<string,int> reason => students with it */
    public static function counts(array $list): array
    {
        $out = array_fill_keys(array_keys(self::REASONS), 0);
        foreach ($list as $r) {
            foreach (array_keys($r['reasons']) as $k) {
                $out[$k]++;
            }
        }
        return $out;
    }

    /** Keep only the students with this reason ('' keeps all). */
    public static function only(array $list, string $reason): array
    {
        return isset(self::REASONS[$reason]) ? array_values(array_filter($list, static fn($r) => isset($r['reasons'][$reason]))) : $list;
    }

    /**
     * @param list<array{id:int|string,name:string,roll_no:string,created_at:string}> $rows
     */
    private static function build(array $rows, bool $fees, ?int $tid): array
    {
        if (!$rows) {
            return [];
        }
        $lim = self::limits();
        $ids = array_map('intval', array_column($rows, 'id'));
        $in = implode(',', $ids);
        $now = time();

        // When each student came into their batches now: no test, homework
        // or attendance is held against the days before.
        $joined = array_column(Db::all("SELECT student_id, MIN(joined_at) AS j FROM student_batches WHERE left_at IS NULL AND student_id IN ($in) GROUP BY student_id"), 'j', 'student_id');
        $batchNames = array_column(Db::all(
            "SELECT sb.student_id, GROUP_CONCAT(DISTINCT b.name ORDER BY b.name SEPARATOR ', ') AS names
               FROM student_batches sb JOIN batches b ON b.id = sb.batch_id
              WHERE sb.left_at IS NULL AND sb.student_id IN ($in)"
            . ($tid !== null ? ' AND sb.batch_id IN (SELECT bt.batch_id FROM batch_teachers bt WHERE bt.admin_user_id = ' . $tid . ' AND ' . Teacher::onDutySql('bt') . ')' : '')
            . ' GROUP BY sb.student_id'), 'names', 'student_id');

        $attendance = ($lim['attendance'] > 0 && Features::on('attendance'))
            ? Attendance::shares($ids, date('Y-m-d', strtotime('-' . $lim['attendance_days'] . ' days', $now))) : [];
        $homework = ($lim['homework'] > 0 && Features::on('homework'))
            ? Homework::missedCounts($ids, date('Y-m-d H:i:s', $now - self::HOMEWORK_DAYS * 86400)) : [];
        $owed = ($fees && $lim['fee_days'] > 0 && Fees::on()) ? Fees::longOverdue($ids, $lim['fee_days']) : [];

        // Papers: every closed paper but the daily revision set, which is old mistakes on purpose.
        $last = array_column(Db::all("SELECT student_id, MAX(started_at) AS t FROM quiz_attempts
                                       WHERE student_id IN ($in) AND status <> 'in_progress' AND mode <> 'daily' GROUP BY student_id"), 't', 'student_id');
        $pcts = [];
        foreach (Db::all("SELECT student_id, 100 * score / max_score AS pct FROM quiz_attempts
                           WHERE student_id IN ($in) AND status <> 'in_progress' AND mode <> 'daily' AND max_score > 0
                             AND started_at >= NOW() - INTERVAL 180 DAY
                           ORDER BY student_id, started_at DESC, id DESC") as $p) {
            $sid = (int)$p['student_id'];
            if (count($pcts[$sid] ?? []) < 6) {
                $pcts[$sid][] = (float)$p['pct'];
            }
        }

        $out = [];
        foreach ($rows as $r) {
            $sid = (int)$r['id'];
            $since = strtotime((string)($joined[$sid] ?? $r['created_at'])) ?: $now;
            $days = (int)floor(($now - $since) / 86400);
            $why = [];

            $a = $attendance[$sid] ?? null;
            if ($a && $a['marked'] >= self::MIN_CLASSES) {
                $share = (int)round(100 * $a['attended'] / $a['marked']);
                if ($share < $lim['attendance']) {
                    $why['attendance'] = "Attendance $share% ({$a['attended']} of {$a['marked']} classes in {$lim['attendance_days']} days)";
                }
            }

            $p = $pcts[$sid] ?? [];
            $marks = [];
            if ($lim['drop'] > 0 && count($p) >= 6) {
                $newer = array_sum(array_slice($p, 0, 3)) / 3;
                $older = array_sum(array_slice($p, 3, 3)) / 3;
                if ($older - $newer >= $lim['drop']) {
                    $marks[] = 'Marks falling: last three ' . round($newer) . '%, the three before ' . round($older) . '%';
                }
            }
            if ($lim['average'] > 0 && count($p) >= self::MIN_PAPERS) {
                $five = array_slice($p, 0, 5);
                $avg = array_sum($five) / count($five);
                if ($avg < $lim['average']) {
                    $marks[] = 'Average ' . round($avg) . '% over the last ' . count($five) . ' papers';
                }
            }
            if ($marks) {
                $why['marks'] = implode('; ', $marks);
            }

            if ($lim['quiet_days'] > 0 && $days >= $lim['quiet_days']) {
                $t = isset($last[$sid]) ? strtotime((string)$last[$sid]) : null;
                if ($t === null) {
                    $why['quiet'] = 'No test yet';
                } elseif ($t < $now - $lim['quiet_days'] * 86400) {
                    $why['quiet'] = 'No test for ' . (int)floor(($now - $t) / 86400) . ' days';
                }
            }

            $hw = $homework[$sid] ?? 0;
            if ($hw >= $lim['homework'] && $hw > 0) {
                $why['homework'] = $hw . ' piece' . ($hw === 1 ? '' : 's') . ' of homework not handed in (' . self::HOMEWORK_DAYS . ' days)';
            }

            if (isset($owed[$sid])) {
                $late = (int)floor(($now - strtotime($owed[$sid]['since'])) / 86400);
                $why['fees'] = Fees::money($owed[$sid]['owed']) . ' overdue, the oldest ' . $late . ' days';
            }

            if ($why) {
                $out[] = ['id' => $sid, 'name' => (string)$r['name'], 'roll_no' => (string)$r['roll_no'],
                          'batches' => (string)($batchNames[$sid] ?? ''), 'reasons' => $why];
            }
        }
        usort($out, static fn($x, $y) => [count($y['reasons']), $x['name']] <=> [count($x['reasons']), $y['name']]);
        return $out;
    }

    // ---- the weekly email -----------------------------------------------------------------

    /**
     * Monday from WEEKLY_HOUR, while switched on: each admin who may open the
     * list and each teacher with their students open gets the week's counts
     * (optional kind risk_weekly, one per person and week). Counts and a
     * link only: no student's name goes into an email.
     *
     * @return int emails queued
     */
    public static function queueWeekly(?int $now = null): int
    {
        $now ??= time();
        $week = date('o-W', $now);
        if (!Features::on('at_risk') || !self::weeklyOn() || (int)date('N', $now) !== 1 || (int)date('G', $now) < self::WEEKLY_HOUR
            || get_setting(self::WEEKLY_SENT) === $week) {
            return 0;
        }
        set_setting(self::WEEKLY_SENT, $week);
        $n = 0;
        foreach (Db::all("SELECT id, username, display_name, email, role FROM admin_users
                           WHERE is_active = 1 AND email IS NOT NULL AND email <> '' AND role IN (?, ?, ?)", [ROLE_ADMIN, ROLE_SUPER, ROLE_TEACHER]) as $st) {
            try {
                $teacher = $st['role'] === ROLE_TEACHER;
                if (!StaffAccess::allows($teacher ? 'teach.students' : 'people.at_risk', $st)) {
                    continue;
                }
                $list = $teacher ? self::forTeacher((int)$st['id']) : self::forAdmin($st);
                if (!$list) {
                    continue;
                }
                $lines = [count($list) . ' student' . (count($list) === 1 ? '' : 's') . ($teacher ? ' of your batches' : '') . ' need a look this week:'];
                foreach (self::counts($list) as $k => $c) {
                    if ($c > 0) {
                        $lines[] = '• ' . self::REASONS[$k] . ": $c";
                    }
                }
                $lines[] = 'The names and reasons are on the page; this email carries no names.';
                if (Notify::queue((string)$st['email'], 'risk_weekly', 'Students who need a look (' . date('j M', $now) . ')',
                    $lines, ['Open the list', Notify::siteUrl($teacher ? 'teacher/at_risk.php' : 'admin/at_risk.php')], 'risk:' . $week . ':' . (int)$st['id'])) {
                    $n++;
                }
            } catch (Throwable $e) {
                error_log('at-risk weekly: ' . $e->getMessage());
            }
        }
        return $n;
    }
}
