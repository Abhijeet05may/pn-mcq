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

    /**
     * What question_fingerprint() throws away and a duplicate check must not:
     * signs, operators, decimal points and the names of LaTeX commands.
     * "A + B" and "A - B" share a fingerprint and are two questions. The
     * fingerprint itself cannot change, because publishing finds live rows by
     * it, so this is compared only among questions whose fingerprints agree.
     *
     * Deliberately forgiving, and tuned on the bank's own repeats: the same
     * question typed again gains a dash at its end, loses a bracket, an "=",
     * a raised figure or a hyphen. None of those make it a new question.
     * Missing a real repeat costs more than flagging one more pair.
     */
    public static function signature(string $text): string
    {
        if (RichText::isRich($text)) {
            $text = RichText::plain($text);
        }
        $s = preg_replace('/[\x{2010}-\x{2015}]/u', '-', normalize_latex($text)) ?? $text;
        // Line breaks, spacing commands and delimiters are layout.
        $s = preg_replace('/\\\\\\\\|\\\\[,;:! ()\[\]]/', ' ', $s);
        $s = preg_replace_callback('/\\\\[dtc]?frac\s*\{((?:[^{}]|\{[^{}]*\})*)\}\s*\{((?:[^{}]|\{[^{}]*\})*)\}/', static function (array $m): string {
            $part = static fn(string $p): string => preg_match('/.[+\-]/', trim($p)) ? '(' . trim($p) . ')' : trim($p);
            return $part($m[1]) . '/' . $part($m[2]);
        }, $s);
        $s = preg_replace('/\\\\(?:left|right|[bB]igg?[lr]?|q?quad|text(?:rm|bf|it|style)?|math(?:rm|bf|it|sf)|boldsymbol|operatorname|rm|bf|mbox|displaystyle|limits|vec|overrightarrow|hat)(?![A-Za-z])/', ' ', $s);
        // What is left of the formatting: braces, dollars, raised and lowered marks, "=".
        $s = preg_replace('/[${}^_=~`\\\\]+/', '', $s);
        $s = mb_strtolower($s, 'UTF-8');
        // "1,000" is 1000; "(2, 3)" is a pair.
        $s = preg_replace('/(?<![\d,])(\d{1,3}),(\d{3})(?![\d,])/', '$1$2', $s);
        $s = preg_replace('/(?<=\d)\.(?=\d)|(?<![\p{L}\p{N}.])\.(?=\d)/u', "\x01", $s);
        $s = preg_replace('/(?<=\d),\s*(?=[-+]?\d)/', "\x02", $s);
        $s = preg_replace('/(?<=\d):(?=\d)/', "\x03", $s);
        // A dash that is punctuation: the end of the question, after a colon,
        // before "(a)", and the hyphen of a word ("self-inductance", "X-ray").
        $s = preg_replace('/[-+\/|*\s.:?;,]+$/u', '', $s);
        $s = preg_replace('/(?<=[:?;])\s*-(?=\s)|\.\s*-(?=\s)|-{2,}/u', ' ', $s);
        $s = preg_replace('/(?<=\p{L}\p{L})\s*-\s*(?=\p{L}\p{L})/u', ' ', $s);
        $s = preg_replace('/(?<=\p{L}{3})-(?=\p{L})|(?<=\p{L})-(?=\p{L}{3})|(?<=\d)-(?=\p{L}{4})/u', ' ', $s);
        // Brackets count only round a sum: sin(x) + 1 is not sin(x + 1).
        $s = preg_replace('/[\[(]([^\[\]()]*[^\s\[\]()][ \t]*[+\-][^\[\]()]*)[\])]/u', "\x04\$1\x05", $s) ?? $s;
        return preg_replace('/[^\p{L}\p{N}\p{M}\p{S}+\-*\/%\x01-\x05]+/u', '', $s) ?? $s;
    }

    /** One question typed twice, as against two that differ by a sign, a decimal or a symbol. */
    public static function sameQuestion(string $a, string $b): bool
    {
        return self::signature($a) === self::signature($b);
    }

    /**
     * Fewer 3-grams than this and a text is too short to call like another:
     * "Define work." would match every question that starts the same way.
     */
    public const MIN_GRAMS = 4;

    /**
     * Gram sets laid out for nearest(): which texts hold each gram, so only
     * texts that share one are counted. A whole chapter (2,000 questions)
     * is compared in a fraction of a second this way.
     *
     * @param array<int|string,array> $pool key => grams()
     * @return array{grams:array,post:array}
     */
    public static function index(array $pool): array
    {
        $post = [];
        foreach ($pool as $key => $grams) {
            foreach ($grams as $gram => $_) {
                $post[$gram][] = $key;
            }
        }
        return ['grams' => $pool, 'post' => $post];
    }

    /**
     * The texts of an index at least $min per cent like this one, most alike
     * first. The shared count is the intersection itself, as both are sets.
     *
     * @return array<int|string,float> key => similarity
     */
    public static function nearest(array $index, array $grams, float $min, int $limit = 5): array
    {
        $n = count($grams);
        if ($n < self::MIN_GRAMS) {
            return [];
        }
        $shared = [];
        foreach ($grams as $gram => $_) {
            foreach ($index['post'][$gram] ?? [] as $key) {
                $shared[$key] = ($shared[$key] ?? 0) + 1;
            }
        }
        $out = [];
        foreach ($shared as $key => $inter) {
            $m = count($index['grams'][$key]);
            if ($m < self::MIN_GRAMS) {
                continue;
            }
            $s = round(100 * $inter / ($n + $m - $inter), 2);
            if ($s >= $min) {
                $out[$key] = $s;
            }
        }
        arsort($out);
        return array_slice($out, 0, $limit, true);
    }
}
