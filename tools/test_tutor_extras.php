<?php
// Teacher users: offer codes, notes in a product, Google (migration 083,
// decisions F82-F84). Codes for products are the super admin's and kept
// apart from plan codes; a code lowers the price, counts once the money is
// paid, and one that leaves nothing to pay starts the product at once. A
// product with notes opens the notes for everyone in its sections, never a
// batch's, read on the site with the teacher's name and email across it.
// Google signs a teacher in to their own account only: a new one after
// sign-up, an old one joined by email, never one joined to another Google
// login, never a student's. Removes everything it made.
//
//     php tools/scratch/run_with_mock.php tools/test_tutor_extras.php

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
function http(string $jar, string $p, $post = null, bool $abs = false, string $dest = 'document'): array
{
    $c = curl_init($abs ? $p : BASE . $p);
    if (is_array($post)) {
        $post = http_build_query($abs ? $post : captcha_add($jar, $p, $post));
    }
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1,
        CURLOPT_HTTPHEADER => ['Accept: text/html', 'Sec-Fetch-Dest: ' . $dest]]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, $post);
    }
    $r = (string)curl_exec($c);
    $hs = curl_getinfo($c, CURLINFO_HEADER_SIZE);
    preg_match('/^Location:\s*(\S+)/mi', substr($r, 0, $hs), $m);
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => substr($r, $hs), 'loc' => $m[1] ?? '', 'head' => substr($r, 0, $hs)];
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
/** Press "Continue with Google" on the teacher sign-in and come back as $who. */
function google(string $jar, array $who): array
{
    $s = http($jar, 'tutor/google.php');
    if (!str_contains($s['loc'], 'google_mock.php')) {
        return ['code' => 0, 'loc' => 'start went to ' . $s['loc'], 'body' => ''];
    }
    $a = http($jar, $s['loc'] . '&' . http_build_query($who), null, true);
    return http($jar, $a['loc'], null, true);
}

if (!PAY_CRED || GOOGLE_CRED === null || !str_contains((string)(GOOGLE_CRED['auth_url'] ?? ''), 'google_mock.php')) {
    exit("Run me through tools/scratch/run_with_mock.php, so the gateways and Google are the stand-ins.\n");
}
if (MAIL_CRED !== null || APP_ENV !== 'development') {
    echo "This test needs a development machine with no mail in the credentials file.\n";
    exit(1);
}
check('migration 083 has run here', Coupons::kindReady() && TutorShop::notesReady() && Tutor::googleReady());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$email = "zz.tx.$tag@example.com";
$gEmail = "zz.txg.$tag@example.com";
$staff = $products = $folders = $notes = $codes = $jars = $saved = [];
$tid = 0;
$studentId = 0;
$batch = 0;
foreach (['staff_2step', 'staff_alert_email', 'tutors_enabled', 'mail_driver', 'mail_host', 'site_address', 'notes_enabled', 'feature_coupons',
          'pay_gateway', 'pay_mode', 'rzp_key_id', 'rzp_key_secret', 'rzp_webhook_secret'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('tutors_enabled', '1');
set_setting('mail_driver', 'smtp');
set_setting('mail_host', '');
set_setting('site_address', 'http://localhost/pn-mcq');
set_setting('notes_enabled', '1');
set_setting('feature_coupons', '1');
set_setting('pay_gateway', 'razorpay');
set_setting('pay_mode', 'test');
set_setting('rzp_key_id', 'rzp_test_MOCKKEY123');
set_setting('rzp_key_secret', Secret::encrypt('mocksecret'));
set_setting('rzp_webhook_secret', Secret::encrypt('mockhook'));
settings_cache(true);
Notify::$allowExampleDomains = true;
$jar = static function () use (&$jars): string {
    $j = (string)tempnam(sys_get_temp_dir(), 'tx');
    $jars[] = $j;
    return $j;
};
$su = ['id' => 0, 'role' => ROLE_SUPER, 'name' => 'ZZ'];
$pdfRel = "uploads/notes/zz_tx_$tag.pdf";
file_put_contents(APP_ROOT . '/' . $pdfRel, "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[]/Count 0>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");

try {
    // ---- the super admin's codes for products -----------------------------------------------------
    $staff['su'] = Db::insert('admin_users', ['username' => "zz_tx_su_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ tx su', 'role' => ROLE_SUPER]);
    $staff['ad'] = Db::insert('admin_users', ['username' => "zz_tx_ad_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ tx ad', 'role' => ROLE_ADMIN]);
    $products[] = $p1 = TutorShop::saveProduct($su, ['name' => "ZZ TX Paper $tag", 'price' => '500', 'days' => '30', 'papers_month' => '5', 'paper_questions' => '30', 'is_active' => 1]);
    $sj = $jar();
    $h = http($sj, 'super/login.php')['body'];
    http($sj, 'super/login.php', ['_csrf' => csrf($h), 'username' => "zz_tx_su_$tag", 'password' => $pw]);
    $sp = http($sj, 'superadmin/admin/tutor_products.php');
    check('the products page has offer codes and the notes choice', $sp['code'] === 200 && str_contains($sp['body'], 'Offer codes for products') && str_contains($sp['body'], 'Study notes'));
    http($sj, 'superadmin/admin/tutor_products.php', ['_csrf' => csrf($sp['body']), 'action' => 'code', 'code_id' => 0, 'code' => "zz-twenty-$tag", 'kind' => 'percent', 'value' => '20',
        'product_ids' => [$p1], 'per_student' => 1, 'is_active' => 1]);
    http($sj, 'superadmin/admin/tutor_products.php', ['_csrf' => csrf($sp['body']), 'action' => 'code', 'code_id' => 0, 'code' => "ZZFREE$TAG", 'kind' => 'percent', 'value' => '100', 'per_student' => 1, 'is_active' => 1]);
    $c20 = Db::one('SELECT * FROM coupons WHERE code = ?', ["ZZTWENTY$TAG"]);
    $cFree = Db::one('SELECT * FROM coupons WHERE code = ?', ["ZZFREE$TAG"]);
    $codes = array_filter([(int)($c20['id'] ?? 0), (int)($cFree['id'] ?? 0)]);
    check('codes saved for products, for the product ticked', $c20 && $c20['for_kind'] === 'products' && $c20['product_ids'] === (string)$p1 && $cFree && $cFree['product_ids'] === null);
    check('a staff activity line for each', (int)Db::value("SELECT COUNT(*) FROM staff_audit WHERE action = 'tutor.coupon' AND staff_id = ?", [$staff['su']]) === 2);

    $aj = $jar();
    $h = http($aj, 'login.php')['body'];
    http($aj, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_tx_ad_$tag", 'password' => $pw]);
    $ac = http($aj, 'admin/coupons.php');
    check('the admin\'s plan codes page does not list product codes', $ac['code'] === 200 && !str_contains($ac['body'], "ZZTWENTY$TAG"));
    http($aj, 'admin/coupons.php', ['_csrf' => csrf($ac['body']), 'action' => 'coupon', 'code' => "ZZADM$TAG", 'kind' => 'percent', 'value' => '10', 'for_kind' => 'products', 'per_student' => 1, 'is_active' => 1]);
    $adm = Db::one('SELECT * FROM coupons WHERE code = ?', ["ZZADM$TAG"]);
    if ($adm) {
        $codes[] = (int)$adm['id'];
    }
    check('a code made on the admin\'s page is always a plan code', $adm && $adm['for_kind'] === 'plans');
    $plan = Db::one('SELECT * FROM plans ORDER BY id LIMIT 1');
    check('a product code does not price a plan', $plan === null || (static function () use ($plan, $TAG): bool {
        try { Coupons::apply("ZZFREE$TAG", $plan, 1); return false; } catch (RuntimeException $e) { return true; }
    })());
    check('a plan code does not price a product', (static function () use ($TAG, $p1): bool {
        try { Coupons::applyProduct("ZZADM$TAG", TutorShop::product($p1), 1); return false; } catch (RuntimeException $e) { return true; }
    })());

    // ---- a teacher pays less with a code ------------------------------------------------------------
    $tid = Tutor::create($email, ['name' => 'Ravi Codes', 'institute_name' => "ZZ Ravi $tag", 'consent' => 1]);
    $t = $jar();
    $lg = http($t, 'tutor/login.php');
    check('the teacher sign-in offers Google', str_contains($lg['body'], 'tutor/google.php') && str_contains($lg['body'], 'Continue with Google'));
    http($t, 'tutor/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'email', 'email' => $email]);
    $lg = http($t, 'tutor/login.php');
    http($t, 'tutor/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'code', 'code' => lastCode($email)]);
    $co = http($t, 'tutor/products.php?buy=' . $p1);
    check('checkout has the code box', str_contains($co['body'], 'Offer code') && str_contains($co['body'], 'Pay ₹500'));
    $ap = http($t, 'tutor/products.php', ['_csrf' => csrf($co['body']), 'product' => $p1, 'coupon' => "zz twenty $tag", 'apply' => '1']);
    check('"Apply" shows the lower price and pays nothing yet', str_contains($ap['body'], '₹400') && str_contains($ap['body'], 'Pay ₹400') && !Db::value('SELECT 1 FROM payments WHERE tutor_id = ?', [$tid]));
    $wrong = http($t, 'tutor/products.php', ['_csrf' => csrf($co['body']), 'product' => $p1, 'coupon' => "NOPE$TAG", 'agree' => '1']);
    check('a wrong code stops the payment and says so', str_contains($wrong['body'], 'not one of ours') && !Db::value('SELECT 1 FROM payments WHERE tutor_id = ?', [$tid]));
    $r = http($t, 'tutor/products.php', ['_csrf' => csrf($co['body']), 'product' => $p1, 'coupon' => "ZZTWENTY$TAG", 'agree' => '1']);
    $pay = Db::one('SELECT * FROM payments WHERE tutor_id = ? ORDER BY id DESC LIMIT 1', [$tid]);
    check('the payment is at the lower price, with the code and the list price', $pay && (int)$pay['amount_paise'] === 40000 && (int)$pay['list_paise'] === 50000
        && (int)$pay['coupon_id'] === (int)$c20['id'] && str_contains($r['loc'], 'pay_mock.php'), $r['loc']);
    check('no use is counted before the money', !Db::value('SELECT 1 FROM coupon_uses WHERE coupon_id = ?', [(int)$c20['id']]));
    $body = json_encode(['event' => 'payment_link.paid', 'payload' => ['payment_link' => ['entity' => ['id' => 'plink_x', 'reference_id' => $pay['order_ref']]],
        'payment' => ['entity' => ['id' => 'pay_TX' . $tag, 'amount' => 40000]]]]);
    Payments::razorpayWebhook($body, hash_hmac('sha256', $body, 'mockhook'));
    Payments::razorpayWebhook($body, hash_hmac('sha256', $body, 'mockhook'));
    check('paid: the product starts and the use is counted once, as the teacher\'s', (int)Db::value('SELECT COUNT(*) FROM tutor_purchases WHERE tutor_id = ?', [$tid]) === 1
        && (int)Db::value('SELECT COUNT(*) FROM coupon_uses WHERE coupon_id = ? AND tutor_id = ? AND student_id IS NULL AND saved_paise = 10000', [(int)$c20['id'], $tid]) === 1);
    check('a code used once cannot be used again', (static function () use ($TAG, $p1, $tid): bool {
        try { Coupons::applyProduct("ZZTWENTY$TAG", TutorShop::product($p1), $tid); return false; } catch (RuntimeException $e) { return str_contains($e->getMessage(), 'already used'); }
    })());
    $products[] = $p2 = TutorShop::saveProduct($su, ['name' => "ZZ TX Other $tag", 'price' => '300', 'days' => '30', 'papers_month' => '5', 'paper_questions' => '30', 'is_active' => 1]);
    check('a code for one product does not price another', (static function () use ($TAG, $p2): bool {
        try { Coupons::applyProduct("ZZTWENTY$TAG", TutorShop::product($p2), 999999); return false; } catch (RuntimeException $e) { return str_contains($e->getMessage(), 'not for this product'); }
    })());

    // ---- a code that covers it all ----------------------------------------------------------------------
    $co = http($t, 'tutor/products.php?buy=' . $p2);
    $ap = http($t, 'tutor/products.php', ['_csrf' => csrf($co['body']), 'product' => $p2, 'coupon' => "ZZFREE$TAG", 'apply' => '1']);
    check('a code for the whole price offers to start at once', str_contains($ap['body'], 'Start my access'));
    $paysBefore = (int)Db::value('SELECT COUNT(*) FROM payments WHERE tutor_id = ?', [$tid]);
    http($t, 'tutor/products.php', ['_csrf' => csrf($co['body']), 'product' => $p2, 'coupon' => "ZZFREE$TAG", 'agree' => '1']);
    $u = Db::one('SELECT * FROM tutor_purchases WHERE tutor_id = ? AND product_id = ?', [$tid, $p2]);
    check('it starts with no payment, marked as by a code', $u && $u['source'] === 'coupon' && (int)$u['amount_paise'] === 0
        && (int)Db::value('SELECT COUNT(*) FROM payments WHERE tutor_id = ?', [$tid]) === $paysBefore
        && (int)Db::value('SELECT saved_paise FROM coupon_uses WHERE coupon_id = ? AND tutor_id = ?', [(int)$cFree['id'], $tid]) === 30000);
    check('the teacher\'s list says so', str_contains(http($t, 'tutor/products.php')['body'], 'With an offer code'));
    set_setting('feature_coupons', '0');
    settings_cache(true);
    check('codes off in the Control Panel: refused, and no box at checkout', (static function () use ($TAG, $p1): bool {
        try { Coupons::applyProduct("ZZFREE$TAG", TutorShop::product($p1), 1); return false; } catch (RuntimeException $e) { return true; }
    })() && !str_contains(http($t, 'tutor/products.php?buy=' . $p1)['body'], 'Offer code'));
    set_setting('feature_coupons', '1');
    settings_cache(true);

    // ---- notes in a product ---------------------------------------------------------------------------
    $sec = Notes::saveClass(0, ['name' => "ZZ TX Sec $tag", 'is_active' => 1]);
    $sec2 = Notes::saveClass(0, ['name' => "ZZ TX Other $tag", 'is_active' => 1]);
    $cat = Notes::saveSubject(0, ['section_id' => $sec, 'name' => "ZZ TX Cat $tag", 'colour' => 'blue', 'is_active' => 1]);
    $cat2 = Notes::saveSubject(0, ['section_id' => $sec2, 'name' => "ZZ TX Cat2 $tag", 'colour' => 'green', 'is_active' => 1]);
    $chap = Notes::saveChapter(0, ['category_id' => $cat, 'name' => "ZZ TX Chap $tag", 'is_active' => 1]);
    $chap2 = Notes::saveChapter(0, ['category_id' => $cat2, 'name' => "ZZ TX Chap2 $tag", 'is_active' => 1]);
    $folders = [[$chap, $cat, $sec], [$chap2, $cat2, $sec2]];
    $batch = Batch::save(['name' => "ZZ TX Batch $tag", 'is_active' => 1]);
    $mkNote = static function (int $ch, string $title, ?int $b) use ($pdfRel): int {
        return Db::insert('notes', ['note_chapter_id' => $ch, 'category_id' => (int)Db::value('SELECT category_id FROM note_chapters WHERE id = ?', [$ch]), 'kind' => 'note', 'batch_id' => $b, 'title' => $title, 'description' => '', 'file_path' => $pdfRel,
            'file_name' => 'n.pdf', 'file_ext' => 'pdf', 'file_bytes' => 120, 'allow_download' => 0, 'is_active' => 1, 'status' => 'published']);
    };
    $notes[] = $open = $mkNote($chap, "ZZ TX Open $tag", null);
    $notes[] = $forBatch = $mkNote($chap, "ZZ TX Batch note $tag", $batch);
    $notes[] = $otherSec = $mkNote($chap2, "ZZ TX Elsewhere $tag", null);
    check('no product with notes: no Notes, and the page sends them home', TutorShop::notesAccess($tid) === null && !str_contains(http($t, 'tutor/index.php')['body'], 'tutor/notes.php')
        && http($t, 'tutor/notes.php')['code'] === 302);
    $sp = http($sj, 'superadmin/admin/tutor_products.php');
    http($sj, 'superadmin/admin/tutor_products.php', ['_csrf' => csrf($sp['body']), 'action' => 'save', 'id' => 0, 'name' => "ZZ TX Notes $tag", 'price' => '200', 'days' => '30',
        'papers_month' => '1', 'paper_questions' => '10', 'is_active' => '1', 'notes' => '1', 'note_section_ids' => [$sec]]);
    $p3 = (int)Db::value('SELECT id FROM tutor_products WHERE name = ?', ["ZZ TX Notes $tag"]);
    $products[] = $p3;
    check('a product saved with notes, for one section', $p3 > 0 && (int)TutorShop::product($p3)['notes'] === 1 && TutorShop::productNoteSections($p3) === [$sec]);
    check('its card says so', in_array("Study notes to read on the site: ZZ TX Sec $tag", TutorShop::lines(TutorShop::product($p3)), true));
    TutorShop::grant($tid, $p3, 'staff', 0, null, 'test', ['id' => $staff['su'], 'role' => ROLE_SUPER, 'name' => 'ZZ']);
    check('bought: the notes of that section', TutorShop::notesAccess($tid) === [$sec] && str_contains(http($t, 'tutor/index.php')['body'], 'tutor/notes.php'));
    $lib = http($t, 'tutor/notes.php')['body'];
    check('the library: their section only', str_contains($lib, "ZZ TX Chap $tag") && !str_contains($lib, "ZZ TX Chap2 $tag"));
    $ch = http($t, 'tutor/notes.php?chapter=' . $chap)['body'];
    check('the chapter: the open note, never a batch\'s', str_contains($ch, "ZZ TX Open $tag") && !str_contains($ch, "ZZ TX Batch note $tag"));
    $rd = http($t, 'tutor/note.php?id=' . $open);
    check('the reader carries their name and email across the page', $rd['code'] === 200 && str_contains($rd['body'], 'data-mark="Ravi Codes · ' . $email) && str_contains($rd['body'], 'pdf.min.js'));
    $f = http($t, 'tutor/note_file.php?id=' . $open, null, false, 'empty');
    check('the viewer gets the file', $f['code'] === 200 && str_starts_with($f['body'], '%PDF'));
    check('opened as a page it goes to the viewer; no download', http($t, 'tutor/note_file.php?id=' . $open)['code'] === 302
        && http($t, 'tutor/note_file.php?id=' . $open . '&dl=1', null, false, 'empty')['code'] === 403);
    check('a batch\'s note and another section\'s stay shut', http($t, 'tutor/note.php?id=' . $forBatch)['code'] === 302
        && http($t, 'tutor/note_file.php?id=' . $forBatch, null, false, 'empty')['code'] === 404 && http($t, 'tutor/note_file.php?id=' . $otherSec, null, false, 'empty')['code'] === 404);
    set_setting('notes_enabled', '0');
    settings_cache(true);
    check('notes off for the site: shut', TutorShop::notesAccess($tid) === null && http($t, 'tutor/note_file.php?id=' . $open, null, false, 'empty')['code'] === 404);
    set_setting('notes_enabled', '1');
    settings_cache(true);

    // ---- Google ----------------------------------------------------------------------------------------
    $studentId = Student::save(0, ['roll_no' => "ZZTX$TAG", 'name' => 'Ravi Student', 'email' => $gEmail, 'is_active' => 1], 'secret123');
    $g = $jar();
    $r = google($g, ['as_email' => $gEmail, 'as_sub' => "gsub$tag", 'as_name' => 'Gita Google']);
    check('a new teacher with Google goes on to sign-up, not to the student with that email', str_contains($r['loc'], 'tutor/signup.php'), $r['loc']);
    $sg = http($g, 'tutor/signup.php');
    check('sign-up starts with the Google name', str_contains($sg['body'], 'value="Gita Google"') && str_contains($sg['body'], 'or with Google'));
    http($g, 'tutor/signup.php', ['_csrf' => csrf($sg['body']), 'name' => 'Gita Google', 'institute_name' => "ZZ Gita $tag", 'consent' => '1']);
    $gt = Tutor::byEmail($gEmail);
    check('the account is made and joined to Google', $gt && $gt['google_sub'] === "gsub$tag");
    check('the student with the same email is untouched', Db::value('SELECT google_sub FROM students WHERE id = ?', [$studentId]) === null);
    $g2 = $jar();
    $r = google($g2, ['as_email' => $gEmail, 'as_sub' => "gsub$tag", 'as_name' => 'Gita Google']);
    check('next time Google signs them straight in', str_contains($r['loc'], 'tutor/index.php') && http($g2, 'tutor/index.php')['code'] === 200, $r['loc']);
    check('their data download says Google is joined, never its number', Tutor::export((int)$gt['id'])['account'] !== [] && Tutor::export((int)$gt['id'])['google_joined'] === true
        && !str_contains(json_encode(Tutor::export((int)$gt['id'])), "gsub$tag"));
    $g3 = $jar();
    $r = google($g3, ['as_email' => $email, 'as_sub' => "rsub$tag", 'as_name' => 'Ravi Codes']);
    check('an account made by email code is joined by its email and signed in', str_contains($r['loc'], 'tutor/index.php') && Tutor::find($tid)['google_sub'] === "rsub$tag", $r['loc']);
    $g4 = $jar();
    $r = google($g4, ['as_email' => $email, 'as_sub' => "other$tag", 'as_name' => 'Someone']);
    $back = http($g4, 'tutor/login.php');
    check('a different Google login for that email is refused, with the reason', str_contains($r['loc'], 'tutor/login.php') && str_contains($back['body'], 'different Google account'), $r['loc']);
    Db::update('tutors', ['status' => 'blocked'], 'id = ?', [(int)$gt['id']]);
    $g5 = $jar();
    $r = google($g5, ['as_email' => $gEmail, 'as_sub' => "gsub$tag", 'as_name' => 'Gita Google']);
    check('a closed account is not signed in', str_contains($r['loc'], 'tutor/login.php') && str_contains(http($g5, 'tutor/login.php')['body'], 'closed'));
} finally {
    foreach ($notes as $id) {
        Db::run('DELETE FROM notes WHERE id = ?', [$id]);
    }
    @unlink(APP_ROOT . '/' . $pdfRel);
    foreach ($folders as [$h, $c, $s]) {
        Db::run('DELETE FROM note_chapters WHERE id = ?', [$h]);
        Db::run('DELETE FROM note_categories WHERE id = ?', [$c]);
        Db::run('DELETE FROM note_sections WHERE id = ?', [$s]);
    }
    if ($batch) {
        Db::run('DELETE FROM batches WHERE id = ?', [$batch]);
    }
    foreach ([$email, $gEmail] as $em) {
        $t = Tutor::byEmail($em);
        if ($t) {
            Db::run('DELETE FROM tutor_purchases WHERE tutor_id = ?', [(int)$t['id']]);
            Db::run('DELETE FROM coupon_uses WHERE tutor_id = ?', [(int)$t['id']]);
            Db::run('DELETE FROM mail_queue WHERE to_email = ?', [$em]);
            Db::run('DELETE FROM payments WHERE tutor_id = ?', [(int)$t['id']]);
            Db::run('DELETE FROM tutors WHERE id = ?', [(int)$t['id']]);
        }
        Db::run('DELETE FROM consents WHERE email = ?', [$em]);
        Db::run('DELETE FROM otp_codes WHERE target = ?', [$em]);
        foreach (glob(Mailer::outboxDir() . '/*_' . preg_replace('/[^a-z0-9.@_-]/i', '_', $em) . '.eml') ?: [] as $fl) {
            @unlink($fl);
        }
    }
    foreach ($codes as $id) {
        Db::run('DELETE FROM coupon_uses WHERE coupon_id = ?', [$id]);
        Db::run('DELETE FROM coupons WHERE id = ?', [$id]);
    }
    foreach ($products as $id) {
        Db::run('DELETE FROM tutor_product_note_sections WHERE product_id = ?', [$id]);
        Db::run('DELETE FROM tutor_purchases WHERE product_id = ?', [$id]);
        Db::run('DELETE FROM tutor_products WHERE id = ?', [$id]);
    }
    if ($studentId) {
        Db::run('DELETE FROM students WHERE id = ?', [$studentId]);
    }
    foreach ($staff as $id) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    Db::run("DELETE FROM staff_audit WHERE staff_name = 'ZZ'");
    Db::run('DELETE FROM login_attempts WHERE username IN (?, ?)', ["zz_tx_su_$tag", "zz_tx_ad_$tag"]);
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    foreach ($jars as $j) {
        @unlink($j);
    }
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
exit($fail ? 1 : 0);
