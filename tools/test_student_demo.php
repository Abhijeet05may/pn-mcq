<?php
// The demo of the student side (2.12.0, lib/StudentDemo.php): not offered
// until questions are picked; the pick takes a chapter's usable questions
// and refuses a wrong size or a thin chapter; the homepage and the guest form
// offer it only while it is offered; the pages open with no sign-in; the test
// screen carries no key; the hand-in is marked on the server and shown with
// the key; nothing is written but the count; the hourly limit holds; the
// Control Panel switch takes it away; the admin's Settings panel picks and
// takes away. Puts every setting back.
//
//     php tools/test_student_demo.php

declare(strict_types=1);

require __DIR__ . '/../config/config.php';

const BASE = 'http://localhost/pn-mcq/';
$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
}
function http(string $jar, string $p, ?array $post = null): array
{
    $c = curl_init(BASE . $p);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1,
        CURLOPT_HTTPHEADER => ['Accept: text/html', 'Sec-Fetch-Dest: document']]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $r = (string)curl_exec($c);
    $hs = curl_getinfo($c, CURLINFO_HEADER_SIZE);
    preg_match('/^Location:\s*(\S+)/mi', substr($r, 0, $hs), $m);
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => substr($r, $hs), 'loc' => $m[1] ?? ''];
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}
function set(string $k, ?string $v): void
{
    if ($v === null) {
        Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]);
    } else {
        set_setting($k, $v);
    }
    settings_cache(true);
}

$keep = [];
foreach (['demo_questions', 'demo_chapter', 'demo_tests_started', 'feature_demo'] as $k) {
    $keep[$k] = get_setting($k);
}
$jars = [];
$jar = static function () use (&$jars): string {
    $f = tempnam(sys_get_temp_dir(), 'dm');
    $jars[] = $f;
    return $f;
};

try {
    set('feature_demo', null);
    set('demo_questions', null);
    set('demo_chapter', null);

    check('not offered before questions are picked', !StudentDemo::offered());
    $home = http($jar(), 'index.php');
    check('the homepage has no "Try the app first" then', !str_contains($home['body'], 'Try the app first'));
    check('a demo page goes home then', http($jar(), 'demo/index.php')['code'] === 302);

    // A chapter with enough usable questions.
    $chapters = StudentDemo::chapters();
    check('chapters for the demo are listed', $chapters !== []);
    $ch = $chapters[0];
    try {
        StudentDemo::pick((int)$ch['id'], 7);
        check('a size not offered is refused', false);
    } catch (InvalidArgumentException) {
        check('a size not offered is refused', true);
    }
    $thin = (int)Db::value('SELECT c.id FROM chapters c LEFT JOIN questions q ON q.chapter_id = c.id GROUP BY c.id HAVING COUNT(q.id) = 0 LIMIT 1');
    if ($thin) {
        try {
            StudentDemo::pick($thin, 5);
            check('a chapter without enough questions is refused', false);
        } catch (InvalidArgumentException) {
            check('a chapter without enough questions is refused', true);
        }
    }
    $size = min(10, (int)$ch['usable']) >= 10 ? 10 : 5;
    $n = StudentDemo::pick((int)$ch['id'], $size);
    settings_cache(true);
    $ids = StudentDemo::ids();
    check('the pick keeps the questions asked for', $n === $size && count($ids) === $size, "$n / " . count($ids));
    check('every one is from the chapter and of a type the demo marks', (int)Db::value(
        "SELECT COUNT(*) FROM questions WHERE id IN (" . implode(',', $ids) . ") AND chapter_id = ? AND question_type IN ('single','multiple','numerical') AND passage_id IS NULL AND is_active = 1",
        [(int)$ch['id']]) === $size);
    check('offered once picked', StudentDemo::offered());

    $home = http($jar(), 'index.php');
    check('the homepage offers "Try the app first"', str_contains($home['body'], 'Try the app first') && str_contains($home['body'], 'demo/index.php'));
    $info = http($jar(), 'student/info.php');
    check('the guest form offers it too', str_contains($info['body'], 'Try the app first'));

    // A visitor, with no sign-in.
    $v = $jar();
    $dash = http($v, 'demo/index.php');
    check('the demo dashboard opens with no sign-in', $dash['code'] === 200 && str_contains($dash['body'], 'See what a student gets'));
    check('it says it is a demo and nothing is saved', str_contains($dash['body'], 'This is a demo.') && str_contains($dash['body'], 'Nothing you do here is saved'));
    check('it is noindex', str_contains($dash['body'], 'name="robots" content="noindex"'));
    check('the sample chart says it is a sample', str_contains($dash['body'], 'these are not anyone'));
    $locked = http($v, 'demo/locked.php?f=notebook');
    check('a locked part says what it gives and needs an account', $locked['code'] === 200 && str_contains($locked['body'], 'Mistake notebook') && str_contains($locked['body'], 'needs an account'));
    check('an unknown part goes back to the demo', http($v, 'demo/locked.php?f=nothing')['code'] === 302);

    $before = (int)Db::value('SELECT COUNT(*) FROM quiz_attempts');
    $beforeConsents = (int)Db::value('SELECT COUNT(*) FROM consents');
    $count = StudentDemo::started();
    $intro = http($v, 'demo/test.php');
    check('the demo test page shows the marking and the screens', str_contains($intro['body'], 'Start on Modern') && str_contains($intro['body'], 'Marking'));
    $bad = http($v, 'demo/test.php', ['ui' => 'modern']);
    check('a start without the token is refused', $bad['code'] !== 302 || !str_contains(http($v, 'demo/test.php')['body'], 'QUIZ_DATA'));
    $go = http($v, 'demo/test.php', ['_csrf' => csrf($intro['body']), 'ui' => 'modern']);
    check('the start goes to the test', $go['code'] === 302);
    $screen = http($v, 'demo/test.php');
    check('the test screen opens in demo mode', str_contains($screen['body'], 'QUIZ_DATA') && preg_match('/demo:\s*true/', $screen['body']) === 1);
    check('the screen carries no key and no solution',
        !preg_match('/correct_options|numerical_answer|"solution"|solution_image/', $screen['body']));
    settings_cache(true);
    check('the count of demo tests went up by one', StudentDemo::started() === $count + 1);

    // Hand in: the right answer to the first, a wrong one to the second, the rest blank.
    $qs = StudentDemo::questions($ids);
    $wrong = static function (array $q): string {
        if ($q['question_type'] === 'numerical') {
            return (string)((float)$q['numerical_answer'] + 1000);
        }
        $key = parse_options((string)$q['correct_options']);
        for ($o = 1; $o <= 4; $o++) {
            if (!in_array($o, $key, true)) return (string)$o;
        }
        return '1';
    };
    $right = static fn(array $q): string => $q['question_type'] === 'numerical' ? (string)(float)$q['numerical_answer'] : (string)$q['correct_options'];
    $items = [['q' => (int)$qs[0]['id'], 'a' => $right($qs[0])], ['q' => (int)$qs[1]['id'], 'a' => $wrong($qs[1])]];
    $expect = Scorer::mark($qs[0], $qs[0], $items[0]['a'])['marks'] + Scorer::mark($qs[1], $qs[1], $items[1]['a'])['marks'];
    $in = http($v, 'demo/test.php', ['_csrf' => csrf($screen['body']), 'items' => json_encode($items), 'score' => 999, 'total' => 999]);
    check('the hand-in goes to the result', $in['code'] === 302 && str_contains($in['loc'], 'demo/result.php'));
    $res = http($v, 'demo/result.php');
    $fmt = rtrim(rtrim(number_format($expect, 2, '.', ''), '0'), '.');
    check('the result is marked on the server, whatever the form says', str_contains($res['body'], '<b>' . $fmt . '</b><span>of ' . (4 * count($ids)) . ' marks'), "expected $fmt");
    check('the result shows the correct answer and a way to an account', str_contains($res['body'], 'Correct answer') || str_contains($res['body'], 'Your answer · correct'));
    check('nothing was written: no paper', (int)Db::value('SELECT COUNT(*) FROM quiz_attempts') === $before);
    check('nothing was written: no agreement', (int)Db::value('SELECT COUNT(*) FROM consents') === $beforeConsents);
    check('a second hand-in finds nothing to hand in', http($v, 'demo/test.php', ['_csrf' => csrf($res['body']), 'items' => '[]'])['loc'] !== '' );

    // The limit an hour, from one browser.
    $tok = csrf(http($v, 'demo/test.php')['body']);
    for ($i = 0; $i < StudentDemo::PER_HOUR; $i++) {
        http($v, 'demo/test.php', ['_csrf' => $tok, 'items' => '[]']);
        http($v, 'demo/test.php', ['_csrf' => $tok, 'ui' => 'modern']);
    }
    $after = http($v, 'demo/test.php', ['_csrf' => $tok, 'items' => '[]']);
    http($v, 'demo/test.php', ['_csrf' => $tok, 'ui' => 'modern']);
    $page = http($v, 'demo/test.php');
    check('past the hourly limit no new test starts', str_contains($page['body'], 'times this hour') && !str_contains($page['body'], 'QUIZ_DATA'));

    // The Control Panel switch.
    set('feature_demo', '0');
    check('switched off: not offered', !StudentDemo::offered());
    check('switched off: the pages go home', http($jar(), 'demo/index.php')['code'] === 302);
    check('switched off: the homepage does not offer it', !str_contains(http($jar(), 'index.php')['body'], 'Try the app first'));
    set('feature_demo', null);

    // The admin's Settings panel, as a super admin made for the test.
    $pw = 'Demo#' . bin2hex(random_bytes(4));
    $uname = 'zz_demo_test_' . bin2hex(random_bytes(3));
    $adminId = Db::insert('admin_users', ['username' => $uname, 'password_hash' => password_hash($pw, PASSWORD_DEFAULT),
        'display_name' => 'ZZ Demo test', 'role' => ROLE_SUPER, 'is_active' => 1]);
    try {
        $s = $jar();
        $lp = http($s, 'super/login.php');
        http($s, 'super/login.php', ['_csrf' => csrf($lp['body']), 'username' => $uname, 'password' => $pw]);
        $set = http($s, 'superadmin/admin/settings.php');
        check('Settings has the demo panel', str_contains($set['body'], 'Demo for visitors') && str_contains($set['body'], 'demo tests taken so far'));
        http($s, 'admin/settings.php', ['_csrf' => csrf($set['body']), 'action' => 'demo', 'do' => 'clear']);
        settings_cache(true);
        check('"Take the demo questions away" stops the demo', !StudentDemo::offered());
        http($s, 'admin/settings.php', ['_csrf' => csrf($set['body']), 'action' => 'demo', 'demo_chapter' => (int)$ch['id'], 'demo_size' => 5]);
        settings_cache(true);
        check('the panel picks again', count(StudentDemo::ids()) === 5);
        check('each change is a Staff activity line', (int)Db::value("SELECT COUNT(*) FROM staff_audit WHERE action = 'settings.demo' AND staff_id = ?", [$adminId]) === 2);
    } finally {
        foreach (['staff_audit' => 'staff_id', 'staff_logins' => 'admin_user_id'] as $t => $c) {
            Db::run("DELETE FROM $t WHERE $c = ?", [$adminId]);
        }
        Db::run('DELETE FROM login_attempts WHERE username = ?', [$uname]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$adminId]);
    }
    // The words for the Control Panel and the guide.
    check('the Control Panel lists the demo', isset(Features::LIST['demo']));
} finally {
    foreach ($keep as $k => $v) {
        set($k, $v);
    }
    foreach ($jars as $f) {
        @unlink($f);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
