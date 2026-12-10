<?php

/**
 * Report cards (Phase 4, migration 060): a term of one batch, its cards
 * worked out on read from what the app already holds, a teacher's remark on
 * each, and publishing. The only reader and writer of report_terms and
 * report_remarks.
 *
 * A card is never stored: it is the term's published class tests and
 * offline tests of the batch (marks, or absent, or not sat), each subject's
 * and the whole term's share, rank in the batch on that share, attendance in
 * the batch's classes and homework handed in, all between the term's days.
 * Correct a mark at its source and the card follows.
 *
 * Who may do what is decided here and nowhere else:
 * - an admin (kept to their branches) makes, changes, publishes and deletes
 *   a term;
 * - a teacher on duty in the batch reads its cards and writes remarks;
 * - a student and their parents see a term only once it is published, only
 *   while results are shown to students, and only their own card.
 */

declare(strict_types=1);

final class ReportCard
{
    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'report_remarks'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    // ---- who may -------------------------------------------------------------------------

    public static function mayManage(array $staff, array $term): bool
    {
        return in_array((string)($staff['role'] ?? ''), [ROLE_ADMIN, ROLE_SUPER], true)
            && Branch::allows($term['branch_id'] !== null ? (int)$term['branch_id'] : null);
    }

    /** Read the cards and write remarks: the admin, or a teacher on duty in the batch. */
    public static function mayRemark(array $staff, array $term): bool
    {
        if ((string)($staff['role'] ?? '') === ROLE_TEACHER) {
            return Teacher::hasBatch((int)$staff['id'], (int)$term['batch_id']);
        }
        return self::mayManage($staff, $term);
    }

    // ---- terms ----------------------------------------------------------------------------

    /** $in: batch_id, title, starts_on, ends_on, note. */
    public static function create(array $staff, array $in): int
    {
        $batch = Batch::find((int)($in['batch_id'] ?? 0));
        if (!$batch || !in_array((string)($staff['role'] ?? ''), [ROLE_ADMIN, ROLE_SUPER], true)
            || !Branch::allows($batch['branch_id'] !== null ? (int)$batch['branch_id'] : null)) {
            throw new InvalidArgumentException('Choose one of your batches.');
        }
        return Db::insert('report_terms', self::fields($in) + ['batch_id' => (int)$batch['id'], 'created_by_id' => (int)$staff['id']]);
    }

    public static function update(array $staff, int $id, array $in): void
    {
        $t = self::own($staff, $id);
        if ($t['published_at'] !== null) {
            throw new InvalidArgumentException('The cards are published; the term can no longer change.');
        }
        Db::update('report_terms', self::fields($in), 'id = ?', [$id]);
    }

    public static function delete(array $staff, int $id): void
    {
        $t = self::own($staff, $id);
        if ($t['published_at'] !== null) {
            throw new InvalidArgumentException('Published cards are kept.');
        }
        Db::run('DELETE FROM report_terms WHERE id = ?', [$id]);
    }

    public static function publish(array $staff, int $id): int
    {
        $t = self::own($staff, $id);
        $n = count(self::students($t));
        if ($n === 0) {
            throw new InvalidArgumentException('The batch has no students.');
        }
        $claimed = Db::run('UPDATE report_terms SET published_at = NOW(), published_by = ? WHERE id = ? AND published_at IS NULL', [(int)$staff['id'], $id])->rowCount();
        if (!$claimed) {
            throw new InvalidArgumentException('The cards are already published.');
        }
        StaffAudit::log('report.publish', (string)$t['title'] . ' (' . (string)$t['batch_name'] . ')', ['students' => $n], $staff);
        return $n;
    }

    /** @return array<string, mixed> */
    private static function fields(array $in): array
    {
        $title = trim((string)preg_replace('/\s+/u', ' ', (string)($in['title'] ?? '')));
        if ($title === '' || mb_strlen($title) > 120) {
            throw new InvalidArgumentException('Give the term a name of up to 120 characters.');
        }
        $from = DateTime::createFromFormat('!Y-m-d', (string)($in['starts_on'] ?? ''));
        $to = DateTime::createFromFormat('!Y-m-d', (string)($in['ends_on'] ?? ''));
        if (!$from || !$to || $from->format('Y-m-d') !== (string)$in['starts_on'] || $to->format('Y-m-d') !== (string)$in['ends_on']) {
            throw new InvalidArgumentException('Choose the first and the last day of the term.');
        }
        if ($to < $from) {
            throw new InvalidArgumentException('The last day comes before the first.');
        }
        return [
            'title' => $title,
            'starts_on' => $from->format('Y-m-d'),
            'ends_on' => $to->format('Y-m-d'),
            'note' => mb_substr(trim((string)($in['note'] ?? '')), 0, 1000) ?: null,
        ];
    }

    private static function own(array $staff, int $id): array
    {
        $t = self::find($id);
        if (!$t || !self::mayManage($staff, $t)) {
            throw new InvalidArgumentException('That term is not yours to change.');
        }
        return $t;
    }

    public static function find(int $id): ?array
    {
        return Db::one('SELECT t.*, b.name AS batch_name, b.branch_id, b.category, b.session_label, pb.display_name AS published_by_name
                          FROM report_terms t JOIN batches b ON b.id = t.batch_id
                          LEFT JOIN admin_users pb ON pb.id = t.published_by WHERE t.id = ?', [$id]) ?: null;
    }

    /** A term this staff member may open (admin of its branch, or a teacher of the batch), else null. */
    public static function forStaff(array $staff, int $id): ?array
    {
        $t = self::find($id);
        return $t && self::mayRemark($staff, $t) ? $t : null;
    }

    private const COUNTS = '(SELECT COUNT(*) FROM student_batches sb JOIN students s ON s.id = sb.student_id
                               WHERE sb.batch_id = t.batch_id AND sb.left_at IS NULL AND s.deleted_at IS NULL) AS students,
                            (SELECT COUNT(*) FROM report_remarks r WHERE r.term_id = t.id) AS remarks';

    public static function listForAdmin(int $batchId = 0): array
    {
        $params = [];
        $where = '1=1' . Branch::andIn('b');
        if ($batchId > 0) {
            $where .= ' AND t.batch_id = ?';
            $params[] = $batchId;
        }
        return Db::all('SELECT t.*, b.name AS batch_name, ' . self::COUNTS . " FROM report_terms t JOIN batches b ON b.id = t.batch_id
                         WHERE $where ORDER BY t.ends_on DESC, t.id DESC LIMIT 300", $params);
    }

    public static function listForTeacher(int $tid): array
    {
        $ids = Teacher::batchIds($tid);
        if (!$ids) {
            return [];
        }
        return Db::all('SELECT t.*, b.name AS batch_name, ' . self::COUNTS . ' FROM report_terms t JOIN batches b ON b.id = t.batch_id
                         WHERE t.batch_id IN (' . implode(',', $ids) . ') ORDER BY t.ends_on DESC, t.id DESC LIMIT 200');
    }

    /** The batch's students now: name and roll number only (decision F8). */
    public static function students(array $term): array
    {
        return Db::all('SELECT s.id, s.name, s.roll_no FROM student_batches sb JOIN students s ON s.id = sb.student_id AND s.deleted_at IS NULL
                         WHERE sb.batch_id = ? AND sb.left_at IS NULL ORDER BY s.name, s.roll_no', [(int)$term['batch_id']]);
    }

    // ---- remarks ---------------------------------------------------------------------------

    public static function saveRemark(array $staff, array $term, int $sid, string $body): void
    {
        if (!self::mayRemark($staff, $term)) {
            throw new InvalidArgumentException('Those cards are not yours to write on.');
        }
        if (!in_array($sid, array_map('intval', array_column(self::students($term), 'id')), true)) {
            throw new InvalidArgumentException('That student is not in the batch.');
        }
        $body = mb_substr(trim((string)preg_replace('/[ \t]+/u', ' ', $body)), 0, 1000);
        if ($body === '') {
            Db::run('DELETE FROM report_remarks WHERE term_id = ? AND student_id = ?', [(int)$term['id'], $sid]);
            return;
        }
        Db::run('INSERT INTO report_remarks (term_id, student_id, body, written_by_id) VALUES (?,?,?,?)
                 ON DUPLICATE KEY UPDATE body = VALUES(body), written_by_id = VALUES(written_by_id), updated_at = NOW()',
            [(int)$term['id'], $sid, $body, (int)$staff['id']]);
    }

    /** student id => [body, writer] */
    public static function remarks(array $term): array
    {
        return array_column(Db::all('SELECT r.student_id, r.body, au.display_name AS writer FROM report_remarks r
                                      LEFT JOIN admin_users au ON au.id = r.written_by_id WHERE r.term_id = ?', [(int)$term['id']]), null, 'student_id');
    }

    // ---- the cards -------------------------------------------------------------------------

    /**
     * Every card of the term, keyed by student id, with the rank worked out
     * across the batch. A card: tests (each kind, title, day, subject, marks,
     * out of, state: sat, absent or not sat), subjects (name => marks, out of,
     * pct), overall, attendance, homework, rank, remark.
     */
    public static function cards(array $term): array
    {
        $students = self::students($term);
        if (!$students) {
            return [];
        }
        $ids = array_map('intval', array_column($students, 'id'));
        $in = implode(',', $ids);
        $batch = (int)$term['batch_id'];
        $from = (string)$term['starts_on'];
        $to = (string)$term['ends_on'];

        // The tests: published class tests set for the batch, and published offline tests of it.
        $tests = [];
        if (TeacherTest::ready()) {
            foreach (Db::all("SELECT t.id, t.title, DATE(t.closes_at) AS day FROM teacher_tests t JOIN teacher_test_batches tb ON tb.test_id = t.id AND tb.batch_id = ?
                               WHERE t.status = 'sent' AND t.results_at IS NOT NULL AND " . TeacherTest::kindSql('t', 'test') . " AND DATE(t.closes_at) BETWEEN ? AND ? ORDER BY t.closes_at", [$batch, $from, $to]) as $t) {
                $subs = Db::all('SELECT DISTINCT sj.name FROM teacher_test_items i JOIN questions q ON q.id = i.question_id JOIN chapters c ON c.id = q.chapter_id
                                  JOIN subjects sj ON sj.id = c.subject_id WHERE i.test_id = ?', [(int)$t['id']]);
                $max = Db::value("SELECT MAX(max_score) FROM quiz_attempts WHERE teacher_test_id = ? AND status <> 'in_progress'", [(int)$t['id']]);
                $tests[] = ['kind' => 'class', 'id' => (int)$t['id'], 'title' => $t['title'], 'day' => $t['day'],
                    'subject' => count($subs) === 1 ? (string)$subs[0]['name'] : 'Mixed', 'max' => $max !== null ? (float)$max : null];
            }
        }
        if (OfflineTest::ready()) {
            foreach (Db::all('SELECT t.id, t.title, t.held_on AS day, t.max_marks, sj.name AS subject FROM offline_tests t LEFT JOIN subjects sj ON sj.id = t.subject_id
                               WHERE t.batch_id = ? AND t.results_at IS NOT NULL AND t.held_on BETWEEN ? AND ? ORDER BY t.held_on', [$batch, $from, $to]) as $t) {
                $tests[] = ['kind' => 'paper', 'id' => (int)$t['id'], 'title' => $t['title'], 'day' => $t['day'],
                    'subject' => (string)($t['subject'] ?? '') !== '' ? (string)$t['subject'] : 'General', 'max' => (float)$t['max_marks']];
            }
        }
        usort($tests, static fn($a, $b) => strcmp((string)$a['day'], (string)$b['day']));

        // Marks per test and student.
        $classMarks = [];
        $classIds = array_column(array_filter($tests, static fn($t) => $t['kind'] === 'class'), 'id');
        if ($classIds) {
            foreach (Db::all("SELECT teacher_test_id, student_id, score, max_score FROM quiz_attempts
                               WHERE teacher_test_id IN (" . implode(',', array_map('intval', $classIds)) . ") AND student_id IN ($in) AND status <> 'in_progress'") as $a) {
                $classMarks[(int)$a['teacher_test_id']][(int)$a['student_id']] = [(float)$a['score'], (float)$a['max_score']];
            }
        }
        // A class test for chosen students only is left off the others' cards (migration 067).
        $chosenFor = [];
        if ($classIds && TeacherTest::assignReady()) {
            foreach (Db::all('SELECT test_id, student_id FROM teacher_test_students WHERE test_id IN (' . implode(',', array_map('intval', $classIds)) . ')') as $r) {
                $chosenFor[(int)$r['test_id']][(int)$r['student_id']] = true;
            }
        }
        $paperMarks = [];
        $paperIds = array_column(array_filter($tests, static fn($t) => $t['kind'] === 'paper'), 'id');
        if ($paperIds) {
            foreach (Db::all('SELECT test_id, student_id, marks, absent FROM offline_marks WHERE test_id IN (' . implode(',', array_map('intval', $paperIds)) . ") AND student_id IN ($in)") as $m) {
                $paperMarks[(int)$m['test_id']][(int)$m['student_id']] = (int)$m['absent'] ? 'absent' : (float)$m['marks'];
            }
        }

        // Attendance in the batch's classes, and homework, between the term's days.
        $att = [];
        if (Attendance::ready()) {
            foreach (Db::all("SELECT sa.student_id, SUM(sa.status <> 'excused') AS marked, SUM(sa.status IN ('present','late')) AS attended
                                FROM student_attendance sa JOIN class_sessions cs ON cs.id = sa.session_id
                               WHERE cs.batch_id = ? AND cs.class_date BETWEEN ? AND ? AND sa.student_id IN ($in) GROUP BY sa.student_id", [$batch, $from, $to]) as $r) {
                $att[(int)$r['student_id']] = [(int)$r['marked'], (int)$r['attended']];
            }
        }
        $hwSet = 0;
        $hw = [];
        $hwChosen = [];
        if (Homework::ready()) {
            $hwIds = array_map('intval', array_column(Db::all('SELECT id FROM homework WHERE batch_id = ? AND DATE(due_at) BETWEEN ? AND ?', [$batch, $from, $to]), 'id'));
            $hwSet = count($hwIds);
            // Work for chosen students counts only for them (migration 067).
            if ($hwIds && Homework::assignReady()) {
                foreach (Db::all('SELECT homework_id, student_id FROM homework_students WHERE homework_id IN (' . implode(',', $hwIds) . ')') as $r) {
                    $hwChosen[(int)$r['homework_id']][(int)$r['student_id']] = true;
                }
            }
            foreach (Db::all("SELECT x.student_id, COUNT(*) AS handed FROM homework_submissions x JOIN homework h ON h.id = x.homework_id
                               WHERE h.batch_id = ? AND DATE(h.due_at) BETWEEN ? AND ? AND x.student_id IN ($in) GROUP BY x.student_id", [$batch, $from, $to]) as $r) {
                $hw[(int)$r['student_id']] = (int)$r['handed'];
            }
        }
        $remarks = self::remarks($term);

        $cards = [];
        foreach ($students as $s) {
            $sid = (int)$s['id'];
            $rows = [];
            $subjects = [];
            $got = 0.0;
            $out = 0.0;
            foreach ($tests as $t) {
                if ($t['kind'] === 'class' && isset($chosenFor[$t['id']]) && !isset($chosenFor[$t['id']][$sid])) {
                    continue;
                }
                $marks = null;
                $max = $t['max'];
                $state = 'not_sat';
                if ($t['kind'] === 'class' && isset($classMarks[$t['id']][$sid])) {
                    [$marks, $max] = $classMarks[$t['id']][$sid];
                    $state = 'sat';
                } elseif ($t['kind'] === 'paper' && isset($paperMarks[$t['id']][$sid])) {
                    $v = $paperMarks[$t['id']][$sid];
                    $state = $v === 'absent' ? 'absent' : 'sat';
                    $marks = $v === 'absent' ? null : $v;
                }
                $rows[] = $t + ['marks' => $marks, 'out_of' => $max, 'state' => $state, 'pct' => $state === 'sat' && $max > 0 ? round($marks / $max * 100, 1) : null];
                if ($state === 'sat' && $max > 0) {
                    $subjects[$t['subject']] ??= ['marks' => 0.0, 'out_of' => 0.0, 'tests' => 0];
                    $subjects[$t['subject']]['marks'] += $marks;
                    $subjects[$t['subject']]['out_of'] += $max;
                    $subjects[$t['subject']]['tests']++;
                    $got += $marks;
                    $out += $max;
                }
            }
            foreach ($subjects as &$sj) {
                $sj['pct'] = round($sj['marks'] / $sj['out_of'] * 100, 1);
                $sj['grade'] = self::grade($sj['pct']);
            }
            unset($sj);
            ksort($subjects);
            [$marked, $attended] = $att[$sid] ?? [0, 0];
            $cards[$sid] = [
                'student' => $s,
                'tests' => $rows,
                'subjects' => $subjects,
                'overall' => ['marks' => $got, 'out_of' => $out, 'pct' => $out > 0 ? round($got / $out * 100, 1) : null,
                    'grade' => $out > 0 ? self::grade(round($got / $out * 100, 1)) : null],
                'attendance' => ['marked' => $marked, 'attended' => $attended, 'pct' => $marked > 0 ? (int)round($attended / $marked * 100) : null],
                'homework' => ['set' => $hwSet - count(array_filter($hwChosen, static fn($who) => !isset($who[$sid]))), 'handed' => $hw[$sid] ?? 0],
                'remark' => $remarks[$sid]['body'] ?? null,
                'remark_by' => $remarks[$sid]['writer'] ?? null,
                'rank' => null,
                'ranked' => 0,
            ];
        }
        // Rank on the term's share, among those with any marks; equal shares share a rank.
        $ranked = array_filter($cards, static fn($c) => $c['overall']['pct'] !== null);
        foreach ($ranked as $sid => $c) {
            $cards[$sid]['rank'] = 1 + count(array_filter($ranked, static fn($o) => $o['overall']['pct'] > $c['overall']['pct']));
            $cards[$sid]['ranked'] = count($ranked);
        }
        return $cards;
    }

    /** One student's card, or null when they are not in the batch. */
    public static function card(array $term, int $sid): ?array
    {
        return self::cards($term)[$sid] ?? null;
    }

    // ---- a student's own --------------------------------------------------------------------

    /**
     * Published terms of the batches the student is in now, newest first; []
     * while results are hidden. A card is worked out for the batch's students
     * now, so one who has left the batch no longer has its cards.
     */
    public static function forStudent(int $sid): array
    {
        if (!self::ready() || get_setting('show_result_to_student') !== '1') {
            return [];
        }
        return Db::all('SELECT t.*, b.name AS batch_name FROM report_terms t JOIN batches b ON b.id = t.batch_id
                         JOIN student_batches sb ON sb.batch_id = t.batch_id AND sb.student_id = ? AND sb.left_at IS NULL
                        WHERE t.published_at IS NOT NULL ORDER BY t.ends_on DESC, t.id DESC', [$sid]);
    }

    /** A published term of the student's own, else null. */
    public static function termForStudent(int $sid, int $termId): ?array
    {
        foreach (self::forStudent($sid) as $t) {
            if ((int)$t['id'] === $termId) {
                return self::find($termId);
            }
        }
        return null;
    }

    /** For the student's data download: the remarks written on their cards, without the writer. */
    public static function export(int $sid): array
    {
        if (!self::ready()) {
            return [];
        }
        return Db::all('SELECT t.title AS term, t.starts_on, t.ends_on, r.body AS remark FROM report_remarks r JOIN report_terms t ON t.id = r.term_id
                         WHERE r.student_id = ? AND t.published_at IS NOT NULL ORDER BY t.ends_on', [$sid]);
    }

    /** Erasing an account removes the remarks about them; the cards were never stored. */
    public static function eraseStudent(int $sid): void
    {
        if (self::ready()) {
            Db::run('DELETE FROM report_remarks WHERE student_id = ?', [$sid]);
        }
    }

    // ---- grades (1.55.0, decision F61) ----------------------------------------------------
    //
    // One scale for the whole site, off until the admin chooses one. A grade
    // is worked out with the card, from its share, and never stored, so a
    // mark corrected at its source changes the grade too.

    /** The ready scales: grade => the lowest share (per cent) that earns it, highest first. */
    public const GRADE_PRESETS = [
        'cbse9' => ['label' => 'CBSE nine-point (A1 to E)', 'bands' => ['A1' => 91, 'A2' => 81, 'B1' => 71, 'B2' => 61, 'C1' => 51, 'C2' => 41, 'D' => 33, 'E' => 0]],
        'af'    => ['label' => 'A to F', 'bands' => ['A' => 90, 'B' => 75, 'C' => 60, 'D' => 45, 'E' => 33, 'F' => 0]],
    ];

    /** The scale in use: grade => lowest share, highest first; [] when grades are off. */
    public static function gradeBands(): array
    {
        $kind = (string)get_setting('report_grades');
        if (isset(self::GRADE_PRESETS[$kind])) {
            return self::GRADE_PRESETS[$kind]['bands'];
        }
        if ($kind === 'custom') {
            return self::parseBands((string)get_setting('report_grades_custom'));
        }
        return [];
    }

    /** The grade a share earns, or null with grades off. */
    public static function grade(?float $pct): ?string
    {
        if ($pct === null) {
            return null;
        }
        foreach (self::gradeBands() as $g => $min) {
            if ($pct + 1e-9 >= $min) {
                return (string)$g;
            }
        }
        return null;
    }

    /**
     * "A+ 95, A 85, B 70, C 50, D 0": a grade and its lowest share, comma
     * separated, highest first, the last starting at 0.
     *
     * @throws InvalidArgumentException with a message safe to show
     */
    public static function parseBands(string $text, bool $strict = false): array
    {
        $out = [];
        $last = 101.0;
        foreach (array_filter(array_map('trim', preg_split('/[,;\n]+/', $text) ?: [])) as $part) {
            if (!preg_match('/^([\p{L}\p{N}+\-]{1,4})\s*[:=]?\s*(\d{1,3}(?:\.\d+)?)%?$/u', $part, $m) || (float)$m[2] > 100 || (float)$m[2] >= $last || isset($out[$m[1]])) {
                if ($strict) {
                    throw new InvalidArgumentException('Write each grade with its lowest share, highest first, such as "A 90, B 75, C 60, D 0": "' . mb_substr($part, 0, 20) . '" does not fit.');
                }
                return [];
            }
            $out[$m[1]] = (float)$m[2];
            $last = (float)$m[2];
        }
        if ($strict && ($out === [] || end($out) > 0)) {
            throw new InvalidArgumentException('The last grade must start at 0, so every share has one.');
        }
        return $out;
    }

    /** "A1 91 · A2 81 · …" for a page. */
    public static function bandsWords(array $bands): string
    {
        return implode(' · ', array_map(static fn($g, $m) => $g . ' ' . self::num((float)$m) . '%+', array_keys($bands), $bands));
    }

    /** Save the site's scale ('' off, a preset, or 'custom' with its text). */
    public static function saveGrades(string $kind, string $custom): void
    {
        if ($kind !== '' && $kind !== 'custom' && !isset(self::GRADE_PRESETS[$kind])) {
            throw new InvalidArgumentException('Choose a scale.');
        }
        if ($kind === 'custom') {
            self::parseBands($custom, true);
        }
        set_setting('report_grades', $kind);
        set_setting('report_grades_custom', mb_substr(trim($custom), 0, 300));
        StaffAudit::log('report.grades', 'Report card grades', ['scale' => $kind === '' ? 'off' : $kind]);
    }

    public static function num(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }
}
