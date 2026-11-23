<?php

/**
 * Closed papers marked again after a key is put right (Phase 14, 1.54.0,
 * decisions F56–F57).
 *
 * The only writer of attempt_rescores, and of attempt_answers.marked_key
 * after a paper closed (Attempt::submit() and DailySet write it at
 * marking). A paper remembers the key it was marked with, so its result
 * shows that key and not today's (asMarked()); staff choose which tests'
 * papers to mark again, every one ticked to begin with (F56). Three
 * decisions, each for the chosen papers only:
 *   key     the question's key as it is now (a person changed it first);
 *   either  a single-correct question where either of two answers is right;
 *   bonus   full marks to everyone who sat it, answered or not (F57).
 * "either" and "bonus" never touch the bank: later papers use its key.
 * Every changed answer keeps its old marks, result and key in
 * attempt_rescores, the paper is added up again (Attempt::recount()), and
 * one line goes to Staff activity. A written answer has no key and is
 * never marked here.
 */

declare(strict_types=1);

final class Rescore
{
    public const DECISIONS = [
        'key'    => 'Mark with the key as it is now',
        'either' => 'Either of two answers is right',
        'bonus'  => 'Bonus: full marks to everyone who sat it',
    ];
    public const REASON_MAX = 300;

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attempt_answers' AND COLUMN_NAME = 'marked_key'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    /** A question's key now, as marked_key keeps it; null for a written answer. */
    public static function keyOf(array $q): ?string
    {
        $type = (string)($q['question_type'] ?? '');
        if ($type === 'subjective') {
            return null;
        }
        if ($type === 'numerical') {
            return self::num($q['numerical_answer'] ?? null) . '|' . self::num($q['numerical_tolerance'] ?? 0);
        }
        $o = parse_options((string)($q['correct_options'] ?? ''));
        sort($o);
        return implode(',', $o);
    }

    /**
     * A served question with its key as the paper was marked, for every page
     * that shows a closed paper: 'key_note' says what differs from today.
     */
    public static function asMarked(array $q, ?string $marked): array
    {
        $q['key_note'] = null;
        if ($marked === null || $marked === '' || ($q['question_type'] ?? '') === 'subjective') {
            return $q;
        }
        $now = self::keyOf($q);
        if ($marked === 'bonus') {
            $q['key_note'] = 'Bonus: full marks to everyone who sat this paper.';
            return $q;
        }
        if (str_starts_with($marked, 'either:')) {
            $q['correct_options'] = substr($marked, 7);
            $q['key_note'] = 'Either answer was accepted for this paper.';
            return $q;
        }
        if (($q['question_type'] ?? '') === 'numerical') {
            [$a, $t] = array_pad(explode('|', $marked, 2), 2, '0');
            $q['numerical_answer'] = $a;
            $q['numerical_tolerance'] = $t;
        } else {
            $q['correct_options'] = $marked;
        }
        if ($now !== null && $now !== $marked) {
            $q['key_note'] = 'This paper was marked with this key; the question\'s key has since been changed.';
        }
        return $q;
    }

    /** The key in words: (b), (a, c), 4.5 ± 0.01, bonus, either (a) or (c). */
    public static function words(?string $key, string $type): string
    {
        if ($key === null || $key === '') {
            return 'none';
        }
        if ($key === 'bonus') {
            return 'bonus';
        }
        if (str_starts_with($key, 'either:')) {
            return 'either ' . implode(' or ', array_map(static fn(int $o): string => '(' . option_letter($o) . ')', parse_options(substr($key, 7))));
        }
        if ($type === 'numerical') {
            [$a, $t] = array_pad(explode('|', $key, 2), 2, '0');
            return $a . ((float)$t > 0 ? ' ± ' . $t : '');
        }
        $o = parse_options($key);
        return $o ? '(' . implode(', ', array_map('option_letter', $o)) . ')' : 'none';
    }

    /**
     * The closed papers that carry a question, by test: a mock paper, a class
     * test, a group test, practice, daily sets. 'other' counts the papers not
     * marked with today's key (or marked before keys were kept). An admin kept
     * to branches sees only their branches' students' papers.
     *
     * @return array<string,array{label:string,ids:int[],other:int}>
     */
    public static function groups(int $qid, bool $branchScope = true): array
    {
        $q = Question::find($qid);
        if (!$q) {
            return [];
        }
        $now = self::keyOf($q);
        $rows = Db::all(
            "SELECT a.id, a.mode, a.pattern_id, a.teacher_test_id, a.group_test_id, aa.marked_key,
                    p.name AS pattern_name, tt.title AS test_title, gt.title AS group_title
               FROM attempt_questions aq
               JOIN quiz_attempts a ON a.id = aq.attempt_id
               LEFT JOIN attempt_answers aa ON aa.attempt_id = a.id AND aa.question_id = aq.question_id
               LEFT JOIN exam_patterns p ON p.id = a.pattern_id
               LEFT JOIN teacher_tests tt ON tt.id = a.teacher_test_id
               LEFT JOIN group_tests gt ON gt.id = a.group_test_id
              WHERE aq.question_id = ? AND a.status <> 'in_progress'" . ($branchScope ? Branch::andStudentIn('a.student_id') : '') . '
              ORDER BY a.id',
            [$qid]
        );
        $out = [];
        foreach ($rows as $r) {
            [$key, $label] = match ($r['mode']) {
                'mock'    => ['pattern:' . (int)$r['pattern_id'], 'Mock paper: ' . ($r['pattern_name'] ?? '#' . $r['pattern_id'])],
                'teacher' => ['test:' . (int)$r['teacher_test_id'], 'Class test: ' . ($r['test_title'] ?? '#' . $r['teacher_test_id'])],
                'group'   => ['group:' . (int)$r['group_test_id'], 'Group test: ' . ($r['group_title'] ?? '#' . $r['group_test_id'])],
                'daily'   => ['daily', 'Daily revision sets'],
                default   => ['practice', 'Practice papers'],
            };
            $out[$key] ??= ['label' => $label, 'ids' => [], 'other' => 0];
            $out[$key]['ids'][] = (int)$r['id'];
            if ($r['marked_key'] === null || $r['marked_key'] !== $now) {
                $out[$key]['other']++;
            }
        }
        return $out;
    }

    /**
     * What marking these papers again would do, without writing anything.
     *
     * @param int[] $attemptIds already checked to be the question's closed papers
     * @param int[] $either for 'either': the options accepted
     * @return array{rows:array<int,array>,changed:int,up:int,down:int,same:int,net:float}
     */
    public static function plan(int $qid, array $attemptIds, string $decision, array $either = [], ?string $newKey = null): array
    {
        $q = self::checkDecision($qid, $decision, $either, $newKey);
        $out = ['rows' => [], 'changed' => 0, 'up' => 0, 'down' => 0, 'same' => 0, 'net' => 0.0];
        $ids = array_values(array_unique(array_map('intval', $attemptIds)));
        foreach (array_chunk($ids, 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $rows = Db::all(
                "SELECT aq.attempt_id, aa.answer_value, COALESCE(aa.marks_awarded, 0) AS marks_awarded, COALESCE(aa.result, 'unattempted') AS result, aa.marked_key,
                        s.marks_correct, s.marks_wrong, s.marks_unattempted, s.partial_scheme, s.partial_marks_3, s.partial_marks_2, s.partial_marks_1
                   FROM attempt_questions aq
                   LEFT JOIN attempt_answers aa ON aa.attempt_id = aq.attempt_id AND aa.question_id = aq.question_id
                   LEFT JOIN exam_sections s ON s.id = aq.section_id
                  WHERE aq.question_id = ? AND aq.attempt_id IN ($in)",
                array_merge([$qid], $chunk)
            );
            foreach ($rows as $r) {
                [$marks, $result, $key] = self::markUnder($q, $r, $r['answer_value'], $decision, $either);
                $old = (float)$r['marks_awarded'];
                $moved = abs($marks - $old) > 0.0001 || $result !== $r['result'];
                $out['rows'][(int)$r['attempt_id']] = ['old' => $old, 'new' => $marks, 'old_result' => (string)$r['result'], 'new_result' => $result,
                    'old_key' => $r['marked_key'], 'new_key' => $key, 'answer' => $r['answer_value'], 'moved' => $moved];
                if ($moved) {
                    $out['changed']++;
                    $out['net'] += $marks - $old;
                    $marks > $old ? $out['up']++ : ($marks < $old ? $out['down']++ : null);
                } else {
                    $out['same']++;
                }
            }
        }
        return $out;
    }

    /**
     * Mark the papers again and keep what each answer had before.
     *
     * @return array{papers:int,changed:int,up:int,down:int}
     * @throws RuntimeException with a message safe to show
     */
    public static function run(int $qid, array $attemptIds, string $decision, array $either, string $reason, ?array $staff = null, ?string $newKey = null): array
    {
        $reason = trim(preg_replace('/\s+/u', ' ', $reason) ?? '');
        if ($reason === '') {
            throw new RuntimeException('Say why the papers are marked again: students see it beside their marks.');
        }
        if (mb_strlen($reason) > self::REASON_MAX) {
            throw new RuntimeException('Keep the reason under ' . self::REASON_MAX . ' characters.');
        }
        if (!$attemptIds) {
            throw new RuntimeException('Tick the papers to mark again.');
        }
        $plan = self::plan($qid, $attemptIds, $decision, $either, $newKey);
        $staff ??= Auth::user();
        // A new key goes into the question first, so the bank and the papers agree.
        if ($decision === 'key' && $newKey !== null) {
            Question::setKey($qid, $newKey, 'key corrected');
        }
        Db::begin();
        try {
            foreach ($plan['rows'] as $aid => $r) {
                Db::run('INSERT INTO attempt_answers (attempt_id, question_id, answer_value, marks_awarded, result, marked_key) VALUES (?,?,?,?,?,?)
                         ON DUPLICATE KEY UPDATE marks_awarded = VALUES(marks_awarded), result = VALUES(result), marked_key = VALUES(marked_key)',
                    [$aid, $qid, $r['answer'], $r['new'], $r['new_result'], $r['new_key']]);
                if ($r['moved']) {
                    Db::insert('attempt_rescores', ['attempt_id' => $aid, 'question_id' => $qid, 'old_marks' => $r['old'], 'new_marks' => $r['new'],
                        'old_result' => $r['old_result'], 'new_result' => $r['new_result'], 'old_key' => $r['old_key'], 'new_key' => $r['new_key'],
                        'decision' => $decision, 'reason' => $reason, 'staff_id' => isset($staff['id']) ? (int)$staff['id'] : null]);
                    Attempt::recount($aid);
                }
            }
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
        StaffAudit::log('tests.rescore', 'Question #' . $qid, ['decision' => $decision, 'papers' => count($plan['rows']),
            'changed' => $plan['changed'], 'reason' => $reason], $staff);
        return ['papers' => count($plan['rows']), 'changed' => $plan['changed'], 'up' => $plan['up'], 'down' => $plan['down']];
    }

    /**
     * Changes made to one paper after it closed, newest last.
     *
     * @return array<int,list<array>> question id => changes
     */
    public static function forAttempt(int $attemptId): array
    {
        if (!self::ready()) {
            return [];
        }
        $out = [];
        foreach (Db::all('SELECT * FROM attempt_rescores WHERE attempt_id = ? ORDER BY created_at, id', [$attemptId]) as $r) {
            $out[(int)$r['question_id']][] = $r;
        }
        return $out;
    }

    /** "+4 to 0 (key corrected)", one change in words for a student. */
    public static function changeWords(array $r, string $type): string
    {
        $n = static fn($v): string => rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.');
        $why = match ($r['decision']) {
            'bonus'  => 'everyone was given full marks',
            'either' => 'either answer was accepted',
            default  => 'the key was corrected to ' . self::words($r['new_key'], $type),
        };
        return 'Marked again on ' . fmt_datetime((string)$r['created_at']) . ': ' . $n($r['old_marks']) . ' became ' . $n($r['new_marks'])
            . ', because ' . $why . '. ' . $r['reason'];
    }

    /**
     * One answer under a decision.
     *
     * @return array{0:float,1:string,2:?string} marks, result, key kept
     */
    private static function markUnder(array $q, array $section, ?string $answer, string $decision, array $either): array
    {
        if ($decision === 'bonus') {
            return [(float)$section['marks_correct'], Scorer::CORRECT, 'bonus'];
        }
        if ($decision === 'either') {
            $chosen = parse_options($answer);
            $key = 'either:' . implode(',', $either);
            if (!$chosen) {
                return [(float)$section['marks_unattempted'], Scorer::UNATTEMPTED, $key];
            }
            return count($chosen) === 1 && in_array($chosen[0], $either, true)
                ? [(float)$section['marks_correct'], Scorer::CORRECT, $key]
                : [(float)$section['marks_wrong'], Scorer::WRONG, $key];
        }
        $m = Scorer::mark($q, $section, $answer);
        return [(float)$m['marks'], (string)$m['result'], self::keyOf($q)];
    }

    /** The question, after checking the decision fits it. */
    private static function checkDecision(int $qid, string $decision, array &$either, ?string $newKey = null): array
    {
        $q = Question::find($qid);
        if (!$q) {
            throw new RuntimeException('That question no longer exists.');
        }
        // A key not yet saved: marked with in memory only; run() saves it first.
        if ($decision === 'key' && $newKey !== null) {
            if ($q['question_type'] === 'numerical') {
                if (!is_numeric(trim($newKey))) {
                    throw new RuntimeException('The answer must be a number.');
                }
                $q['numerical_answer'] = (float)trim($newKey);
            } else {
                $o = parse_options($newKey);
                sort($o);
                if (!$o || ($q['question_type'] === 'single' && count($o) !== 1)) {
                    throw new RuntimeException($q['question_type'] === 'single' ? 'A single-correct question has exactly one right option. For two, choose "Either of two answers is right".' : 'Tick at least one right option.');
                }
                $q['correct_options'] = implode(',', $o);
            }
        }
        if (!isset(self::DECISIONS[$decision])) {
            throw new RuntimeException('Choose how to mark the papers again.');
        }
        if ($q['question_type'] === 'subjective') {
            throw new RuntimeException('A written answer has no key; its marks are given by a person.');
        }
        if ($decision === 'either') {
            $either = array_values(array_unique(array_map('intval', $either)));
            sort($either);
            if ($q['question_type'] !== 'single') {
                throw new RuntimeException('"Either is right" is for a single-correct question.');
            }
            if (count($either) < 2) {
                throw new RuntimeException('Tick the two (or more) answers that are right.');
            }
            foreach ($either as $o) {
                $has = trim((string)($q["option$o"] ?? '')) !== '' || !empty($q["option{$o}_image"]) || (!empty($q['options_in_figure']) && $o <= 4);
                if (!$has) {
                    throw new RuntimeException('Option ' . option_letter($o) . ' is not in the question.');
                }
            }
        }
        if ($decision === 'key' && (self::keyOf($q) === '' || ($q['question_type'] === 'numerical' && $q['numerical_answer'] === null))) {
            throw new RuntimeException('The question has no key to mark with.');
        }
        return $q;
    }

    private static function num($v): string
    {
        return rtrim(rtrim(number_format((float)$v, 6, '.', ''), '0'), '.') ?: '0';
    }
}
