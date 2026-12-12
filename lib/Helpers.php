<?php

/**
 * Small functions used across every page.
 */

declare(strict_types=1);

// Set in config/config.php since 1.15.0; here too for a server whose
// config.php is older, so the teacher role never turns into a fatal error.
defined('AREA_TEACHER') || define('AREA_TEACHER', 'teacher');
defined('ROLE_TEACHER') || define('ROLE_TEACHER', 'teacher');

/** The shortest staff password: staff accounts read students' details. */
const MIN_PASSWORD_LEN = 8;

/** HTML-escape. Use on every value printed into markup. */
function e(?string $s): string
{
    return htmlspecialchars($s ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Build a URL under the app root, at the address of whoever is signed in
 * (lib/RoleUrl.php: an editor's qbank/ is editor/, a guest's student/ is
 * guest/ ...). Always pass the real path, as before.
 */
function url(string $path = ''): string
{
    return BASE_URL . '/' . RoleUrl::path(ltrim($path, '/'));
}

/**
 * Full address of a page, scheme and host included, for the few places
 * that must not be relative: canonical links, the sitemap, structured
 * data. The host comes from the request, so anything that is not a
 * plain host name is refused rather than echoed into the page.
 */
function public_url(string $path = ''): string
{
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    if (!preg_match('/^[a-z0-9.-]+(:\d{1,5})?$/', $host)) {
        $host = 'localhost';
    }
    $https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    // The plain address, never a role's (lib/RoleUrl.php): these go to other
    // people (emails), to search engines, and to Google as our callback.
    return ($https ? 'https' : 'http') . '://' . $host . BASE_URL . '/' . ltrim($path, '/');
}

/**
 * What a caught exception may say to the person on the page.
 *
 * Our own exceptions are written to be read: "That chapter still holds
 * questions." A database error is not: its text names tables, columns
 * and SQL, and a PDOException is a RuntimeException too, so it used to
 * reach the screen through every `catch (RuntimeException)`. A PHP
 * Error carries file paths. Both are logged and replaced with a
 * sentence.
 */
function error_text(Throwable $e): string
{
    if ($e instanceof PDOException) {
        error_log('Database error: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        // 23000: a unique key or a foreign key said no.
        return (string)$e->getCode() === '23000'
            ? 'That clashes with something already saved: a name that is taken, or a record still in use.'
            : 'The server had a problem saving this. Try again.';
    }
    if (!$e instanceof Exception) {
        error_log('Error: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        return 'Something went wrong on the server. Try again.';
    }
    return $e->getMessage();
}

function redirect(string $path): never
{
    header('Location: ' . url($path));
    exit;
}

/**
 * URL for one of our own stylesheets or scripts, stamped with the
 * file's change time.
 *
 * The stamp is what lets a phone keep the file until it really
 * changes. Stamping with the current time instead makes every page
 * load a fresh download, which on mobile data is the opposite of what
 * a student sitting a paper needs.
 */
function asset_url(string $path): string
{
    $file = APP_ROOT . '/' . ltrim($path, '/');
    $stamp = is_file($file) ? (int)filemtime($file) : 0;
    return url($path) . ($stamp > 0 ? '?v=' . $stamp : '');
}

/**
 * Clean up the characters Word's equation converter leaves behind.
 *
 * The "Convert to Office Math" pass inserts U+2942 as an invisible
 * alignment mark — it survives into the LaTeX and KaTeX chokes on it.
 * The others are look-alike dashes and a stray zero-width space.
 */
function normalize_latex(string $s): string
{
    $map = [
        "\u{2942}" => '',     // ⥂  alignment mark
        "\u{2212}" => '-',    // −  true minus
        "\u{2010}" => '-',    // ‐  non-breaking hyphen
        "\u{200B}" => '',     //    zero-width space
        "\u{00A0}" => ' ',    //    non-breaking space
    ];
    $s = strtr($s, $map);
    $s = decode_symbol_font($s);

    // Word writes "10^{- 9}"; the space breaks nothing but reads badly.
    $s = preg_replace('/\{\s*-\s+/', '{-', $s);

    // Degrees get typed several ways. A raised zero or letter o in
    // front of a temperature unit is always a degree sign.
    $s = preg_replace('/[⁰ᵒº]\s*(?=[CFK]\b)/u', '°', $s);
    $s = preg_replace('/\^\{\s*[o0]\s*\}\s*(?=[CFK]\b)/u', '°', $s);
    $s = preg_replace('/\^\{\\circ\}\s*(?=[CFK]\b)/u', '°', $s);

    // "90 ° C" reads as three things; "90 °C" reads as one.
    $s = preg_replace('/\s+°\s*(?=[CFK]\b)/u', ' °', $s);

    return trim(preg_replace('/[ \t]{2,}/', ' ', $s));
}

/**
 * Adobe Symbol font positions, as real Unicode.
 *
 * A Greek letter typed in Word with the Symbol font is not stored as
 * θ. Word puts it in the Private Use Area — U+F071 — where it only
 * means anything to that one font. Word draws it correctly; every
 * other program shows an empty box.
 *
 * Keyed by the low byte, so U+F071 is looked up as 0x71.
 */
const SYMBOL_FONT_MAP = [
    // upper case Greek
    0x41 => 'Α',
    0x42 => 'Β',
    0x43 => 'Χ',
    0x44 => 'Δ',
    0x45 => 'Ε',
    0x46 => 'Φ',
    0x47 => 'Γ',
    0x48 => 'Η',
    0x49 => 'Ι',
    0x4A => 'ϑ',
    0x4B => 'Κ',
    0x4C => 'Λ',
    0x4D => 'Μ',
    0x4E => 'Ν',
    0x4F => 'Ο',
    0x50 => 'Π',
    0x51 => 'Θ',
    0x52 => 'Ρ',
    0x53 => 'Σ',
    0x54 => 'Τ',
    0x55 => 'Υ',
    0x56 => 'ς',
    0x57 => 'Ω',
    0x58 => 'Ξ',
    0x59 => 'Ψ',
    0x5A => 'Ζ',

    // lower case Greek
    0x61 => 'α',
    0x62 => 'β',
    0x63 => 'χ',
    0x64 => 'δ',
    0x65 => 'ε',
    0x66 => 'φ',
    0x67 => 'γ',
    0x68 => 'η',
    0x69 => 'ι',
    0x6A => 'ϕ',
    0x6B => 'κ',
    0x6C => 'λ',
    0x6D => 'μ',
    0x6E => 'ν',
    0x6F => 'ο',
    0x70 => 'π',
    0x71 => 'θ',
    0x72 => 'ρ',
    0x73 => 'σ',
    0x74 => 'τ',
    0x75 => 'υ',
    0x76 => 'ϖ',
    0x77 => 'ω',
    0x78 => 'ξ',
    0x79 => 'ψ',
    0x7A => 'ζ',

    // operators and arrows physics questions actually use
    0x22 => '∀',
    0x24 => '∃',
    0x27 => '∍',
    0x2D => '−',
    0x40 => '≅',
    0x5C => '∴',
    0x5E => '⊥',
    0x60 => '‾',
    0xA3 => '≤',
    0xA5 => '∞',
    0xA6 => 'ƒ',
    0xAB => '↔',
    0xAC => '←',
    0xAD => '↑',
    0xAE => '→',
    0xAF => '↓',
    0xB0 => '°',
    0xB1 => '±',
    0xB2 => '″',
    0xB3 => '≥',
    0xB4 => '×',
    0xB5 => '∝',
    0xB6 => '∂',
    0xB7 => '•',
    0xB8 => '÷',
    0xB9 => '≠',
    0xBA => '≡',
    0xBB => '≈',
    0xBC => '…',
    0xBD => '|',
    0xBE => '—',
    0xC5 => '⊕',
    0xC7 => '∩',
    0xC8 => '∪',
    0xD6 => '√',
    0xD7 => '⋅',
    0xD8 => '¬',
    0xD9 => '∧',
    0xDA => '∨',
    0xE5 => '∑',
    0xF2 => '∫',
];

/**
 * Turn Symbol-font placeholders into the letters they stand for.
 *
 * Anything in the Private Use Area that has no known meaning is
 * dropped rather than left in — an empty box in a question is worse
 * than a missing character, because the reader cannot tell it was ever
 * meant to be something.
 */
function decode_symbol_font(string $s): string
{
    if (!preg_match('/[\x{F020}-\x{F0FF}]/u', $s)) {
        return $s;
    }

    return preg_replace_callback(
        '/[\x{F000}-\x{F0FF}]/u',
        static function (array $m): string {
            $code = mb_ord($m[0], 'UTF-8');
            if ($code === false) {
                return '';
            }
            return SYMBOL_FONT_MAP[$code & 0xFF] ?? '';
        },
        $s
    ) ?? $s;
}

/** True when a string carries inline maths we need KaTeX for. */
function has_latex(string $s): bool
{
    return (bool)preg_match('/\$[^$]+\$|\\\\[a-zA-Z]+/', $s);
}

/**
 * Turn a stored image path into something the browser can fetch.
 * Old rows hold "../uploads/x.jpg" which only resolved from /admin.
 */
function image_url(?string $stored): ?string
{
    if ($stored === null || $stored === '') {
        return null;
    }
    $clean = preg_replace('#^(\.\./)+#', '', $stored);
    $clean = ltrim($clean, '/');
    return url($clean);
}

/**
 * Question, option or solution text as safe HTML, with its pictures and
 * tables in place (lib/RichText.php). $staff shows a missing picture as
 * a box instead of leaving it out.
 */
function rich(?string $text, bool $staff = false): string
{
    return RichText::html($text, ['staff' => $staff]);
}

/** Parse "1,3" into [1,3]. Tolerates spaces and stray separators. */
function parse_options(?string $csv): array
{
    if ($csv === null || trim($csv) === '') {
        return [];
    }
    $parts = preg_split('/[,\s;]+/', trim($csv), -1, PREG_SPLIT_NO_EMPTY);
    $out = [];
    foreach ($parts as $p) {
        $n = (int)$p;
        if ($n >= 1 && $n <= MAX_OPTIONS) {
            $out[] = $n;
        }
    }
    sort($out);
    return array_values(array_unique($out));
}

/** Letter answer from a docx ("c") to an option number (3). */
function letter_to_option(string $letter): ?int
{
    $i = array_search(
        strtolower(trim($letter)),
        ['a', 'b', 'c', 'd', 'e', 'f'],
        true
    );
    return $i === false ? null : $i + 1;
}

/** 1 -> 'a'. */
function option_letter(int $n): string
{
    return chr(96 + $n);
}

/**
 * The options a question actually has, as [number => text].
 * A question with four filled columns and two empty ones returns four
 * entries, so nothing downstream has to know six columns exist.
 */
function question_options(array $q): array
{
    $out = [];
    for ($i = 1; $i <= MAX_OPTIONS; $i++) {
        $hasText  = trim((string)($q["option{$i}"] ?? '')) !== '';
        $hasImage = !empty($q["option{$i}_image"]);
        if ($hasText || $hasImage) {
            $out[$i] = $q["option{$i}"] ?? '';
        }
    }
    return $out;
}

// ---- theme --------------------------------------------------------

/**
 * Cookie holding the reader's choice: 'system', 'light' or 'dark'.
 * Named here so nothing else has to guess it.
 */
const THEME_COOKIE = 'pnq_theme';

/** The stored choice, defaulting to following the operating system. */
function theme_choice(): string
{
    $v = $_COOKIE[THEME_COOKIE] ?? 'system';
    return in_array($v, ['light', 'dark', 'system'], true) ? $v : 'system';
}

/**
 * Attribute for the <html> tag:
 *
 *     <html lang="en"<?= theme_attr() ?>>
 *
 * Empty when the choice is 'system', which lets the
 * prefers-color-scheme rule in the stylesheet decide.
 *
 * This runs server-side on purpose. Setting the theme from JavaScript
 * alone means every page load starts light and then flips, and a white
 * flash is exactly what somebody reading in the dark does not want.
 */
function theme_attr(): string
{
    $choice = theme_choice();
    return $choice === 'system' ? '' : ' data-theme="' . $choice . '"';
}

/** True when the reader has explicitly picked this mode. */
function theme_is(string $mode): bool
{
    return theme_choice() === $mode;
}

// ---- CSRF ---------------------------------------------------------

function csrf_token(): string
{
    if (empty($_SESSION['_csrf'])) {
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

/** Call at the top of every POST handler. */
function csrf_check(): void
{
    // From the form body only. A token accepted from the address
    // would end up in browser history, server logs and the Referer
    // header of the next page.
    $sent = $_POST['_csrf'] ?? '';
    if (!hash_equals(csrf_token(), (string)$sent)) {
        // 403, not Laravel's 419: Apache has no name for 419 and sends
        // it on as a 500, which reads in the logs as the server failing.
        http_response_code(403);
        exit('This form expired. Go back, reload the page and try again.');
    }
}

// ---- flash messages ----------------------------------------------

function flash(string $text, string $type = 'success'): void
{
    $_SESSION['_flash'][] = ['text' => $text, 'type' => $type];
}

/**
 * One flashed message on the student, parent and teacher-user pages, drawn
 * by its kind: a success must never look like an error.
 */
function flash_box(array $f): string
{
    $kind = match ($f['type'] ?? 'success') {
        'error', 'danger' => 'error',
        'warning', 'warn' => 'warn',
        default => 'ok',
    };
    return '<div class="notice-flash is-' . $kind . '" role="' . ($kind === 'error' ? 'alert' : 'status') . '">' . e((string)($f['text'] ?? '')) . '</div>';
}

/**
 * A class's room as people read it: "Room 12" for "12", but a room typed as
 * "Room 2" or "room B" is not given a second "Room". Plain text; escape it.
 */
function room_label(?string $room): string
{
    $room = trim((string)$room);
    return $room === '' ? '' : (stripos($room, 'room') === 0 ? $room : 'Room ' . $room);
}

function flash_take(): array
{
    $f = $_SESSION['_flash'] ?? [];
    unset($_SESSION['_flash']);
    return $f;
}

// ---- misc ---------------------------------------------------------

/**
 * The visitor's IP address, or '' when there is no valid one. Behind a
 * proxy listed in TRUSTED_PROXIES, the nearest address in X-Forwarded-For
 * that is not one of those proxies; otherwise the connection's own.
 */
function client_ip(): string
{
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if ($ip !== '' && TRUSTED_PROXIES && in_array($ip, TRUSTED_PROXIES, true) && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        foreach (array_reverse(array_map('trim', explode(',', (string)$_SERVER['HTTP_X_FORWARDED_FOR']))) as $hop) {
            if (!in_array($hop, TRUSTED_PROXIES, true)) {
                $ip = $hop;
                break;
            }
        }
    }
    return filter_var($ip, FILTER_VALIDATE_IP) !== false ? substr($ip, 0, 45) : '';
}

/** Guard an ORDER BY against injection by whitelisting. */
function safe_sort(string $requested, array $allowed, string $fallback): string
{
    return in_array($requested, $allowed, true) ? $requested : $fallback;
}

function safe_dir(string $requested): string
{
    return strtolower($requested) === 'asc' ? 'ASC' : 'DESC';
}

/**
 * Page numbers worth a link: first, last, and a short run either side
 * of where you are.
 *
 * A link for every page is fine at twelve pages. The question list
 * runs to hundreds, and a row of 257 buttons is not navigation.
 *
 * @return int[] ascending; a jump of more than one between two
 *               neighbours is where the caller prints a gap
 */
function page_window(int $page, int $totalPages, int $span = 2): array
{
    $pages = [1, $totalPages];
    for ($i = $page - $span; $i <= $page + $span; $i++) {
        if ($i > 0 && $i <= $totalPages) {
            $pages[] = $i;
        }
    }
    $pages = array_values(array_unique($pages));
    sort($pages);
    return $pages;
}

function fmt_datetime(?string $sqlDate): string
{
    if (!$sqlDate) return '—';
    $ts = strtotime($sqlDate);
    return $ts ? date('d M Y, h:i A', $ts) : '—';
}

/** 75 → "1m 15s", 3700 → "1h 1m", 0 → "—". */
function fmt_duration(int $seconds): string
{
    if ($seconds <= 0) return '—';
    $h = intdiv($seconds, 3600);
    $m = intdiv($seconds % 3600, 60);
    $s = $seconds % 60;
    if ($h > 0) return $h . 'h ' . $m . 'm';
    if ($m > 0) return $s ? $m . 'm ' . $s . 's' : $m . 'm';
    return $s . 's';
}

/**
 * Normalisation is deliberately aggressive because a false collision is cheap
 * — a human reviews it — while a miss means a duplicate question reaches a paper.
 */
function question_fingerprint(string $questionText): string
{
    // A picture's file name is not part of the question, and a table's
    // tags are not either; only the words count. Text with neither comes
    // out exactly as it always did.
    if (RichText::isRich($questionText)) {
        $questionText = RichText::plain($questionText);
    }
    $s = mb_strtolower($questionText, 'UTF-8');
    $s = preg_replace('/\\\\[a-zA-Z]+/', '', $s);
    $s = str_replace(['$', '\\(', '\\)', '\\[', '\\]', '{', '}'], '', $s);
    $s = preg_replace('/[[:punct:]]/u', '', $s);
    $s = preg_replace('/\s+/u', ' ', $s);
    return sha1(trim($s));
}

/**
 * Returns [optionNumber => storedPath] for whichever option1_image...option6_image are set.
 * Mirrors question_options().
 */
function question_option_images(array $q): array
{
    $out = [];
    for ($i = 1; $i <= MAX_OPTIONS; $i++) {
        $path = trim((string)($q['option' . $i . '_image'] ?? ''));
        if ($path !== '') {
            $out[$i] = $path;
        }
    }
    return $out;
}

function question_has_option_images(array $q): bool
{
    return count(question_option_images($q)) > 0;
}

function avatar_url(): string
{
    return url('assets/img/avatar.svg');
}

function get_setting(string $key): ?string
{
    $settings = settings_cache();
    return $settings[$key] ?? null;
}

/**
 * Every setting, read once per request.
 * Pass true after writing one so the next read sees it.
 */
function settings_cache(bool $forget = false): array
{
    static $settings = null;
    if ($forget) {
        $settings = null;
        return [];
    }
    if ($settings === null) {
        $settings = [];
        $rows = Db::all('SELECT setting_key, setting_value FROM app_settings');
        foreach ($rows as $row) {
            $settings[$row['setting_key']] = (string)$row['setting_value'];
        }
    }
    return $settings;
}

function set_setting(string $key, string $value): void
{
    Db::run(
        'INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
        [$key, $value]
    );
    settings_cache(true);
}

// ---- branding -----------------------------------------------------

/**
 * The institute's name, as the super admin set it (App details, or the
 * installer). A neutral stand-in until then, never another client's name.
 */
function brand_name(): string
{
    $name = trim((string)get_setting('institute_name'));
    return $name !== '' ? $name : 'Test portal';
}

/** Two or three letters for the collapsed sidebar. */
function brand_short(): string
{
    $short = trim((string)get_setting('brand_short'));
    return $short !== '' ? $short : Course::makeBadge(brand_name());
}

/** Uploaded logo, or null when there is none and the name stands in. */
function brand_logo_url(): ?string
{
    return image_url(get_setting('brand_logo'));
}

/**
 * The <link> for the browser tab icon: the uploaded one, or the
 * default that ships with the app. Printed in every page's <head>.
 */
function favicon_tag(): string
{
    $custom = get_setting('brand_favicon');
    if ($custom) {
        $type = str_ends_with(strtolower($custom), '.ico') ? 'image/x-icon' : 'image/png';
        return '<link rel="icon" type="' . $type . '" href="' . e(image_url($custom)) . '">';
    }
    return '<link rel="icon" type="image/svg+xml" href="' . e(url('assets/img/favicon.svg')) . '">';
}

/**
 * The page being served, as a path under the app root:
 * "qbank/questions.php". Empty when it cannot be worked out.
 */
function app_page(): string
{
    $root   = strtolower(str_replace('\\', '/', (string)realpath(APP_ROOT)));
    $script = str_replace('\\', '/', (string)realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')));
    if ($root === '' || !str_starts_with(strtolower($script), $root)) {
        return '';
    }
    return strtolower(ltrim(substr($script, strlen($root)), '/'));
}

// ---- maintenance mode ---------------------------------------------

/**
 * Close the app to everyone but the super admin.
 *
 * Runs at the end of config.php, so no page can forget it. Three
 * things stay open on purpose: sign-in and sign-out, or the super
 * admin could never get back in to switch it off; and sync/, because
 * loading a chapter onto the live site is exactly the kind of work
 * maintenance mode is switched on for.
 */
function maintenance_gate(): void
{
    if (PHP_SAPI === 'cli') {
        return;
    }

    $root   = strtolower(str_replace('\\', '/', (string)realpath(APP_ROOT)));
    $script = strtolower(str_replace('\\', '/', (string)realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''))));
    $page   = ltrim(str_starts_with($script, $root) ? substr($script, strlen($root)) : '', '/');

    // super/login.php stays open: the super admin is the one who can
    // switch maintenance off, and signs in only there.
    if (in_array($page, ['login.php', 'logout.php', 'super/login.php'], true) || str_starts_with($page, 'sync/')) {
        return;
    }

    try {
        if (get_setting('maintenance_mode') !== '1') {
            return;
        }
    } catch (Throwable) {
        // No settings table yet: a fresh install, not a closed one.
        return;
    }

    if (Auth::isSuper()) {
        return;
    }

    $message = trim((string)get_setting('maintenance_message'));
    if ($message === '') {
        $message = 'We are making some changes. Please come back in a little while.';
    }

    http_response_code(503);
    header('Retry-After: 600');

    // The quiz saves answers in the background and expects JSON back.
    if (in_array($page, ['student/save_answer.php', 'qbank/publish_api.php', 'qbank/bulk_replace_image.php'], true)) {
        header('Content-Type: application/json');
        exit(json_encode(['success' => false, 'error' => $message]));
    }

    $name = e(brand_name());
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . $name . '</title>' . favicon_tag()
        . '<link rel="stylesheet" href="' . e(asset_url('assets/css/tokens.css')) . '">'
        . '<style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;'
        . 'font-family:var(--font-ui);background:var(--s-page);color:var(--s-ink);}'
        . '.box{max-width:420px;margin:var(--space-4);padding:var(--space-6);background:var(--s-card);'
        . 'border:1px solid var(--s-line-soft);border-radius:var(--s-radius-lg);text-align:center;}'
        . 'h1{font-size:20px;margin:0 0 var(--space-3);}p{margin:0;line-height:1.5;color:var(--s-ink-dim);}'
        . 'a{color:var(--s-primary);}</style></head><body><div class="box">'
        . '<h1>' . $name . '</h1><p>' . nl2br(e($message)) . '</p>';
    if (Auth::check()) {
        echo '<form method="post" action="' . e(url('logout.php')) . '" style="margin-top:var(--space-4);">'
            . csrf_field() . '<button type="submit" style="font:inherit;cursor:pointer;">Sign out</button></form>';
    } else {
        // Only the super admin gets past maintenance, so that is the
        // sign-in worth offering here.
        echo '<p style="margin-top:var(--space-4);font-size:13px;"><a href="' . e(url('super/login.php')) . '">Super admin sign in</a></p>';
    }
    echo '</div></body></html>';
    exit;
}

