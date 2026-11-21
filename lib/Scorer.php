<?php
/**
 * Marking.
 *
 * This runs on the server, from the stored answer key, and nowhere
 * else. The old quiz added up the score in JavaScript and posted the
 * total, which meant any student could send whatever number they liked.
 */

declare(strict_types=1);

final class Scorer
{
    public const CORRECT     = 'correct';
    public const PARTIAL     = 'partial';
    public const WRONG       = 'wrong';
    public const UNATTEMPTED = 'unattempted';
    /** A written answer not yet checked by a person (decision F27). */
    public const PENDING     = 'pending';

    /**
     * Mark one answer.
     *
     * @param array  $question row from `questions`
     * @param array  $section  row from `exam_sections`
     * @param string|null $answer  "3", "1,3" or "4.25" as the student sent it
     * @return array{marks:float,result:string}
     */
    public static function mark(array $question, array $section, ?string $answer): array
    {
        $answer = $answer === null ? '' : trim($answer);

        // A written answer (a class test only) has no key: it waits for its
        // teacher's marks (manual()). Photos alone count as an answer.
        if (($question['question_type'] ?? '') === 'subjective') {
            return $answer !== '' || !empty($question['has_files'])
                ? self::out(0.0, self::PENDING)
                : self::out((float)$section['marks_unattempted'], self::UNATTEMPTED);
        }

        if ($answer === '') {
            return self::out((float)$section['marks_unattempted'], self::UNATTEMPTED);
        }

        return $question['question_type'] === 'numerical'
            ? self::markNumerical($question, $section, $answer)
            : self::markOptions($question, $section, $answer);
    }

    // -----------------------------------------------------------------

    private static function markNumerical(array $q, array $section, string $answer): array
    {
        if (!is_numeric($answer)) {
            return self::out((float)$section['marks_wrong'], self::WRONG);
        }

        $given     = (float)$answer;
        $expected  = (float)$q['numerical_answer'];
        $tolerance = (float)($q['numerical_tolerance'] ?? 0);

        // JEE Advanced asks for two decimal places, so a bare equality
        // test would fail a correct 0.333... answer entered as 0.33.
        $hit = $tolerance > 0
            ? abs($given - $expected) <= $tolerance + 1e-9
            : abs($given - $expected) < 1e-9;

        return $hit
            ? self::out((float)$section['marks_correct'], self::CORRECT)
            : self::out((float)$section['marks_wrong'], self::WRONG);
    }

    private static function markOptions(array $q, array $section, string $answer): array
    {
        $correct = parse_options((string)$q['correct_options']);
        $chosen  = parse_options($answer);

        if ($correct === []) {
            // A question with no stored answer cannot be marked against.
            // Give the benefit of the doubt rather than penalising.
            return self::out(0.0, self::UNATTEMPTED);
        }
        if ($chosen === []) {
            return self::out((float)$section['marks_unattempted'], self::UNATTEMPTED);
        }

        $wrongPicked = array_diff($chosen, $correct);
        $allPicked   = count($chosen) === count($correct) && !$wrongPicked;

        if ($allPicked) {
            return self::out((float)$section['marks_correct'], self::CORRECT);
        }
        if ($wrongPicked) {
            return self::out((float)$section['marks_wrong'], self::WRONG);
        }

        // Every pick is right, but not all right options were picked.
        if (($section['partial_scheme'] ?? 'none') === 'jee_adv_partial') {
            $part = self::jeeAdvancedLadder(self::ladder($section), count($correct), count($chosen));
            if ($part > 0) {
                return self::out($part, self::PARTIAL);
            }
        }

        // Without a partial scheme an incomplete answer scores nothing,
        // rather than being penalised as wrong.
        return self::out(0.0, self::PARTIAL);
    }

    /**
     * The part marks a section uses when it has none of its own (a row
     * from before migration 019, the staff demo test). The admin sets each
     * section's in admin/pattern_edit.php (partial_marks_3/2/1).
     */
    public const PARTIAL_LADDER = ['three_of_four' => 3.0, 'two' => 2.0, 'one' => 1.0];

    /**
     * A section's part marks, also printed on the Exam Center screen's
     * section box (QuizScreen::sections()).
     *
     * @return array{three_of_four:float,two:float,one:float}
     */
    public static function ladder(array $section): array
    {
        return [
            'three_of_four' => (float)($section['partial_marks_3'] ?? self::PARTIAL_LADDER['three_of_four']),
            'two'           => (float)($section['partial_marks_2'] ?? self::PARTIAL_LADDER['two']),
            'one'           => (float)($section['partial_marks_1'] ?? self::PARTIAL_LADDER['one']),
        ];
    }

    /**
     * JEE Advanced 2026 Paper 2, Section 2, with the section's numbers.
     *
     *   full  all correct options chosen (handled above)
     *   +3    four are correct and three were chosen
     *   +2    three or more correct and exactly two chosen, both right
     *   +1    two or more correct and exactly one chosen, and it is right
     */
    private static function jeeAdvancedLadder(array $ladder, int $nCorrect, int $nChosen): float
    {
        if ($nCorrect === 4 && $nChosen === 3) return $ladder['three_of_four'];
        if ($nCorrect >= 3 && $nChosen === 2) return $ladder['two'];
        if ($nCorrect >= 2 && $nChosen === 1) return $ladder['one'];
        return 0.0;
    }

    /**
     * The marks a teacher gave a written answer, from 0 to the section's
     * full marks, as a result: full marks correct, some partial, none wrong.
     *
     * @throws InvalidArgumentException outside that range
     */
    public static function manual(array $section, float $marks): array
    {
        $full = (float)$section['marks_correct'];
        if ($marks < 0 || $marks > $full + 0.0001) {
            throw new InvalidArgumentException('Marks must be from 0 to ' . rtrim(rtrim(number_format($full, 2), '0'), '.') . '.');
        }
        $marks = round($marks, 2);
        return self::out($marks, $marks >= $full ? self::CORRECT : ($marks > 0 ? self::PARTIAL : self::WRONG));
    }

    private static function out(float $marks, string $result): array
    {
        return ['marks' => $marks, 'result' => $result];
    }

    /** Plain-language marking summary, shown to the student before they start. */
    public static function describe(array $section): string
    {
        if (($section['question_type'] ?? '') === 'subjective') {
            return 'Up to ' . rtrim(rtrim(number_format((float)$section['marks_correct'], 2), '0'), '.') . ' marks · checked by your teacher';
        }
        $bits = ['+' . rtrim(rtrim(number_format((float)$section['marks_correct'], 2), '0'), '.')
                 . ' correct'];

        $wrong = (float)$section['marks_wrong'];
        $bits[] = $wrong < 0
            ? rtrim(rtrim(number_format($wrong, 2), '0'), '.') . ' wrong'
            : 'no penalty';

        if (($section['partial_scheme'] ?? 'none') === 'jee_adv_partial') {
            $bits[] = 'partial credit';
        }
        return implode(' · ', $bits);
    }
}
