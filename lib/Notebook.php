<?php

/**
 * A signed-in student's notebook: the questions they last got wrong,
 * part right or skipped, the ones they bookmarked, and the ones they
 * have ticked off as understood.
 *
 * Mistakes are read from the marked attempts, not copied anywhere, so
 * a question answered correctly in a later test leaves the list on
 * its own. student_questions holds only what the student chose: a
 * bookmark, or "understood".
 */

declare(strict_types=1);

final class Notebook
{
    public const VIEWS = ['mistakes', 'saved', 'understood'];

    /**
     * What a student says went wrong with a wrong answer (migration 029),
     * with the advice the notebook gives for it. Never read by marking.
     */
    public const MISTAKE_TYPES = [
        'careless'    => ['Careless', 'Read the question twice and underline what it asks before you choose.'],
        'concept'     => ['Did not know the idea', 'Go back to the theory of this chapter, or ask the AI teacher or a teacher.'],
        'calculation' => ['Calculation slip', 'Write each step, and check signs and units before you choose.'],
        'time'        => ['Ran out of time', 'Practise against the clock; leave a long one and come back to it.'],
    ];

    /**
     * Record (or clear, with null) what went wrong with one answer. Only on
     * the student's own closed paper (or an answer already locked and marked
     * in today's daily set), and only where it was wrong or part right.
     */
    public static function setMistakeType(int $studentId, int $attemptId, int $questionId, ?string $type): bool
    {
        if ($type !== null && !isset(self::MISTAKE_TYPES[$type])) {
            return false;
        }
        $closed = "(a.status <> 'in_progress' OR (a.mode = 'daily' AND aa.answer_value IS NOT NULL))";
        Db::run(
            "UPDATE attempt_answers aa
               JOIN quiz_attempts a ON a.id = aa.attempt_id
                SET aa.mistake_type = ?
              WHERE aa.attempt_id = ? AND aa.question_id = ? AND a.student_id = ?
                AND $closed AND aa.result IN ('wrong','partial')",
            [$type, $attemptId, $questionId, $studentId]
        );
        return (bool)Db::value(
            "SELECT 1 FROM attempt_answers aa JOIN quiz_attempts a ON a.id = aa.attempt_id
              WHERE aa.attempt_id = ? AND aa.question_id = ? AND a.student_id = ? AND $closed
                AND aa.result IN ('wrong','partial') AND aa.mistake_type <=> ?",
            [$attemptId, $questionId, $studentId, $type]
        );
    }

    /** How many of these notebook rows carry each mistake type. @return array<string,int> */
    public static function typeCounts(array $items): array
    {
        $out = array_fill_keys(array_keys(self::MISTAKE_TYPES), 0);
        foreach ($items as $r) {
            if (isset($out[$r['last_type'] ?? ''])) {
                $out[$r['last_type']]++;
            }
        }
        return $out;
    }

    /**
     * @return array<int,array> rows keyed by question id, newest first
     */
    public static function items(int $studentId, string $view, ?int $chapterId = null, int $limit = 200): array
    {
        $params = [$studentId, $studentId];
        $chapterSql = '';
        if ($chapterId) {
            $chapterSql = ' AND q.chapter_id = ?';
            $params[] = $chapterId;
        }

        // Every question this student has met in a finished paper, with
        // the result of the most recent meeting.
        $rows = Db::all(
            "SELECT q.id, q.chapter_id, c.name AS chapter_name,
                    COUNT(*) AS seen,
                    SUM(aa.result IN ('wrong','partial')) AS wrongs,
                    SUBSTRING_INDEX(GROUP_CONCAT(aa.result ORDER BY a.id DESC), ',', 1) AS last_result,
                    SUBSTRING_INDEX(GROUP_CONCAT(COALESCE(aa.answer_value, '') ORDER BY a.id DESC SEPARATOR '|'), '|', 1) AS last_answer,
                    NULLIF(SUBSTRING_INDEX(GROUP_CONCAT(COALESCE(aa.mistake_type, '') ORDER BY a.id DESC SEPARATOR '|'), '|', 1), '') AS last_type,
                    SUBSTRING_INDEX(GROUP_CONCAT(a.id ORDER BY a.id DESC), ',', 1) AS last_attempt,
                    MAX(a.submitted_at) AS last_at,
                    COALESCE(MAX(sq.bookmarked), 0) AS bookmarked,
                    MAX(sq.understood_at) AS understood_at
               FROM attempt_answers aa
               JOIN quiz_attempts a ON a.id = aa.attempt_id
               JOIN questions q     ON q.id = aa.question_id
               LEFT JOIN chapters c ON c.id = q.chapter_id
               LEFT JOIN student_questions sq ON sq.question_id = q.id AND sq.student_id = ?
              WHERE a.student_id = ? AND a.status <> 'in_progress' AND " . Attempt::shownSql('a') . "$chapterSql
              GROUP BY q.id, q.chapter_id, c.name
              ORDER BY last_at DESC
              LIMIT 2000",
            $params
        );

        $out = [];
        foreach ($rows as $r) {
            $keep = match ($view) {
                'saved'      => (int)$r['bookmarked'] === 1,
                'understood' => $r['understood_at'] !== null,
                default      => $r['last_result'] !== 'correct' && $r['understood_at'] === null,
            };
            if ($keep) {
                $out[(int)$r['id']] = $r;
            }
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    /** Counts for the three tabs. */
    public static function counts(int $studentId): array
    {
        $out = [];
        foreach (self::VIEWS as $v) {
            $out[$v] = count(self::items($studentId, $v, null, 2000));
        }
        return $out;
    }

    /** Chapters that have something in this view, for the filter. */
    public static function chapters(int $studentId, string $view): array
    {
        $out = [];
        foreach (self::items($studentId, $view, null, 2000) as $r) {
            if ($r['chapter_id']) {
                $out[(int)$r['chapter_id']] = $r['chapter_name'];
            }
        }
        asort($out);
        return $out;
    }

    /**
     * Turn a flag on or off. Only for a question the student has met in
     * one of their own finished papers, so the notebook cannot be used
     * to pull an arbitrary question and its answer out of the bank.
     */
    public static function set(int $studentId, int $questionId, string $flag, bool $on): bool
    {
        if (!in_array($flag, ['bookmarked', 'understood'], true) || !self::hasMet($studentId, $questionId)) {
            return false;
        }
        $value = $flag === 'bookmarked' ? ($on ? 1 : 0) : ($on ? date('Y-m-d H:i:s') : null);
        $col   = $flag === 'bookmarked' ? 'bookmarked' : 'understood_at';
        // $col is one of two fixed names above, never input.
        Db::run(
            "INSERT INTO student_questions (student_id, question_id, $col) VALUES (?,?,?)
             ON DUPLICATE KEY UPDATE $col = VALUES($col)",
            [$studentId, $questionId, $value]
        );
        return true;
    }

    public static function hasMet(int $studentId, int $questionId): bool
    {
        return (bool)Db::value(
            "SELECT 1 FROM attempt_questions aq
               JOIN quiz_attempts a ON a.id = aq.attempt_id
              WHERE a.student_id = ? AND aq.question_id = ? AND a.status <> 'in_progress' AND " . Attempt::shownSql('a') . "
              LIMIT 1",
            [$studentId, $questionId]
        );
    }

    /**
     * Questions for a practice paper from the notebook, each with the
     * section it was last served in, so it is marked the same way.
     *
     * @return array<int,array{question_id:int,section_id:int}>
     */
    public static function practiceSet(int $studentId, string $view, ?int $chapterId, int $max = 20): array
    {
        $ids = array_slice(array_keys(self::items($studentId, $view, $chapterId, 500)), 0, $max);
        $picked = [];
        foreach ($ids as $qid) {
            $sec = Db::value(
                "SELECT aq.section_id FROM attempt_questions aq
                   JOIN quiz_attempts a ON a.id = aq.attempt_id
                   JOIN exam_sections s ON s.id = aq.section_id
                   JOIN questions q ON q.id = aq.question_id AND q.is_active = 1
                  WHERE a.student_id = ? AND aq.question_id = ?
                  ORDER BY a.id DESC LIMIT 1",
                [$studentId, $qid]
            );
            if ($sec) {
                $picked[] = ['question_id' => $qid, 'section_id' => (int)$sec];
            }
        }
        return $picked;
    }
}
