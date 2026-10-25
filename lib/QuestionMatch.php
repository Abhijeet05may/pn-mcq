<?php

/**
 * Telling whether two questions are really the same question.
 *
 * question_fingerprint() (Helpers.php) catches the same text typed
 * twice. It misses the commonest near-copy: the same setup with new
 * numbers. The skeleton replaces every number, and the unit after it,
 * with #, so "a 5 kg block on a 30° incline" and "a 2 kg block on a 45°
 * incline" become one skeleton. Similarity then catches rewording.
 */

declare(strict_types=1);

final class QuestionMatch
{
    // A unit is dropped only straight after a number, so the article "a"
    // or the letter "s" elsewhere in a sentence are kept.
    private const UNITS = 'm|cm|mm|km|nm|um|μm|s|sec|secs|second|seconds|ms|min|mins|minute|minutes|h|hr|hrs|hour|hours'
        . '|kg|g|gm|mg|n|kn|mn|j|kj|mj|ev|kev|mev|w|kw|mw|v|kv|mv|a|ma|ka|ohm|ohms|ω|hz|khz|mhz|k|kelvin|c|μc|uc|mc|nc'
        . '|pa|kpa|atm|bar|mol|t|wb|f|μf|uf|pf|nf|rad|deg|degree|degrees|°|l|ml|cal|kcal|db|lux|cd'
        . '|metre|metres|meter|meters|newton|newtons|joule|joules|watt|watts|volt|volts|ampere|amperes|amp|amps'
        . '|per|squared|cubed';

    /** The normalised skeleton text. */
    public static function skeletonText(string $text): string
    {
        if (RichText::isRich($text)) {
            $text = RichText::plain($text);
        }
        $s = mb_strtolower(normalize_latex($text), 'UTF-8');
        // \frac{1}{2}, \times, \text{m}: the command names go, their
        // arguments stay and are then numbers or words like any other.
        $s = preg_replace('/\\\\[a-z]+/u', ' ', $s);
        $s = str_replace(['$', '{', '}', '^', '_', '\\', '~'], ' ', $s);
        // Numbers, decimals and scientific notation (3e8, 1.5e-3).
        $s = preg_replace('/[-+]?\d+(?:[.,]\d+)?(?:e[-+]?\d+)?/u', ' # ', $s);
        $s = preg_replace('/[^\p{L}\p{N}#°ωμ ]+/u', ' ', $s);
        $s = preg_replace('/\s+/u', ' ', ' ' . $s . ' ');
        // "# m s" (from m/s), "# # #" (from 3 × 10^8): one #, units gone.
        do {
            $before = $s;
            $s = preg_replace('/ # (?:(?:' . self::UNITS . ') )+/u', ' # ', $s);
            $s = preg_replace('/ # (?:# )+/u', ' # ', $s);
        } while ($s !== $before);
        return trim($s);
    }

    public static function skeletonFingerprint(string $text): string
    {
        return sha1(self::skeletonText($text));
    }

    /** Word 3-grams of a skeleton, as a set (gram => true). Short texts use words. */
    public static function grams(string $skeleton): array
    {
        $w = $skeleton === '' ? [] : explode(' ', $skeleton);
        $out = [];
        if (count($w) < 3) {
            foreach ($w as $x) {
                $out[$x] = true;
            }
            return $out;
        }
        for ($i = 0, $n = count($w) - 2; $i < $n; $i++) {
            $out[$w[$i] . ' ' . $w[$i + 1] . ' ' . $w[$i + 2]] = true;
        }
        return $out;
    }

    /** Jaccard similarity of two gram sets, 0 to 100. */
    public static function similarity(array $a, array $b): float
    {
        if (!$a || !$b) {
            return 0.0;
        }
        $inter = count(array_intersect_key($a, $b));
        $union = count($a) + count($b) - $inter;
        return $union > 0 ? round(100 * $inter / $union, 2) : 0.0;
    }

    /**
     * The numbers in a text, in order, as written ("5", "0.25"). Used to
     * prove that a "cosmetic" fix left every number alone.
     */
    public static function numbers(string $text): array
    {
        // A picture's file name carries digits that are not the question's.
        $s = preg_replace('/\\\\[a-zA-Z]+/', ' ', normalize_latex(RichText::plain($text)));
        preg_match_all('/\d+(?:\.\d+)?/', $s, $m);
        return array_map(static function (string $n): string {
            return str_contains($n, '.') ? rtrim(rtrim($n, '0'), '.') : (ltrim($n, '0') ?: '0');
        }, $m[0]);
    }

    /** The words of a text without numbers, LaTeX or punctuation, as a set. */
    public static function words(string $text): array
    {
        $s = mb_strtolower(preg_replace('/\\\\[a-zA-Z]+/', ' ', normalize_latex(RichText::plain($text))), 'UTF-8');
        preg_match_all('/\p{L}{2,}/u', $s, $m);
        return array_fill_keys($m[0], true);
    }
}
