<?php
// The Add / Edit student window on admin/students.php (1.92.0), over HTTP:
// the list draws the Add window posting to admin/student_edit.php with
// from_list; ?part=1 gives one student's Edit window and nothing else; a save
// from the window goes back to the list with its filters and shows the new
// password once; a refusal goes back to the window with what was typed and
// the reason, never the password; a back that is not the list's own query is
// ignored; the Users list edits in the same window and goes back there
// (1.92.1); the full edit page still saves as before. Removes its rows.
//
//     php tools/test_student_window.php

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
function http(string $jar, string $p, ?array $post = null, bool $follow = false): array
{
    $c = curl_init(BASE . $p);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1, CURLOPT_FOLLOWLOCATION => $follow,
        CURLOPT_HTTPHEADER => ['Accept: text/html']]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $r = (string)curl_exec($c);
    $hs = curl_getinfo($c, CURLINFO_HEADER_SIZE);
    preg_match('/^Location:\s*(.+)$/mi', substr($r, 0, $hs), $m);
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'loc' => trim($m[1] ?? ''), 'body' => substr($r, $hs)];
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}

$tag = strtoupper(bin2hex(random_bytes(3)));
$pw = 'Zz#' . bin2hex(random_bytes(4));
$saved = [];
foreach (['staff_2step', 'staff_alert_email'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
$admin = 0;

try {
    $admin = Db::insert('admin_users', ['username' => "zz_sw_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ sw', 'role' => ROLE_ADMIN]);
    $jar = (string)tempnam(sys_get_temp_dir(), 'sw');
    $h = http($jar, 'login.php')['body'];
    http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_sw_$tag", 'password' => $pw]);

    // The list and its Add window.
    $list = http($jar, 'admin/students.php?q=ZZW', null, true)['body'];
    check('the list opens', str_contains($list, 'id="pp-stu-add"'));
    check('Add opens the window, and is still a link to the page without script', preg_match('#href="[^"]*student_edit\.php" data-pp="pp-stu-add"#', $list) === 1);
    check('the Add window posts to student_edit.php from the list, with the list\'s query', preg_match('#<dialog class="pp pp-stu" id="pp-stu-add".*?<form method="post" action="[^"]*student_edit\.php" class="sa-form">.*?name="from_list" value="1".*?name="back" value="\?q=ZZW"#s', $list) === 1);
    check('its fields have their own ids', str_contains($list, 'id="sa-roll"') && !str_contains($list, 'id="s-roll"'));
    check('a new student is given a password by default', preg_match('#name="password_choice" value="generate" checked#', $list) === 1 && !str_contains($list, 'value="keep"'));

    // Add from the window: back to the list, the password shown once.
    $tok = csrf($list);
    $r = http($jar, 'admin/student_edit.php', ['_csrf' => $tok, 'id' => 0, 'from_list' => 1, 'back' => '?q=ZZW', 'roll_no' => "ZZW-$tag", 'name' => 'ZZ Window Student',
        'account_type' => 'student', 'is_active' => 1, 'password_choice' => 'generate']);
    check('a save from the window goes back to the list with its query', $r['code'] === 302 && str_contains($r['loc'], 'students.php?q=ZZW'), $r['loc']);
    $sid = (int)Db::value('SELECT id FROM students WHERE roll_no = ?', ["ZZW-$tag"]);
    check('the student is made', $sid > 0);
    $after = http($jar, 'admin/students.php?q=ZZW', null, true)['body'];
    check('the list shows the new password once', preg_match('#Password for <strong>ZZ Window Student</strong> \(ZZW-' . $tag . '\):\s*<code[^>]*>[^<]{6,}</code>#', $after) === 1);
    check('and not again', !str_contains(http($jar, 'admin/students.php?q=ZZW', null, true)['body'], 'Password for <strong>ZZ Window Student'));

    // The same roll number again: back to the window with the reason and what was typed.
    $r = http($jar, 'admin/student_edit.php', ['_csrf' => $tok, 'id' => 0, 'from_list' => 1, 'back' => '?q=ZZW', 'roll_no' => "ZZW-$tag", 'name' => 'ZZ Second Try',
        'phone' => '9876501234', 'account_type' => 'student', 'is_active' => 1, 'password_choice' => 'type', 'password' => 'Typed#Secret9']);
    check('a refusal goes back to the list', $r['code'] === 302 && str_contains($r['loc'], 'students.php?q=ZZW'), $r['loc']);
    $back = http($jar, 'admin/students.php?q=ZZW', null, true)['body'];
    check('the Add window comes back open, with the reason', preg_match('#<dialog class="pp pp-stu" id="pp-stu-add" aria-labelledby="pp-stu-title" open>.*?notice-error#s', $back) === 1);
    check('with what was typed', str_contains($back, 'value="ZZ Second Try"') && str_contains($back, 'value="9876501234"') && preg_match('#value="type" checked#', $back) === 1);
    check('never the password typed', !str_contains($back, 'Typed#Secret9'));
    check('only once', !str_contains(http($jar, 'admin/students.php?q=ZZW', null, true)['body'], 'value="ZZ Second Try"'));

    // One student's Edit window.
    $part = http($jar, "admin/student_edit.php?part=1&id=$sid&back=" . rawurlencode('?q=ZZW'));
    check('?part=1 gives the window\'s form only', $part['code'] === 200 && str_contains($part['body'], 'class="sa-form"') && !str_contains($part['body'], '<html'), (string)$part['code']);
    check('filled in, with keep the password first', str_contains($part['body'], 'value="ZZW-' . $tag . '"') && preg_match('#value="keep" checked#', $part['body']) === 1);
    check('with the way to the full page', str_contains($part['body'], 'student_edit.php?id=' . $sid . '"') && str_contains($part['body'], 'More: details'));
    check('its fields have ids of their own', str_contains($part['body'], 'id="se-roll"'));
    $r = http($jar, 'admin/student_edit.php?id=' . $sid, ['_csrf' => $tok, 'id' => $sid, 'from_list' => 1, 'back' => '?q=ZZW', 'roll_no' => "ZZW-$tag", 'name' => 'ZZ Window Renamed',
        'account_type' => 'student', 'is_active' => 1, 'password_choice' => 'keep']);
    check('an edit from the window saves and goes back to the list', $r['code'] === 302 && str_contains($r['loc'], 'students.php?q=ZZW') && Db::value('SELECT name FROM students WHERE id = ?', [$sid]) === 'ZZ Window Renamed', $r['loc']);
    check('keeping the password shows none', !str_contains(http($jar, 'admin/students.php?q=ZZW', null, true)['body'], 'Password for'));

    // A back that is not the list's own query goes nowhere else.
    $r = http($jar, 'admin/student_edit.php?id=' . $sid, ['_csrf' => $tok, 'id' => $sid, 'from_list' => 1, 'back' => 'https://example.com/x', 'roll_no' => "ZZW-$tag", 'name' => 'ZZ Window Renamed',
        'account_type' => 'student', 'is_active' => 1, 'password_choice' => 'keep']);
    check('a back that is not a query is ignored', $r['code'] === 302 && !str_contains($r['loc'], 'example.com') && str_contains($r['loc'], 'students.php'), $r['loc']);

    // The Users list (1.92.1): Edit in the same window, back to the Users list.
    $uid = Student::save(0, ['roll_no' => "ZZW-{$tag}U", 'name' => 'ZZ Window User', 'phone' => '', 'email' => '', 'batch_id' => null, 'is_active' => 1], 'Zz#User12345');
    Db::update('students', ['signup_source' => 'self', 'account_type' => null], 'id = ?', [$uid]);
    $users = http($jar, 'admin/users.php?q=ZZ+Window', null, true)['body'];
    check('users: Edit opens the window, and is still a link to the page', preg_match('#href="[^"]*student_edit\.php\?id=' . $uid . '" data-stu-edit="' . $uid . '"#', $users) === 1);
    check('users: no Add window there', str_contains($users, 'id="pp-stu-edit"') && !str_contains($users, 'id="pp-stu-add"'));
    $part = http($jar, "admin/student_edit.php?part=1&id=$uid&list=users&back=" . rawurlencode('?q=ZZ+Window'))['body'];
    check('users: the window goes back to the Users list', str_contains($part, 'name="list" value="users"') && preg_match('#href="[^"]*users\.php\?q=ZZ\+Window"#', $part) === 1);
    check('users: a user is named, not numbered, in the window', str_contains($part, 'Edit ZZ Window User') && !str_contains($part, 'Roll number ZZW-'));
    $r = http($jar, 'admin/student_edit.php?id=' . $uid, ['_csrf' => $tok, 'id' => $uid, 'from_list' => 1, 'list' => 'users', 'back' => '?q=ZZ+Window', 'roll_no' => "ZZW-{$tag}U",
        'name' => 'ZZ Window User', 'account_type' => 'user', 'is_active' => 1, 'password_choice' => 'generate']);
    check('users: a save goes back to the Users list with its query', $r['code'] === 302 && str_contains($r['loc'], 'users.php?q=ZZ+Window'), $r['loc']);
    $after = http($jar, 'admin/users.php?q=ZZ+Window', null, true)['body'];
    check('users: the new password is shown there once, without a roll number', preg_match('#Password for <strong>ZZ Window User</strong>:\s*<code#', $after) === 1 && str_contains($after, 'give it to the person now'));
    $r = http($jar, 'admin/student_edit.php?id=' . $uid, ['_csrf' => $tok, 'id' => $uid, 'from_list' => 1, 'list' => 'users', 'back' => '?q=ZZ+Window', 'roll_no' => "ZZW-$tag",
        'name' => 'ZZ Clash', 'account_type' => 'user', 'is_active' => 1, 'password_choice' => 'keep']);
    check('users: a refusal goes back to the Users list', $r['code'] === 302 && str_contains($r['loc'], 'users.php?q=ZZ+Window'), $r['loc']);
    $back = http($jar, 'admin/users.php?q=ZZ+Window', null, true)['body'];
    check('users: the Edit window comes back open, with the reason and what was typed', preg_match('#<dialog class="pp pp-stu" id="pp-stu-edit" aria-labelledby="pp-stu-title" open>.*?notice-error.*?value="ZZ Clash"#s', $back) === 1);
    $r = http($jar, 'admin/student_edit.php?id=' . $uid, ['_csrf' => $tok, 'id' => $uid, 'from_list' => 1, 'list' => 'nowhere', 'back' => '', 'roll_no' => "ZZW-{$tag}U",
        'name' => 'ZZ Window User', 'account_type' => 'user', 'is_active' => 1, 'password_choice' => 'keep']);
    check('a list that is not one of the two goes to the Students list', $r['code'] === 302 && str_contains($r['loc'], 'students.php'), $r['loc']);

    // The full page as before.
    $page = http($jar, 'admin/student_edit.php?id=' . $sid, null, true)['body'];
    check('the full page draws the same fields', str_contains($page, 'id="s-roll"') && str_contains($page, 'class="sa-cols"') && str_contains($page, 'Details'));
    $r = http($jar, 'admin/student_edit.php?id=' . $sid, ['_csrf' => csrf($page), 'id' => $sid, 'roll_no' => "ZZW-$tag", 'name' => 'ZZ Page Save',
        'account_type' => 'student', 'is_active' => 1, 'password_choice' => 'keep']);
    check('a save from the full page stays on it', $r['code'] === 302 && str_contains($r['loc'], 'student_edit.php?id=' . $sid) && Db::value('SELECT name FROM students WHERE id = ?', [$sid]) === 'ZZ Page Save', $r['loc']);
} finally {
    foreach (Db::all('SELECT id FROM students WHERE roll_no LIKE ?', ["ZZW-$tag%"]) as $row) {
        Db::run('DELETE FROM student_batches WHERE student_id = ?', [$row['id']]);
        Db::run('DELETE FROM staff_data_views WHERE student_id = ?', [$row['id']]);
        Db::run('DELETE FROM students WHERE id = ?', [$row['id']]);
    }
    if ($admin) {
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ? OR username_tried = ?', [$admin, "zz_sw_$tag"]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_sw_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$admin]);
    }
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
