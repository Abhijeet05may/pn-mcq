<?php

/**
 * Which test screen a paper is sat on: Modern (phone first, every choice
 * saved at once) or Exam Center (the computer-based exam's own layout
 * and saving rules).
 *
 * Decided here and nowhere else. The pattern says which screens are
 * allowed; within that the student's pick wins, then their saved
 * preference, the pattern's default and the global default. The choice is
 * written on the attempt when it starts and never changes after, so a
 * resume opens the same screen. Marking never reads any of it.
 */

declare(strict_types=1);

final class ExamUi
{
    public const MODERN = 'modern';
    public const EXAM_CENTER = 'exam_center';
    public const MODES = [self::MODERN, self::EXAM_CENTER];

    public static function label(string $mode): string
    {
        return $mode === self::EXAM_CENTER ? 'Exam Center' : 'Modern';
    }

    /** @return string[] the screens this pattern lets a student use */
    public static function allowed(array $pattern): array
    {
        $a = $pattern['ui_allowed'] ?? 'both';
        return in_array($a, self::MODES, true) ? [$a] : self::MODES;
    }

    public static function globalDefault(): string
    {
        $d = get_setting('exam_ui_default');
        return in_array($d, self::MODES, true) ? $d : self::MODERN;
    }

    /** The student's saved choice, for a signed-in student. */
    public static function preferred(?int $studentId): ?string
    {
        if ($studentId === null) {
            return null;
        }
        $p = Db::value('SELECT preferred_ui FROM students WHERE id = ?', [$studentId]);
        return in_array($p, self::MODES, true) ? $p : null;
    }

    /**
     * The screen a paper on this pattern opens in.
     *
     * @param string|null $picked what the student chose on the instructions page
     */
    public static function choose(array $pattern, ?string $picked, ?int $studentId): string
    {
        $allowed = self::allowed($pattern);
        foreach ([$picked, self::preferred($studentId), $pattern['ui_default'] ?? null, self::globalDefault()] as $mode) {
            if (in_array($mode, $allowed, true)) {
                return $mode;
            }
        }
        return $allowed[0];
    }

    public static function setPreferred(int $studentId, string $mode): void
    {
        if (in_array($mode, self::MODES, true)) {
            Db::update('students', ['preferred_ui' => $mode], 'id = ?', [$studentId]);
        }
    }

    /** The screen an attempt was started in. */
    public static function ofAttempt(array $attempt): string
    {
        return ($attempt['ui_mode'] ?? '') === self::EXAM_CENTER ? self::EXAM_CENTER : self::MODERN;
    }

    /** As in the real exam: only Save & Next and Mark for Review & Next save. */
    public static function strictSave(): bool
    {
        return get_setting('exam_ui_strict_save') !== '0';
    }

    public static function keypadOnly(): bool
    {
        return get_setting('exam_ui_keypad_only') === '1';
    }

    public static function showConfidence(): bool
    {
        return get_setting('exam_ui_show_confidence') === '1';
    }
}
