<?php
// "AI cover" on the staff Notes page (qbank/note_cover.php, Ai::noteCover),
// against tools/ai_mock.php: a cover is drawn, cleaned and shown but
// saved only on "Use this cover", from the session, never from the
// browser; a script in the drawing is stripped; a reply with no picture is
// an error; a cover for another note is refused; with the AI off, nothing.
//     php tools/scratch/run_with_mock.php tools/test_note_covers_ai_http.php
declare(strict_types=1);

require __DIR__ . '/../config/config.php';

if (AI_API_URL === null || !str_contains(AI_API_URL, 'ai_mock.php')) {
    exit("Point 'ai' => ['api_url' => ...ai_mock.php] in credentials.local.php first (tools/scratch/run_with_mock.php).\n");
}

const BASE = 'http://localhost/pn-mcq/';
$pass = 0;
$fail = 0;
function check(string $n, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok || $d === '' ? '' : "  -- $d") . "\n"; }
function http(string $jar, string $p, ?array $post = null): string
{
    $c = curl_init(BASE . $p);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 120]);
    if ($post !== null) { curl_setopt($c, CURLOPT_POST, true); curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post)); }
    $r = (string)curl_exec($c);
    curl_close($c);
    return $r;
}
function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }

$aiBefore = get_setting('ai_enabled');
$notesBefore = get_setting('notes_enabled');
$max = [];
foreach (['note_sections', 'note_categories', 'note_chapters', 'notes'] as $t) {
    $max[$t] = (int)Db::value("SELECT COALESCE(MAX(id), 0) FROM $t");
}
$pw = 'Zz#' . bin2hex(random_bytes(4));
$ed = Db::insert('admin_users', ['username' => 'zz_ntai_ed', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ', 'role' => 'editor']);

try {
    set_setting('ai_enabled', '1');
    // Staff reach notes only while notes are on (Control Panel).
    set_setting('notes_enabled', '1');
    $sec = Notes::saveSection(0, ['name' => 'ZZ Cover section', 'colour' => 'green', 'is_active' => 1]);
    $cat = Notes::saveCategory(0, ['section_id' => $sec, 'name' => 'ZZ Class', 'is_active' => 1]);
    $ch = Notes::saveChapter(0, ['category_id' => $cat, 'name' => 'ZZ Optics', 'is_active' => 1]);
    $make = static function (string $title) use ($ch): int {
        $tmp = tempnam(sys_get_temp_dir(), 'nt');
        file_put_contents($tmp, "%PDF-1.4\n%%EOF\n");
        return Notes::save(0, ['note_chapter_id' => $ch, 'title' => $title, 'is_active' => 1], ['file' => ['name' => 'a.pdf', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK]], 'test');
    };
    $a = $make('Lenses & mirrors');
    $b = $make('Prisms MOCKCOVER:script');
    $none = $make('Waves MOCKCOVER:none');

    $jar = tempnam(sys_get_temp_dir(), 'jar');
    $h = http($jar, 'login.php');
    http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => 'zz_ntai_ed', 'password' => $pw]);
    $h = http($jar, 'qbank/notes.php');
    $t = csrf($h);
    check('the Notes page offers AI cover while the AI is on', str_contains($h, 'js-nt-ai') && str_contains($h, 'id="pp-cover"'));

    $r = json_decode(http($jar, 'qbank/note_cover.php', ['_csrf' => $t, 'action' => 'ai', 'id' => $a]), true);
    $svg = base64_decode((string)substr((string)($r['src'] ?? ''), strlen('data:image/svg+xml;base64,')));
    check('a cover is drawn and shown', ($r['ok'] ?? false) && str_contains($svg, '<svg') && str_contains($svg, 'Lenses &amp; mirrors'), json_encode($r));
    check('nothing is saved yet', Notes::find($a)['thumb_path'] === null);
    $r = json_decode(http($jar, 'qbank/note_cover.php', ['_csrf' => $t, 'action' => 'ai_use', 'id' => $b]), true);
    check('the cover drawn for one note cannot be kept on another', !($r['ok'] ?? true) && Notes::find($b)['thumb_path'] === null);
    $r = json_decode(http($jar, 'qbank/note_cover.php', ['_csrf' => $t, 'action' => 'ai', 'id' => $a]), true);
    $r = json_decode(http($jar, 'qbank/note_cover.php', ['_csrf' => $t, 'action' => 'ai_use', 'id' => $a, 'svg' => '<svg><script>evil()</script></svg>']), true);
    $n = Notes::find($a);
    $file = $n['thumb_path'] ? (string)file_get_contents(APP_ROOT . '/' . $n['thumb_path']) : '';
    check('"Use this cover" keeps the drawing that was shown, not one sent by the browser',
        ($r['ok'] ?? false) && $n['thumb_source'] === 'ai' && str_contains($file, 'Lenses') && !str_contains($file, 'evil'), json_encode($r));
    $r = json_decode(http($jar, 'qbank/note_cover.php', ['_csrf' => $t, 'action' => 'ai_use', 'id' => $a]), true);
    check('it is kept once, not twice', !($r['ok'] ?? true));

    $r = json_decode(http($jar, 'qbank/note_cover.php', ['_csrf' => $t, 'action' => 'ai', 'id' => $b]), true);
    $svg = base64_decode((string)substr((string)($r['src'] ?? ''), strlen('data:image/svg+xml;base64,')));
    check('a script and an event handler in the drawing are stripped', ($r['ok'] ?? false) && !str_contains($svg, '<script') && !str_contains($svg, 'onload'), $svg);
    $r = json_decode(http($jar, 'qbank/note_cover.php', ['_csrf' => $t, 'action' => 'ai', 'id' => $none]), true);
    check('a reply with no picture is an error, nothing saved', !($r['ok'] ?? true) && str_contains((string)($r['error'] ?? ''), 'did not draw') && Notes::find($none)['thumb_path'] === null, json_encode($r));

    set_setting('ai_enabled', '0');
    $h = http($jar, 'qbank/notes.php');
    check('with the AI off the button is not offered', !str_contains($h, 'js-nt-ai'));
    $r = json_decode(http($jar, 'qbank/note_cover.php', ['_csrf' => csrf($h), 'action' => 'ai', 'id' => $b]), true);
    check('and the request is refused', !($r['ok'] ?? true) && str_contains((string)($r['error'] ?? ''), 'switched off'));
    $c = curl_init(BASE . 'qbank/note_cover.php');
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(['action' => 'ai', 'id' => $a])]);
    curl_exec($c);
    $code = curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    curl_close($c);
    check('without signing in, no cover', in_array($code, [302, 403], true), (string)$code);
} finally {
    foreach (Db::all('SELECT id FROM notes WHERE id > ?', [$max['notes']]) as $r) {
        Notes::delete((int)$r['id']);
    }
    foreach (['note_chapters', 'note_categories', 'note_sections'] as $t) {
        Db::run("DELETE FROM $t WHERE id > ?", [$max[$t]]);
    }
    Db::run('DELETE FROM admin_users WHERE id = ?', [$ed]);
    Db::run("DELETE FROM login_attempts WHERE username = 'zz_ntai_ed'");
    if ($notesBefore === null) {
        Db::run("DELETE FROM app_settings WHERE setting_key = 'notes_enabled'");
    } else {
        set_setting('notes_enabled', (string)$notesBefore);
    }
    if ($aiBefore === null) {
        Db::run("DELETE FROM app_settings WHERE setting_key = 'ai_enabled'");
    } else {
        set_setting('ai_enabled', (string)$aiBefore);
    }
    echo "cleaned up\n";
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
