<?php
// One sign-in and one sign-up (1.63.0): signin.php and signup.php send the
// visitor to the tab asked for, else the first open; each tab page carries
// the bar of the tabs open, and only those (Parents, Teacher users, student
// sign-in, sign-up switched on and off); with one tab there is no bar; the
// teacher page's ?new=1 is the sign-up tab; the homepage offers Sign in,
// Create an account and the guest's way; the public menu and footer have one
// Sign in; the old addresses still open; and a student, a parent and a
// teacher user still sign in through their tab. Puts every setting back and
// removes what it made.
//
//     php tools/test_signin_tabs.php

declare(strict_types=1);

require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';

const BASE = 'http://localhost/pn-mcq/';
$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
}
function http(string $jar, string $p, $post = null): array
{
    $c = curl_init(BASE . $p);
    if (is_array($post)) {
        $post = http_build_query(captcha_add($jar, $p, $post));
    }
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1,
        CURLOPT_HTTPHEADER => ['Accept: text/html', 'Sec-Fetch-Dest: document']]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, $post);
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
function lastCode(string $to): string
{
    $files = glob(Mailer::outboxDir() . '/*_' . preg_replace('/[^a-z0-9.@_-]/i', '_', $to) . '.eml') ?: [];
    sort($files);
    $f = end($files);
    if (!$f) return '';
    $raw = (string)file_get_contents($f);
    if (preg_match('/text\/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n([A-Za-z0-9+\/=\r\n]+)/', $raw, $m)) {
        $raw = base64_decode(preg_replace('/\s+/', '', $m[1]));
    }
    return preg_match('/\b(\d{6})\b/', $raw, $m) ? $m[1] : '';
}
/** The tab labels on a page, and the one marked current. */
function tabs(string $body): array
{
    preg_match_all('#<a class="entry-tab" href="[^"]*"( aria-current="page")?>([^<]+)</a>#', $body, $m, PREG_SET_ORDER);
    $all = [];
    $cur = '';
    foreach ($m as $x) {
        $all[] = $x[2];
        if ($x[1] !== '') {
            $cur = $x[2];
        }
    }
    return [$all, $cur];
}
function set(string $k, ?string $v): void
{
    if ($v === null) {
        // Not saved before the run: take it off again, so the default stands.
        Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]);
    } else {
        set_setting($k, $v);
    }
    settings_cache(true);
}

$keys = ['student_login', 'student_signup', 'feature_parents', 'tutors_enabled'];
$saved = [];
foreach ($keys as $k) {
    $saved[$k] = get_setting($k);
}
$jar = (string)tempnam(sys_get_temp_dir(), 'st');
$tag = substr(str_shuffle('abcdefghijklmnopqrstuvwxyz'), 0, 6);
$roll = 'ZZTAB' . strtoupper($tag);
$pw = 'Tabs#pass12';
$parentMail = "zz.tabs.parent.$tag@example.com";
$tutorMail = "zz.tabs.tutor.$tag@example.com";
$sid = 0;

$clean = static function () use (&$sid, $roll, $parentMail, $tutorMail): void {
    if ($p = Guardian::byEmail($parentMail)) {
        Db::run('DELETE FROM parent_students WHERE parent_id = ?', [(int)$p['id']]);
        Db::run('DELETE FROM parents WHERE id = ?', [(int)$p['id']]);
    }
    if ($t = Tutor::byEmail($tutorMail)) {
        Db::run('DELETE FROM tutors WHERE id = ?', [(int)$t['id']]);
    }
    foreach ([$parentMail, $tutorMail] as $m) {
        Db::run('DELETE FROM otp_codes WHERE target = ?', [$m]);
        Db::run('DELETE FROM consents WHERE email = ?', [$m]);
        Db::run('DELETE FROM mail_queue WHERE to_email = ?', [$m]);
        foreach (glob(Mailer::outboxDir() . '/*_' . preg_replace('/[^a-z0-9.@_-]/i', '_', $m) . '.eml') ?: [] as $f) {
            @unlink($f);
        }
    }
    $id = $sid ?: (int)Db::value('SELECT id FROM students WHERE roll_no = ?', [$roll]);
    if ($id) {
        Db::run('DELETE FROM parent_students WHERE student_id = ?', [$id]);
        foreach (['consents', 'student_logins', 'student_sessions', 'student_batches'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM login_attempts WHERE username = ?', [$roll]);
};

try {
    $clean();
    access_open();

    // ---- everything on --------------------------------------------------------------------------
    set('student_login', 'optional');
    set('student_signup', '1');
    set('feature_parents', '1');
    set('tutors_enabled', '1');
    check('the four ways are open on this machine', Tutor::on() && Guardian::on() && Student::signupOpen(),
        'tutors ' . var_export(Tutor::on(), true) . ', signup ' . var_export(Student::signupOpen(), true));

    $r = http($jar, 'signin');
    check('signin opens the Student tab first', $r['code'] === 302 && str_ends_with($r['loc'], 'student/login.php'), $r['loc']);
    $r = http($jar, 'signin?as=parent');
    check('signin?as=parent opens the Parent tab', str_ends_with($r['loc'], 'parent/login.php'), $r['loc']);
    $r = http($jar, 'signin?as=teacher');
    check('signin?as=teacher opens the Teacher tab', str_ends_with($r['loc'], 'tutor/login.php'), $r['loc']);
    $r = http($jar, 'signin?as=staff');
    check('an unknown tab falls back to the first', str_ends_with($r['loc'], 'student/login.php'), $r['loc']);
    $r = http($jar, 'signin.php');
    check('signin.php works too', str_ends_with($r['loc'], 'student/login.php'), $r['loc']);
    $r = http($jar, 'signup');
    check('signup opens the Student account tab', str_ends_with($r['loc'], 'student/signup.php'), $r['loc']);
    $r = http($jar, 'signup?as=teacher');
    check('signup?as=teacher opens the teacher page as sign-up', str_ends_with($r['loc'], 'tutor/login.php?new=1'), $r['loc']);

    $pages = [
        'student/login.php'     => [['Student', 'Parent', 'Teacher'], 'Student'],
        'parent/login.php'      => [['Student', 'Parent', 'Teacher'], 'Parent'],
        'tutor/login.php'       => [['Student', 'Parent', 'Teacher'], 'Teacher'],
        'student/signup.php'    => [['Student account', 'Teacher account'], 'Student account'],
        'tutor/login.php?new=1' => [['Student account', 'Teacher account'], 'Teacher account'],
    ];
    foreach ($pages as $p => [$want, $cur]) {
        $b = http($jar, $p);
        [$all, $now] = tabs($b['body']);
        check("$p: tabs " . implode(', ', $want) . ", on $cur", $b['code'] === 200 && $all === $want && $now === $cur, $b['code'] . ' ' . json_encode([$all, $now]));
    }
    $t = http($jar, 'tutor/login.php?new=1')['body'];
    check('the teacher sign-up tab is worded for a new account', str_contains($t, 'Create a teacher account') && str_contains($t, 'name="email"'));
    $t = http($jar, 'tutor/login.php')['body'];
    check('the Teacher tab says it is for teachers, and points the institute\'s own to the staff sign-in',
        str_contains($t, 'For teachers') && str_contains($t, 'Staff sign-in') && str_contains($t, '/login.php'));
    check('the panel beside the Teacher tab is about papers', str_contains($t, 'Test papers from our question bank'));
    $pl = http($jar, 'parent/login.php')['body'];
    check('the panel beside the Parent tab is about the child', str_contains($pl, 'Follow your child'));
    $sl = http($jar, 'student/login.php')['body'];
    check('the Student tab keeps the guest\'s way and sign-up, and drops the separate parent line',
        str_contains($sl, 'Continue as a guest') && str_contains($sl, 'student/signup.php') && !str_contains($sl, 'A parent?'));
    $su = http($jar, 'student/signup.php')['body'];
    check('sign-up tells a parent there is no form for them', str_contains($su, 'There is no form for you') && str_contains($su, 'parent/login.php'));

    // The homepage: Sign in, Create an account, the guest's way; one Sign in in the menu and footer.
    $h = http($jar, '')['body'];
    check('the homepage offers Sign in, Create an account and the guest\'s way', str_contains($h, 'How do you want to start?')
        && str_contains($h, 'Students, parents and teachers: one page, a tab for each.')
        && str_contains($h, '>Create an account<') && str_contains($h, 'student/info.php'));
    check('the old choices are gone', !str_contains($h, 'Sign in as a student') && !str_contains($h, 'Sign in to my account')
        && !str_contains($h, 'student/login.php?as='));
    check('a parent is pointed to their tab', str_contains($h, 'signin?as=parent'));
    $faq = http($jar, 'faq')['body'];
    check('public pages: one Sign in, and Create an account', substr_count($faq, 'href="/pn-mcq/signin"') >= 2
        && str_contains($faq, 'href="/pn-mcq/signup"') && !str_contains($faq, 'Student sign-in') && !str_contains($faq, '>Parent sign-in<'));

    // ---- some ways closed ------------------------------------------------------------------------
    set('tutors_enabled', '0');
    [$all] = tabs(http($jar, 'student/login.php')['body']);
    check('teacher users off: no Teacher tab', $all === ['Student', 'Parent'], json_encode($all));
    check('and signin?as=teacher falls back to Student', str_ends_with(http($jar, 'signin?as=teacher')['loc'], 'student/login.php'));
    [$all] = tabs(http($jar, 'student/signup.php')['body']);
    check('one way to sign up: no bar on the sign-up page', $all === [], json_encode($all));
    check('the homepage names students and parents', str_contains(http($jar, '')['body'], 'Students and parents: one page, a tab for each.'));

    set('feature_parents', '0');
    [$all] = tabs(http($jar, 'student/login.php')['body']);
    check('students alone: no bar', $all === [], json_encode($all));
    check('the homepage worded for students alone', str_contains(http($jar, '')['body'], 'With your roll number or email, and your password.'));

    set('student_signup', '0');
    $r = http($jar, 'signup');
    check('nothing to sign up for: signup sends to sign in', str_ends_with($r['loc'], '/signin'), $r['loc']);
    $h = http($jar, '')['body'];
    check('and the homepage offers no Create an account', !str_contains($h, '>Create an account<') && !str_contains($h, 'href="/pn-mcq/signup"'));

    set('feature_parents', '1');
    set('student_login', 'off');
    $r = http($jar, 'signin');
    check('student sign-in off: signin opens the Parent tab', str_ends_with($r['loc'], 'parent/login.php'), $r['loc']);
    set('feature_parents', '0');
    $r = http($jar, 'signin');
    check('nothing to sign in to: signin sends to the guest form', str_ends_with($r['loc'], 'student/info.php'), $r['loc']);
    $h = http($jar, '')['body'];
    check('and the homepage offers the guest\'s way alone', !str_contains($h, 'href="/pn-mcq/signin"') && str_contains($h, 'student/info.php'));

    // ---- each tab still signs in ---------------------------------------------------------------
    foreach ($keys as $k) {
        set($k, $saved[$k]);
    }
    set('student_login', 'optional');
    set('feature_parents', '1');
    set('tutors_enabled', '1');
    $sid = Student::save(0, ['roll_no' => $roll, 'name' => 'Tabs Student', 'is_active' => 1], $pw);
    consent_ok($sid);
    $sj = (string)tempnam(sys_get_temp_dir(), 'ss');
    $lg = http($sj, 'student/login.php');
    $r = http($sj, 'student/login.php', ['_csrf' => csrf($lg['body']), 'roll_no' => $roll, 'password' => $pw]);
    check('a student signs in on the Student tab', str_contains($r['loc'], 'home.php'), $r['loc']);
    @unlink($sj);

    $pid = Db::insert('parents', ['name' => 'Tabs Parent', 'email' => $parentMail, 'phone' => null, 'created_by' => 1]);
    Db::insert('parent_students', ['parent_id' => $pid, 'student_id' => $sid, 'relation' => 'mother', 'source' => 'staff', 'confirmed_at' => date('Y-m-d H:i:s')]);
    $pj = (string)tempnam(sys_get_temp_dir(), 'sp');
    $lg = http($pj, 'parent/login.php');
    http($pj, 'parent/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'email', 'email' => $parentMail]);
    $cp = http($pj, 'parent/login.php');
    $r = http($pj, 'parent/login.php', ['_csrf' => csrf($cp['body']), 'step' => 'code', 'code' => lastCode($parentMail)]);
    check('a parent signs in on the Parent tab', $pid > 0 && str_contains($r['loc'], 'parent/index.php'), $r['loc']);
    @unlink($pj);

    $tj = (string)tempnam(sys_get_temp_dir(), 'su');
    $lg = http($tj, 'tutor/login.php?new=1');
    http($tj, 'tutor/login.php?new=1', ['_csrf' => csrf($lg['body']), 'step' => 'email', 'email' => $tutorMail]);
    $cp = http($tj, 'tutor/login.php');
    $r = http($tj, 'tutor/login.php', ['_csrf' => csrf($cp['body']), 'step' => 'code', 'code' => lastCode($tutorMail)]);
    check('a new teacher from the Teacher account tab goes on to make the account', str_contains($r['loc'], 'tutor/signup.php'), $r['loc']);
    @unlink($tj);
} finally {
    foreach ($keys as $k) {
        set($k, $saved[$k]);
    }
    $clean();
    @unlink($jar);
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
