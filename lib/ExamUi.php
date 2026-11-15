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
    public static function choose(array $pattern, ?string $picked, ?int $studentId, string $course = ''): string
    {
        $allowed = self::allowed($pattern);
        // Exam Center may be switched off for this kind of student
        // (Access, feature exam_center, for this course's test); a pattern
        // allowing it alone then still opens, on Modern.
        if (!Access::allows('exam_center', $studentId ? ['id' => $studentId] : null, $course)) {
            return self::MODERN;
        }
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

    /**
     * Exam Center needs a computer screen. A student who opens it on a phone
     * may move the running paper to Modern, if the pattern allows Modern.
     * Answers, marks and the clock are untouched; the paper only changes
     * screen. Never the other way: Modern is the one that works everywhere.
     */
    public static function canSwitchToModern(array $attempt): bool
    {
        if ($attempt['status'] !== 'in_progress' || self::ofAttempt($attempt) !== self::EXAM_CENTER) {
            return false;
        }
        $pattern = $attempt['pattern_id'] ? Pattern::find((int)$attempt['pattern_id']) : null;
        return in_array(self::MODERN, self::allowed($pattern ?? []), true);
    }

    public static function switchToModern(array $attempt): bool
    {
        if (!self::canSwitchToModern($attempt)) {
            return false;
        }
        Db::run(
            "UPDATE quiz_attempts SET ui_mode = 'modern' WHERE id = ? AND status = 'in_progress'",
            [(int)$attempt['id']]
        );
        return true;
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
