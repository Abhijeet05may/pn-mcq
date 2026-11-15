<?php

/**
 * What each kind of student may use, as the admin set it (migration 024,
 * admin/access.php). Every feature check on the student side asks here
 * and nowhere else, on the server, so a hidden button is never the only
 * thing in the way.
 *
 * Who someone is, most particular first:
 *   person:<id>   a value set for one student (Edit page), until its end date
 *   plan:<id>     their paid plan (lib/Plans, later; none yet)
 *   student/user  their account type (Student::type())
 *   guest         no account
 * A value missing for one is looked for in the next; the base ones fall
 * back to DEFAULTS. NULL means no limit.
 *
 * Never here, so never limited: seeing one's own results, saving answers,
 * the clock, one's own data (download, correct, delete), password resets.
 */

declare(strict_types=1);

final class Access
{
    /**
     * The features, in the order the admin's table shows them. "number"
     * values are a count (0 = none, null = no limit); "bool" are 1 or 0.
     * "accounts" ones mean nothing for a guest.
     */
    public const FEATURES = [
        'tests'              => ['Tests a day (a guest: in all)',             'number', false],
        'first_chapter_only' => ['Only the first chapter of the exam',        'bool',   false],
        'multi_chapter'      => ['Several chapters in one test',              'bool',   false],
        'max_questions'      => ['Most questions in a practice test',         'number', false],
        'mock_papers'        => ['Mock papers',                               'bool',   false],
        'retry_practice'     => ['Retry wrong answers, notebook practice',    'bool',   false],
        'solutions'          => ['Solutions in the answer review',            'bool',   false],
        'leaderboard'        => ['Rank, percentile and leaderboard',          'bool',   false],
        'exam_center'        => ['Exam Center test screen',                   'bool',   false],
        'ai_per_day'         => ['AI teacher answers a day',                  'number', true],
        'doubts_per_day'     => ['Doubts to a teacher a day',                 'number', true],
        'progress'           => ['Progress map and weak chapters',            'bool',   true],
        'daily_set'          => ['Daily revision set (10 questions)',         'bool',   true],
        'group_tests'        => ['Group tests made a day (sitting one is a test)', 'number', true],
        'devices'          => ['Devices signed in at once',                 'number', true],
    ];

    public const BASE = ['guest' => 'Guest', 'user' => 'Free user', 'student' => 'Institute student'];

    /** Until the admin saves otherwise: the owner's table of 13 November 2026. */
    public const DEFAULTS = [
        'guest'   => ['tests' => 1, 'first_chapter_only' => 1, 'multi_chapter' => 0, 'max_questions' => 10, 'mock_papers' => 0,
                      'retry_practice' => 0, 'solutions' => 1, 'leaderboard' => 1, 'exam_center' => 1,
                      'ai_per_day' => 0, 'doubts_per_day' => 0, 'progress' => 0, 'daily_set' => 0, 'group_tests' => 0, 'devices' => null],
        'user'    => ['tests' => 1, 'first_chapter_only' => 0, 'multi_chapter' => 0, 'max_questions' => 20, 'mock_papers' => 0,
                      'retry_practice' => 1, 'solutions' => 1, 'leaderboard' => 1, 'exam_center' => 1,
                      'ai_per_day' => 0, 'doubts_per_day' => 0, 'progress' => 0, 'daily_set' => 1, 'group_tests' => 1, 'devices' => 1],
        'student' => ['tests' => null, 'first_chapter_only' => 0, 'multi_chapter' => 1, 'max_questions' => null, 'mock_papers' => 1,
                      'retry_practice' => 1, 'solutions' => 1, 'leaderboard' => 1, 'exam_center' => 1,
                      'ai_per_day' => 20, 'doubts_per_day' => 5, 'progress' => 1, 'daily_set' => 1, 'group_tests' => null, 'devices' => 2],
    ];

    /** @var array<string,array<string,array{value:?int,expires_at:?string}>> per request */
    private static array $rows = [];
    private static array $students = [];

    // ---- who --------------------------------------------------------------------------

    /**
     * The audiences that apply, most particular first.
     *
     * @param array|null $who a student row or session ("id" for an account);
     *                        null: the person on this request
     * @param string $course the course of the test in hand (migration 034): a
     *                       user's plan counts only where Plans::covers() it;
     *                       '' (not about one course) always counts it
     * @return string[]
     */
    public static function audiences(?array $who = null, string $course = ''): array
    {
        $who ??= $_SESSION['student'] ?? [];
        $id = (int)($who['id'] ?? 0);
        if ($id <= 0) {
            return ['guest'];
        }
        $row = self::$students[$id] ??= (Db::one('SELECT id, signup_source, account_type FROM students WHERE id = ?', [$id]) ?: []);
        $type = Student::type($row ?: ['signup_source' => 'staff']);
        // A user's paid plan comes before their type. An institute student
        // needs no plan, and is never limited by one (owner's rule).
        $plan = $type === Student::TYPE_USER ? Plans::active($id) : null;
        if ($plan && !Plans::covers((int)$plan['plan_id'], $course)) {
            $plan = null;
        }
        return $plan ? ['person:' . $id, 'plan:' . (int)$plan['plan_id'], $type] : ['person:' . $id, $type];
    }

    /**
     * One audience's own value, for the admin's table and a plan's card:
     * what is saved, else the starting value (a plan starts as an
     * institute student does).
     */
    public static function audienceValue(string $audience, string $feature): ?int
    {
        $row = self::row($audience, $feature);
        if ($row !== false) {
            return $row['value'] === null ? null : (int)$row['value'];
        }
        $base = isset(self::DEFAULTS[$audience]) ? $audience : 'student';
        return self::DEFAULTS[$base][$feature] ?? null;
    }

    /** A feature's value for someone: an int, or null for no limit. */
    public static function value(string $feature, ?array $who = null, string $course = ''): ?int
    {
        if (!isset(self::FEATURES[$feature])) {
            throw new InvalidArgumentException("Unknown feature $feature");
        }
        $list = self::audiences($who, $course);
        foreach ($list as $aud) {
            $row = self::row($aud, $feature);
            if ($row !== false) {
                return $row['value'] === null ? null : (int)$row['value'];
            }
        }
        $base = end($list);
        return array_key_exists($feature, self::DEFAULTS[$base] ?? []) ? self::DEFAULTS[$base][$feature] : null;
    }

    public static function allows(string $feature, ?array $who = null, string $course = ''): bool
    {
        $v = self::value($feature, $who, $course);
        return $v === null || $v > 0;
    }

    /** The saved row, or false when there is none (or it has ended). */
    private static function row(string $audience, string $feature): array|false
    {
        if (!isset(self::$rows[$audience])) {
            self::$rows[$audience] = [];
            try {
                foreach (Db::all('SELECT feature, value, expires_at FROM feature_access WHERE audience = ?', [$audience]) as $r) {
                    self::$rows[$audience][$r['feature']] = $r;
                }
            } catch (PDOException $e) {
                // A database without 024: everyone gets the defaults.
                error_log('feature access: ' . $e->getMessage());
            }
        }
        $r = self::$rows[$audience][$feature] ?? null;
        if ($r === null || ($r['expires_at'] !== null && strtotime((string)$r['expires_at']) < time())) {
            return false;
        }
        return $r;
    }

    /** Read the saved values again (a long-running script, a test). */
    public static function forget(): void
    {
        self::$rows = [];
        self::$students = [];
        if (class_exists('Plans', false)) {
            Plans::forget();
        }
    }

    // ---- the admin's table ----------------------------------------------------------------

    /** Everything saved for one audience: feature => [value, expires_at]. */
    public static function saved(string $audience): array
    {
        self::$rows = [];
        self::row($audience, 'tests');
        return self::$rows[$audience] ?? [];
    }

    /**
     * Save one audience's values. $values: feature => '' (no limit), a
     * number, or 'on'/'off'; a feature missing from $values is cleared
     * (back to the default, or to the type for a person).
     */
    public static function save(string $audience, array $values, string $by, ?string $expires = null): void
    {
        if (!preg_match('/^(guest|user|student|plan:\d+|person:\d+)$/', $audience)) {
            throw new InvalidArgumentException('Unknown audience.');
        }
        foreach (self::FEATURES as $f => [, $kind]) {
            if (!array_key_exists($f, $values) || $values[$f] === 'inherit') {
                Db::run('DELETE FROM feature_access WHERE audience = ? AND feature = ?', [$audience, $f]);
                continue;
            }
            $raw = trim((string)$values[$f]);
            $v = $kind === 'bool'
                ? (in_array($raw, ['1', 'on'], true) ? 1 : 0)
                : ($raw === '' ? null : max(0, min(100000, (int)$raw)));
            Db::run(
                'INSERT INTO feature_access (audience, feature, value, expires_at, updated_by) VALUES (?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE value = VALUES(value), expires_at = VALUES(expires_at), updated_by = VALUES(updated_by)',
                [$audience, $f, $v, $expires, mb_substr($by, 0, 120)]
            );
        }
        self::$rows = [];
    }

    // ---- tests ---------------------------------------------------------------------------------

    /**
     * Papers counted against "tests": an account's started today, a guest's
     * ever. The daily revision set is not a test and is never counted.
     */
    public static function testsUsed(?array $who = null): int
    {
        $who ??= $_SESSION['student'] ?? [];
        if ((int)($who['id'] ?? 0) > 0) {
            return (int)Db::value("SELECT COUNT(*) FROM quiz_attempts WHERE student_id = ? AND started_at >= CURDATE() AND mode <> 'daily'", [(int)$who['id']]);
        }
        $phone = Pattern::phoneKey($who['phone'] ?? null);
        $email = mb_strtolower(trim((string)($who['email'] ?? '')));
        $or = [];
        $params = [];
        if (strlen($phone) === 10) {
            $or[] = "RIGHT(REGEXP_REPLACE(COALESCE(phone, ''), '[^0-9]', ''), 10) = ?";
            $params[] = $phone;
        }
        if ($email !== '') {
            $or[] = 'LOWER(email) = ?';
            $params[] = $email;
        }
        if (!empty($who['consent_id'])) {
            $or[] = 'consent_id = ?';
            $params[] = (int)$who['consent_id'];
        }
        if (!$or) {
            return 0;
        }
        return (int)Db::value("SELECT COUNT(*) FROM quiz_attempts WHERE student_id IS NULL AND mode <> 'daily' AND (" . implode(' OR ', $or) . ')', $params);
    }

    /** Tests left (null: no limit). */
    public static function testsLeft(?array $who = null, string $course = ''): ?int
    {
        $limit = self::value('tests', $who, $course);
        return $limit === null ? null : max(0, $limit - self::testsUsed($who));
    }

    /** The first chapter an exam offers students, for "only the first chapter". */
    public static function firstChapter(string $exam): ?int
    {
        foreach (ExamBank::sources($exam) as $bank) {
            $id = Db::value(
                'SELECT c.id FROM chapters c WHERE c.category = ? AND c.is_visible = 1
                    AND EXISTS (SELECT 1 FROM questions q WHERE q.chapter_id = c.id AND q.is_active = 1)
                  ORDER BY c.sort_order, c.name LIMIT 1',
                [$bank]
            );
            if ($id) {
                return (int)$id;
            }
        }
        return null;
    }

    /**
     * Why this person may not start this paper, or null when they may.
     * Asked by start.php (and the instructions page, to say so before),
     * retry.php and notebook_practice.php. The pattern's own rules (open
     * times, attempts) are Pattern::closedReason()'s.
     *
     * @param string $kind "test", "retry" or "notebook"
     * @param int[] $chapterIds
     */
    public static function startBlock(string $mode, array $chapterIds, string $exam, string $kind = 'test', ?array $who = null): ?string
    {
        $who ??= $_SESSION['student'] ?? [];
        if ($kind !== 'test' && !self::allows('retry_practice', $who, $exam)) {
            return self::why('Retrying wrong answers and notebook practice are', $who, $exam);
        }
        if ($mode === 'mock' && !self::allows('mock_papers', $who, $exam)) {
            return self::why('Mock papers are', $who, $exam);
        }
        if ($kind === 'test' && $mode === 'practice') {
            if (count($chapterIds) > 1 && !self::allows('multi_chapter', $who, $exam)) {
                return self::why('A test from several chapters is', $who, $exam);
            }
            if ((int)self::value('first_chapter_only', $who, $exam) === 1) {
                $first = self::firstChapter($exam);
                if ($first !== null && $chapterIds !== [$first]) {
                    return self::firstChapterNote($exam, $who);
                }
            }
        }
        $left = self::testsLeft($who, $exam);
        if ($left !== null && $left <= 0) {
            return self::noTestsNote($who, $exam);
        }
        return null;
    }

    /** "Without an account you can practise Units and Dimensions only. …" */
    public static function firstChapterNote(string $exam, ?array $who = null): string
    {
        $first = self::firstChapter($exam);
        $name = $first ? (string)Db::value('SELECT name FROM chapters WHERE id = ?', [$first]) : 'the first chapter';
        $who ??= $_SESSION['student'] ?? [];
        return ((int)($who['id'] ?? 0) > 0 ? 'On your account you can practise ' : 'Without an account you can practise ') . $name . ' only. '
            . ((int)($who['id'] ?? 0) > 0 ? '' : (Student::signupOpen() ? 'Create a free account to choose any chapter.' : 'Sign in to choose any chapter.'));
    }

    /** Said when the tests are used up, worded for who is asking. */
    public static function noTestsNote(?array $who = null, string $course = ''): string
    {
        $who ??= $_SESSION['student'] ?? [];
        $n = (int)self::value('tests', $who, $course);
        if ((int)($who['id'] ?? 0) > 0) {
            return 'You have used today\'s ' . $n . ' test' . ($n === 1 ? '' : 's') . '. Come back tomorrow'
                . (self::type($who, $course) === 'user' ? ', or upgrade your plan for more.' : '.') . self::notCovered($who, $course);
        }
        return 'You have taken the free test' . ($n === 1 ? '' : 's') . ' a guest can take. '
            . (Student::signupOpen() ? 'Create a free account for a test every day.' : 'Sign in to take more tests.');
    }

    /**
     * A practice paper's length within the limit: null (the pattern's own)
     * becomes the limit when the pattern is longer.
     */
    public static function clampCount(?int $count, int $patternTotal, ?array $who = null, string $course = ''): ?int
    {
        $max = self::value('max_questions', $who, $course);
        if ($max === null) {
            return $count;
        }
        $max = max(1, $max);
        return ($count ?? $patternTotal) <= $max ? $count : $max;
    }

    /** "Mock papers are not in your plan." worded for who is asking. */
    public static function why(string $what, ?array $who = null, string $course = ''): string
    {
        $who ??= $_SESSION['student'] ?? [];
        $elsewhere = self::notCovered($who, $course);
        return match (self::type($who, $course)) {
            'guest'   => $what . ' for students with an account. ' . (Student::signupOpen() ? 'Create a free account, or sign in.' : 'Sign in to use them.'),
            'user'    => $elsewhere !== ''
                ? $what . ' not in the free account.' . $elsewhere
                : $what . ' not in your plan.' . (Plans::all(true) ? ' See Plans on your Profile or dashboard.' : ''),
            default   => $what . ' not open on your account. Ask your teacher.',
        };
    }

    private static function type(array $who, string $course = ''): string
    {
        $list = self::audiences($who, $course);
        return end($list);
    }

    /**
     * " Your plan is for SSC CGL, so in IBPS PO tests the free account's
     * limits apply." when a user holds a plan that is not for this course;
     * '' otherwise.
     */
    private static function notCovered(array $who, string $course): string
    {
        $id = (int)($who['id'] ?? 0);
        if ($course === '' || $id <= 0) {
            return '';
        }
        $plan = Plans::active($id);
        if (!$plan || Plans::covers((int)$plan['plan_id'], $course) || !in_array('user', self::audiences($who), true)) {
            return '';
        }
        return ' Your plan is ' . lcfirst(Plans::coverageLine((int)$plan['plan_id'])) . ', so in ' . Course::label($course) . ' tests the free account\'s limits apply.';
    }

    // ---- devices ---------------------------------------------------------------------------------

    /**
     * Note this sign-in's device; past the account's limit, the oldest
     * devices are signed out (they find out on their next page).
     */
    public static function signedIn(int $studentId): void
    {
        try {
            $hash = hash('sha256', session_id());
            Db::run('INSERT IGNORE INTO student_sessions (student_id, session_hash, device) VALUES (?, ?, ?)',
                [$studentId, $hash, mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 160)]);
            $max = self::value('devices', ['id' => $studentId]);
            if ($max !== null) {
                $keep = array_column(Db::all('SELECT id FROM student_sessions WHERE student_id = ? ORDER BY last_seen_at DESC, id DESC LIMIT ' . max(1, $max), [$studentId]), 'id');
                if ($keep) {
                    Db::run('DELETE FROM student_sessions WHERE student_id = ? AND id NOT IN (' . implode(',', array_map('intval', $keep)) . ')', [$studentId]);
                }
            }
        } catch (PDOException $e) {
            error_log('student sessions: ' . $e->getMessage());
        }
    }

    /**
     * Is this browser still one of the account's devices? An account with
     * none on record (signed in before 024) is let through and recorded.
     */
    public static function stillSignedIn(int $studentId): bool
    {
        try {
            $hash = hash('sha256', session_id());
            $row = Db::one('SELECT id, last_seen_at FROM student_sessions WHERE session_hash = ? AND student_id = ?', [$hash, $studentId]);
            if ($row) {
                if (strtotime((string)$row['last_seen_at']) < time() - 300) {
                    Db::run('UPDATE student_sessions SET last_seen_at = NOW() WHERE id = ?', [(int)$row['id']]);
                }
                return true;
            }
            if (!Db::value('SELECT 1 FROM student_sessions WHERE student_id = ? LIMIT 1', [$studentId])) {
                self::signedIn($studentId);
                return true;
            }
            return false;
        } catch (PDOException $e) {
            error_log('student sessions: ' . $e->getMessage());
            return true;
        }
    }

    /** A new session id for a signed-in account (a password change), keeping its device record. */
    public static function regenerate(): void
    {
        $old = hash('sha256', session_id());
        session_regenerate_id(true);
        try {
            Db::run('UPDATE student_sessions SET session_hash = ? WHERE session_hash = ?', [hash('sha256', session_id()), $old]);
        } catch (PDOException) {
        }
    }

    /** The session id changes at sign-in and sign-out; the record follows it. */
    public static function forgetSession(): void
    {
        try {
            Db::run('DELETE FROM student_sessions WHERE session_hash = ?', [hash('sha256', session_id())]);
        } catch (PDOException) {
        }
    }
}
