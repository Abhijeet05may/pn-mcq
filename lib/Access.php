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
        'notes'              => ['Study notes',                               'bool',   true],
        'lectures'           => ['Recorded lectures for every student',       'bool',   true],
        // A student's own DPP written by the AI (2.8.0, lib/OwnDpp.php): its own daily limit, apart from AI answers.
        'own_dpp'            => ['Own DPPs with the AI a day',                'number', true],
    ];

    /**
     * Where a new plan does not start as an institute student does. Lectures
     * for every student are off for plans until the admin ticks a plan
     * (owner's choice, 4 Dec 2026); a plan saved before they existed reads
     * the same.
     */
    public const PLAN_START = ['lectures' => 0, 'own_dpp' => 5];

    public const BASE = ['guest' => 'Guest', 'user' => 'Free user', 'student' => 'Institute student'];

    /** Until the admin saves otherwise: the owner's table of 13 November 2026. */
    public const DEFAULTS = [
        'guest'   => ['tests' => 1, 'first_chapter_only' => 1, 'multi_chapter' => 0, 'max_questions' => 10, 'mock_papers' => 0,
                      'retry_practice' => 0, 'solutions' => 1, 'leaderboard' => 1, 'exam_center' => 1,
                      'ai_per_day' => 0, 'doubts_per_day' => 0, 'progress' => 0, 'daily_set' => 0, 'group_tests' => 0, 'devices' => null, 'notes' => 0, 'lectures' => 0, 'own_dpp' => 0],
        'user'    => ['tests' => 1, 'first_chapter_only' => 0, 'multi_chapter' => 0, 'max_questions' => 20, 'mock_papers' => 0,
                      'retry_practice' => 1, 'solutions' => 1, 'leaderboard' => 1, 'exam_center' => 1,
                      'ai_per_day' => 0, 'doubts_per_day' => 0, 'progress' => 0, 'daily_set' => 1, 'group_tests' => 1, 'devices' => 2, 'notes' => 0, 'lectures' => 0, 'own_dpp' => 1],
        'student' => ['tests' => null, 'first_chapter_only' => 0, 'multi_chapter' => 1, 'max_questions' => null, 'mock_papers' => 1,
                      'retry_practice' => 1, 'solutions' => 1, 'leaderboard' => 1, 'exam_center' => 1,
                      'ai_per_day' => 20, 'doubts_per_day' => 5, 'progress' => 1, 'daily_set' => 1, 'group_tests' => null, 'devices' => 2, 'notes' => 1, 'lectures' => 1, 'own_dpp' => 5],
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
        if (str_starts_with($audience, 'plan:')) {
            return self::planStart($feature);
        }
        $base = isset(self::DEFAULTS[$audience]) ? $audience : 'student';
        return self::DEFAULTS[$base][$feature] ?? null;
    }

    /** What a plan has for a feature before the admin saves its column. */
    public static function planStart(string $feature): ?int
    {
        return array_key_exists($feature, self::PLAN_START) ? self::PLAN_START[$feature] : (self::DEFAULTS['student'][$feature] ?? null);
    }

    /** A feature's value for someone: an int, or null for no limit. */
    public static function value(string $feature, ?array $who = null, string $course = ''): ?int
    {
        if (!isset(self::FEATURES[$feature])) {
            throw new InvalidArgumentException("Unknown feature $feature");
        }
        // Switched off for the whole site (Control Panel): nobody has it.
        if (Features::accessOff($feature)) {
            return 0;
        }
        $list = self::audiences($who, $course);
        foreach ($list as $aud) {
            $row = self::row($aud, $feature);
            if ($row !== false) {
                return $row['value'] === null ? null : (int)$row['value'];
            }
            // A plan's column shows its starting value for these, so the
            // plan holder gets that, not their type's.
            if (str_starts_with($aud, 'plan:') && array_key_exists($feature, self::PLAN_START)) {
                return self::PLAN_START[$feature];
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
            return (int)Db::value('SELECT COUNT(*) FROM quiz_attempts a WHERE a.student_id = ? AND a.started_at >= CURDATE() AND ' . self::accountTestSql('a'), [(int)$who['id']]);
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
        return (int)Db::value("SELECT COUNT(*) FROM quiz_attempts WHERE student_id IS NULL AND mode NOT IN ('daily','teacher','dpp') AND (" . implode(' OR ', $or) . ')', $params);
    }

    /**
     * Which of an account's papers are its tests for "tests a day": not the
     * daily set, a class test, a DPP, and not a paper sat as a guest and
     * joined to the account at sign-in (2.11.4, owner's choice: a new account
     * starts its first day with its tests). A guest's paper is known by the
     * guest agreement it carries (an account's papers carry none).
     */
    public static function accountTestSql(string $a = 'a'): string
    {
        return "$a.mode NOT IN ('daily','teacher','dpp')
            AND NOT EXISTS (SELECT 1 FROM consents gc WHERE gc.id = $a.consent_id AND gc.context = 'guest')";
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

    /**
     * Said when the tests are used up, worded for who is asking. $way false
     * leaves out the sentence saying what to do, for a page that puts a link there.
     */
    public static function noTestsNote(?array $who = null, string $course = '', bool $way = true): string
    {
        $who ??= $_SESSION['student'] ?? [];
        $n = (int)self::value('tests', $who, $course);
        if ((int)($who['id'] ?? 0) > 0) {
            return 'You have used today\'s ' . $n . ' test' . ($n === 1 ? '' : 's') . '. Come back tomorrow'
                . (self::type($who, $course) === 'user' ? ', or upgrade your plan for more.' : '.') . self::notCovered($who, $course);
        }
        return 'You have taken the free test' . ($n === 1 ? '' : 's') . ' a guest can take.'
            . (!$way ? '' : (Student::signupOpen() ? ' Create a free account for a test every day.' : ' Sign in to take more tests.'));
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

    /**
     * "Mock papers are not in your plan." worded for who is asking. $way false
     * leaves out the sentence saying what to do, for a page that puts a link there.
     */
    public static function why(string $what, ?array $who = null, string $course = '', bool $way = true): string
    {
        $who ??= $_SESSION['student'] ?? [];
        $elsewhere = self::notCovered($who, $course);
        return match (self::type($who, $course)) {
            'guest'   => $what . ' for students with an account.' . (!$way ? '' : (Student::signupOpen() ? ' Create a free account, or sign in.' : ' Sign in to use them.')),
            'user'    => $elsewhere !== ''
                ? $what . ' not in the free account.' . $elsewhere
                : $what . ' not in your plan.' . ($way && Plans::all(true) ? ' See Plans on your Profile or dashboard.' : ''),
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

    /** A device not seen for this long frees its place by itself (a lost phone, a cleared browser). */
    public const DEVICE_IDLE_DAYS = 30;

    /** How many devices the account may be signed in on at once; null is no limit. */
    public static function deviceLimit(int $studentId): ?int
    {
        $max = self::value('devices', ['id' => $studentId]);
        return $max === null ? null : max(1, $max);
    }

    /**
     * The account's signed-in devices, newest sign-in first, each with a
     * readable name and whether it is the browser asking.
     */
    public static function devices(int $studentId): array
    {
        self::pruneIdle($studentId);
        $mine = hash('sha256', (string)session_id());
        $rows = [];
        try {
            $rows = Db::all('SELECT id, device, ip_address, last_ip, method, created_at, last_seen_at, session_hash
                               FROM student_sessions WHERE student_id = ? ORDER BY created_at DESC, id DESC', [$studentId]);
        } catch (PDOException $e) {
            error_log('student sessions: ' . $e->getMessage());
        }
        foreach ($rows as &$r) {
            $r['label'] = self::deviceLabel((string)$r['device']);
            $r['this'] = hash_equals((string)$r['session_hash'], $mine);
            unset($r['session_hash']);
        }
        unset($r);
        return $rows;
    }

    /** Would one more device go past the limit? (This browser, if already listed, never does.) */
    public static function deviceFull(int $studentId): bool
    {
        $max = self::deviceLimit($studentId);
        if ($max === null) {
            return false;
        }
        self::pruneIdle($studentId);
        try {
            if (Db::value('SELECT 1 FROM student_sessions WHERE student_id = ? AND session_hash = ?', [$studentId, hash('sha256', (string)session_id())])) {
                return false;
            }
            return (int)Db::value('SELECT COUNT(*) FROM student_sessions WHERE student_id = ?', [$studentId]) >= $max;
        } catch (PDOException $e) {
            return false;
        }
    }

    /**
     * Note this sign-in's device, with its IP and how it signed in.
     * Nothing is signed out here: past the limit, Student::signIn() asks
     * which device to sign out first (student/devices_choose.php).
     *
     * @return int the device's row, 0 when it could not be written
     */
    public static function signedIn(int $studentId, string $method = 'password'): int
    {
        try {
            $hash = hash('sha256', (string)session_id());
            $ip = client_ip() ?: null;
            Db::run('INSERT INTO student_sessions (student_id, session_hash, device, ip_address, last_ip, method) VALUES (?, ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE student_id = VALUES(student_id), device = VALUES(device), ip_address = VALUES(ip_address),
                                             last_ip = VALUES(last_ip), method = VALUES(method), created_at = NOW(), last_seen_at = NOW()',
                [$studentId, $hash, mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 160), $ip, $ip, mb_substr($method, 0, 12)]);
            return (int)Db::value('SELECT id FROM student_sessions WHERE session_hash = ?', [$hash]);
        } catch (PDOException $e) {
            error_log('student sessions: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Is this browser still one of the account's devices? An account with
     * none on record (signed in before 024) is let through and recorded.
     * Keeps the device's last IP and when it was last seen.
     */
    public static function stillSignedIn(int $studentId): bool
    {
        try {
            $hash = hash('sha256', (string)session_id());
            $row = Db::one('SELECT id, last_seen_at, last_ip FROM student_sessions WHERE session_hash = ? AND student_id = ?', [$hash, $studentId]);
            if ($row) {
                $ip = client_ip() ?: null;
                if (strtotime((string)$row['last_seen_at']) < time() - 300 || ($ip !== null && $ip !== $row['last_ip'])) {
                    Db::run('UPDATE student_sessions SET last_seen_at = NOW(), last_ip = COALESCE(?, last_ip) WHERE id = ?', [$ip, (int)$row['id']]);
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

    /** Sign one device of this account out; it finds out on its next page. */
    public static function revoke(int $studentId, int $deviceId): bool
    {
        try {
            return Db::run('DELETE FROM student_sessions WHERE id = ? AND student_id = ?', [$deviceId, $studentId])->rowCount() > 0;
        } catch (PDOException $e) {
            return false;
        }
    }

    /** Sign out every device of the account, or every one but the browser asking. */
    public static function revokeAll(int $studentId, bool $keepThis = false): int
    {
        try {
            return $keepThis
                ? Db::run('DELETE FROM student_sessions WHERE student_id = ? AND session_hash <> ?', [$studentId, hash('sha256', (string)session_id())])->rowCount()
                : Db::run('DELETE FROM student_sessions WHERE student_id = ?', [$studentId])->rowCount();
        } catch (PDOException $e) {
            return 0;
        }
    }

    /** Devices not seen for DEVICE_IDLE_DAYS give their place back. */
    private static function pruneIdle(int $studentId): void
    {
        try {
            Db::run('DELETE FROM student_sessions WHERE student_id = ? AND last_seen_at < NOW() - INTERVAL ' . self::DEVICE_IDLE_DAYS . ' DAY', [$studentId]);
        } catch (PDOException) {
        }
    }

    /** "Chrome on Android phone", "Safari on iPhone", "Edge on Windows": a browser's name for people. */
    public static function deviceLabel(string $ua): string
    {
        if (trim($ua) === '') {
            return 'Unknown device';
        }
        $browser = match (true) {
            str_contains($ua, 'Edg/') || str_contains($ua, 'EdgA/') || str_contains($ua, 'EdgiOS/') => 'Edge',
            str_contains($ua, 'OPR/') || str_contains($ua, 'Opera') => 'Opera',
            str_contains($ua, 'SamsungBrowser/') => 'Samsung Internet',
            str_contains($ua, 'Firefox/') || str_contains($ua, 'FxiOS/') => 'Firefox',
            str_contains($ua, 'Chrome/') || str_contains($ua, 'CriOS/') => 'Chrome',
            str_contains($ua, 'Safari/') => 'Safari',
            default => 'A browser',
        };
        $os = match (true) {
            str_contains($ua, 'iPhone') => 'iPhone',
            str_contains($ua, 'iPad') => 'iPad',
            str_contains($ua, 'Android') => str_contains($ua, 'Mobile') ? 'Android phone' : 'Android tablet',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Mac OS X') || str_contains($ua, 'Macintosh') => 'Mac',
            str_contains($ua, 'CrOS') => 'Chromebook',
            str_contains($ua, 'Linux') => 'Linux',
            default => '',
        };
        return $browser . ($os !== '' ? ' on ' . $os : '');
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
