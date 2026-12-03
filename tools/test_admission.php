<?php
// The admission desk (migration 085, release 1.64.0): an admin admits a
// student in one press, through the real page with a photo and a document:
// the account in the batch (roll = admission number unless typed), the
// record, the photo, the document, the parent's account, the fee account
// from the batch's structure and the first payment with a receipt, one
// admission.make line, the password shown once. A mistake anywhere in the
// form makes nothing. The Control Panel switch and the Control access part
// shut it; teachers and editors never open it.
// Removes everything it made, and puts settings back.
//
//     php tools/test_admission.php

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
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => substr($r, $hs), 'loc' => $m[1] ?? ''];
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}

check('migration 085 has run here', Admission::ready());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$batches = [];
$jars = [];
$tmp = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'admission_enabled', 'feature_parents', 'feature_fees'] as $k) {
    $saved[$k] = get_setting($k);
}
$counter = Db::value("SELECT value FROM fee_counters WHERE name = 'receipt'");
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('feature_parents', '1');
set_setting('feature_fees', '1');
Features::set('admission', false);
settings_cache(true);
$name = static fn(string $x): string => "Zz Adm $x";
$roll = static fn(string $x): string => "ZZAD$TAG$x";

// A real picture and a small PDF, written to temporary files.
$png = (string)tempnam(sys_get_temp_dir(), 'ad') ;
file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
$pdf = (string)tempnam(sys_get_temp_dir(), 'ad');
file_put_contents($pdf, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n");
$php = (string)tempnam(sys_get_temp_dir(), 'ad');
file_put_contents($php, "<?php echo 'x';");
$tmp = [$png, $pdf, $php];

try {
    foreach (['ad' => ROLE_ADMIN, 't' => ROLE_TEACHER, 'ed' => ROLE_EDITOR] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_ad_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ ad $k", 'role' => $role]);
    }
    $me = ['id' => $staff['ad'], 'role' => ROLE_ADMIN, 'name' => 'ZZ ad ad'];
    $b1 = Batch::save(['name' => "ZZ AD1 $tag", 'is_active' => 1]);
    $b2 = Batch::save(['name' => "ZZ AD2 $tag", 'is_active' => 1]);
    $batches = [$b1, $b2];
    $fs1 = Fees::saveStructure($me, ['batch_id' => $b1, 'title' => "ZZ fee $tag", 'total' => '12000',
        'label' => ['First', 'Second'], 'due' => [date('Y-m-d'), date('Y-m-d', strtotime('+60 days'))], 'amount' => ['6000', '6000']]);
    $fs2 = Fees::saveStructure($me, ['batch_id' => $b2, 'title' => "ZZ fee2 $tag", 'total' => '5000',
        'label' => ['All'], 'due' => [date('Y-m-d')], 'amount' => ['5000']]);

    $sign = static function (string $k) use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'ad');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_ad_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $ad = $sign('ad');

    // ---- the switch -------------------------------------------------------------------------------
    check('switched off, the desk is not there', http($ad, 'admin/admission.php')['code'] === 404);
    Features::set('admission', true);
    settings_cache(true);
    $page = http($ad, 'admin/admission.php');
    check('switched on, the desk opens with its form', $page['code'] === 200 && str_contains($page['body'], 'Admit and make the account'), (string)$page['code']);
    check('the menu shows Admission', str_contains($page['body'], 'Admission'));
    check('a teacher never opens it', http($sign('t'), 'admin/admission.php')['code'] !== 200);
    check('an editor never opens it', http($sign('ed'), 'admin/admission.php')['code'] !== 200);

    $base = static fn(array $over = []) => $over + [
        '_csrf' => csrf($page['body']), 'name' => $name('One'), 'phone' => '9876501234', 'email' => "zz.adm.$tag@example.com",
        'dob' => '2010-04-05', 'gender' => 'female', 'school' => 'ZZ School', 'class_level' => 'Class 11', 'address' => '1 ZZ Road',
        'batch_id' => (string)$b1, 'admission_no' => '', 'roll_no' => '', 'admitted_on' => date('Y-m-d'),
        'relation' => 'mother', 'parent_name' => 'Zz Adm Parent', 'parent_email' => "zz.admp.$tag@example.com", 'parent_phone' => '9876505678',
        'structure_id' => (string)$fs1, 'pay_amount' => '6000', 'pay_method' => 'cash', 'pay_reference' => '',
    ];
    $count = static fn() => (int)Db::value('SELECT COUNT(*) FROM students WHERE name LIKE ?', ['Zz Adm %']);

    // ---- a mistake makes nothing ------------------------------------------------------------------
    $bad = [
        'no mobile and no email' => ['phone' => '', 'email' => ''],
        'a date of birth in the future' => ['dob' => date('Y-m-d', strtotime('+1 year'))],
        'a fee of another batch' => ['structure_id' => (string)$fs2],
        'a first payment above the fee' => ['pay_amount' => '20000'],
        'UPI without its reference' => ['pay_method' => 'upi'],
        'the parent with the student\'s own email' => ['parent_email' => "zz.adm.$tag@example.com"],
        'a batch not in the list' => ['batch_id' => '999999999'],
    ];
    foreach ($bad as $what => $over) {
        $r = http($ad, 'admin/admission.php', $base($over));
        check("refused, nothing made: $what", $count() === 0 && $r['code'] === 200 && str_contains($r['body'], 'notice-error'), $r['code'] . ' ' . $count());
    }
    $r = http($ad, 'admin/admission.php', $base() + ['photo' => new CURLFile($php, 'image/jpeg', 'photo.jpg')]);
    check('refused, nothing made: a PHP file named .jpg as the photo', $count() === 0 && str_contains($r['body'], 'JPG, PNG or WEBP'));
    check('the form keeps what was typed after a mistake', str_contains($r['body'], 'value="ZZ School"'));

    // ---- the admission ----------------------------------------------------------------------------
    $r = http($ad, 'admin/admission.php', $base() + ['photo' => new CURLFile($png, 'image/png', 'me.png'),
        'docs[0]' => new CURLFile($pdf, 'application/pdf', 'marks.pdf'), 'doc_kind[0]' => 'marksheet']);
    $s = Db::one('SELECT * FROM students WHERE name = ?', [$name('One')]);
    check('admitted: the account is made and the page goes back to the desk', $s && str_contains($r['loc'], 'admission.php'), $r['code'] . ' ' . substr(strip_tags($r['body']), 0, 300));
    $sid = (int)($s['id'] ?? 0);
    $shown = http($ad, 'admin/admission.php')['body'];
    check('the admission number is made, and is the roll number', $s && preg_match('/^[A-Z0-9]+-\d{4}-\d{4}$/', (string)$s['admission_no']) && $s['roll_no'] === $s['admission_no'], (string)($s['admission_no'] ?? ''));
    check('the sign-in is shown once, with the admission number', str_contains($shown, 'password <b>') && str_contains($shown, (string)$s['admission_no']));
    preg_match('/password <b>([^<]+)</', $shown, $m);
    check('the password shown is the account\'s', isset($m[1]) && password_verify(html_entity_decode($m[1]), (string)$s['password_hash']));
    check('... and only once', !str_contains(http($ad, 'admin/admission.php')['body'], 'password <b>'));
    check('the student is in the batch', in_array($b1, Batch::idsOf($sid), true));
    check('the record is kept', $s['dob'] === '2010-04-05' && $s['school'] === 'ZZ School' && $s['gender'] === 'female' && $s['admitted_on'] === date('Y-m-d'));
    check('the photo is kept, by our name, as a picture', $s['photo'] && str_starts_with((string)$s['photo'], 'uploads/students/') && str_ends_with((string)$s['photo'], '.png') && is_file(APP_ROOT . '/' . $s['photo']));
    $doc = Db::one('SELECT * FROM student_documents WHERE student_id = ?', [$sid]);
    check('the document is kept as a marksheet', $doc && $doc['kind'] === 'marksheet' && $doc['file_ext'] === 'pdf' && is_file(APP_ROOT . '/' . $doc['file_path']));
    $par = Db::one('SELECT p.*, ps.relation, ps.confirmed_at FROM parents p JOIN parent_students ps ON ps.parent_id = p.id WHERE ps.student_id = ?', [$sid]);
    check('the parent has an account, joined and confirmed', $par && $par['email'] === "zz.admp.$tag@example.com" && $par['relation'] === 'mother' && $par['confirmed_at'] !== null);
    $fee = Db::one('SELECT * FROM student_fees WHERE student_id = ?', [$sid]);
    check('the fee account is made from the batch\'s structure', $fee && (int)$fee['structure_id'] === $fs1 && (int)$fee['total_paise'] === 1200000);
    $pay = $fee ? Db::one('SELECT * FROM fee_payments WHERE student_fee_id = ?', [(int)$fee['id']]) : null;
    check('the first payment is recorded with a receipt number', $pay && (int)$pay['amount_paise'] === 600000 && $pay['method'] === 'cash' && $pay['receipt_no'] !== '');
    check('the page offers the receipt', $pay && str_contains($shown, 'fee_receipt.php?id=' . (int)$pay['id']));
    check('one admission.make line in Staff activity', (int)Db::value("SELECT COUNT(*) FROM staff_audit WHERE action = 'admission.make' AND staff_id = ?", [$staff['ad']]) === 1);
    check('the student signs in with that roll and password', isset($m[1]) && password_verify(html_entity_decode($m[1]), (string)$s['password_hash']));

    // ---- a typed roll, no fee, no parent ---------------------------------------------------------
    $page = http($ad, 'admin/admission.php');
    $r = http($ad, 'admin/admission.php', $base(['_csrf' => csrf($page['body']), 'name' => $name('Two'), 'email' => '', 'roll_no' => strtolower($roll('2')),
        'parent_email' => '', 'parent_name' => '', 'structure_id' => '0', 'pay_amount' => '']));
    $s2 = Db::one('SELECT * FROM students WHERE name = ?', [$name('Two')]);
    check('a typed roll number is kept (upper case), with its own admission number', $s2 && $s2['roll_no'] === $roll('2') && $s2['admission_no'] !== $s2['roll_no']);
    check('no fee and no parent when none is chosen', $s2 && !Db::value('SELECT 1 FROM student_fees WHERE student_id = ?', [(int)$s2['id']]) && !Db::value('SELECT 1 FROM parent_students WHERE student_id = ?', [(int)$s2['id']]));
    $r = http($ad, 'admin/admission.php', $base(['_csrf' => csrf($page['body']), 'name' => $name('Three'), 'roll_no' => $roll('2'), 'parent_email' => '', 'structure_id' => '0']));
    check('a roll number in use is refused before anything is made', !Db::value('SELECT 1 FROM students WHERE name = ?', [$name('Three')]) && str_contains($r['body'], 'already in use'));

    // ---- a piece that fails later does not undo the student -------------------------------------
    // A parent's account that already has as many children as it may.
    $full = Db::insert('parents', ['name' => 'Zz Adm Full', 'email' => "zz.admfull.$tag@example.com"]);
    for ($i = 0; $i < Guardian::MAX_CHILDREN; $i++) {
        $f = Db::insert('students', ['roll_no' => $roll('F' . $i), 'name' => $name('Filler'), 'password_hash' => 'x']);
        Db::insert('parent_students', ['parent_id' => $full, 'student_id' => $f, 'relation' => 'guardian']);
    }
    $page = http($ad, 'admin/admission.php');
    $r = http($ad, 'admin/admission.php', $base(['_csrf' => csrf($page['body']), 'name' => $name('Four'), 'email' => '', 'parent_email' => "zz.admfull.$tag@example.com",
        'structure_id' => '0', 'pay_amount' => '']));
    $s4 = (int)Db::value('SELECT id FROM students WHERE name = ?', [$name('Four')]);
    $shown = http($ad, 'admin/admission.php')['body'];
    check('a piece that fails after the checks leaves the student admitted', $s4 > 0 && !Db::value('SELECT 1 FROM parent_students WHERE student_id = ?', [$s4]));
    check('... and the page says what to finish', str_contains($shown, 'The parent was not added') && str_contains($shown, 'password <b>'));

    // ---- Control access ---------------------------------------------------------------------------
    Db::run("INSERT INTO staff_permissions (audience, perm_key, value) VALUES ('person:" . (int)$staff['ad'] . "', 'people.admission', 0)");
    $rows = new ReflectionProperty('StaffAccess', 'rows');
    $rows->setAccessible(true);
    $rows->setValue(null, null);
    check('locked under Control access, the desk answers 403', http($ad, 'admin/admission.php')['code'] === 403);
    check('... and the menu leaves it out', !str_contains(http($ad, 'admin/dashboard.php')['body'], 'admin/admission'));
    Db::run("DELETE FROM staff_permissions WHERE audience = 'person:" . (int)$staff['ad'] . "'");
} finally {
    foreach (Db::all('SELECT id FROM students WHERE name LIKE ? OR roll_no LIKE ?', ['Zz Adm %', "ZZAD$TAG%"]) as $s) {
        $id = (int)$s['id'];
        StudentDocs::erase($id);
        StudentRecord::erase($id);
        foreach (Db::all('SELECT id FROM student_fees WHERE student_id = ?', [$id]) as $f) {
            Db::run('DELETE FROM fee_payments WHERE student_fee_id = ?', [$f['id']]);
            Db::run('DELETE FROM fee_installments WHERE student_fee_id = ?', [$f['id']]);
            Db::run('DELETE FROM student_fees WHERE id = ?', [$f['id']]);
        }
        foreach (['parent_students', 'consents', 'student_logins', 'student_sessions', 'student_batches', 'student_documents'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM parents WHERE email LIKE ?', ["zz.adm%.$tag@example.com"]);
    Db::run('DELETE FROM mail_queue WHERE to_email LIKE ?', ["zz.adm%.$tag@example.com"]);
    $counter === null || $counter === false
        ? Db::run("DELETE FROM fee_counters WHERE name = 'receipt'")
        : Db::run("UPDATE fee_counters SET value = ? WHERE name = 'receipt'", [(int)$counter]);
    foreach ($batches as $id) {
        Db::run('DELETE FROM fee_structures WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM student_batches WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM batches WHERE id = ?', [$id]);
    }
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM staff_permissions WHERE audience = ?', ['person:' . $id]);
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_ad_{$k}_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    foreach (array_merge($jars, $tmp) as $j) {
        @unlink($j);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
