<?php
// Control Panel presets (1.59.0, decision F79): a plan changes nothing and
// lists only the switches that move; it never names an outside service, the
// AI or branches; "Apply" through the page switches exactly what was shown,
// writes one line to Staff activity, and leaves the skipped switches alone;
// an admin cannot reach it. Puts every switch back as it was.
//
//     php tools/test_presets.php

declare(strict_types=1);

require __DIR__ . '/../config/config.php';

const BASE = 'http://localhost/pn-mcq/';
$pass = 0;
$fail = 0;
function check(string $n, bool $ok, string $d = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok || $d === '' ? '' : "  -- $d") . "\n";
}
function http(string $jar, string $p, ?array $post = null): array
{
    $c = curl_init(BASE . $p);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_FOLLOWLOCATION => 1,
        CURLOPT_HTTPHEADER => ['Sec-Fetch-Dest: document']]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $r = (string)curl_exec($c);
    $code = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    curl_close($c);
    return ['code' => $code, 'body' => $r];
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}

$own = ['branches' => 'branches_enabled', 'notes' => 'notes_enabled', 'ai_generator' => 'aigen_enabled', 'ai_fixer' => 'aifix_enabled', 'videos' => 'videos_enabled',
    'zoom' => 'zoom_enabled', 'messaging' => 'messaging_enabled', 'tutors' => 'tutors_enabled', 'fees_online' => 'fees_online_enabled'];
$before = [];
foreach (array_keys(Features::LIST) as $k) {
    $sk = $own[$k] ?? 'feature_' . $k;
    $before[$sk] = Db::value('SELECT setting_value FROM app_settings WHERE setting_key = ?', [$sk]);
}
$tag = bin2hex(random_bytes(3));
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$jars = [];

try {
    check('every preset names real features only', !array_diff(array_merge(...array_values(array_map(static fn($p) => $p[2], Features::PRESETS))), array_keys(Features::LIST)));
    check('and never one it must not touch', !array_intersect(array_merge(...array_values(array_map(static fn($p) => $p[2], Features::PRESETS))), Features::PRESET_SKIP));

    // A known starting point: every switch the presets move is on; the skipped ones as they were.
    foreach (array_keys(Features::LIST) as $k) {
        if (!in_array($k, Features::PRESET_SKIP, true)) {
            Features::set($k, true);
        }
    }
    Features::set('videos', false);
    Features::set('branches', false);
    settings_cache(true);
    check('a plan changes nothing', Features::presetPlan('govt') !== [] && Features::on('fees') && Features::on('attendance'));
    $plan = Features::presetPlan('govt');
    check('the govt plan switches the batch parts off', isset($plan['fees'], $plan['attendance'], $plan['parents'], $plan['timetable']) && $plan['fees'][2] === false);
    check('and lists only what moves', !isset($plan['plans']) && !isset($plan['notes']));
    check('nothing skipped is ever in a plan', !array_intersect(array_keys(Features::presetPlan('school')), Features::PRESET_SKIP)
        && !array_intersect(array_keys(Features::presetPlan('coaching')), Features::PRESET_SKIP));
    check('coaching, with everything already on, moves nothing', Features::presetPlan('coaching') === []);
    try {
        Features::presetPlan('nope');
        check('an unknown preset is refused', false);
    } catch (InvalidArgumentException $e) {
        check('an unknown preset is refused', true);
    }

    foreach (['su' => ROLE_SUPER, 'ad' => ROLE_ADMIN] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_ps_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ ps $k", 'role' => $role]);
    }
    $sign = static function (string $k, string $page) use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'ps');
        $jars[] = $jar;
        $h = http($jar, $page)['body'];
        http($jar, $page, ['_csrf' => csrf($h), 'username' => "zz_ps_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $su = $sign('su', 'super/login.php');
    $p = http($su, 'super/control.php');
    check('the Control Panel offers the three presets', $p['code'] === 200 && substr_count($p['body'], 'name="preset_action" value="plan"') === 3 && str_contains($p['body'], 'Government exam test series'));
    $p = http($su, 'super/control.php', ['_csrf' => csrf($p['body']), 'preset_action' => 'plan', 'preset' => 'school']);
    check('"See what changes" shows the table and changes nothing', str_contains($p['body'], 'Apply these ' . count(Features::presetPlan('school')) . ' changes') && str_contains($p['body'], 'Group tests')
        && Features::on('group_tests'));
    // A switch moved by hand after the plan is not undone by applying it.
    Features::set('daily_set', false);
    settings_cache(true);
    http($su, 'super/control.php', ['_csrf' => csrf($p['body']), 'preset_action' => 'apply']);
    settings_cache(true);
    check('"Apply" switches what was shown', !Features::on('group_tests') && !Features::on('leaderboard') && !Features::on('plans') && Features::on('fees') && Features::on('attendance'));
    check('and nothing it did not show', !Features::on('daily_set') && !Features::on('videos') && !Features::on('branches'));
    check('one line in Staff activity', (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'control.preset' AND staff_id = ? AND target = 'School'", [$staff['su']]));
    $p = http($su, 'super/control.php');
    http($su, 'super/control.php', ['_csrf' => csrf($p['body']), 'preset_action' => 'apply']);
    check('a second "Apply" with no plan does nothing', (int)Db::value("SELECT COUNT(*) FROM staff_audit WHERE action = 'control.preset' AND staff_id = ?", [$staff['su']]) === 1);
    $ad = $sign('ad', 'login.php');
    $r = http($ad, 'super/control.php');
    check('an admin cannot reach the Control Panel', !str_contains($r['body'], 'Start from a preset'));
} finally {
    foreach ($before as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, (string)$v);
    }
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM login_attempts WHERE username LIKE ?', ["zz_ps_%_$tag"]);
    foreach ($jars as $j) {
        @unlink($j);
    }
    echo "settings restored\n";
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
