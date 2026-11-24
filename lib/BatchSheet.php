<?php

declare(strict_types=1);

/**
 * One mock paper's results for a batch, as a sheet to print or send to
 * parents: rank, roll number, name, score, section marks, and who did
 * not sit it.
 *
 * Signed-in students only, since a guest belongs to no batch. Each
 * student counts once: their first finished sitting by default, so a
 * retake cannot lift a rank, or their best if staff ask for it. Only
 * stored marks are read; nothing is marked again here.
 */
final class BatchSheet
{
    public const FIRST = 'first';
    public const BEST  = 'best';

    /** Mock papers with at least one finished sitting by a student with an account. */
    public static function tests(): array
    {
        return Db::all(
            "SELECT p.id, p.name, COUNT(a.id) AS sittings, MAX(a.started_at) AS last_at
               FROM exam_patterns p
               JOIN quiz_attempts a ON a.pattern_id = p.id
              WHERE p.mode = 'mock' AND a.student_id IS NOT NULL AND a.status <> 'in_progress'
              GROUP BY p.id, p.name
              ORDER BY last_at DESC"
        );
    }

    /**
     * @param int|null $batchId null for every batch
     * @return array{test:?array, sections:array, rows:array, absent:array, summary:array}
     */
    public static function build(int $patternId, ?int $batchId, string $which = self::FIRST): array
    {
        $test = Db::one("SELECT id, name FROM exam_patterns WHERE id = ? AND mode = 'mock'", [$patternId]);
        $empty = ['test' => $test, 'sections' => [], 'rows' => [], 'absent' => [], 'summary' => ['sat' => 0, 'of' => 0, 'avg_pct' => null, 'top_pct' => null, 'first_at' => null, 'last_at' => null]];
        if ($test === null) {
            return $empty;
        }

        // In the batch: any of the student's batches (migration 042). An admin
        // kept to some branches sees their own students only (lib/Branch.php).
        $batchSql = ($batchId !== null ? ' AND ' . Batch::memberSql('s') : '') . Branch::andIn('s');
        $params = $batchId !== null ? [$patternId, $batchId] : [$patternId];
        $sittings = Db::all(
            "SELECT a.id, a.student_id, a.score, a.max_score, a.correct_count, a.partial_count, a.wrong_count,
                    a.attempted_count, a.total_questions, a.started_at, a.submitted_at, a.status,
                    s.roll_no, s.name, b.name AS batch_name
               FROM quiz_attempts a
               JOIN students s ON s.id = a.student_id
               LEFT JOIN batches b ON b.id = s.batch_id
              WHERE a.pattern_id = ? AND a.status <> 'in_progress'$batchSql
              ORDER BY a.started_at, a.id",
            $params
        );

        // One sitting per student.
        $chosen = [];
        foreach ($sittings as $r) {
            $sid = (int)$r['student_id'];
            if (!isset($chosen[$sid])) {
                $chosen[$sid] = $r;
            } elseif ($which === self::BEST && (float)$r['score'] > (float)$chosen[$sid]['score']) {
                $chosen[$sid] = $r;
            }
        }
        $rows = array_values($chosen);

        $sections = Db::all(
            'SELECT id, name FROM exam_sections WHERE pattern_id = ? ORDER BY section_no, sort_order, id',
            [$patternId]
        );
        $bySection = [];
        if ($rows) {
            $ids = array_map(static fn($r) => (int)$r['id'], $rows);
            $in = implode(',', array_fill(0, count($ids), '?'));
            foreach (Db::all(
                "SELECT aq.attempt_id, aq.section_id, COALESCE(SUM(aa.marks_awarded), 0) AS marks
                   FROM attempt_questions aq
                   LEFT JOIN attempt_answers aa ON aa.attempt_id = aq.attempt_id AND aa.question_id = aq.question_id
                  WHERE aq.attempt_id IN ($in)
                  GROUP BY aq.attempt_id, aq.section_id",
                $ids
            ) as $m) {
                $bySection[(int)$m['attempt_id']][(int)$m['section_id']] = (float)$m['marks'];
            }
        }

        // Highest score first; equal scores share a rank (1, 2, 2, 4).
        usort($rows, static fn($x, $y) => [(float)$y['score'], $x['name']] <=> [(float)$x['score'], $y['name']]);
        $rank = 0;
        $prev = null;
        foreach ($rows as $i => &$r) {
            if ($prev === null || (float)$r['score'] !== $prev) {
                $rank = $i + 1;
                $prev = (float)$r['score'];
            }
            $r['rank'] = $rank;
            $r['pct'] = (float)$r['max_score'] > 0 ? round((float)$r['score'] / (float)$r['max_score'] * 100, 1) : null;
            $r['blank'] = max(0, (int)$r['total_questions'] - (int)$r['attempted_count']);
            $r['seconds'] = $r['submitted_at'] ? max(0, strtotime((string)$r['submitted_at']) - strtotime((string)$r['started_at'])) : null;
            $r['sections'] = $bySection[(int)$r['id']] ?? [];
        }
        unset($r);

        $absent = Db::all(
            'SELECT s.roll_no, s.name, b.name AS batch_name
               FROM students s LEFT JOIN batches b ON b.id = s.batch_id
              WHERE s.is_active = 1 AND s.deleted_at IS NULL' . ($batchId !== null ? ' AND ' . Batch::memberSql('s') : ' AND NOT (' . Batch::inNoneSql('s') . ')') . Branch::andIn('s') . '
           ORDER BY s.roll_no',
            $batchId !== null ? [$batchId] : []
        );
        $satRolls = array_flip(array_map(static fn($r) => (string)$r['roll_no'], $rows));
        $absent = array_values(array_filter($absent, static fn($s) => !isset($satRolls[(string)$s['roll_no']])));

        $pcts = array_values(array_filter(array_column($rows, 'pct'), static fn($p) => $p !== null));
        $times = array_column($rows, 'started_at');
        return [
            'test'     => $test,
            'sections' => $sections,
            'rows'     => $rows,
            'absent'   => $absent,
            'summary'  => [
                'sat'      => count($rows),
                'of'       => count($rows) + count($absent),
                'avg_pct'  => $pcts ? round(array_sum($pcts) / count($pcts), 1) : null,
                'top_pct'  => $pcts ? max($pcts) : null,
                'first_at' => $times ? min($times) : null,
                'last_at'  => $times ? max($times) : null,
            ],
        ];
    }
}
