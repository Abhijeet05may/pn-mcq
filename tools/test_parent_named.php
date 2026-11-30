<?php
// A parent named by the student (migration 084): the agreement form asks for
// the parent's email and mobile apart (either is enough); a student under 18
// who signs up with a parent's email gets that parent an account to confirm,
// which shows the parent nothing and brings them no alert until they sign in
// with the code and confirm (a missing tick refused; their agreement kept,
// the child's own untouched); "Not my child" takes the link off (and the
// account with it when it is the last); a mobile typed on the parent sign-in
// is answered plainly; the student adds and takes off their own parents on
// the Profile (a limit a day; one the institute added stays); staff see who
// joined them and confirm by adding the same email; re-agreeing joins one
// too; parents switched off fall back to the notice. Removes everything it
// made, and puts settings back.
//
//     php tools/test_parent_named.php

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
/** A page, following the redirect to the person's own address (lib/RoleUrl.php). */
function page(string $jar, string $p): array
{
    $r = http($jar, $p);
    if ($r['code'] === 302 && $r['loc'] !== '' && str_contains($r['loc'], basename((string)parse_url($p, PHP_URL_PATH)))) {
        $loc = $r['loc'];
        $path = str_starts_with($loc, 'http') ? (string)parse_url($loc, PHP_URL_PATH) . (parse_url($loc, PHP_URL_QUERY) ? '?' . parse_url($loc, PHP_URL_QUERY) : '') : $loc;
        // BASE_URL is worked out from the request, so on the command line the folder comes from BASE.
        $r = http($jar, ltrim((string)preg_replace('#^' . preg_quote(rtrim((string)parse_url(BASE, PHP_URL_PATH), '/'), '#') . '/?#', '', $path), '/'));
    }
    return $r;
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
function outbox(string $to): array
{
    return glob(Mailer::outboxDir() . '/*_' . preg_replace('/[^a-z0-9.@_-]/i', '_', $to) . '.eml') ?: [];
}
/** A parent signs in with the code; returns where the code sent them. */
function parentIn(string $jar, string $email): string
{
    $lg = http($jar, 'parent/login.php');
    http($jar, 'parent/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'email', 'email' => $email]);
    $cp = http($jar, 'parent/login.php');
    return http($jar, 'parent/login.php', ['_csrf' => csrf($cp['body']), 'step' => 'code', 'code' => lastCode($email)])['loc'];
}

if (MAIL_CRED !== null || APP_ENV !== 'development') {
    echo "This test needs a development machine with no mail in the credentials file.\n";
    exit(1);
}
check('migration 084 has run here', Guardian::confirmReady());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
// Names hold letters only (lib/Validate.php): the tag's digits become letters there.
$NM = strtr($TAG, '0123456789', 'GHIJKLMNOP');
$pw = 'Zz#' . bin2hex(random_bytes(4));
$kid = "zz.pn.kid.$tag@example.com";
$mum = "zz.pn.mum.$tag@example.com";
$mails = [$kid, $mum];
$mail = static function (string $who) use ($tag, &$mails): string {
    $m = "zz.pn.$who.$tag@example.com";
    $mails[] = $m;
    return $m;
};
$students = [];
$staff = [];
$jars = [];
$jar = static function () use (&$jars): string {
    $j = (string)tempnam(sys_get_temp_dir(), 'pn');
    $jars[] = $j;
    return $j;
};
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'student_login', 'student_signup', 'google_signin', 'guest_verify', 'feature_parents', 'mail_driver', 'mail_host'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('student_login', 'optional');
set_setting('student_signup', '1');
set_setting('google_signin', '0');
set_setting('guest_verify', 'off');
set_setting('feature_parents', '1');
set_setting('mail_driver', 'smtp');
set_setting('mail_host', '');
settings_cache(true);

try {
    // ---- the agreement form: email and mobile apart ----------------------------------------------
    $e = [];
    $g = Consent::fromPost(['agree' => '1', 'age' => 'guardian', 'guardian' => 'A.B@Example.com'], $e);
    check('an email alone is enough', $g && !$e && $g['guardian_email'] === 'a.b@example.com' && $g['guardian'] === 'a.b@example.com' && $g['guardian_phone'] === null);
    $g = Consent::fromPost(['agree' => '1', 'age' => 'guardian', 'guardian' => '', 'guardian_phone' => '9876543210'], $e);
    check('a mobile alone is enough', $g && !$e && $g['guardian_phone'] === '9876543210' && $g['guardian_email'] === null);
    $g = Consent::fromPost(['agree' => '1', 'age' => 'guardian', 'guardian' => 'a@b.co', 'guardian_phone' => '9876543210'], $e);
    check('both are kept together for the record', $g && $g['guardian'] === 'a@b.co, 9876543210');
    $g = Consent::fromPost(['agree' => '1', 'age' => 'guardian', 'guardian' => '9876543210'], $e);
    check('a mobile in the email box (the old form) is taken as the mobile', $g && $g['guardian_phone'] === '9876543210' && $g['guardian_email'] === null);
    $e = [];
    check('neither: asked for one', Consent::fromPost(['agree' => '1', 'age' => 'guardian'], $e) === null && str_contains($e['guardian'] ?? '', 'email or 10-digit mobile'));
    $e = [];
    check('a bad mobile is refused', Consent::fromPost(['agree' => '1', 'age' => 'guardian', 'guardian_phone' => '12345'], $e) === null && isset($e['guardian_phone']));
    $e = [];
    check('18 or over asks for no parent', ($g = Consent::fromPost(['agree' => '1', 'age' => 'adult', 'guardian' => 'x@y.co'], $e)) && $g['guardian'] === null);
    check('a record is read back into its parts', Consent::guardianParts('a@b.co, 9876543210') === ['email' => 'a@b.co', 'phone' => '9876543210']
        && Consent::guardianParts('9876543210') === ['email' => null, 'phone' => '9876543210'] && Consent::guardianParts(null) === ['email' => null, 'phone' => null]);

    // ---- sign-up under 18 with a parent's email --------------------------------------------------
    $sj = $jar();
    $h = http($sj, 'student/signup.php')['body'];
    check('sign-up asks for the parent\'s email and mobile apart, and says what the email is for',
        str_contains($h, 'name="guardian"') && str_contains($h, 'name="guardian_phone"') && str_contains($h, 'your parent signs in with it'));
    $r = http($sj, 'student/signup.php', ['_csrf' => csrf($h), 'name' => "ZZ Kid $NM", 'email' => $kid, 'phone' => '', 'password' => $pw, 'password_confirm' => $pw,
        'age' => 'guardian', 'guardian' => strtoupper($mum), 'guardian_phone' => '9811122233']);
    check('a code is sent to the student first', str_contains($r['loc'], 'verify.php') && !Guardian::byEmail($mum), $r['loc']);
    $v = http($sj, 'student/verify.php');
    $r = http($sj, 'student/verify.php', ['_csrf' => csrf($v['body']), 'code' => lastCode($kid)]);
    $kidId = (int)Db::value('SELECT id FROM students WHERE email = ?', [$kid]);
    $students[] = $kidId;
    check('the account is made', $kidId > 0 && str_contains($r['loc'], 'home.php'), $r['loc']);
    $p = Guardian::byEmail($mum);
    $link = $p ? Db::one('SELECT * FROM parent_students WHERE parent_id = ? AND student_id = ?', [(int)$p['id'], $kidId]) : null;
    check('the parent gets an account, joined to the child as theirs to confirm', $p && $link && $link['source'] === 'student' && $link['confirmed_at'] === null
        && $p['phone'] === '9811122233' && $p['created_by'] === null && $p['name'] === "Parent of ZZ Kid $NM");
    $pid = (int)($p['id'] ?? 0);
    $c = Db::one("SELECT * FROM consents WHERE student_id = ? AND context = 'signup' ORDER BY id DESC LIMIT 1", [$kidId]);
    check('the child\'s agreement keeps both the email and the mobile they gave', $c && $c['age_basis'] === 'guardian' && $c['guardian_contact'] === "$mum, 9811122233");
    check('the plain notice is not sent as well', !outbox($mum));
    check('until they confirm the parent sees nothing and gets no alert', !Guardian::children($pid) && count(Guardian::pending($pid)) === 1
        && !Guardian::emailsOf($kidId) && !Guardian::parentsOf($kidId) && !Guardian::ofStudents([$kidId]));
    check('but the email may sign in, to confirm', Guardian::canSignIn($mum));
    check('the staff list says the child waits for the parent', str_contains(implode('|', array_column(Guardian::all("ZZ Kid $NM"), 'children')), "ZZ Kid $NM (waiting for the parent)"));

    Notify::$allowExampleDomains = true;
    Db::run("DELETE FROM mail_queue WHERE kind = 'parent_added' AND to_email = ?", [$mum]);
    Notify::parentAdded($mum, "ZZ Kid $NM", $kidId);
    Notify::parentAdded($mum, "ZZ Kid $NM", $kidId);
    $q = Db::all("SELECT * FROM mail_queue WHERE kind = 'parent_added' AND to_email = ?", [$mum]);
    Notify::$allowExampleDomains = false;
    check('the parent\'s email is queued once, says how to sign in and how to say no', count($q) === 1 && str_contains((string)$q[0]['body_text'], 'parent/login.php')
        && str_contains((string)$q[0]['body_text'], 'Not my child') && str_contains((string)$q[0]['subject'], "ZZ Kid $NM"));

    // ---- the parent signs in -------------------------------------------------------------------------
    $pj = $jar();
    $lg = http($pj, 'parent/login.php');
    check('the sign-in page says which email to use', str_contains($lg['body'], 'the email your child gave') && str_contains($lg['body'], 'inputmode="email"'));
    $r = http($pj, 'parent/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'email', 'email' => '98111 22233']);
    check('a mobile number is answered plainly, with no code', str_contains($r['body'], 'Signing in with a mobile number is not available yet')
        && !Db::value("SELECT 1 FROM otp_codes WHERE target LIKE '%9811122233%'"));
    $loc = parentIn($pj, $mum);
    check('the code takes them to confirm their child first', str_contains($loc, 'parent/confirm.php'), $loc);
    check('their pages wait for it', str_contains(http($pj, 'parent/index.php')['loc'], 'parent/confirm.php') && str_contains(http($pj, 'parent/account.php')['loc'], 'parent/confirm.php'));
    $cf = http($pj, 'parent/confirm.php');
    check('the confirm page names the child and shows nothing else of theirs', $cf['code'] === 200 && str_contains($cf['body'], "ZZ Kid $NM")
        && str_contains($cf['body'], 'Yes, this is my child') && str_contains($cf['body'], 'Not my child') && !str_contains($cf['body'], 'parent/inbox.php'));
    $r = http($pj, 'parent/confirm.php', ['_csrf' => csrf($cf['body']), 'student' => $kidId, 'action' => 'confirm', 'name' => 'ZZ Mum', 'relation' => 'mother']);
    check('without the tick, nothing is confirmed', str_contains($r['body'], 'Please tick the box') && count(Guardian::pending($pid)) === 1);
    $consentBefore = Db::value('SELECT consent_at FROM students WHERE id = ?', [$kidId]);
    $r = http($pj, 'parent/confirm.php', ['_csrf' => csrf($r['body']), 'student' => $kidId, 'action' => 'confirm', 'name' => 'ZZ Mum', 'relation' => 'mother', 'agree' => '1']);
    check('with it, they go to their child\'s page', str_contains($r['loc'], 'parent/index.php?child=' . $kidId), $r['loc']);
    $link = Db::one('SELECT * FROM parent_students WHERE parent_id = ? AND student_id = ?', [$pid, $kidId]);
    check('the link is confirmed, with their name and relation', $link && $link['confirmed_at'] !== null && $link['relation'] === 'mother'
        && Guardian::find($pid)['name'] === 'ZZ Mum' && count(Guardian::children($pid)) === 1 && count(Guardian::emailsOf($kidId)) === 1);
    $pc = Db::one("SELECT * FROM consents WHERE context = 'parent' AND student_id = ? ORDER BY id DESC LIMIT 1", [$kidId]);
    check('the parent\'s own agreement is kept, for that child', $pc && $pc['email'] === $mum && $pc['name'] === 'ZZ Mum' && $pc['version'] === Privacy::VERSION && $pc['ip_address'] !== '');
    check('the child\'s own agreement is not touched by it', Db::value('SELECT consent_at FROM students WHERE id = ?', [$kidId]) === $consentBefore);
    $dash = http($pj, 'parent/index.php');
    check('the parent now sees the child', $dash['code'] === 200 && str_contains($dash['body'], "ZZ Kid $NM") && !str_contains($dash['body'], 'named you as their parent'));
    check('the download says what they confirmed', str_contains(http($pj, 'parent/account.php?download=1')['body'], "ZZ Kid $NM"));

    // ---- the student's Profile -----------------------------------------------------------------------------
    $pf = page($sj, 'student/profile.php');
    check('the Profile has the Parent tab: confirmed, added by the student, the email hidden', $pf['code'] === 200 && str_contains($pf['body'], 'data-tab="parent"')
        && str_contains($pf['body'], 'ZZ Mum') && str_contains($pf['body'], 'confirmed') && str_contains($pf['body'], 'added by you')
        && str_contains($pf['body'], e(Guardian::maskEmail($mum))) && !str_contains($pf['body'], $mum), $pf['code'] . ' ' . $pf['loc'] . ' ' . (str_contains($pf['body'], 'data-tab="parent"') ? 'tab' : 'notab') . ' ' . (str_contains($pf['body'], $mum) ? 'FULLMAIL' : ''));
    $dad = $mail('dad');
    $r = http($sj, 'student/profile.php', ['_csrf' => csrf($pf['body']), 'action' => 'parent_add', 'email' => $dad, 'phone' => '']);
    $dadP = Guardian::byEmail($dad);
    check('a student adds a parent from the Profile, as theirs to confirm', $dadP && count(Guardian::pending((int)$dadP['id'])) === 1 && str_contains($r['loc'], 'profile.php'), $r['loc']);
    $r = http($sj, 'student/profile.php', ['_csrf' => csrf($pf['body']), 'action' => 'parent_add', 'email' => $dad]);
    check('the same parent twice is refused', str_contains($r['body'], 'already added'));
    $pf = page($sj, 'student/profile.php');
    check('the Profile says the new one waits', str_contains($pf['body'], 'Waiting for them to sign in and confirm'));
    $r = http($sj, 'student/profile.php', ['_csrf' => csrf($pf['body']), 'action' => 'parent_remove', 'parent_id' => (int)$dadP['id']]);
    check('the student takes off a parent they added; alone, its account goes', !Guardian::byEmail($dad) && str_contains($r['loc'], 'profile.php'));
    foreach (['two', 'three'] as $w) {
        http($sj, 'student/profile.php', ['_csrf' => csrf($pf['body']), 'action' => 'parent_add', 'email' => $mail($w)]);
    }
    $four = $mail('four');
    $r = http($sj, 'student/profile.php', ['_csrf' => csrf($pf['body']), 'action' => 'parent_add', 'email' => $four]);
    check('at most ' . Guardian::STUDENT_ADDS_PER_DAY . ' a day', str_contains($r['body'], 'You can add another tomorrow') && !Guardian::byEmail($four));

    // ---- staff ---------------------------------------------------------------------------------------------
    $staff['ad'] = Db::insert('admin_users', ['username' => "zz_pn_ad_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ pn ad', 'role' => ROLE_ADMIN]);
    $aj = $jar();
    $h = http($aj, 'login.php')['body'];
    http($aj, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_pn_ad_$tag", 'password' => $pw]);
    $se = http($aj, 'admin/student_edit.php?id=' . $kidId);
    check('the student\'s page says who joined each parent and who waits', str_contains($se['body'], 'Named by the student; the parent confirmed')
        && str_contains($se['body'], 'pill pill-warn">Waiting'));
    check('and what the student gave when agreeing', str_contains($se['body'], "$mum, 9811122233"));
    $two = "zz.pn.two.$tag@example.com";
    http($aj, 'admin/student_edit.php?id=' . $kidId, ['_csrf' => csrf($se['body']), 'action' => 'parent_add', 'name' => 'ZZ Two Real', 'email' => $two, 'relation' => 'father']);
    $twoP = Guardian::byEmail($two);
    check('staff adding the same email confirm it for the parent', $twoP && !Guardian::pending((int)$twoP['id']) && count(Guardian::children((int)$twoP['id'])) === 1
        && $twoP['name'] === 'ZZ Two Real' && (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'parent.confirm' AND staff_id = ?", [$staff['ad']]));
    $inst = $mail('inst');
    http($aj, 'admin/student_edit.php?id=' . $kidId, ['_csrf' => csrf($se['body']), 'action' => 'parent_add', 'name' => 'ZZ Inst', 'email' => $inst, 'relation' => 'guardian']);
    $instP = Guardian::byEmail($inst);
    $il = $instP ? Db::one('SELECT * FROM parent_students WHERE parent_id = ?', [(int)$instP['id']]) : null;
    check('a parent the institute adds is theirs and confirmed at once', $il && $il['source'] === 'staff' && $il['confirmed_at'] !== null);
    $pf = page($sj, 'student/profile.php');
    $r = http($sj, 'student/profile.php', ['_csrf' => csrf($pf['body']), 'action' => 'parent_remove', 'parent_id' => (int)$instP['id']]);
    check('the student cannot take off one the institute added', str_contains($r['body'], 'Only a parent you added yourself') && Guardian::byEmail($inst));
    check('and the Profile says the institute added them, with no button', str_contains($pf['body'], 'added by the institute'));

    // ---- "Not my child" ---------------------------------------------------------------------------------------
    $three = "zz.pn.three.$tag@example.com";
    $tj = $jar();
    check('a parent who has confirmed nothing signs in to the confirm page', str_contains(parentIn($tj, $three), 'parent/confirm.php'));
    $cf = http($tj, 'parent/confirm.php');
    $r = http($tj, 'parent/confirm.php', ['_csrf' => csrf($cf['body']), 'student' => $kidId, 'action' => 'decline']);
    check('"Not my child": the link and the account go, and they are signed out', !Guardian::byEmail($three) && str_contains($r['loc'], 'parent/login.php')
        && str_contains(http($tj, 'parent/index.php')['loc'], 'parent/login.php'));
    // A parent with another child keeps the account.
    $sib = Student::save(0, ['roll_no' => "ZZPN{$TAG}S", 'name' => "ZZ Sib $NM", 'is_active' => 1], $pw);
    $students[] = $sib;
    consent_ok($sib);
    check('a brother or sister names the same parent: joined to the same account', Guardian::fromStudent($sib, $mum) && count(Guardian::pending($pid)) === 1);
    $dash = http($pj, 'parent/index.php');
    check('the parent is told on every page that a child waits', str_contains($dash['body'], "ZZ Sib $NM has") && str_contains($dash['body'], 'parent/confirm.php'));
    $cf = http($pj, 'parent/confirm.php');
    http($pj, 'parent/confirm.php', ['_csrf' => csrf($cf['body']), 'student' => $sib, 'action' => 'decline']);
    check('declining one keeps the account and the other child', Guardian::byEmail($mum) && count(Guardian::children($pid)) === 1 && !Guardian::pending($pid));
    $r = http($pj, 'parent/confirm.php', ['_csrf' => csrf($cf['body']), 'student' => $kidId, 'action' => 'confirm', 'name' => 'ZZ Mum', 'agree' => '1']);
    check('a child already confirmed cannot be confirmed again', !Db::value("SELECT COUNT(*) > 1 FROM consents WHERE context = 'parent' AND student_id = ?", [$kidId]));

    // ---- agreeing again joins a parent ---------------------------------------------------------------------------
    $re = Student::save(0, ['roll_no' => "ZZPN{$TAG}R", 'name' => "ZZ Re $NM", 'is_active' => 1], $pw);
    $students[] = $re;
    Db::update('students', ['consent_version' => '2000-01-01'], 'id = ?', [$re]);
    $rj = $jar();
    $h = http($rj, 'student/login.php')['body'];
    http($rj, 'student/login.php', ['_csrf' => csrf($h), 'roll_no' => "ZZPN{$TAG}R", 'identifier' => "ZZPN{$TAG}R", 'password' => $pw]);
    $cp = page($rj, 'student/consent.php');
    check('an account agreeing again is asked for the parent the same way', $cp['code'] === 200 && str_contains($cp['body'], 'name="guardian_phone"'), (string)$cp['code']);
    $reMum = $mail('remum');
    http($rj, 'student/consent.php', ['_csrf' => csrf($cp['body']), 'age' => 'guardian', 'guardian' => $reMum]);
    $rp = Guardian::byEmail($reMum);
    check('and the parent it names is joined to confirm', $rp && count(Guardian::pending((int)$rp['id'])) === 1);

    // ---- a guest, and parents switched off ------------------------------------------------------------------------
    $gMum = $mail('gmum');
    Consent::record(['name' => 'ZZ Guest', 'email' => $mail('guest')], 'guest', ['age' => 'guardian', 'guardian' => $gMum, 'guardian_email' => $gMum, 'guardian_phone' => null]);
    check('a guest\'s parent gets the notice, never an account', !Guardian::byEmail($gMum) && count(outbox($gMum)) === 1);
    set_setting('feature_parents', '0');
    settings_cache(true);
    $off = Student::save(0, ['roll_no' => "ZZPN{$TAG}O", 'name' => "ZZ Off $NM", 'is_active' => 1], $pw);
    $students[] = $off;
    $oMum = $mail('omum');
    check('parents off: nothing is joined', !Guardian::fromStudent($off, $oMum));
    Consent::record(['student_id' => $off, 'name' => "ZZ Off $NM"], 'account', ['age' => 'guardian', 'guardian' => $oMum]);
    check('and the agreement sends the notice, as before', !Guardian::byEmail($oMum) && count(outbox($oMum)) === 1);
    check('the sign-up form says only what is true then', !str_contains(http($jar(), 'student/signup.php')['body'], 'your parent signs in with it'));
    set_setting('feature_parents', '1');
    settings_cache(true);

    // ---- deleting the parent's account -------------------------------------------------------------------------------
    $cf = http($pj, 'parent/account.php');
    http($pj, 'parent/account.php', ['_csrf' => csrf($cf['body']), 'confirm' => 'DELETE']);
    check('a parent who deletes their account takes their name off their agreements', !Guardian::byEmail($mum)
        && !Db::value("SELECT 1 FROM consents WHERE context = 'parent' AND email = ?", [$mum])
        && (bool)Db::value("SELECT 1 FROM consents WHERE context = 'parent' AND student_id = ? AND withdrawn_at IS NOT NULL", [$kidId]));
} catch (Throwable $e) {
    check('no error', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($mails as $m) {
        $p = Guardian::byEmail($m);
        if ($p) {
            Db::run('DELETE FROM parent_students WHERE parent_id = ?', [(int)$p['id']]);
            Db::run('DELETE FROM parents WHERE id = ?', [(int)$p['id']]);
        }
        Db::run('DELETE FROM consents WHERE email = ? OR guardian_contact LIKE ?', [$m, $m . '%']);
        Db::run('DELETE FROM otp_codes WHERE target = ?', [$m]);
        Db::run('DELETE FROM mail_queue WHERE to_email = ?', [$m]);
        foreach (outbox($m) as $fl) {
            @unlink($fl);
        }
    }
    $students[] = (int)Db::value('SELECT id FROM students WHERE email = ?', [$kid]);
    foreach (array_unique(array_filter($students)) as $id) {
        Db::run('DELETE FROM parent_students WHERE student_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ['parentadd:' . $id]);
        Db::run('DELETE FROM mail_queue WHERE ref LIKE ?', ['%' . $id]);
        foreach (['consents', 'student_logins', 'student_sessions', 'student_batches'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    Db::run("DELETE FROM parents WHERE email LIKE ?", ["zz.pn.%.$tag@example.com"]);
    Db::run("DELETE FROM mail_queue WHERE to_email LIKE ?", ["zz.pn.%.$tag@example.com"]);
    Db::run("DELETE FROM login_attempts WHERE username LIKE ?", ["%zzpn{$tag}%"]);
    foreach ($staff as $id) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_pn_ad_$tag"]);
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    foreach ($jars as $j) {
        @unlink($j);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
