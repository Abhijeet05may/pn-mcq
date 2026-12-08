<?php

/**
 * Numbers for a signed-in student's dashboard and progress page:
 * today's count against the daily goal, the streak, every chapter's
 * accuracy and pace, and the leaderboard for a mock paper.
 *
 * All read from finished and running attempts; nothing is stored.
 */

declare(strict_types=1);

final class StudentStats
{
    /** Questions answered today, in any test, finished or not. */
    public static function answeredToday(int $studentId): int
    {
        return (int)Db::value(
            "SELECT COUNT(*) FROM attempt_answers aa
               JOIN quiz_attempts a ON a.id = aa.attempt_id
              WHERE a.student_id = ? AND aa.answered_at >= CURDATE()
                AND aa.answer_value IS NOT NULL AND aa.answer_value <> ''",
            [$studentId]
        );
    }

    /**
     * Days in a row with at least one answer. A streak still counts
     * this morning if yesterday was kept, so it does not read 0 at
     * breakfast for someone who practised last night.
     */
    public static function streak(int $studentId): int
    {
        $days = array_column(Db::all(
            "SELECT DISTINCT DATE(aa.answered_at) AS d
               FROM attempt_answers aa
               JOIN quiz_attempts a ON a.id = aa.attempt_id
              WHERE a.student_id = ? AND aa.answer_value IS NOT NULL AND aa.answer_value <> ''
                AND aa.answered_at >= CURDATE() - INTERVAL 400 DAY
              ORDER BY d DESC",
            [$studentId]
        ), 'd');
        if (!$days) {
            return 0;
        }
        $expect = new DateTimeImmutable('today');
        if ($days[0] !== $expect->format('Y-m-d')) {
            $expect = $expect->modify('-1 day');
        }
        $n = 0;
        foreach ($days as $d) {
            if ($d !== $expect->format('Y-m-d')) {
                break;
            }
            $n++;
            $expect = $expect->modify('-1 day');
        }
        return $n;
    }

    /**
     * Every chapter a student can practise, with their numbers in it.
     * Chapters never tried come back with attempted = 0.
     */
    public static function chapterMap(int $studentId): array
    {
        return Db::all(
            "SELECT c.id, c.name, c.category, c.subject_id, s.name AS subject_name,
                    COALESCE(st.attempted, 0) AS attempted,
                    COALESCE(st.correct, 0)   AS correct,
                    st.avg_sec,
                    st.last_at
               FROM chapters c
               JOIN subjects s ON s.id = c.subject_id AND s.is_active = 1
               LEFT JOIN (
                    SELECT q.chapter_id,
                           COUNT(*) AS attempted,
                           SUM(aa.result = 'correct') AS correct,
                           ROUND(AVG(NULLIF(aa.time_spent_sec, 0))) AS avg_sec,
                           MAX(a.submitted_at) AS last_at
                      FROM attempt_answers aa
                      JOIN quiz_attempts a ON a.id = aa.attempt_id
                      JOIN questions q ON q.id = aa.question_id
                     WHERE a.student_id = ? AND a.status <> 'in_progress' AND aa.result <> 'unattempted' AND " . Attempt::shownSql('a') . "
                     GROUP BY q.chapter_id
               ) st ON st.chapter_id = c.id
              WHERE c.is_visible = 1
              ORDER BY c.category, s.sort_order, s.name, c.sort_order, c.name",
            [$studentId]
        );
    }

    /**
     * Best score per signed-in student on one mock, highest first.
     * Names only, never phone numbers. With $batchId, that batch only.
     *
     * @return array{rows: array, me: ?array}
     */
    public static function leaderboard(int $patternId, ?int $batchId, int $studentId, int $limit = 10): array
    {
        $params = [$patternId];
        $batchSql = '';
        if ($batchId) {
            $batchSql = ' AND ' . Batch::memberSql('s');
            $params[] = $batchId;
        }
        $all = Db::all(
            "SELECT s.id, s.name, MAX(a.score) AS best, MAX(a.max_score) AS max_score
               FROM quiz_attempts a
               JOIN students s ON s.id = a.student_id AND s.is_active = 1
              WHERE a.pattern_id = ? AND a.mode = 'mock' AND a.status <> 'in_progress'$batchSql
              GROUP BY s.id, s.name
              ORDER BY best DESC, s.name
              LIMIT 2000",
            $params
        );
        $rows = [];
        $me = null;
        $rank = 0;
        $prev = null;
        foreach ($all as $i => $r) {
            // Equal scores share a rank.
            if ($prev === null || (float)$r['best'] < $prev) {
                $rank = $i + 1;
                $prev = (float)$r['best'];
            }
            $r['rank'] = $rank;
            if ($i < $limit) {
                $rows[] = $r;
            }
            if ((int)$r['id'] === $studentId) {
                $me = $r;
            }
        }
        return ['rows' => $rows, 'me' => $me, 'total' => count($all)];
    }

    public static function leaderboardOn(): bool
    {
        return get_setting('leaderboard_enabled') !== '0';
    }
}
