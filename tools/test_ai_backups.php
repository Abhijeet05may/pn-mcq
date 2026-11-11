<?php
// Backup models when one hits its limit, against tools/ai_mock.php.
// Needs 'ai' => ['api_url' => ...ai_mock.php] in credentials.local.php.
require __DIR__ . '/../config/config.php';
if (AI_API_URL === null || !str_contains(AI_API_URL, 'ai_mock.php')) {
    exit("Point 'ai' => ['api_url' => ...ai_mock.php] in credentials.local.php first.\n");
}
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok || $d === '' ? '' : "  -- $d") . "\n"; }
function setting(string $k, ?string $v): void
{
    if ($v === null) { Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]); } else { set_setting($k, $v); }
    settings_cache(true);
}
$backup = Db::all('SELECT setting_key, setting_value FROM app_settings');
$usage = Db::all('SELECT * FROM ai_usage WHERE day = CURDATE()');
try {
    setting('ai_key_gemini', Ai::encrypt('test-key-gemini'));
    setting('ai_model_pauses', '');

    setting('ai_backups_gemini', null);
    check('Gemini backups default to the free-tier text models', AiClient::backups('gemini')[0] === 'gemini-3.8-flash' && in_array('gemini-2.5-flash-lite', AiClient::backups('gemini'), true));
    check('no backups by default for Claude', AiClient::backups('claude') === []);

    setting('ai_backups_gemini', 'gemini-x-quota-min, gemini-x-overloaded, gemini-3.8-flash');
    $t = microtime(true);
    $r = AiClient::call('gemini', 'gemini-x-quota-day', 'x', 'Say hi.');
    check('limit hit: the same request is answered by the next free model', $r['ok'] && $r['model'] === 'gemini-3.8-flash', json_encode([$r['ok'], $r['model'], $r['error']]));
    check('switching does not wait (no sleep on a limit when a backup exists)', microtime(true) - $t < 3, (string)round(microtime(true) - $t, 2));
    $p = AiClient::paused();
    $midnightPT = (new DateTimeImmutable('tomorrow', new DateTimeZone('America/Los_Angeles')))->getTimestamp();
    check('a daily limit rests the model until midnight Pacific', abs(($p['gemini|gemini-x-quota-day'] ?? 0) - $midnightPT) <= 120, date('c', $p['gemini|gemini-x-quota-day'] ?? 0));
    check('a per-minute limit rests it for the delay asked', ($p['gemini|gemini-x-quota-min'] ?? 0) - time() >= 25 && ($p['gemini|gemini-x-quota-min'] ?? 0) - time() <= 40);
    check('an overloaded model rests for about a minute', ($p['gemini|gemini-x-overloaded'] ?? 0) - time() >= 50);

    $t = microtime(true);
    $r = AiClient::call('gemini', 'gemini-x-quota-day', 'x', 'Say hi.');
    check('a resting model is not called again: straight to the free one', $r['ok'] && $r['model'] === 'gemini-3.8-flash' && microtime(true) - $t < 2);

    setting('ai_backups_gemini', 'gemini-y-quota-day');
    $r = AiClient::call('gemini', 'gemini-x-quota-day', 'x', 'Say hi.');
    check('the whole list resting: a clear message, nothing thrown', !$r['ok'] && $r['status'] === 429 && str_contains($r['error'], 'limit'), (string)$r['error']);

    AiClient::clearPauses();
    check('"Try them all again now" clears the rests', AiClient::paused() === []);

    // The students' and staff's older helpers (Ai::call) switch the same way.
    setting('ai_provider', 'gemini');
    setting('ai_enabled', '1');
    setting('ai_model_fast_gemini', 'gemini-x-quota-min');
    setting('ai_backups_gemini', 'gemini-3.8-flash');
    try {
        $text = Ai::call('staff:1', 'Reply with the single word OK.', 'Say OK.');
        check('older helpers switch too', str_contains($text, 'OK'), $text);
    } catch (RuntimeException $e) {
        check('older helpers switch too', false, $e->getMessage());
    }
    check('...and rest the tired model', isset(AiClient::paused()['gemini|gemini-x-quota-min']));

    setting('ai_backups_gemini', '');
    AiClient::clearPauses();
    $r = AiClient::call('gemini', 'gemini-nosuchmodel', 'x', 'Say hi.');
    check('with no backups, an unknown model fails as before and rests', !$r['ok'] && str_contains($r['error'], 'does not know') && isset(AiClient::paused()['gemini|gemini-nosuchmodel']));
} finally {
    Db::run('DELETE FROM app_settings');
    foreach ($backup as $s) { Db::run('INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)', [$s['setting_key'], $s['setting_value']]); }
    Db::run('DELETE FROM ai_usage WHERE day = CURDATE()');
    foreach ($usage as $u) { Db::insert('ai_usage', $u); }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
