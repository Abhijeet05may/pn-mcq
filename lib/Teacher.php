<?php

/**
 * What an institute teacher sees (Phase 1.2; migrations 042 to 044): the
 * one place that decides it, so no teacher page writes its own scope.
 *
 * A teacher's students are the students in their batches now
 * (batch_teachers × student_batches). A doubt is theirs when its student
 * is in one of their batches and the question's subject is the one they
 * teach there (or they teach every subject). An attempt is theirs when its
 * student is theirs and the paper is closed (rule 1: no answer of a
 * running test ever reaches a page).
 *
 * Never selected here, so never on a teacher page: a student's phone,
 * email, address or IP (decision F8).
 */

declare(strict_types=1);

final class Teacher
{
    /** How far back reports and progress look. */
    public const DAYS = 180;

    // ---- scope -----------------------------------------------------------------

    private static ?bool $dated = null;

    /**
     * SQL true when a batch_teachers row (alias) is in force today: a
     * substitute's duty has dates (migration 046); none means open-ended.
     */
    public static function onDutySql(string $alias = 'bt'): string
    {
        if (self::$dated === null) {
            try {
                self::$dated = (bool)Db::value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'batch_teachers' AND COLUMN_NAME = 'ends_on'");
            } catch (PDOException $e) {
                self::$dated = false;
            }
        }
        if (!self::$dated) {
            return '1=1';
        }
        $a = preg_replace('/[^a-z0-9_]/i', '', $alias);
        return "($a.starts_on IS NULL OR $a.starts_on <= CURDATE()) AND ($a.ends_on IS NULL OR $a.ends_on >= CURDATE())";
    }

    /**
     * The subjects a teacher teaches in one batch, or across their batches;
     * null when they teach every subject there (a row with subject 0).
     *
     * @return list<int>|null
     */
    public static function subjects(int $tid, ?int $batchId = null): ?array
    {
        $rows = Db::all('SELECT DISTINCT bt.subject_id FROM batch_teachers bt WHERE bt.admin_user_id = ? AND ' . self::onDutySql('bt')
            . ($batchId !== null ? ' AND bt.batch_id = ' . (int)$batchId : ''), [$tid]);
        $ids = array_map('intval', array_column($rows, 'subject_id'));
        return (!$ids || in_array(0, $ids, true)) ? null : $ids;
    }


    /** @return list<int> the teacher's batches */
    public static function batchIds(int $tid): array
    {
        return array_map('intval', array_column(Db::all('SELECT DISTINCT batch_id FROM batch_teachers bt WHERE bt.admin_user_id = ? AND ' . self::onDutySql('bt'), [$tid]), 'batch_id'));
    }

    public static function hasBatch(int $tid, int $batchId): bool
    {
        return (bool)Db::value('SELECT 1 FROM batch_teachers bt WHERE bt.admin_user_id = ? AND bt.batch_id = ? AND ' . self::onDutySql('bt') . ' LIMIT 1', [$tid, $batchId]);
    }

    /** SQL true when the student row (alias) is in one of the teacher's batches; one "?" for the teacher. */
    public static function studentSql(string $alias = 's'): string
    {
        $a = preg_replace('/[^a-z0-9_]/i', '', $alias);
        return "EXISTS (SELECT 1 FROM student_batches sb_t JOIN batch_teachers bt_t ON bt_t.batch_id = sb_t.batch_id
                         WHERE sb_t.student_id = $a.id AND sb_t.left_at IS NULL AND bt_t.admin_user_id = ? AND " . self::onDutySql('bt_t') . ')';
    }

    public static function seesStudent(int $tid, int $sid): bool
    {
        return (bool)Db::value('SELECT 1 FROM students s WHERE s.id = ? AND s.deleted_at IS NULL AND ' . self::studentSql('s'), [$sid, $tid]);
    }

    /** One of the teacher's students: id, name, roll number, the batches they share. Null when not theirs. */
    public static function student(int $tid, int $sid): ?array
    {
        if (!self::seesStudent($tid, $sid)) {
            return null;
        }
        $s = Db::one('SELECT id, name, roll_no, is_active FROM students WHERE id = ?', [$sid]);
        $s['batches'] = array_column(Db::all(
            'SELECT b.id, b.name FROM student_batches sb JOIN batches b ON b.id = sb.batch_id
              WHERE sb.student_id = ? AND sb.left_at IS NULL
                AND b.id IN (SELECT bt.batch_id FROM batch_teachers bt WHERE bt.admin_user_id = ? AND ' . self::onDutySql('bt') . ')
              ORDER BY b.name', [$sid, $tid]), 'name', 'id');
        return $s;
    }

    /** A closed attempt by one of the teacher's students, else null. */
    public static function attempt(int $tid, int $attemptId): ?array
    {
        $a = Attempt::find($attemptId);
        if (!$a || $a['status'] === 'in_progress' || empty($a['student_id']) || !self::seesStudent($tid, (int)$a['student_id'])) {
            return null;
        }
        return $a;
    }

    // ---- students and their tests ----------------------------------------------------

    /** The students of one of the teacher's batches, with their tests (closed papers, last DAYS). */
    public static function students(int $tid, int $batchId): array
    {
        if (!self::hasBatch($tid, $batchId)) {
            return [];
        }
        return Db::all(
            "SELECT s.id, s.name, s.roll_no, s.is_active, sb.joined_at,
                    COUNT(a.id) AS tests,
                    AVG(CASE WHEN a.max_score > 0 THEN 100 * a.score / a.max_score END) AS avg_pct,
                    MAX(a.started_at) AS last_at
               FROM student_batches sb
               JOIN students s ON s.id = sb.student_id AND s.deleted_at IS NULL
               LEFT JOIN quiz_attempts a ON a.student_id = s.id AND a.status <> 'in_progress'
                     AND a.started_at >= NOW() - INTERVAL " . self::DAYS . " DAY
              WHERE sb.batch_id = ? AND sb.left_at IS NULL
              GROUP BY s.id, s.name, s.roll_no, s.is_active, sb.joined_at
              ORDER BY s.name, s.roll_no",
            [$batchId]
        );
    }

    /** A student's closed papers, newest first. */
    public static function attemptsOf(int $sid, int $limit = 100): array
    {
        $rows = Db::all(
            "SELECT * FROM quiz_attempts WHERE student_id = ? AND status <> 'in_progress' ORDER BY started_at DESC LIMIT " . max(1, min(500, $limit)),
            [$sid]
        );
        foreach ($rows as &$r) {
            $r['title'] = Attempt::title($r);
            $r['pct'] = (float)$r['max_score'] > 0 ? round(100 * (float)$r['score'] / (float)$r['max_score'], 1) : null;
        }
        return $rows;
    }

    /** Accuracy by chapter for one student or a batch, weakest first. */
    /**
     * A batch's weakest topics (migration 061), as chapters() is for chapters:
     * questions with a topic only, the last DAYS days, at least three answers.
     */
    public static function topics(int $batchId, int $limit = 15, ?array $subjects = null): array
    {
        if (!Question::topicReady()) {
            return [];
        }
        $where = "a.status <> 'in_progress' AND aa.result <> 'unattempted' AND a.started_at >= NOW() - INTERVAL " . self::DAYS . ' DAY'
            . ' AND EXISTS (SELECT 1 FROM student_batches sb WHERE sb.student_id = a.student_id AND sb.batch_id = ? AND sb.left_at IS NULL)'
            . ($subjects ? ' AND c.subject_id IN (' . implode(',', array_map('intval', $subjects)) . ')' : '');
        return Db::all(
            "SELECT tp.id, tp.name, c.name AS chapter, COUNT(*) AS attempted, SUM(aa.result = 'correct') AS correct,
                    ROUND(100 * SUM(aa.result = 'correct') / COUNT(*), 1) AS pct
               FROM attempt_answers aa
               JOIN quiz_attempts a ON a.id = aa.attempt_id
               JOIN questions q ON q.id = aa.question_id
               JOIN topics tp ON tp.id = q.topic_id
               JOIN chapters c ON c.id = q.chapter_id
              WHERE $where
              GROUP BY tp.id, tp.name, c.name
             HAVING COUNT(*) >= 3
              ORDER BY pct ASC, attempted DESC
              LIMIT " . max(1, min(50, $limit)),
            [$batchId]
        );
    }

    public static function chapters(?int $sid, ?int $batchId = null, int $limit = 15, ?array $subjects = null): array
    {
        $where = "a.status <> 'in_progress' AND aa.result <> 'unattempted' AND a.started_at >= NOW() - INTERVAL " . self::DAYS . ' DAY'
            . ($subjects ? ' AND c.subject_id IN (' . implode(',', array_map('intval', $subjects)) . ')' : '');
        $args = [];
        if ($sid !== null) {
            $where .= ' AND a.student_id = ?';
            $args[] = $sid;
        }
        if ($batchId !== null) {
            $where .= ' AND EXISTS (SELECT 1 FROM student_batches sb WHERE sb.student_id = a.student_id AND sb.batch_id = ? AND sb.left_at IS NULL)';
            $args[] = $batchId;
        }
        return Db::all(
            "SELECT c.id, c.name, COUNT(*) AS attempted, SUM(aa.result = 'correct') AS correct,
                    ROUND(100 * SUM(aa.result = 'correct') / COUNT(*), 1) AS pct
               FROM attempt_answers aa
               JOIN quiz_attempts a ON a.id = aa.attempt_id
               JOIN questions q ON q.id = aa.question_id
               JOIN chapters c ON c.id = q.chapter_id
              WHERE $where
              GROUP BY c.id, c.name
             HAVING COUNT(*) >= 3
              ORDER BY pct ASC, attempted DESC
              LIMIT " . max(1, min(50, $limit)),
            $args
        );
    }

    /** The newest closed papers of the teacher's students. */
    public static function recentAttempts(int $tid, int $limit = 10, int $offset = 0): array
    {
        $rows = Db::all(
            "SELECT a.*, s.name AS sname, s.roll_no
               FROM quiz_attempts a JOIN students s ON s.id = a.student_id AND s.deleted_at IS NULL
              WHERE a.status <> 'in_progress' AND " . self::studentSql('s') . "
              ORDER BY a.submitted_at DESC, a.id DESC LIMIT " . max(1, min(100, $limit)) . " OFFSET " . max(0, $offset),
            [$tid]
        );
        foreach ($rows as &$r) {
            $r['title'] = Attempt::title($r);
            $r['pct'] = (float)$r['max_score'] > 0 ? round(100 * (float)$r['score'] / (float)$r['max_score'], 1) : null;
        }
        return $rows;
    }

    // ---- a batch's report -------------------------------------------------------------

    /**
     * A batch over the last DAYS: who sat a test, the average, weak
     * chapters, and the questions most often got wrong.
     *
     * @return array{students:int,tested:int,tests:int,avg:?float,chapters:array,missed:array}
     */
    public static function report(int $batchId, ?array $subjects = null): array
    {
        $subj = $subjects ? ' AND c.subject_id IN (' . implode(',', array_map('intval', $subjects)) . ')' : '';
        $since = 'a.started_at >= NOW() - INTERVAL ' . self::DAYS . ' DAY';
        $in = 'EXISTS (SELECT 1 FROM student_batches sb WHERE sb.student_id = a.student_id AND sb.batch_id = ? AND sb.left_at IS NULL)';
        $students = (int)Db::value('SELECT COUNT(*) FROM student_batches sb JOIN students s ON s.id = sb.student_id AND s.deleted_at IS NULL WHERE sb.batch_id = ? AND sb.left_at IS NULL', [$batchId]);
        $t = Db::one("SELECT COUNT(DISTINCT a.student_id) AS tested, COUNT(*) AS tests,
                             AVG(CASE WHEN a.max_score > 0 THEN 100 * a.score / a.max_score END) AS avg_pct
                        FROM quiz_attempts a WHERE a.status <> 'in_progress' AND $since AND $in", [$batchId]);
        $missed = Db::all(
            "SELECT q.id, q.question, c.name AS chapter, COUNT(*) AS seen, SUM(aa.result = 'wrong') AS wrong
               FROM attempt_answers aa
               JOIN quiz_attempts a ON a.id = aa.attempt_id
               JOIN questions q ON q.id = aa.question_id
               LEFT JOIN chapters c ON c.id = q.chapter_id
              WHERE a.status <> 'in_progress' AND $since AND $in$subj
              GROUP BY q.id, q.question, c.name
             HAVING SUM(aa.result = 'wrong') > 0
              ORDER BY SUM(aa.result = 'wrong') DESC, COUNT(*) DESC
              LIMIT 10",
            [$batchId]
        );
        return [
            'students' => $students,
            'tested' => (int)($t['tested'] ?? 0),
            'tests' => (int)($t['tests'] ?? 0),
            'avg' => $t['avg_pct'] !== null ? round((float)$t['avg_pct'], 1) : null,
            'chapters' => self::chapters(null, $batchId, 15, $subjects),
            'topics' => self::topics($batchId, 15, $subjects),
            'missed' => $missed,
        ];
    }

    // ---- doubts -----------------------------------------------------------------------

    /**
     * SQL true when doubt d (with question q left-joined) is the teacher's;
     * one "?" for the teacher. Its subject is the question's chapter's, or,
     * for a doubt with no question (migration 067), the one the student named.
     */
    private static function doubtSql(): string
    {
        // The question's subject read from d alone: MariaDB 10.4 returns nothing when a
        // subquery's LEFT JOIN names a column of an outer LEFT JOINed table (q).
        $ofQuestion = '(SELECT c_d.subject_id FROM questions q_d JOIN chapters c_d ON c_d.id = q_d.chapter_id WHERE q_d.id = d.question_id)';
        $subject = Doubts::filesReady() ? "COALESCE($ofQuestion, d.subject_id)" : $ofQuestion;
        return "EXISTS (SELECT 1 FROM student_batches sb_d JOIN batch_teachers bt_d ON bt_d.batch_id = sb_d.batch_id
                         WHERE sb_d.student_id = d.student_id AND sb_d.left_at IS NULL AND bt_d.admin_user_id = ? AND " . self::onDutySql('bt_d') . "
                           AND (bt_d.subject_id = 0 OR bt_d.subject_id = $subject))";
    }

    /** The teacher's doubts, newest first: the student's name and roll number, never more. */
    public static function doubts(int $tid, string $status = 'open'): array
    {
        $where = $status === 'all' ? '1=1' : 'd.status = ?';
        $args = $status === 'all' ? [$tid] : [$status, $tid];
        return Db::all(
            "SELECT d.id, d.question_id, d.attempt_id, d.body, d.ai_reply, d.reply, d.status, d.created_at, d.replied_at,
                    s.name AS student_name, s.roll_no, q.question, c.name AS chapter_name" . Doubts::aboutCols()
                    . (Doubts::filesReady() ? ', d.files, d.reply_files, d.reply_link, d.resolved_at' : ", NULL AS files, NULL AS reply_files, NULL AS reply_link, NULL AS resolved_at") . "
               FROM doubts d
               JOIN students s ON s.id = d.student_id AND s.deleted_at IS NULL
               LEFT JOIN questions q ON q.id = d.question_id
               LEFT JOIN chapters c ON c.id = q.chapter_id
              WHERE $where AND " . self::doubtSql() . "
              ORDER BY d.created_at DESC LIMIT 100",
            $args
        );
    }

    /** status => count, for the tabs and the menu. */
    public static function doubtCounts(int $tid): array
    {
        $out = ['open' => 0, 'answered' => 0, 'closed' => 0];
        try {
            foreach (Db::all('SELECT d.status, COUNT(*) AS n FROM doubts d LEFT JOIN questions q ON q.id = d.question_id
                               JOIN students s ON s.id = d.student_id AND s.deleted_at IS NULL
                              WHERE ' . self::doubtSql() . ' GROUP BY d.status', [$tid]) as $r) {
                $out[(string)$r['status']] = (int)$r['n'];
            }
        } catch (PDOException $e) {
            error_log('teacher doubts: ' . $e->getMessage());
        }
        return $out;
    }

    public static function seesDoubt(int $tid, int $doubtId): bool
    {
        return (bool)Db::value('SELECT 1 FROM doubts d LEFT JOIN questions q ON q.id = d.question_id WHERE d.id = ? AND ' . self::doubtSql(), [$doubtId, $tid]);
    }

    // ---- students who need attention (Phase 1.3) ----------------------------------------

    /** Days without a finished paper before a student is listed. */
    public const QUIET_DAYS = 7;

    /**
     * The teacher's students who need a look: no finished paper for
     * QUIET_DAYS, an average under 40% over their last five, or their last
     * three papers 10 points below the three before. Each with the reason.
     *
     * @return list<array{id:int,name:string,roll_no:string,reason:string}>
     */
    public static function attention(int $tid, int $limit = 20): array
    {
        $out = [];
        $rows = Db::all(
            "SELECT s.id, s.name, s.roll_no,
                    (SELECT MAX(a.started_at) FROM quiz_attempts a WHERE a.student_id = s.id AND a.status <> 'in_progress') AS last_at
               FROM students s
              WHERE s.deleted_at IS NULL AND s.is_active = 1 AND " . self::studentSql('s') . '
              ORDER BY s.name',
            [$tid]
        );
        foreach ($rows as $r) {
            $pcts = array_map('floatval', array_column(Db::all(
                "SELECT 100 * score / max_score AS pct FROM quiz_attempts
                  WHERE student_id = ? AND status <> 'in_progress' AND max_score > 0
                  ORDER BY started_at DESC LIMIT 6", [(int)$r['id']]), 'pct'));
            $reason = null;
            if (!$r['last_at'] || strtotime((string)$r['last_at']) < time() - self::QUIET_DAYS * 86400) {
                $reason = $r['last_at'] ? 'No test for ' . (int)floor((time() - strtotime((string)$r['last_at'])) / 86400) . ' days' : 'No test yet';
            } elseif (count($pcts) >= 6 && (array_sum(array_slice($pcts, 0, 3)) - array_sum(array_slice($pcts, 3, 3))) / 3 <= -10) {
                $reason = 'Marks falling: last three ' . round(array_sum(array_slice($pcts, 0, 3)) / 3) . '%, the three before ' . round(array_sum(array_slice($pcts, 3, 3)) / 3) . '%';
            } elseif ($pcts && array_sum(array_slice($pcts, 0, 5)) / count(array_slice($pcts, 0, 5)) < 40) {
                $reason = 'Average ' . round(array_sum(array_slice($pcts, 0, 5)) / count(array_slice($pcts, 0, 5))) . '% over the last papers';
            }
            if ($reason !== null) {
                $out[] = ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'roll_no' => (string)$r['roll_no'], 'reason' => $reason];
                if (count($out) >= $limit) {
                    break;
                }
            }
        }
        return $out;
    }

    // ---- feedback on a student (Phase 1.3) ----------------------------------------------

    /** The teacher's own notes on one student, newest first. */
    public static function feedback(int $tid, int $sid): array
    {
        return Db::all('SELECT id, body, show_student, created_at FROM teacher_feedback WHERE student_id = ? AND admin_user_id = ? ORDER BY id DESC', [$sid, $tid]);
    }

    public static function addFeedback(int $tid, int $sid, string $body, bool $showStudent): void
    {
        $body = trim($body);
        if ($body === '' || mb_strlen($body) > 2000) {
            throw new InvalidArgumentException('Write a note of up to 2000 characters.');
        }
        if (!self::seesStudent($tid, $sid)) {
            throw new InvalidArgumentException('That student is not in your batches.');
        }
        $id = Db::insert('teacher_feedback', ['student_id' => $sid, 'admin_user_id' => $tid, 'body' => $body, 'show_student' => $showStudent ? 1 : 0]);
        StaffAudit::log('feedback.add', (string)Db::value('SELECT name FROM students WHERE id = ?', [$sid]) . ' (note #' . $id . ')', ['shown_to_student' => $showStudent]);
    }

    /** A teacher deletes only their own note. */
    public static function deleteFeedback(int $tid, int $id): void
    {
        if (Db::run('DELETE FROM teacher_feedback WHERE id = ? AND admin_user_id = ?', [$id, $tid])->rowCount() === 1) {
            StaffAudit::log('feedback.delete', 'note #' . $id);
        }
    }

    // ---- notices to their batches (Phase 1.3) -------------------------------------------

    /** The teacher's own notices, newest first. */
    public static function notices(int $tid): array
    {
        return Db::all('SELECT a.*, b.name AS batch_name FROM announcements a LEFT JOIN batches b ON b.id = a.batch_id
                         WHERE a.created_by_id = ? ORDER BY a.created_at DESC LIMIT 50', [$tid]);
    }

    /** A notice to one of the teacher's batches; it shows on those students' dashboards. */
    public static function addNotice(array $staff, int $batchId, string $title, string $body, ?string $expires): void
    {
        $tid = (int)$staff['id'];
        if (!self::hasBatch($tid, $batchId)) {
            throw new InvalidArgumentException('Choose one of your batches.');
        }
        $title = trim((string)preg_replace('/\s+/u', ' ', $title));
        if ($title === '' || mb_strlen($title) > 150) {
            throw new InvalidArgumentException('Give the notice a title of up to 150 characters.');
        }
        if ($expires !== null && $expires !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $expires)) {
            throw new InvalidArgumentException('The last day does not look right.');
        }
        Db::insert('announcements', [
            'title' => $title, 'body' => mb_substr(trim($body), 0, 4000) ?: null, 'batch_id' => $batchId, 'is_active' => 1,
            'expires_at' => $expires ? $expires . ' 23:59:59' : null,
            'created_by' => mb_substr((string)($staff['name'] ?? 'Teacher'), 0, 120), 'created_by_id' => $tid,
        ]);
    }

    public static function removeNotice(int $tid, int $id): void
    {
        Db::run('DELETE FROM announcements WHERE id = ? AND created_by_id = ?', [$id, $tid]);
    }

    // ---- putting students in a batch (decision F5) --------------------------------------

    /**
     * Institute students by roll number into one of the teacher's batches.
     * Accounts of users (who made their own) are not the teacher's to file.
     *
     * @return array{added:int,unknown:list<string>,skipped:list<string>}
     */
    public static function addByRolls(int $tid, int $batchId, string $rolls): array
    {
        if (!self::hasBatch($tid, $batchId)) {
            return ['added' => 0, 'unknown' => [], 'skipped' => []];
        }
        $found = Batch::idsForRolls($rolls);
        $ok = [];
        $skipped = [];
        foreach ($found['ids'] as $sid) {
            $r = Db::one('SELECT id, roll_no FROM students s WHERE s.id = ? AND s.deleted_at IS NULL AND ' . Student::typeSql(Student::TYPE_STUDENT, 's'), [$sid]);
            if ($r) {
                $ok[] = $sid;
            } else {
                $skipped[] = (string)Db::value('SELECT roll_no FROM students WHERE id = ?', [$sid]);
            }
        }
        return ['added' => $ok ? Batch::add($batchId, $ok, $tid) : 0, 'unknown' => $found['unknown'], 'skipped' => $skipped];
    }

    /** Take students out of one of the teacher's batches. */
    public static function remove(int $tid, int $batchId, array $studentIds): int
    {
        return self::hasBatch($tid, $batchId) ? Batch::remove($batchId, $studentIds) : 0;
    }
}
