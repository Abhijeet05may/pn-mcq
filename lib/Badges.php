<?php

/**
 * Badges a student earns by rule (Phase 16, migration 082, decisions F77,
 * F78). The only reader and writer of student_badges. The list is LIST, in
 * code; each badge is earned once, and stays.
 *
 * - Only an account earns one (a guest has no account to keep it on).
 * - check() works out what the student has now and adds what they newly
 *   reached. It runs when a paper closes (Attempt::submit(), never stopping
 *   it), when a lecture is watched through, when the student opens their
 *   badges or dashboard, and each night for those whose tests closed lately
 *   (sweep(), from cron/backup.php), so a rank settled after the paper closed
 *   is still found.
 * - A badge that would tell a mark (full marks, first place) is given only
 *   while results are shown, and only from a paper whose result the student
 *   may see (Attempt::shownSql()); first place also needs the leaderboard on.
 *   First place is the best score among at least RANK_MIN students with an
 *   account, on a test that has finished: a scheduled mock paper after it
 *   closed, a class test once published, a group test once over. Equal best
 *   scores all count.
 * - Nothing to buy or win (F78): no points, money or plan days. Marking never
 *   reads it. Switched off in the Control Panel, nothing is added or shown;
 *   what was earned is kept.
 */

declare(strict_types=1);

final class Badges
{
    /** key => [title, what it is for, measure, goal] */
    public const LIST = [
        'first_test'     => ['First test', 'Finished your first test.', 'tests', 1],
        'questions_100'  => ['100 questions', 'Answered 100 questions in finished tests.', 'questions', 100],
        'questions_500'  => ['500 questions', 'Answered 500 questions in finished tests.', 'questions', 500],
        'questions_1000' => ['1,000 questions', 'Answered 1,000 questions in finished tests.', 'questions', 1000],
        'streak_7'       => ['7 days in a row', 'Answered questions on seven days in a row.', 'streak', 7],
        'streak_30'      => ['30 days in a row', 'Answered questions on thirty days in a row.', 'streak', 30],
        'full_marks'     => ['Full marks', 'Full marks in a test of 10 or more questions.', 'full', 1],
        'rank_1'         => ['Top of the test', 'First in a mock paper, class test or group test that at least five students sat.', 'rank', 1],
        'lectures_10'    => ['10 lectures', 'Watched ten recorded lectures through.', 'lectures', 10],
    ];

    /** Students with an account a test needs before first place counts. */
    public const RANK_MIN = 5;
    /** The fewest questions in a paper whose full marks count. */
    public const FULL_MIN = 10;
    /** Seconds between two checks from the dashboard in one browser. */
    public const CHECK_GAP = 600;

    /** Line drawings for each measure (24 x 24, stroked with currentColor). */
    public const ICONS = [
        'tests'     => '<path d="M9 3h6v3H9z"/><path d="M15 4.5h3a1 1 0 0 1 1 1V20a1 1 0 0 1-1 1H6a1 1 0 0 1-1-1V5.5a1 1 0 0 1 1-1h3"/><path d="M8.5 13l2.5 2.5 4.5-5"/>',
        'questions' => '<circle cx="12" cy="12" r="9"/><path d="M9.5 9.5a2.5 2.5 0 1 1 3.5 2.3c-.6.3-1 .9-1 1.6M12 17h.01"/>',
        'streak'    => '<path d="M12 3c1 3.5 5 5.5 5 10a5 5 0 0 1-10 0c0-2 1-3.5 2-4.5.3 1.5 1 2.5 2 3 0-3.5.5-6 1-8.5z"/>',
        'full'      => '<path d="M12 3l2.7 5.6 6.1.9-4.4 4.3 1 6.1L12 17l-5.4 2.9 1-6.1-4.4-4.3 6.1-.9z"/>',
        'rank'      => '<path d="M8 21h8M12 17v4M7 4h10v5a5 5 0 0 1-10 0z"/><path d="M7 6H4a3 3 0 0 0 3 4M17 6h3a3 3 0 0 1-3 4"/>',
        'lectures'  => '<rect x="2" y="5" width="15" height="14" rx="2"/><path d="M17 10l5-3v10l-5-3z"/>',
    ];

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_badges'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    public static function on(): bool
    {
        return self::ready() && Features::on('badges');
    }

    public static function icon(string $badge): string
    {
        $measure = self::LIST[$badge][2] ?? 'tests';
        return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
            . self::ICONS[$measure] . '</svg>';
    }

    /** Whether results, and so marks-telling badges, may be given and shown now. */
    private static function marksShown(): bool
    {
        return get_setting('show_result_to_student') === '1';
    }

    /** The badges this site offers now (a badge already earned always shows). */
    public static function offered(array $earned = []): array
    {
        $out = [];
        foreach (self::LIST as $k => $b) {
            $open = match ($b[2]) {
                'full' => self::marksShown(),
                'rank' => self::marksShown() && Features::on('leaderboard'),
                'lectures' => Features::on('videos') && Lectures::viewsReady(),
                default => true,
            };
            if ($open || isset($earned[$k])) {
                $out[$k] = $b;
            }
        }
        return $out;
    }

    /** The student's badges, badge => row, in the order earned. */
    public static function earned(int $sid): array
    {
        if (!self::ready() || $sid <= 0) {
            return [];
        }
        $out = [];
        foreach (Db::all('SELECT badge, ref, earned_at FROM student_badges WHERE student_id = ? ORDER BY earned_at, id', [$sid]) as $r) {
            if (isset(self::LIST[$r['badge']])) {
                $out[$r['badge']] = $r;
            }
        }
        return $out;
    }

    /**
     * What the student has now on each measure asked for: a count, or for
     * full marks and first place the paper or test it came from (null: none).
     */
    private static function measure(int $sid, string $m): int|string|null
    {
        switch ($m) {
            case 'tests':
                return (int)Db::value("SELECT COUNT(*) FROM quiz_attempts WHERE student_id = ? AND status <> 'in_progress' AND mode <> 'daily'", [$sid]);
            case 'questions':
                return (int)Db::value("SELECT COUNT(*) FROM attempt_answers aa JOIN quiz_attempts a ON a.id = aa.attempt_id
                                        WHERE a.student_id = ? AND a.status <> 'in_progress' AND aa.answer_value IS NOT NULL AND aa.answer_value <> ''", [$sid]);
            case 'streak':
                return StudentStats::streak($sid);
            case 'lectures':
                return Lectures::viewsReady() ? (int)Db::value('SELECT COUNT(*) FROM lecture_views WHERE student_id = ? AND completed_at IS NOT NULL', [$sid]) : 0;
            case 'full':
                if (!self::marksShown()) {
                    return null;
                }
                $id = Db::value("SELECT a.id FROM quiz_attempts a WHERE a.student_id = ? AND a.status <> 'in_progress' AND a.mode <> 'daily'
                                    AND a.total_questions >= " . self::FULL_MIN . ' AND a.max_score > 0 AND a.score >= a.max_score AND ' . Attempt::shownSql('a') . '
                                  ORDER BY a.submitted_at LIMIT 1', [$sid]);
                return $id ? 'attempt:' . (int)$id : null;
            case 'rank':
                return (self::marksShown() && Features::on('leaderboard')) ? self::firstPlace($sid) : null;
        }
        return null;
    }

    /** A finished test where the student's best is the best of RANK_MIN or more: "mock:12", or null. */
    private static function firstPlace(int $sid): ?string
    {
        $kinds = [
            'mock'    => ['pattern_id', 'exam_patterns t ON t.id = a.pattern_id', 't.closes_at IS NOT NULL AND t.closes_at < NOW()'],
            // A class test, not a DPP: a DPP is practice, its results out from the start.
            'teacher' => ['teacher_test_id', 'teacher_tests t ON t.id = a.teacher_test_id', 't.results_at IS NOT NULL AND t.results_at <= NOW() AND ' . TeacherTest::kindSql('t', 'test')],
            'group'   => ['group_test_id', 'group_tests t ON t.id = a.group_test_id', 't.ends_at < NOW() - INTERVAL ' . (int)Attempt::GRACE_SECONDS . ' SECOND'],
        ];
        foreach ($kinds as $mode => [$col, $join, $closed]) {
            try {
                $mine = Db::all("SELECT a.$col AS test_id, MAX(a.score) AS best FROM quiz_attempts a JOIN $join
                                  WHERE a.student_id = ? AND a.mode = ? AND a.status <> 'in_progress' AND $closed AND " . Attempt::shownSql('a') . "
                                  GROUP BY a.$col HAVING best > 0 ORDER BY MAX(a.submitted_at) DESC LIMIT 200", [$sid, $mode]);
            } catch (PDOException $e) {
                continue;   // a table of a later migration
            }
            foreach ($mine as $m) {
                $top = Db::one("SELECT MAX(b.score) AS top, COUNT(DISTINCT b.student_id) AS n FROM quiz_attempts b
                                 WHERE b.$col = ? AND b.mode = ? AND b.status <> 'in_progress' AND b.student_id IS NOT NULL", [(int)$m['test_id'], $mode]);
                if ((int)$top['n'] >= self::RANK_MIN && (float)$m['best'] >= (float)$top['top']) {
                    return $mode . ':' . (int)$m['test_id'];
                }
            }
        }
        return null;
    }

    /**
     * Add every badge the student has newly reached. Never throws: a badge
     * must not stop a paper closing or a page opening.
     *
     * @param string[]|null $only measures to look at (null: all)
     * @return string[] the badges added now
     */
    public static function check(int $sid, ?array $only = null): array
    {
        try {
            if (!self::on() || $sid <= 0 || !Db::value('SELECT 1 FROM students WHERE id = ? AND deleted_at IS NULL', [$sid])) {
                return [];
            }
            $earned = self::earned($sid);
            $todo = [];
            foreach (self::offered() as $k => $b) {
                if (!isset($earned[$k]) && ($only === null || in_array($b[2], $only, true))) {
                    $todo[$b[2]][] = $k;
                }
            }
            $new = [];
            foreach ($todo as $m => $keys) {
                $now = self::measure($sid, $m);
                foreach ($keys as $k) {
                    $reached = is_string($now) || (is_int($now) && $now >= self::LIST[$k][3]);
                    if ($reached && Db::run('INSERT IGNORE INTO student_badges (student_id, badge, ref) VALUES (?, ?, ?)', [$sid, $k, is_string($now) ? $now : null])->rowCount() > 0) {
                        $new[] = $k;
                    }
                }
            }
            return $new;
        } catch (Throwable $e) {
            error_log('badges for student ' . $sid . ': ' . $e->getMessage());
            return [];
        }
    }

    /**
     * check(), at most once in CHECK_GAP seconds for a browser: the dashboard
     * asks on every visit, and a first place settled since the last paper
     * shows without waiting for the night.
     */
    public static function checkSoon(int $sid): array
    {
        $last = (int)($_SESSION['badges_checked'][$sid] ?? 0);
        if (time() - $last < self::CHECK_GAP) {
            return [];
        }
        $_SESSION['badges_checked'][$sid] = time();
        return self::check($sid);
    }

    /**
     * Every badge offered, for the student's page: earned (with when) or how
     * far along ("64 of 100").
     */
    public static function progress(int $sid): array
    {
        $earned = self::earned($sid);
        $cache = [];
        $out = [];
        foreach (self::offered($earned) as $k => [$title, $text, $m, $goal]) {
            $row = ['key' => $k, 'title' => $title, 'text' => $text, 'goal' => $goal, 'now' => null, 'earned_at' => $earned[$k]['earned_at'] ?? null];
            if ($row['earned_at'] === null && $goal > 1) {
                $cache[$m] ??= self::measure($sid, $m);
                $row['now'] = is_int($cache[$m]) ? min($goal, $cache[$m]) : null;
            }
            $out[] = $row;
        }
        return $out;
    }

    /** Badges earned since a time, newest first (the inbox). */
    public static function since(int $sid, string $since): array
    {
        if (!self::on()) {
            return [];
        }
        return array_values(array_filter(array_reverse(self::earned($sid)), static fn($r) => (string)$r['earned_at'] >= $since));
    }

    /** The titles of a student's badges, for a teacher's or parent's page. */
    public static function titles(int $sid): array
    {
        return self::on() ? array_map(static fn($k) => self::LIST[$k][0], array_keys(self::earned($sid))) : [];
    }

    /**
     * Each night: check every account whose test closed lately, or whose
     * mock paper, class test or group test finished lately, so a first
     * place settled after the paper closed is found.
     */
    public static function sweep(int $days = 3): int
    {
        if (!self::on()) {
            return 0;
        }
        $since = date('Y-m-d H:i:s', time() - $days * 86400);
        $ids = [];
        $ask = static function (string $sql) use (&$ids, $since): void {
            try {
                foreach (Db::all($sql, [$since]) as $r) {
                    $ids[(int)$r['student_id']] = true;
                }
            } catch (PDOException $e) {
                // a table of a later migration
            }
        };
        $ask("SELECT DISTINCT student_id FROM quiz_attempts WHERE student_id IS NOT NULL AND status <> 'in_progress' AND submitted_at >= ?");
        $ask("SELECT DISTINCT a.student_id FROM quiz_attempts a JOIN exam_patterns t ON t.id = a.pattern_id WHERE a.student_id IS NOT NULL AND a.mode = 'mock' AND t.closes_at >= ? AND t.closes_at < NOW()");
        $ask("SELECT DISTINCT a.student_id FROM quiz_attempts a JOIN teacher_tests t ON t.id = a.teacher_test_id WHERE a.student_id IS NOT NULL AND t.results_at >= ? AND " . TeacherTest::kindSql('t', 'test'));
        $ask("SELECT DISTINCT a.student_id FROM quiz_attempts a JOIN group_tests t ON t.id = a.group_test_id WHERE a.student_id IS NOT NULL AND t.ends_at >= ? AND t.ends_at < NOW()");
        $n = 0;
        foreach (array_slice(array_keys($ids), 0, 5000) as $sid) {
            self::check($sid);
            $n++;
        }
        return $n;
    }

    /** For the student's data download. */
    public static function exportFor(int $sid): array
    {
        return array_map(static fn($r) => ['badge' => self::LIST[$r['badge']][0], 'earned_at' => $r['earned_at']], array_values(self::earned($sid)));
    }

    /** Erasing an account (MyData::erase()). */
    public static function eraseStudent(int $sid): void
    {
        if (self::ready()) {
            Db::run('DELETE FROM student_badges WHERE student_id = ?', [$sid]);
        }
    }
}
