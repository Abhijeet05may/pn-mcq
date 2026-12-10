<?php

/**
 * What students' answers say about each question (item analysis): how many
 * got it right, how long they took, which answer they picked, and whether
 * the strongest students did better on it than the weakest.
 *
 * The only reader and writer of question_stats (migration 078). The bank's
 * figures are worked out again each night (cron/backup.php) or on a press,
 * from closed papers, counting a student's first paper with a question only:
 * a retry, notebook practice or the daily set's old mistake meets it again
 * and knows it (decision F55). A guest is counted each time: there is no
 * account to tell their papers apart. One test's figures (a mock paper, a
 * class test) are worked out when asked, from its own papers.
 *
 * Two signals, never acted on by themselves: the strongest students mostly
 * picking another answer than the key (key_doubt, also in "Has problem" and
 * the AI checker), and the level the results suggest. Below MIN_SITTERS
 * neither is given. Marking never reads any of it. Counts only, no names,
 * so editors may see them.
 */

declare(strict_types=1);

final class ItemStats
{
    /** Fewer sitters than this, and no doubt or level is offered (F55). */
    public const MIN_SITTERS = 20;
    /** Fewer sitters of one test than this, and a student's result takes the bank's figures instead. */
    public const MIN_TEST_SITTERS = 10;
    /** A question's level as students read it. */
    public const LEVELS = ['easy' => 'Easy', 'medium' => 'Medium', 'hard' => 'Hard'];
    /** On a result: right at or below this share is "a tough one" for a student who got it; */
    public const TOUGH_AT = 25;
    /** ... and a miss at or above this share is one most students got ("Easy ones missed"). */
    public const MOST_AT = 60;
    /** The strongest and the weakest groups, by the share of their paper's marks. */
    public const GROUP_SHARE = 0.27;
    /** Of the strongest group, at least this many answered before a doubt is raised. */
    public const MIN_TOP_ANSWERED = 5;
    /** ... and this share of them picked the same other answer. */
    public const DOUBT_SHARE = 0.5;
    /** Right shares (half for part right) at or above, at or below which a level is suggested. */
    public const EASY_AT = 0.75;
    public const HARD_AT = 0.30;
    /** Not more often than this from a press. */
    public const PRESS_GAP_MIN = 10;

    private const CHUNK = 400;
    private const MAX_NUMBER_PICKS = 6;

    private static ?bool $ready = null;
    private static ?array $doubts = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'question_stats'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    /**
     * Work every question's figures out again and store them. Questions no
     * closed paper carries any more lose their row.
     *
     * @return array{questions:int,doubts:int,seconds:float}
     */
    public static function refresh(): array
    {
        $t = microtime(true);
        $now = date('Y-m-d H:i:s');
        $max = (int)Db::value('SELECT COALESCE(MAX(question_id), 0) FROM attempt_answers');
        $done = $doubts = 0;
        for ($from = 1; $from <= $max; $from += self::CHUNK) {
            $rows = Db::all(
                "SELECT aa.question_id, a.student_id, aa.answer_value, aa.result, aa.time_spent_sec,
                        CASE WHEN a.max_score > 0 THEN a.score / a.max_score END AS pct
                   FROM attempt_answers aa
                   JOIN quiz_attempts a ON a.id = aa.attempt_id
                  WHERE a.status <> 'in_progress' AND aa.question_id BETWEEN ? AND ?
                  ORDER BY aa.question_id, a.submitted_at, a.id",
                [$from, $from + self::CHUNK - 1]
            );
            if (!$rows) {
                continue;
            }
            $byQ = [];
            $seen = [];
            foreach ($rows as $r) {
                $qid = (int)$r['question_id'];
                if ($r['student_id'] !== null) {
                    $k = $qid . ':' . $r['student_id'];
                    if (isset($seen[$k])) {
                        continue;
                    }
                    $seen[$k] = true;
                }
                $byQ[$qid][] = $r;
            }
            $questions = self::questionRows(array_keys($byQ));
            foreach ($byQ as $qid => $list) {
                if (!isset($questions[$qid])) {
                    continue;
                }
                $s = self::compute($questions[$qid], $list);
                Db::run(
                    'REPLACE INTO question_stats (question_id, sitters, answered, correct, partial, wrong, avg_time_sec, picks,
                                                  top_pick, top_share, discrimination, key_doubt, level_hint, updated_at)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                    [$qid, $s['sitters'], $s['answered'], $s['correct'], $s['partial'], $s['wrong'], $s['avg_time_sec'],
                     json_encode($s['picks']), $s['top_pick'], $s['top_share'], $s['discrimination'], $s['key_doubt'] ? 1 : 0, $s['level_hint'], $now]
                );
                $done++;
                $doubts += $s['key_doubt'] ? 1 : 0;
            }
        }
        Db::run('DELETE FROM question_stats WHERE updated_at < ?', [$now]);
        set_setting('item_stats_at', $now);
        self::$doubts = null;
        return ['questions' => $done, 'doubts' => $doubts, 'seconds' => round(microtime(true) - $t, 2)];
    }

    /** When the bank's figures were last worked out, or null. */
    public static function refreshedAt(): ?string
    {
        $at = (string)get_setting('item_stats_at');
        return $at !== '' ? $at : null;
    }

    /** Whether a press may work them out again now (not within PRESS_GAP_MIN). */
    public static function mayRefresh(): bool
    {
        $at = self::refreshedAt();
        return $at === null || strtotime($at) <= time() - self::PRESS_GAP_MIN * 60;
    }

    /**
     * The figures of one test, from its own papers (every paper counts: each
     * is a sitting of that test), worked out now and not stored.
     *
     * @param int[] $attemptIds closed papers only are read
     * @return array<int,array> question id => compute()
     */
    public static function forAttempts(array $attemptIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $attemptIds))));
        if (!$ids) {
            return [];
        }
        $byQ = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            foreach (Db::all("SELECT aa.question_id, aa.answer_value, aa.result, aa.time_spent_sec,
                                     CASE WHEN a.max_score > 0 THEN a.score / a.max_score END AS pct
                                FROM attempt_answers aa
                                JOIN quiz_attempts a ON a.id = aa.attempt_id
                               WHERE a.status <> 'in_progress' AND aa.attempt_id IN ($in)", $chunk) as $r) {
                $byQ[(int)$r['question_id']][] = $r;
            }
        }
        $questions = self::questionRows(array_keys($byQ));
        $out = [];
        foreach ($byQ as $qid => $list) {
            if (isset($questions[$qid])) {
                $out[$qid] = self::compute($questions[$qid], $list);
            }
        }
        return $out;
    }

    /**
     * What a student's result says about each question of their paper
     * (release 2.3.0): of the students who sat it, the share who attempted it
     * and who got it right.
     *
     * A mock paper, a group test or a class test is compared with its own
     * papers (one per account, its first; a guest's each), so everyone met
     * the same paper the same way; a question too few of them sat, and every
     * other paper, takes the bank's nightly figures. Below MIN_TEST_SITTERS
     * of a test, or MIN_SITTERS of the bank, a question is left out. A level
     * the results suggest only from MIN_SITTERS. Counts only, never a name.
     *
     * @param array $attempt the paper (mode, pattern_id, group_test_id, teacher_test_id)
     * @param int[] $questionIds its questions that are marked by the key (not written answers)
     * @return array<int,array{sitters:int,attempted:int,right:int,partly:int,from:string,hint:?string}>
     */
    public static function forResult(array $attempt, array $questionIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $questionIds))));
        if (!$ids) {
            return [];
        }
        $out = [];
        $scope = match ((string)($attempt['mode'] ?? '')) {
            'mock'    => ['a.pattern_id', (int)($attempt['pattern_id'] ?? 0)],
            'group'   => ['a.group_test_id', (int)($attempt['group_test_id'] ?? 0)],
            'teacher' => ['a.teacher_test_id', (int)($attempt['teacher_test_id'] ?? 0)],
            default   => null,
        };
        if ($scope !== null && $scope[1] > 0) {
            [$col, $val] = $scope;
            $first = str_replace('a.', 'f.', $col);
            $in = implode(',', array_fill(0, count($ids), '?'));
            $rows = Db::all(
                "SELECT aa.question_id, COUNT(*) AS sitters,
                        SUM(COALESCE(aa.answer_value, '') <> '') AS answered,
                        SUM(aa.result = 'correct') AS correct, SUM(aa.result = 'partial') AS partial
                   FROM quiz_attempts a
                   JOIN attempt_answers aa ON aa.attempt_id = a.id
                  WHERE $col = ? AND a.mode = ? AND a.status <> 'in_progress'
                    AND aa.question_id IN ($in)
                    AND (a.student_id IS NULL
                         OR a.id = (SELECT MIN(f.id) FROM quiz_attempts f
                                     WHERE f.student_id = a.student_id AND $first = $col AND f.status <> 'in_progress'))
                  GROUP BY aa.question_id",
                array_merge([$val, (string)$attempt['mode']], $ids)
            );
            foreach ($rows as $r) {
                if ((int)$r['sitters'] >= self::MIN_TEST_SITTERS) {
                    $out[(int)$r['question_id']] = self::shares($r, 'test', null);
                }
            }
        }
        $rest = array_values(array_diff($ids, array_keys($out)));
        foreach (self::of($rest) as $qid => $s) {
            if ((int)$s['sitters'] >= self::MIN_SITTERS) {
                $out[$qid] = self::shares($s, 'bank', $s['level_hint'] ?? null);
            }
        }
        return $out;
    }

    /** Whole percentages of the sitters, and the level the results suggest. */
    private static function shares(array $r, string $from, ?string $hint): array
    {
        $n = max(1, (int)$r['sitters']);
        $pct = static fn($v): int => (int)round(100 * (int)$v / $n);
        if ($from === 'test') {
            $hint = null;
            if ((int)$r['sitters'] >= self::MIN_SITTERS) {
                $share = ((int)$r['correct'] + 0.5 * (int)$r['partial']) / $n;
                $hint = $share >= self::EASY_AT ? 'easy' : ($share <= self::HARD_AT ? 'hard' : 'medium');
            }
        }
        return [
            'sitters' => (int)$r['sitters'], 'attempted' => $pct($r['answered']),
            'right' => $pct($r['correct']), 'partly' => $pct($r['partial']),
            'from' => $from, 'hint' => in_array($hint, ['easy', 'medium', 'hard'], true) ? $hint : null,
        ];
    }

    /**
     * The stored figures of these questions.
     *
     * @param int[] $ids
     * @return array<int,array> question id => row, picks decoded
     */
    public static function of(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids || !self::ready()) {
            return [];
        }
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (Db::all('SELECT * FROM question_stats WHERE question_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')', $chunk) as $r) {
                $r['picks'] = json_decode((string)$r['picks'], true) ?: [];
                $out[(int)$r['question_id']] = $r;
            }
        }
        return $out;
    }

    /**
     * Questions whose key the strongest students doubt, with why, for
     * "Has problem" and the AI checker.
     *
     * @return array<int,string> question id => a sentence for a person
     */
    public static function doubts(): array
    {
        if (self::$doubts === null) {
            self::$doubts = [];
            if (self::ready()) {
                foreach (Db::all('SELECT qs.question_id, qs.top_pick, qs.top_share, qs.sitters, q.question_type
                                    FROM question_stats qs JOIN questions q ON q.id = qs.question_id
                                   WHERE qs.key_doubt = 1') as $r) {
                    self::$doubts[(int)$r['question_id']] = self::doubtWords($r);
                }
            }
        }
        return self::$doubts;
    }

    /** "Most of the strongest students (70%) picked (c), not the key." */
    public static function doubtWords(array $s): string
    {
        return 'Most of the strongest students (' . (int)round((float)$s['top_share'] * 100) . '%) answered '
            . self::answerWords((string)$s['top_pick'], (string)($s['question_type'] ?? '')) . ', not the key; '
            . (int)$s['sitters'] . ' sat it.';
    }

    /** An answer as students see it: (c), (a, c), or the number. */
    public static function answerWords(string $answer, string $type): string
    {
        if ($type === 'numerical') {
            return $answer;
        }
        $options = parse_options($answer);
        return $options ? '(' . implode(', ', array_map('option_letter', $options)) . ')' : $answer;
    }

    /** "62% right · 48 sat · 1 min 5 s" for a list. */
    public static function line(array $s): string
    {
        $n = (int)$s['sitters'];
        $right = $n > 0 ? (int)round(100 * ((int)$s['correct'] + 0.5 * (int)$s['partial']) / $n) : 0;
        $time = $s['avg_time_sec'] !== null ? ' · ' . self::duration((int)$s['avg_time_sec']) : '';
        return $right . '% right · ' . $n . ' sat' . $time;
    }

    public static function duration(int $sec): string
    {
        return $sec >= 60 ? intdiv($sec, 60) . ' min ' . ($sec % 60) . ' s' : $sec . ' s';
    }

    /**
     * The figures of one question from its sittings.
     *
     * @param array $q the question row (type and key, read now)
     * @param array<int,array{answer_value:?string,result:string,time_spent_sec:mixed,pct:mixed}> $rows
     */
    public static function compute(array $q, array $rows): array
    {
        $type = (string)$q['question_type'];
        $n = count($rows);
        $count = ['correct' => 0, 'partial' => 0, 'wrong' => 0];
        $picks = [];
        $times = [];
        foreach ($rows as $r) {
            $res = (string)$r['result'];
            if (isset($count[$res])) {
                $count[$res]++;
            }
            $answer = self::norm($r['answer_value'], $type);
            if ($answer === '') {
                continue;
            }
            if ((int)$r['time_spent_sec'] > 0) {
                $times[] = (int)$r['time_spent_sec'];
            }
            if ($type === 'numerical') {
                $picks[$answer] = ($picks[$answer] ?? 0) + 1;
            } elseif ($type !== 'subjective') {
                foreach (parse_options($answer) as $o) {
                    $picks[(string)$o] = ($picks[(string)$o] ?? 0) + 1;
                }
            }
        }
        if ($type === 'numerical') {
            arsort($picks);
            $picks = array_slice($picks, 0, self::MAX_NUMBER_PICKS, true);
        } else {
            ksort($picks);
        }
        $answered = count(array_filter($rows, static fn(array $r): bool => self::norm($r['answer_value'], $type) !== ''));

        $out = [
            'sitters' => $n, 'answered' => $answered, 'correct' => $count['correct'], 'partial' => $count['partial'], 'wrong' => $count['wrong'],
            'avg_time_sec' => $times ? (int)round(array_sum($times) / count($times)) : null,
            'picks' => $picks, 'top_pick' => null, 'top_share' => null, 'discrimination' => null,
            'key_doubt' => false, 'level_hint' => null,
        ];
        if ($n < self::MIN_SITTERS || $type === 'subjective') {
            return $out;
        }

        $credit = static fn(array $r): float => $r['result'] === 'correct' ? 1.0 : ($r['result'] === 'partial' ? 0.5 : 0.0);
        $share = (array_sum(array_map($credit, $rows))) / $n;
        $out['level_hint'] = $share >= self::EASY_AT ? 'easy' : ($share <= self::HARD_AT ? 'hard' : 'medium');

        $ranked = array_values(array_filter($rows, static fn(array $r): bool => $r['pct'] !== null));
        usort($ranked, static fn(array $a, array $b): int => (float)$b['pct'] <=> (float)$a['pct']);
        $k = (int)round(count($ranked) * self::GROUP_SHARE);
        if ($k < 1 || count($ranked) < self::MIN_SITTERS) {
            return $out;
        }
        $top = array_slice($ranked, 0, $k);
        $bottom = array_slice($ranked, -$k);
        $out['discrimination'] = round(array_sum(array_map($credit, $top)) / $k - array_sum(array_map($credit, $bottom)) / $k, 2);

        $topPicks = [];
        foreach ($top as $r) {
            $a = self::norm($r['answer_value'], $type);
            if ($a !== '') {
                $topPicks[$a] = ($topPicks[$a] ?? 0) + 1;
            }
        }
        if ($topPicks) {
            arsort($topPicks);
            $pick = (string)array_key_first($topPicks);
            $answeredTop = array_sum($topPicks);
            $out['top_pick'] = $pick;
            $out['top_share'] = round($topPicks[$pick] / $answeredTop, 2);
            // Against the key as it is now, so a key put right clears the doubt.
            $now = Scorer::mark($q, ['marks_correct' => 1, 'marks_wrong' => 0, 'marks_unattempted' => 0, 'partial_scheme' => 'none'], $pick);
            $out['key_doubt'] = $answeredTop >= self::MIN_TOP_ANSWERED && $out['top_share'] >= self::DOUBT_SHARE
                && $now['result'] !== Scorer::CORRECT;
        }
        return $out;
    }

    /** One answer in one spelling: "3,1" is "1,3"; "4.50" is "4.5". */
    private static function norm(?string $answer, string $type): string
    {
        $a = trim((string)$answer);
        if ($a === '') {
            return '';
        }
        if ($type === 'numerical') {
            return is_numeric($a) ? rtrim(rtrim(sprintf('%.6F', (float)$a), '0'), '.') : $a;
        }
        if ($type === 'subjective') {
            return 'text';
        }
        $o = parse_options($a);
        sort($o);
        return implode(',', $o);
    }

    /** @return array<int,array> id => the columns compute() and Scorer need */
    private static function questionRows(array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (Db::all('SELECT id, question_type, correct_options, numerical_answer, numerical_tolerance
                                FROM questions WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')', $chunk) as $r) {
                $out[(int)$r['id']] = $r;
            }
        }
        return $out;
    }
}
