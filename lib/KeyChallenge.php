<?php

/**
 * A student's challenge of a key, inside the test's window (Phase 14,
 * 1.54.0, decisions F58–F59).
 *
 * The only reader and writer of key_challenges. A window exists only for a
 * scheduled mock paper (from its close) and a class test (from the moment
 * its results are published), for the test's challenge_hours; 0 is none, and
 * practice papers never have one (they have "Report a mistake"). While the
 * window is open, or any challenge of the test waits, the test's results are
 * provisional; then final. At most MAX_PER_PAPER challenges a paper, one a
 * question, written text only. Who sent one is never shown to staff: a row
 * names the paper, and the pages read only counts, reasons and words.
 * Accepting is marking again (lib/Rescore.php); rejecting needs a word.
 */

declare(strict_types=1);

final class KeyChallenge
{
    public const MAX_PER_PAPER = 10;
    public const NOTE_MAX = 500;
    public const NOTE_MIN = 10;
    /** The longest window a test may have: two weeks. */
    public const MAX_HOURS = 336;
    public const REASONS = [
        'key'      => 'The key is wrong',
        'two'      => 'More than one answer is right',
        'question' => 'The question is wrong or unclear',
        'other'    => 'Something else',
    ];

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'key_challenges'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    /**
     * A closed paper's window: when it ends and whether it is open now; null
     * when its test has none.
     *
     * @return array{until:string,open:bool,kind:string,ref:int}|null
     */
    public static function window(array $attempt): ?array
    {
        if (!self::ready() || ($attempt['status'] ?? '') === 'in_progress') {
            return null;
        }
        $from = null;
        $hours = 0;
        $kind = '';
        $ref = 0;
        if ($attempt['mode'] === 'mock' && !empty($attempt['pattern_id'])) {
            $p = Db::one('SELECT challenge_hours, closes_at FROM exam_patterns WHERE id = ?', [(int)$attempt['pattern_id']]);
            [$from, $hours, $kind, $ref] = [$p['closes_at'] ?? null, (int)($p['challenge_hours'] ?? 0), 'pattern', (int)$attempt['pattern_id']];
        } elseif ($attempt['mode'] === 'teacher' && !empty($attempt['teacher_test_id'])) {
            $t = Db::one('SELECT challenge_hours, results_at FROM teacher_tests WHERE id = ?', [(int)$attempt['teacher_test_id']]);
            [$from, $hours, $kind, $ref] = [$t['results_at'] ?? null, (int)($t['challenge_hours'] ?? 0), 'test', (int)$attempt['teacher_test_id']];
        }
        if ($hours <= 0 || $from === null) {
            return null;
        }
        $until = date('Y-m-d H:i:s', (int)strtotime((string)$from) + $hours * 3600);
        return ['until' => $until, 'open' => time() < strtotime($until), 'kind' => $kind, 'ref' => $ref];
    }

    /**
     * Whether a paper's result may still change: its window is open, or a
     * challenge of its test still waits. Final otherwise (or with no window).
     */
    public static function provisional(array $attempt): bool
    {
        $w = self::window($attempt);
        if ($w === null) {
            return false;
        }
        return $w['open'] || (bool)Db::value("SELECT 1 FROM key_challenges WHERE status = 'open' AND " . self::testCol($w['kind']) . ' = ? LIMIT 1', [$w['ref']]);
    }

    /** @return array<int,array> question id => this paper's challenge */
    public static function forAttempt(int $attemptId): array
    {
        if (!self::ready()) {
            return [];
        }
        $out = [];
        foreach (Db::all('SELECT * FROM key_challenges WHERE attempt_id = ?', [$attemptId]) as $r) {
            $out[(int)$r['question_id']] = $r;
        }
        return $out;
    }

    /**
     * A student challenges one question's key on their own closed paper. The
     * caller has made sure the paper is theirs.
     *
     * @throws RuntimeException with a message safe to show
     */
    public static function raise(array $attempt, int $qid, string $reason, string $note): void
    {
        $w = self::window($attempt);
        if ($w === null) {
            throw new RuntimeException('This test has no time for challenging keys.');
        }
        if (!$w['open']) {
            throw new RuntimeException('The time for challenging keys ended on ' . fmt_datetime($w['until']) . '.');
        }
        if (!isset(self::REASONS[$reason])) {
            throw new RuntimeException('Choose what is wrong.');
        }
        $note = trim(preg_replace('/[ \t]+/u', ' ', $note) ?? '');
        if (mb_strlen($note) < self::NOTE_MIN) {
            throw new RuntimeException('Say in a sentence why the key is wrong, and what you think is right.');
        }
        if (mb_strlen($note) > self::NOTE_MAX) {
            throw new RuntimeException('Keep it under ' . self::NOTE_MAX . ' characters.');
        }
        $type = Db::value('SELECT q.question_type FROM attempt_questions aq JOIN questions q ON q.id = aq.question_id WHERE aq.attempt_id = ? AND aq.question_id = ?',
            [(int)$attempt['id'], $qid]);
        if ($type === null) {
            throw new RuntimeException('That question is not in your paper.');
        }
        if ($type === 'subjective') {
            throw new RuntimeException('A written answer is marked by your teacher; ask them about it.');
        }
        if (Db::value('SELECT 1 FROM key_challenges WHERE attempt_id = ? AND question_id = ?', [(int)$attempt['id'], $qid])) {
            throw new RuntimeException('You have already challenged this key.');
        }
        if ((int)Db::value('SELECT COUNT(*) FROM key_challenges WHERE attempt_id = ?', [(int)$attempt['id']]) >= self::MAX_PER_PAPER) {
            throw new RuntimeException('A paper may challenge at most ' . self::MAX_PER_PAPER . ' keys.');
        }
        Db::insert('key_challenges', [
            'attempt_id' => (int)$attempt['id'], 'question_id' => $qid,
            'pattern_id' => $w['kind'] === 'pattern' ? $w['ref'] : null,
            'teacher_test_id' => $w['kind'] === 'test' ? $w['ref'] : null,
            'reason' => $reason, 'note' => $note,
        ]);
    }

    /**
     * Challenges of one test (or every mock paper), by question: counts per
     * reason and the words, never who sent them.
     *
     * @param string $kind 'pattern' or 'test'
     * @param int|null $ref one test, or null for every test of that kind
     * @param bool $open waiting ones, or the decided ones
     * @return list<array{kind:string,ref:int,question_id:int,count:int,reasons:array,notes:string[],status:string,reply:?string,decided_at:?string}>
     */
    public static function grouped(string $kind, ?int $ref = null, bool $open = true): array
    {
        if (!self::ready()) {
            return [];
        }
        $col = self::testCol($kind);
        $rows = Db::all("SELECT kc.* FROM key_challenges kc JOIN quiz_attempts a ON a.id = kc.attempt_id
                          WHERE kc.$col IS NOT NULL" . ($ref !== null ? " AND kc.$col = ?" : '') . ' AND kc.status ' . ($open ? "= 'open'" : "<> 'open'")
            . ($kind === 'pattern' ? Branch::andStudentIn('a.student_id') : '') . '
                          ORDER BY kc.created_at', $ref !== null ? [$ref] : []);
        $out = [];
        foreach ($rows as $r) {
            $k = $r[$col] . ':' . $r['question_id'] . ($open ? '' : ':' . $r['status']);
            $out[$k] ??= ['kind' => $kind, 'ref' => (int)$r[$col], 'question_id' => (int)$r['question_id'], 'count' => 0, 'reasons' => [],
                'notes' => [], 'status' => (string)$r['status'], 'reply' => $r['reply'], 'decided_at' => $r['decided_at']];
            $out[$k]['count']++;
            $out[$k]['reasons'][$r['reason']] = ($out[$k]['reasons'][$r['reason']] ?? 0) + 1;
            $out[$k]['notes'][] = (string)$r['note'];
        }
        return array_values($out);
    }

    /** Challenges waiting, for a bell: every mock paper's (an admin's), or one teacher's tests'. */
    public static function waitingCount(?int $teacherId = null): int
    {
        if (!self::ready()) {
            return 0;
        }
        return $teacherId === null
            ? (int)Db::value("SELECT COUNT(DISTINCT kc.pattern_id, kc.question_id) FROM key_challenges kc JOIN quiz_attempts a ON a.id = kc.attempt_id
                               WHERE kc.status = 'open' AND kc.pattern_id IS NOT NULL" . Branch::andStudentIn('a.student_id'))
            : (int)Db::value("SELECT COUNT(DISTINCT kc.teacher_test_id, kc.question_id) FROM key_challenges kc JOIN teacher_tests t ON t.id = kc.teacher_test_id
                               WHERE kc.status = 'open' AND t.teacher_id = ?", [$teacherId]);
    }

    /**
     * Answer every waiting challenge of one question in one test.
     *
     * @return int how many were answered
     * @throws RuntimeException with a message safe to show
     */
    public static function decide(string $kind, int $ref, int $qid, string $status, string $reply, ?array $staff = null): int
    {
        if (!in_array($status, ['accepted', 'rejected'], true)) {
            throw new RuntimeException('Accept or reject.');
        }
        $reply = trim(preg_replace('/\s+/u', ' ', $reply) ?? '');
        if ($status === 'rejected' && mb_strlen($reply) < 5) {
            throw new RuntimeException('Say why the key stands: students read it.');
        }
        if (mb_strlen($reply) > self::NOTE_MAX) {
            throw new RuntimeException('Keep the answer under ' . self::NOTE_MAX . ' characters.');
        }
        $staff ??= Auth::user();
        $col = self::testCol($kind);
        $n = Db::run("UPDATE key_challenges SET status = ?, reply = ?, decided_by = ?, decided_at = NOW()
                       WHERE $col = ? AND question_id = ? AND status = 'open'",
            [$status, $reply !== '' ? $reply : null, isset($staff['id']) ? (int)$staff['id'] : null, $ref, $qid])->rowCount();
        if ($n > 0) {
            StaffAudit::log('tests.challenge', ($kind === 'pattern' ? 'Mock paper #' : 'Class test #') . $ref . ', question #' . $qid,
                ['status' => $status, 'challenges' => $n], $staff);
        }
        return $n;
    }

    private static function testCol(string $kind): string
    {
        return $kind === 'test' ? 'teacher_test_id' : 'pattern_id';
    }
}
