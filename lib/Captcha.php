<?php

/**
 * A picture CAPTCHA of our own, for the student entry forms (owner's
 * request: on every form, always). No outside service, which would load
 * a script from another site (AGENTS.md: no CDN), and no GD or Imagick,
 * which the host lacks: the letters are drawn as SVG strokes from the
 * small stroke font below, each tilted, stretched and wobbled, among
 * noise curves. The picture is printed inline, in currentColor, so it
 * reads by day and by night.
 *
 * The answer lives in the session, one per form, used once and gone
 * after ten minutes. A hidden "website" field (a honeypot) catches the
 * bots that fill every box. Markup is in includes/captcha_field.php.
 */

declare(strict_types=1);

final class Captcha
{
    public const FORMS  = ['guest', 'signup', 'login', 'login_code', 'forgot', 'result', 'contact', 'parent', 'tutor', 'admission'];
    private const CHARS = 'ABCDEFGHJKMNPQRSTUVWXYZ2345679';   // no 0/O, 1/I/L, 8/B
    private const LEN   = 5;
    private const TTL   = 600;

    /** A stroke font on a 10 × 14 grid: each glyph is a list of polylines. */
    private const GLYPHS = [
        'A' => [[[0, 14], [5, 0], [10, 14]], [[2, 9], [8, 9]]],
        'B' => [[[0, 0], [0, 14], [7, 14], [10, 11], [10, 9], [7, 7], [0, 7]], [[0, 0], [6, 0], [9, 2], [9, 5], [6, 7]]],
        'C' => [[[10, 2], [8, 0], [2, 0], [0, 2], [0, 12], [2, 14], [8, 14], [10, 12]]],
        'D' => [[[0, 0], [0, 14], [6, 14], [10, 10], [10, 4], [6, 0], [0, 0]]],
        'E' => [[[10, 0], [0, 0], [0, 14], [10, 14]], [[0, 7], [7, 7]]],
        'F' => [[[10, 0], [0, 0], [0, 14]], [[0, 7], [7, 7]]],
        'G' => [[[10, 2], [8, 0], [2, 0], [0, 2], [0, 12], [2, 14], [8, 14], [10, 12], [10, 8], [5, 8]]],
        'H' => [[[0, 0], [0, 14]], [[10, 0], [10, 14]], [[0, 7], [10, 7]]],
        'J' => [[[10, 0], [10, 11], [7, 14], [3, 14], [0, 11]]],
        'K' => [[[0, 0], [0, 14]], [[10, 0], [0, 8]], [[3, 6], [10, 14]]],
        'M' => [[[0, 14], [0, 0], [5, 8], [10, 0], [10, 14]]],
        'N' => [[[0, 14], [0, 0], [10, 14], [10, 0]]],
        'P' => [[[0, 14], [0, 0], [7, 0], [10, 3], [10, 5], [7, 8], [0, 8]]],
        'Q' => [[[2, 0], [8, 0], [10, 2], [10, 12], [8, 14], [2, 14], [0, 12], [0, 2], [2, 0]], [[6, 10], [10, 15]]],
        'R' => [[[0, 14], [0, 0], [7, 0], [10, 3], [10, 5], [7, 8], [0, 8]], [[4, 8], [10, 14]]],
        'S' => [[[10, 2], [8, 0], [2, 0], [0, 2], [0, 5], [2, 7], [8, 7], [10, 9], [10, 12], [8, 14], [2, 14], [0, 12]]],
        'T' => [[[0, 0], [10, 0]], [[5, 0], [5, 14]]],
        'U' => [[[0, 0], [0, 12], [2, 14], [8, 14], [10, 12], [10, 0]]],
        'V' => [[[0, 0], [5, 14], [10, 0]]],
        'W' => [[[0, 0], [2, 14], [5, 6], [8, 14], [10, 0]]],
        'X' => [[[0, 0], [10, 14]], [[10, 0], [0, 14]]],
        'Y' => [[[0, 0], [5, 7], [10, 0]], [[5, 7], [5, 14]]],
        'Z' => [[[0, 0], [10, 0], [0, 14], [10, 14]]],
        '2' => [[[0, 3], [2, 0], [8, 0], [10, 3], [10, 5], [0, 14], [10, 14]]],
        '3' => [[[0, 1], [2, 0], [8, 0], [10, 2], [10, 5], [7, 7], [3, 7]], [[7, 7], [10, 9], [10, 12], [8, 14], [2, 14], [0, 13]]],
        '4' => [[[8, 14], [8, 0], [0, 10], [10, 10]]],
        '5' => [[[10, 0], [1, 0], [0, 6], [7, 6], [10, 8], [10, 12], [8, 14], [2, 14], [0, 12]]],
        '6' => [[[9, 1], [7, 0], [3, 0], [0, 4], [0, 12], [2, 14], [8, 14], [10, 12], [10, 9], [8, 7], [2, 7], [0, 9]]],
        '7' => [[[0, 0], [10, 0], [3, 14]]],
        '9' => [[[10, 5], [8, 7], [2, 7], [0, 5], [0, 2], [2, 0], [8, 0], [10, 2], [10, 10], [7, 14], [3, 14], [1, 13]]],
    ];

    /** A new answer for this form, replacing any before it. */
    public static function fresh(string $form): string
    {
        self::guard($form);
        $code = '';
        for ($i = 0; $i < self::LEN; $i++) {
            $code .= self::CHARS[random_int(0, strlen(self::CHARS) - 1)];
        }
        $_SESSION['captcha'][$form] = ['code' => $code, 'at' => time()];
        return $code;
    }

    /**
     * Was the right answer typed? The answer is spent either way, so a
     * wrong guess cannot be followed by another at the same picture.
     */
    public static function check(string $form, string $typed, string $honeypot = ''): bool
    {
        self::guard($form);
        $want = $_SESSION['captcha'][$form] ?? null;
        unset($_SESSION['captcha'][$form]);
        if ($honeypot !== '' || !is_array($want) || time() - (int)$want['at'] > self::TTL) {
            return false;
        }
        $typed = strtoupper((string)preg_replace('/\s+/', '', $typed));
        return $typed !== '' && hash_equals((string)$want['code'], $typed);
    }

    public const WRONG = 'The letters did not match the picture. Type the letters in the new picture.';

    /** The picture of this form's answer as inline SVG, making an answer if there is none. */
    public static function svg(string $form): string
    {
        self::guard($form);
        $code = (string)($_SESSION['captcha'][$form]['code'] ?? '');
        if ($code === '' || time() - (int)($_SESSION['captcha'][$form]['at'] ?? 0) > self::TTL) {
            $code = self::fresh($form);
        }
        $w = 200;
        $h = 64;
        $out = '';
        // Noise first, so the letters sit on top of some of it.
        for ($i = 0; $i < 3; $i++) {
            $out .= sprintf('<path d="M%d %d Q%d %d %d %d" stroke-width="%.1f" opacity=".55"/>',
                random_int(0, 30), random_int(8, $h - 8), random_int(60, 140), random_int(-10, $h + 10),
                random_int(170, $w), random_int(8, $h - 8), random_int(12, 20) / 10);
        }
        $cell = ($w - 24) / self::LEN;
        foreach (str_split($code) as $i => $ch) {
            $s = random_int(19, 25) / 10;                 // scale: glyph about 22 px wide
            $a = deg2rad(random_int(-20, 20));             // tilt
            $cx = 12 + $cell * $i + $cell / 2 + random_int(-3, 3);
            $cy = $h / 2 + random_int(-4, 4);
            $d = '';
            foreach (self::GLYPHS[$ch] as $stroke) {
                foreach ($stroke as $k => [$gx, $gy]) {
                    // Wobble each point a little, then scale and turn about the glyph's middle.
                    $x = ($gx - 5 + random_int(-6, 6) / 10) * $s;
                    $y = ($gy - 7 + random_int(-6, 6) / 10) * $s;
                    $px = $cx + $x * cos($a) - $y * sin($a);
                    $py = $cy + $x * sin($a) + $y * cos($a);
                    $d .= ($k === 0 ? 'M' : 'L') . round($px, 1) . ' ' . round($py, 1);
                }
            }
            $out .= '<path d="' . $d . '" stroke-width="' . (random_int(24, 30) / 10) . '"/>';
        }
        for ($i = 0; $i < 2; $i++) {
            $out .= sprintf('<path d="M%d %d C%d %d %d %d %d %d" stroke-width="%.1f" opacity=".7"/>',
                random_int(0, 20), random_int(10, $h - 10), random_int(40, 80), random_int(-20, $h + 20),
                random_int(110, 160), random_int(-20, $h + 20), random_int(180, $w), random_int(10, $h - 10), random_int(10, 16) / 10);
        }
        for ($i = 0; $i < 30; $i++) {
            $out .= '<circle cx="' . random_int(0, $w) . '" cy="' . random_int(0, $h) . '" r="' . (random_int(6, 14) / 10) . '" stroke="none" fill="currentColor" opacity=".45"/>';
        }
        return '<svg class="captcha-svg" viewBox="0 0 ' . $w . ' ' . $h . '" width="' . $w . '" height="' . $h . '" role="img" aria-label="Picture of letters to type"'
            . ' fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round">' . $out . '</svg>';
    }

    private static function guard(string $form): void
    {
        if (!in_array($form, self::FORMS, true)) {
            throw new InvalidArgumentException('Unknown captcha form.');
        }
    }
}
