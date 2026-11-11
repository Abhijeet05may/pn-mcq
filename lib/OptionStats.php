<?php

declare(strict_types=1);

/**
 * Which options students actually chose, question by question.
 *
 * A question nearly everyone gets wrong is hard, or its key is wrong.
 * The choices tell the two apart: when most students who answered picked
 * the same "wrong" option, more of them than picked the key, the key is
 * the first thing to check.
 *
 * Read only from attempt_answers of finished papers; marking never
 * reads any of this. The caller passes the WHERE it already uses for
 * its other numbers (on quiz_attempts `a`), so every figure on a page
 * describes the same set of papers. That WHERE is built from fixed
 * fragments by the page; values go in $params only.
 */
final class OptionStats
{
    /** Fewer answers than this say nothing about a key yet. */
    public const MIN_ANSWERED = 5;

    /**
     * Answers chosen for these questions. Numerical questions are left
     * out: their answers are numbers, not options.
     *
     * @param int[] $questionIds
     * @return array<int, array{answered:int, counts:array<string,int>}> keyed by question id;
     *         counts keyed by the stored answer ("2", "1,3")
     */
    public static function forQuestions(array $questionIds, string $whereSql, array $params): array
    {
        $ids = array_values(array_unique(array_map('intval', $questionIds)));
        if ($ids === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $rows = Db::all(
            "SELECT aa.question_id, aa.answer_value, COUNT(*) AS n
               FROM quiz_attempts a
               JOIN attempt_answers aa ON aa.attempt_id = a.id
               JOIN questions q        ON q.id = aa.question_id
              WHERE $whereSql AND aa.question_id IN ($in)
                AND q.question_type <> 'numerical'
                AND aa.answer_value IS NOT NULL AND aa.answer_value <> ''
              GROUP BY aa.question_id, aa.answer_value",
            array_merge($params, $ids)
        );
        $out = [];
        foreach ($rows as $r) {
            $qid = (int)$r['question_id'];
            $key = self::normalise((string)$r['answer_value']);
            $out[$qid]['counts'][$key] = ($out[$qid]['counts'][$key] ?? 0) + (int)$r['n'];
            $out[$qid]['answered'] = ($out[$qid]['answered'] ?? 0) + (int)$r['n'];
        }
        foreach ($out as &$o) {
            arsort($o['counts']);
        }
        unset($o);
        return $out;
    }

    /**
     * Single-answer questions whose most chosen option is not the key and
     * was chosen by more students than the key was. Worst first.
     *
     * @return array<int, array> rows with id, question, chapter_name, correct_options,
     *         answered, key_count, top (stored answer), top_count
     */
    public static function suspectKeys(string $whereSql, array $params, int $limit = 20): array
    {
        $rows = Db::all(
            "SELECT aa.question_id, aa.answer_value, COUNT(*) AS n
               FROM quiz_attempts a
               JOIN attempt_answers aa ON aa.attempt_id = a.id
               JOIN questions q        ON q.id = aa.question_id
              WHERE $whereSql AND q.question_type <> 'numerical'
                AND q.correct_options IS NOT NULL AND q.correct_options NOT LIKE '%,%'
                AND aa.answer_value IS NOT NULL AND aa.answer_value <> ''
              GROUP BY aa.question_id, aa.answer_value",
            $params
        );
        $by = [];
        foreach ($rows as $r) {
            $by[(int)$r['question_id']][self::normalise((string)$r['answer_value'])] = (int)$r['n'];
        }
        if ($by === []) {
            return [];
        }

        $in = implode(',', array_fill(0, count($by), '?'));
        $questions = [];
        foreach (Db::all(
            "SELECT q.id, q.question, q.correct_options, c.name AS chapter_name
               FROM questions q LEFT JOIN chapters c ON c.id = q.chapter_id
              WHERE q.id IN ($in)",
            array_keys($by)
        ) as $q) {
            $questions[(int)$q['id']] = $q;
        }

        $out = [];
        foreach ($by as $qid => $counts) {
            $q = $questions[$qid] ?? null;
            $answered = array_sum($counts);
            if ($q === null || $answered < self::MIN_ANSWERED) {
                continue;
            }
            $key = self::normalise((string)$q['correct_options']);
            arsort($counts);
            $top = (string)array_key_first($counts);
            $keyCount = $counts[$key] ?? 0;
            if ($top === $key || $counts[$top] <= $keyCount) {
                continue;
            }
            $out[] = $q + ['answered' => $answered, 'key_count' => $keyCount, 'top' => $top, 'top_count' => $counts[$top]];
        }
        // The clearer the pattern, the higher: the share that chose the
        // other option, then how many answered.
        usort($out, static fn($x, $y) => [$y['top_count'] / $y['answered'], $y['answered']] <=> [$x['top_count'] / $x['answered'], $x['answered']]);
        return array_slice($out, 0, $limit);
    }

    /** "3", " 1, 3" and "3,1" all as "1,3". */
    public static function normalise(string $answer): string
    {
        $opts = parse_options($answer);
        sort($opts);
        return implode(',', $opts);
    }

    /** "1,3" as "a, c" for the page. */
    public static function letters(string $answer): string
    {
        return implode(', ', array_map('option_letter', parse_options($answer)));
    }
}
