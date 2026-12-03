<?php
// The admission form on the website (migration 085, release 1.64.0):
// closed, it is not there (404, not in the sitemap); an admin opens it on
// Control access for chosen batches (an admin kept to branches only ticks
// their own); a form with a mistake keeps nothing; a good one waits for an
// email code, then becomes an application with its photo and marksheet;
// the admin reads it (bell, list, files), admits it through the desk (the
// photo and marksheet go to the student, the agreement too) or refuses it
// with a reason (emailed, files deleted); Retention deletes old forms and
// files of forms whose code never came.
// Removes everything it made, and puts settings back.
//
//     php tools/test_admission_public.php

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
/** $post: an array (files as CURLFile, sent as multipart) or null. */
function http(string $jar, string $p, ?array $post = null): array
{
    $c = curl_init(BASE . $p);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1,
        CURLOPT_HTTPHEADER => ['Accept: text/html', 'Sec-Fetch-Dest: document']]);
    if ($post !== null) {
        $multi = (bool)array_filter($post, static fn($v) => $v instanceof CURLFile);
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, $multi ? $post : http_build_query($post));
    }
    $r = (string)curl_exec($c);
    $hs = curl_getinfo($c, CURLINFO_HEADER_SIZE);
    preg_match('/^Location:\s*(\S+)/mi', substr($r, 0, $hs), $m);
    preg_match('/^Content-Type:\s*([^;\r\n]+)/mi', substr($r, 0, $hs), $t);
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => substr($r, $hs), 'loc' => $m[1] ?? '', 'type' => $t[1] ?? ''];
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
    if (!$f) {
        return '';
    }
    $raw = (string)file_get_contents($f);
    if (preg_match('/text\/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n([A-Za-z0-9+\/=\r\n]+)/', $raw, $m)) {
        $raw = base64_decode(preg_replace('/\s+/', '', $m[1]));
    }
    return preg_match('/\b(\d{6})\b/', $raw, $m) ? $m[1] : '';
}
/** Files in uploads/applications/ (not the guard files). */
function staged(): array
{
    return array_values(array_filter(glob(UPLOAD_DIR . '/applications/*.*') ?: [], static fn($p) => basename($p) !== 'index.html'));
}

check('migration 085 has run here', Admission::ready());
check('email codes can go out on this machine', Mailer::configured());

$tag = strtolower(bin2hex(random_bytes(3)));
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$batches = [];
$branch = 0;
$jars = [];
$tmp = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'admission_enabled', 'admission_public', 'admission_batches', 'feature_parents', 'branches_enabled'] as $k) {
    $saved[$k] = Db::value('SELECT setting_value FROM app_settings WHERE setting_key = ?', [$k]);
}
$stagedBefore = staged();
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('feature_parents', '1');
set_setting('admission_public', '0');
set_setting('admission_batches', '');
Features::set('admission', true);
settings_cache(true);
$email = "zz.apl.$tag@example.com";
$pEmail = "zz.aplp.$tag@example.com";

$png = (string)tempnam(sys_get_temp_dir(), 'ap');
file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
$pdf = (string)tempnam(sys_get_temp_dir(), 'ap');
file_put_contents($pdf, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n");
$php = (string)tempnam(sys_get_temp_dir(), 'ap');
file_put_contents($php, "<?php echo 'x';");
$tmp = [$png, $pdf, $php];

try {
    foreach (['ad' => ROLE_ADMIN, 'kb' => ROLE_ADMIN, 'ed' => ROLE_EDITOR] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_ap_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ ap $k", 'role' => $role]);
    }
    $me = ['id' => $staff['ad'], 'role' => ROLE_ADMIN, 'name' => 'ZZ ap ad'];
    $b1 = Batch::save(['name' => "ZZ AP1 $tag", 'is_active' => 1]);
    $b2 = Batch::save(['name' => "ZZ AP2 $tag", 'is_active' => 1]);
    $batches = [$b1, $b2];
    $sign = static function (string $k) use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'ap');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_ap_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $pub = (string)tempnam(sys_get_temp_dir(), 'ap');
    $jars[] = $pub;

    // ---- closed -----------------------------------------------------------------------------------
    check('closed, the page is not there', http($pub, 'admission')['code'] === 404);
    check('... nor in the sitemap', !str_contains(http($pub, 'sitemap.xml')['body'], '/admission<'));

    // ---- an admin opens it on Control access ------------------------------------------------------
    $ad = $sign('ad');
    $ca = http($ad, 'admin/control_access.php');
    check('Control access has the admission form', $ca['code'] === 200 && str_contains($ca['body'], 'The admission form on the website') && str_contains($ca['body'], 'name="open"'));
    http($ad, 'admin/control_access.php', ['_csrf' => csrf($ca['body']), 'action' => 'admission_public', 'open' => '1', 'batches' => [(string)$b1]]);
    settings_cache(true);
    check('the form is opened for the batch ticked', Admission::publicOn() && array_column(Admission::openBatches(), 'id') === [$b1]);
    check('one admission.public line in Staff activity', (int)Db::value("SELECT COUNT(*) FROM staff_audit WHERE action = 'admission.public' AND staff_id = ?", [$staff['ad']]) === 1);

    $form = http($pub, 'admission');
    check('open, the page is there with the ticked batch only', $form['code'] === 200 && str_contains($form['body'], "ZZ AP1 $tag") && !str_contains($form['body'], "ZZ AP2 $tag"), (string)$form['code']);
    check('... one h1, a canonical, and in the sitemap', substr_count($form['body'], '<h1') === 1 && str_contains($form['body'], 'rel="canonical"') && str_contains(http($pub, 'sitemap.xml')['body'], '/admission<'));

    // ---- mistakes keep nothing --------------------------------------------------------------------
    $base = static fn(array $over = []) => $over + [
        'batch_id' => (string)$b1, 'name' => 'Zz Apl One', 'email' => $email, 'phone' => '9876511111', 'dob' => '2010-05-06', 'gender' => 'male',
        'address' => '2 ZZ Lane', 'school' => 'ZZ High', 'class_level' => 'Class 10', 'age' => 'guardian', 'parent_name' => 'Zz Apl Parent',
        'parent_relation' => 'father', 'parent_email' => $pEmail, 'parent_phone' => '9876522222', 'agree' => '1',
    ];
    $post = static function (array $fields, array $files = []) use ($pub): array {
        $f = http($pub, 'admission');
        $fields += ['_csrf' => csrf($f['body']), 'captcha' => captcha_code($pub, 'admission')];
        return http($pub, 'admission', $fields + $files);
    };
    $photo = static fn() => ['photo' => new CURLFile($png, 'image/png', 'me.png')];
    $codes = static fn() => (int)Db::value("SELECT COUNT(*) FROM otp_codes WHERE target = ? AND purpose = 'admission'", [$email]);
    $r = http($pub, 'admission', $base(['_csrf' => csrf(http($pub, 'admission')['body']), 'captcha' => 'XXXXX']) + $photo());
    check('a wrong CAPTCHA keeps nothing', $codes() === 0 && str_contains($r['body'], 'Please check the form') && staged() == $stagedBefore);
    $r = $post($base());
    check('no photo: refused, nothing kept', $codes() === 0 && str_contains($r['body'], 'Add a recent photo') && staged() == $stagedBefore);
    $r = $post($base(), ['photo' => new CURLFile($php, 'image/jpeg', 'me.jpg')]);
    check('a PHP file named .jpg as the photo: refused', $codes() === 0 && str_contains($r['body'], 'JPG, PNG or WEBP') && staged() == $stagedBefore);
    $r = $post($base(['parent_name' => '', 'parent_email' => '', 'parent_phone' => '']) + $photo());
    check('under 18 with no parent: refused', $codes() === 0 && str_contains($r['body'], 'For a student under 18'));
    $r = $post($base(['batch_id' => (string)$b2]) + $photo());
    check('a batch not ticked: refused', $codes() === 0 && str_contains($r['body'], 'Choose the batch'));
    $r = $post($base(['agree' => '']) + $photo());
    check('no agreement: refused', $codes() === 0 && str_contains($r['body'], 'Tick the box'));
    check('... and the form keeps what was typed', str_contains($r['body'], 'value="ZZ High"'));

    // ---- a good form waits for its code -----------------------------------------------------------
    $r = $post($base() + $photo() + ['marksheet' => new CURLFile($pdf, 'application/pdf', 'marks.pdf')]);
    check('a good form goes to the code page', str_contains($r['loc'], 'student/verify.php') && $codes() === 1, $r['code'] . ' ' . $r['loc'] . ' ' . substr(strip_tags($r['body']), 0, 300));
    check('its photo and marksheet are kept, on no application yet', count(staged()) === count($stagedBefore) + 2 && !Db::value('SELECT 1 FROM admission_applications WHERE email = ?', [$email]));
    $v = http($pub, 'student/verify.php');
    check('the code page names the email', $v['code'] === 200 && str_contains($v['body'], $email) && str_contains($v['body'], 'send the form'));
    $r = http($pub, 'student/verify.php', ['_csrf' => csrf($v['body']), 'code' => '000000']);
    check('a wrong code makes nothing', !Db::value('SELECT 1 FROM admission_applications WHERE email = ?', [$email]) && str_contains($r['body'], 'notice-error'));
    $code = lastCode($email);
    $r = http($pub, 'student/verify.php', ['_csrf' => csrf($r['body']), 'code' => $code]);
    $app = Db::one('SELECT * FROM admission_applications WHERE email = ?', [$email]);
    check('the right code makes the application, waiting', $app && $app['status'] === 'waiting' && (int)$app['batch_id'] === $b1 && preg_match('/^[A-Z2-9]{8}$/', (string)$app['ref']), $code . ' ' . $r['loc']);
    $aid = (int)($app['id'] ?? 0);
    check('... with the details typed', $app && $app['dob'] === '2010-05-06' && $app['school'] === 'ZZ High' && $app['parent_email'] === $pEmail && $app['parent_relation'] === 'father');
    $files = Admission::files($aid);
    check('... and its photo and marksheet', count($files) === 2 && $files[0]['kind'] === 'photo' && $files[0]['file_ext'] === 'png' && $files[1]['file_ext'] === 'pdf');
    $con = Db::one('SELECT * FROM consents WHERE id = ?', [(int)($app['consent_id'] ?? 0)]);
    check('the agreement is kept, under 18 with the parent', $con && $con['context'] === 'admission' && $con['age_basis'] === 'guardian' && str_contains((string)$con['guardian_contact'], $pEmail));
    $done = http($pub, (string)preg_replace('#^.*?/pn-mcq/#', '', $r['loc']));
    check('the page gives the reference', str_contains($done['body'], (string)$app['ref']));
    $again = $post($base() + $photo());
    check('the same email again: already waiting', str_contains($again['body'], 'already waiting') && count(staged()) === count($stagedBefore) + 2);

    // ---- the admin reads it -----------------------------------------------------------------------
    $list = http($ad, 'admin/admission.php?tab=forms');
    check('the list shows the form, with the count', str_contains($list['body'], 'Zz Apl One') && str_contains($list['body'], 'Forms from the website (1)'));
    check('the bell says a form waits', str_contains(http($ad, 'admin/qbank/notices.php')['body'], 'Admission forms'));
    $f = http($ad, 'admin/application_file.php?id=' . (int)$files[0]['id']);
    check('the photo opens for the admin, as a picture', $f['code'] === 200 && $f['type'] === 'image/png');
    check('uploads/applications/ answers nobody', http($pub, (string)$files[0]['file_path'])['code'] === 403);
    check('an editor never opens a form\'s file', http($sign('ed'), 'admin/application_file.php?id=' . (int)$files[0]['id'])['code'] !== 200);
    $open = http($ad, 'admin/admission.php?app=' . $aid);
    check('the form opens as the desk, filled in', str_contains($open['body'], 'value="Zz Apl One"') && str_contains($open['body'], 'name="app_id" value="' . $aid . '"')
        && str_contains($open['body'], 'application_file.php?id=' . (int)$files[0]['id']));

    // ---- admitted through the desk ----------------------------------------------------------------
    $fields = ['_csrf' => csrf($open['body']), 'app_id' => (string)$aid, 'name' => 'Zz Apl One', 'email' => $email, 'phone' => '9876511111',
        'dob' => '2010-05-06', 'gender' => 'male', 'school' => 'ZZ High', 'class_level' => 'Class 10', 'address' => '2 ZZ Lane',
        'batch_id' => (string)$b1, 'admission_no' => '', 'roll_no' => '', 'admitted_on' => date('Y-m-d'),
        'relation' => 'father', 'parent_name' => 'Zz Apl Parent', 'parent_email' => $pEmail, 'parent_phone' => '9876522222', 'structure_id' => '0'];
    $r = http($ad, 'admin/admission.php', $fields);
    $s = Db::one('SELECT * FROM students WHERE email = ?', [$email]);
    $sid = (int)($s['id'] ?? 0);
    check('admitted: the account is made', $s && str_contains($r['loc'], 'admission.php'), $r['code'] . ' ' . substr(strip_tags($r['body']), 0, 300));
    check('the form\'s photo is the student\'s, copied', $s && str_starts_with((string)$s['photo'], 'uploads/students/') && is_file(APP_ROOT . '/' . $s['photo']));
    $doc = Db::one('SELECT * FROM student_documents WHERE student_id = ?', [$sid]);
    check('the marksheet is the student\'s document', $doc && $doc['kind'] === 'marksheet' && $doc['file_ext'] === 'pdf' && is_file(APP_ROOT . '/' . $doc['file_path']));
    $app = Db::one('SELECT * FROM admission_applications WHERE id = ?', [$aid]);
    check('the form is admitted, joined to the student', $app['status'] === 'admitted' && (int)$app['student_id'] === $sid && (int)$app['decided_by'] === $staff['ad']);
    check('... and its own files are gone', !Admission::files($aid) && !is_file(APP_ROOT . '/' . $files[0]['file_path']) && !is_file(APP_ROOT . '/' . $files[1]['file_path']));
    check('the agreement is the account\'s', (int)Db::value('SELECT student_id FROM consents WHERE id = ?', [(int)$app['consent_id']]) === $sid
        && Db::value('SELECT consent_version FROM students WHERE id = ?', [$sid]) === Privacy::VERSION);
    check('the audit line names the form', (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'admission.make' AND staff_id = ? AND detail LIKE ?", [$staff['ad'], '%' . $app['ref'] . '%']));
    $r = http($ad, 'admin/admission.php', ['_csrf' => csrf(http($ad, 'admin/admission.php')['body'])] + $fields);
    check('an admitted form cannot be admitted again', (int)Db::value('SELECT COUNT(*) FROM students WHERE email = ?', [$email]) === 1 && str_contains($r['body'], 'no longer waiting'));

    // ---- refused ----------------------------------------------------------------------------------
    // Made in this process, so the emails to example.com are queued and can be read.
    Notify::$allowExampleDomains = true;
    $email2 = "zz.apl2.$tag@example.com";
    $up = static function (string $src, string $name) use (&$tmp): array {
        $copy = (string)tempnam(sys_get_temp_dir(), 'ap');
        copy($src, $copy);
        $tmp[] = $copy;
        return ['name' => $name, 'tmp_name' => $copy, 'error' => UPLOAD_ERR_OK, 'size' => filesize($copy)];
    };
    $d = Admission::prepare($base(['name' => 'Zz Apl Two', 'email' => $email2, 'age' => 'adult']), ['photo' => $up($png, 'two.png')]);
    $ref2 = Admission::submit($d, $email2);
    $a2 = Db::one('SELECT * FROM admission_applications WHERE ref = ?', [$ref2]);
    $a2id = (int)$a2['id'];
    check('the applicant is emailed the reference', (bool)Db::value("SELECT 1 FROM mail_queue WHERE kind = 'admission_received' AND to_email = ? AND body_text LIKE ?", [$email2, "%$ref2%"]));
    check('... and so is the parent', (bool)Db::value("SELECT 1 FROM mail_queue WHERE kind = 'admission_received' AND to_email = ?", [$pEmail]));
    check('an adult\'s parent gets no "your ward" notice', !Db::value("SELECT 1 FROM mail_queue WHERE kind = 'parent_notice' AND to_email = ?", [$pEmail]));
    $staffTo = Notify::staffAddresses();
    check('the staff are emailed with the form\'s link', !$staffTo || (bool)Db::value("SELECT 1 FROM mail_queue WHERE kind = 'admission_staff' AND ref = ?", ['admission:' . $a2id]));
    $open = http($ad, 'admin/admission.php?app=' . $a2id);
    $r = http($ad, 'admin/admission.php?app=' . $a2id, ['_csrf' => csrf($open['body']), 'action' => 'refuse', 'app_id' => (string)$a2id, 'reason' => '']);
    check('refusing needs a reason', str_contains($r['body'], 'Give the reason') && Db::value('SELECT status FROM admission_applications WHERE id = ?', [$a2id]) === 'waiting');
    $f2 = Admission::files($a2id);
    Admission::refuse($me, $a2id, 'The batch is full.');
    $a2 = Db::one('SELECT * FROM admission_applications WHERE id = ?', [$a2id]);
    check('refused with the reason, files deleted at once', $a2['status'] === 'refused' && $a2['refuse_reason'] === 'The batch is full.' && !Admission::files($a2id) && !is_file(APP_ROOT . '/' . $f2[0]['file_path']));
    check('the applicant is emailed the reason', (bool)Db::value("SELECT 1 FROM mail_queue WHERE kind = 'admission_refused' AND to_email = ? AND body_text LIKE '%batch is full%'", [$email2]));
    check('one admission.refuse line', (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'admission.refuse' AND staff_id = ?", [$staff['ad']]));
    Notify::$allowExampleDomains = false;

    // ---- an admin kept to a branch ----------------------------------------------------------------
    set_setting('branches_enabled', '1');
    settings_cache(true);
    $branch = Db::insert('branches', ['name' => "ZZ AP Br $tag"]);
    Db::update('batches', ['branch_id' => $branch], 'id = ?', [$b2]);
    Db::insert('staff_branches', ['admin_user_id' => $staff['kb'], 'branch_id' => $branch]);
    $kb = $sign('kb');
    check('Control access is the whole institute: not theirs', http($kb, 'admin/control_access.php')['code'] === 403);
    $ca = http($kb, 'admin/admission.php?tab=forms');
    check('an admin kept to a branch sets the form on the Forms tab: their batches, not the switch', str_contains($ca['body'], "ZZ AP2 $tag") && !str_contains($ca['body'], "ZZ AP1 $tag") && !str_contains($ca['body'], 'name="open"'));
    http($kb, 'admin/admission.php?tab=forms', ['_csrf' => csrf($ca['body']), 'action' => 'admission_public', 'open' => '0', 'batches' => [(string)$b2, (string)$b1]]);
    settings_cache(true);
    check('... ticks their own batch, and leaves the rest and the switch as they were', Admission::publicOn() && array_map('intval', array_column(Admission::openBatches(), 'id')) == [$b1, $b2]);
    set_setting('branches_enabled', (string)($saved['branches_enabled'] ?? '0'));
    settings_cache(true);

    // ---- Retention --------------------------------------------------------------------------------
    @mkdir(UPLOAD_DIR . '/applications', 0755, true);
    $old = UPLOAD_DIR . '/applications/20000101_zz' . $tag . '.png';
    $new = UPLOAD_DIR . '/applications/20000101_zy' . $tag . '.png';
    copy($png, $old);
    copy($png, $new);
    touch($old, time() - 2 * 86400);
    $tmp[] = $old;
    $tmp[] = $new;
    Admission::purgeOld(date('Y-m-d H:i:s', time() - 86400));
    check('a file on no form, a day old, goes; a newer one stays', !is_file($old) && is_file($new));
    check('a recent form stays', (bool)Db::value('SELECT 1 FROM admission_applications WHERE id = ?', [$a2id]));
    Db::run('UPDATE admission_applications SET updated_at = DATE_SUB(NOW(), INTERVAL 7 MONTH) WHERE id IN (?, ?)', [$aid, $a2id]);
    // What Retention::run() passes (the whole run would also clear this machine's other old records).
    $n = Admission::purgeOld(date('Y-m-d H:i:s', strtotime('-' . Privacy::APPLICATION_MONTHS . ' months')));
    check('forms past ' . Privacy::APPLICATION_MONTHS . ' months are deleted', $n === 2 && !Db::value('SELECT 1 FROM admission_applications WHERE id IN (?, ?)', [$aid, $a2id]));
    check('... and Retention runs it', str_contains((string)file_get_contents(APP_ROOT . '/lib/Retention.php'), 'Admission::purgeOld('));

    // ---- closed again -----------------------------------------------------------------------------
    set_setting('admission_public', '0');
    settings_cache(true);
    check('closed again, the page is gone', http($pub, 'admission')['code'] === 404);
} finally {
    Notify::$allowExampleDomains = false;
    foreach (Db::all('SELECT id FROM admission_applications WHERE email LIKE ?', ["zz.apl%.$tag@example.com"]) as $a) {
        foreach (Admission::files((int)$a['id']) as $f) {
            @unlink(APP_ROOT . '/' . $f['file_path']);
        }
        Db::run('DELETE FROM admission_applications WHERE id = ?', [(int)$a['id']]);
    }
    foreach (array_diff(staged(), $stagedBefore) as $f) {
        @unlink($f);
    }
    foreach (Db::all('SELECT id FROM students WHERE email LIKE ?', ["zz.apl%.$tag@example.com"]) as $s) {
        $id = (int)$s['id'];
        StudentDocs::erase($id);
        StudentRecord::erase($id);
        foreach (['parent_students', 'student_logins', 'student_sessions', 'student_batches', 'student_documents'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM consents WHERE email LIKE ? OR guardian_contact LIKE ?', ["zz.apl%.$tag@example.com", "%zz.apl%.$tag@example.com%"]);
    Db::run('DELETE FROM parents WHERE email LIKE ?', ["zz.apl%.$tag@example.com"]);
    Db::run('DELETE FROM otp_codes WHERE target LIKE ?', ["zz.apl%.$tag@example.com"]);
    Db::run('DELETE FROM mail_queue WHERE to_email LIKE ? OR (kind = ? AND body_text LIKE ?)', ["zz.apl%.$tag@example.com", 'admission_staff', '%zz.apl%' . $tag . '%']);
    foreach (glob(Mailer::outboxDir() . '/*zz.apl*' . $tag . '*') ?: [] as $f) {
        @unlink($f);
    }
    foreach ($batches as $id) {
        Db::run('DELETE FROM student_batches WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM batches WHERE id = ?', [$id]);
    }
    if ($branch) {
        Db::run('DELETE FROM branches WHERE id = ?', [$branch]);
    }
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_ap_{$k}_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, (string)$v);
    }
    foreach (array_merge($jars, $tmp) as $j) {
        @unlink($j);
    }
    echo "cleaned up, settings restored\n";
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
