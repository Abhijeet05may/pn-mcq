<?php
// "Split options with AI" on the import preview, over HTTP against
// tools/ai_mock.php: an import is staged from the fixtures, then the
// split endpoint is asked about texts that split honestly, that the
// "model" changes, and that hold no options. Cleans up after itself.
//
// Needs 'ai' => ['api_url' => ...ai_mock.php] in credentials.local.php.

declare(strict_types=1);

require __DIR__ . '/../config/config.php';
if (AI_API_URL === null || !str_contains(AI_API_URL, 'ai_mock.php')) {
    exit("Point 'ai' => ['api_url' => ...ai_mock.php] in credentials.local.php first.\n");
}
const BASE = 'http://localhost/pn-mcq/';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "  -- $detail") . "\n";
}
function http(string $jar, string $path, ?array $post = null, bool $multipart = false): array
{
    $c = curl_init(BASE . $path);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 120]);
    if ($post !== null) { curl_setopt($c, CURLOPT_POST, true); curl_setopt($c, CURLOPT_POSTFIELDS, $multipart ? $post : http_build_query($post)); }
    $raw = (string)curl_exec($c);
    $hs = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);
    $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
    preg_match('/^Location:\s*(.+)$/mi', substr($raw, 0, $hs), $m);
    return ['code' => $code, 'loc' => trim($m[1] ?? ''), 'body' => substr($raw, $hs)];
}
function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }

$settingsBackup = Db::all('SELECT setting_key, setting_value FROM app_settings');
$usageBackup = Db::all('SELECT * FROM ai_usage WHERE day = CURDATE()');
$cat = (string)Db::value('SELECT category FROM chapters ORDER BY id LIMIT 1');
$chapterId = Db::insert('chapters', ['name' => 'ZZ AI split http', 'category' => $cat, 'is_visible' => 0]);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$editorId = Db::insert('admin_users', ['username' => 'zz_split_ed', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ', 'role' => 'editor']);
$jar = tempnam(sys_get_temp_dir(), 'e');

try {
    foreach (['ai_key_gemini' => Ai::encrypt('test-key-gemini'), 'aifix_enabled' => '1', 'aifix_provider' => 'gemini', 'aifix_daily_limit' => '1000'] as $k => $v) {
        set_setting($k, $v);
    }
    $h = http($jar, 'login.php')['body'];
    http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => 'zz_split_ed', 'password' => $pw]);
    $h = http($jar, 'qbank/bulk_upload.php')['body'];
    $r = http($jar, 'qbank/bulk_upload.php', [
        '_csrf' => csrf($h), 'chapter_id' => $chapterId, 'difficulty' => 'easy', 'numerical_tolerance' => '0.01',
        'paper' => new CURLFile(__DIR__ . '/fixtures/paper.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'paper.docx'),
        'key' => new CURLFile(__DIR__ . '/fixtures/key.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'key.docx'),
    ], true);
    $preview = http($jar, 'qbank/bulk_preview.php')['body'];
    $t = csrf($preview);
    check('the button is only on cards whose options could not be read', !str_contains($preview, 'class="aisplit"') && str_contains($preview, 'Options unreadable (0)'));

    $ask = fn(string $text, ?string $token = null) => json_decode(http($jar, 'qbank/ai_split_preview.php',
        ['_csrf' => $token ?? $t, 'index' => 0, 'question' => $text])['body'], true) ?: [];

    $r = $ask('A ball is thrown up at $20\,m/s$. Find the height. (a) $10\,m$ (b) $20\,m$ (c) $30\,m$ (d) $40\,m$');
    check('an honest split comes back as stem and four options', ($r['ok'] ?? false)
        && $r['stem'] === 'A ball is thrown up at $20\,m/s$. Find the height.'
        && $r['options'] === ['$10\,m$', '$20\,m$', '$30\,m$', '$40\,m$'], json_encode($r));

    $r = $ask('Which is a vector? MOCKSPLIT:keeplabel (a) speed (b) mass (c) velocity (d) time');
    check('labels the model left on are taken off', ($r['ok'] ?? false) && $r['options'] === ['speed', 'mass', 'velocity', 'time'], json_encode($r));

    $r = $ask('Find the force. MOCKSPLIT:changenum (a) 2 N (b) 4 N (c) 6 N (d) 8 N');
    check('a split that changes a number is refused', !($r['ok'] ?? true) && str_contains((string)($r['error'] ?? ''), 'not used'), json_encode($r));

    $r = $ask('Find the force. MOCKSPLIT:drop (a) 2 N (b) 4 N (c) 6 N (d) 8 N');
    check('a split that drops and invents an option is refused', !($r['ok'] ?? true), json_encode($r));

    $r = $ask('Find the force on the block. MOCKSPLIT:none');
    check('"no options here" comes back as a reason, not a split', !($r['ok'] ?? true) && str_contains((string)($r['error'] ?? ''), 'No labelled options'), json_encode($r));

    $r = $ask('anything (a) 1 (b) 2 (c) 3 (d) 4', 'wrong-token');
    check('a wrong CSRF token is refused', !($r['ok'] ?? true) && str_contains((string)($r['error'] ?? ''), 'reload'), json_encode($r));

    $r = json_decode(http($jar, 'qbank/ai_split_preview.php', ['_csrf' => $t, 'index' => 999, 'question' => 'x'])['body'], true) ?: [];
    check('a question that is not in the import is refused', !($r['ok'] ?? true) && str_contains((string)($r['error'] ?? ''), 'not in the import'), json_encode($r));

    set_setting('aifix_enabled', '0');
    $r = $ask('anything (a) 1 (b) 2 (c) 3 (d) 4');
    check('nothing is sent while the fixer is off', !($r['ok'] ?? true) && str_contains((string)($r['error'] ?? ''), 'switched off'), json_encode($r));

    $firstQ = static fn(string $html): string => preg_match('/name="questions\[0\]\[question\]"[^>]*>(.*?)<\/textarea>/s', $html, $m) ? $m[1] : '';
    $after = http($jar, 'qbank/bulk_preview.php')['body'];
    check('asking writes nothing to the import itself', $firstQ($after) !== '' && $firstQ($after) === $firstQ($preview));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    // Cancel the staged import so its pictures leave uploads/temp.
    $p = http($jar, 'qbank/bulk_preview.php')['body'];
    if (csrf($p) !== '') {
        http($jar, 'qbank/bulk_upload_cancel.php', ['_csrf' => csrf($p)]);
    }
    Db::run('DELETE FROM import_batches WHERE chapter_id = ?', [$chapterId]);
    Db::run('DELETE FROM chapters WHERE id = ?', [$chapterId]);
    Db::run('DELETE FROM admin_users WHERE id = ?', [$editorId]);
    Db::run("DELETE FROM login_attempts WHERE username = 'zz_split_ed'");
    Db::run('DELETE FROM app_settings');
    foreach ($settingsBackup as $s) {
        Db::insert('app_settings', $s);
    }
    Db::run('DELETE FROM ai_usage WHERE day = CURDATE()');
    foreach ($usageBackup as $u) {
        Db::insert('ai_usage', $u);
    }
    @unlink($jar);
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
