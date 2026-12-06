<?php
// Teacher products (migration 065, lib/TutorShop.php): the super admin adds
// products (checked, logged); a teacher user sees them, pays through the
// gateway stand-ins (tools/pay_mock.php, Razorpay and PayU) and the product
// starts only on a signature the server checks, once, at the right amount;
// a second of the same product starts after the first; two products add up
// their papers, take the larger questions and open all their chapters; the
// super admin gives and ends a purchase (logged); teachers' money stays off
// the plans' Revenue and Payments; a receipt; their data download. Removes
// everything it made and puts settings back. Run through the wrapper:
//     php tools/scratch/run_with_mock.php tools/test_tutor_products.php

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
function http(string $jar, string $p, $post = null, bool $abs = false): array
{
    $c = curl_init($abs ? $p : BASE . $p);
    if (is_array($post)) {
        $post = http_build_query($abs ? $post : captcha_add($jar, $p, $post));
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
function threw(callable $f): bool
{
    try {
        $f();
    } catch (InvalidArgumentException | RuntimeException $e) {
        return true;
    }
    return false;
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

if (!PAY_CRED) {
    exit("Run me through tools/scratch/run_with_mock.php, so the gateways are the stand-ins.\n");
}
if (MAIL_CRED !== null || APP_ENV !== 'development') {
    echo "This test needs a development machine with no mail in the credentials file.\n";
    exit(1);
}
check('migration 065 has run here', TutorShop::ready() && TutorShop::payReady());

$tag = strtolower(bin2hex(random_bytes(3)));
$pw = 'Zz#' . bin2hex(random_bytes(4));
$email = "zz.tsh.$tag@example.com";
$staff = [];
$chapters = [];
$products = [];
$tid = 0;
$jars = [];
$saved = [];
foreach (['tutor_free_papers_month', 'staff_2step', 'staff_alert_email', 'tutors_enabled', 'mail_driver', 'mail_host', 'site_address',
          'pay_gateway', 'pay_mode', 'rzp_key_id', 'rzp_key_secret', 'rzp_webhook_secret', 'payu_key', 'payu_salt'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('tutors_enabled', '1');
set_setting('mail_driver', 'smtp');
set_setting('mail_host', '');
set_setting('site_address', 'http://localhost/pn-mcq');
set_setting('pay_gateway', 'razorpay');
set_setting('pay_mode', 'test');
set_setting('rzp_key_id', 'rzp_test_MOCKKEY123');
set_setting('rzp_key_secret', Secret::encrypt('mocksecret'));
set_setting('rzp_webhook_secret', Secret::encrypt('mockhook'));
// These checks are about accounts with no free plan (1.79.0 adds one; tools/test_tutor_free_plan.php covers it).
set_setting('tutor_free_papers_month', '0');
settings_cache(true);
$openBefore = array_map('intval', array_column(Db::all('SELECT id FROM chapters WHERE tutor_open = 1'), 'id'));
$logFile = APP_ROOT . '/logs/app-error.log';
clearstatcache();
$logAt = is_file($logFile) ? filesize($logFile) : 0;
$jar = static function () use (&$jars): string {
    $j = (string)tempnam(sys_get_temp_dir(), 'tsh');
    $jars[] = $j;
    return $j;
};
$revenueBefore = Revenue::summary(date('Y-m-d'), date('Y-m-d'), true)['income'];

try {
    $course = Course::names()[0] ?? 'IIT-JEE Mains';
    $chapters = [
        Db::insert('chapters', ['name' => "ZZ TSH one $tag", 'category' => $course, 'is_visible' => 1, 'tutor_open' => 1]),
        Db::insert('chapters', ['name' => "ZZ TSH two $tag", 'category' => $course, 'is_visible' => 1, 'tutor_open' => 1]),
        Db::insert('chapters', ['name' => "ZZ TSH shut $tag", 'category' => $course, 'is_visible' => 1, 'tutor_open' => 0]),
    ];
    [$one, $two, $shut] = $chapters;

    // ---- the super admin adds products ---------------------------------------------------------------
    $staff['su'] = Db::insert('admin_users', ['username' => "zz_tsh_su_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ tsh su', 'role' => ROLE_SUPER]);
    $su = $jar();
    $h = http($su, 'super/login.php')['body'];
    http($su, 'super/login.php', ['_csrf' => csrf($h), 'username' => "zz_tsh_su_$tag", 'password' => $pw]);
    $sp = http($su, 'superadmin/admin/tutor_products.php');
    check('the products page opens for the super admin', $sp['code'] === 200 && str_contains($sp['body'], 'Add a product') && str_contains($sp['body'], "ZZ TSH one $tag")
        && !str_contains($sp['body'], "ZZ TSH shut $tag"));
    $bad = http($su, 'superadmin/admin/tutor_products.php', ['_csrf' => csrf($sp['body']), 'action' => 'save', 'id' => 0, 'name' => "ZZ TSH Starter $tag", 'price' => '0.5',
        'days' => '30', 'papers_month' => '5', 'paper_questions' => '30', 'is_active' => '1']);
    check('a price under ₹1 is refused, and the form keeps what was typed', $bad['code'] === 200 && str_contains($bad['body'], 'Price: rupees') && str_contains($bad['body'], "ZZ TSH Starter $tag")
        && !Db::value('SELECT 1 FROM tutor_products WHERE name = ?', ["ZZ TSH Starter $tag"]));
    http($su, 'superadmin/admin/tutor_products.php', ['_csrf' => csrf($sp['body']), 'action' => 'save', 'id' => 0, 'name' => "ZZ TSH Starter $tag", 'price' => '499',
        'days' => '30', 'papers_month' => '5', 'paper_questions' => '30', 'is_active' => '1', 'chapter_ids' => [$one, $shut]]);
    $p1 = (int)Db::value('SELECT id FROM tutor_products WHERE name = ?', ["ZZ TSH Starter $tag"]);
    $products[] = $p1;
    check('a product is saved in paise, with only its open chapter, logged', $p1 > 0 && (int)TutorShop::product($p1)['price_paise'] === 49900
        && TutorShop::productChapterIds($p1) === [$one] && (int)Db::value("SELECT COUNT(*) FROM staff_audit WHERE action = 'tutor.product' AND staff_id = ?", [$staff['su']]) === 1);
    $p2 = TutorShop::saveProduct(['id' => $staff['su'], 'role' => ROLE_SUPER, 'name' => 'ZZ'], ['name' => "ZZ TSH Pro $tag", 'price' => '1,499', 'days' => '90',
        'papers_month' => '20', 'paper_questions' => '80', 'is_active' => 1]);
    $p3 = TutorShop::saveProduct(['id' => $staff['su'], 'role' => ROLE_SUPER, 'name' => 'ZZ'], ['name' => "ZZ TSH Off $tag", 'price' => '99', 'days' => '7',
        'papers_month' => '1', 'paper_questions' => '10', 'is_active' => 0]);
    $products[] = $p2;
    $products[] = $p3;
    check('"1,499" is ₹1,499; a product with no chapters is for every open chapter', (int)TutorShop::product($p2)['price_paise'] === 149900 && TutorShop::productChapterIds($p2) === []);

    // ---- the teacher sees them -------------------------------------------------------------------------
    $tid = Tutor::create($email, ['name' => 'Ravi Shop', 'institute_name' => "ZZ Ravi Classes $tag", 'consent' => 1]);
    $t = $jar();
    $lg = http($t, 'tutor/login.php');
    http($t, 'tutor/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'email', 'email' => $email]);
    $lg = http($t, 'tutor/login.php');
    http($t, 'tutor/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'code', 'code' => lastCode($email)]);
    $home = http($t, 'tutor/index.php');
    check('home says there is no access yet and offers Buy access', $home['code'] === 200 && str_contains($home['body'], 'do not have access') && str_contains($home['body'], 'tutor/products.php'));
    $pg = http($t, 'tutor/products.php');
    check('the products page shows those on sale with their numbers, not the one off sale', $pg['code'] === 200 && str_contains($pg['body'], "ZZ TSH Starter $tag")
        && str_contains($pg['body'], '₹499') && str_contains($pg['body'], '5 papers a month') && str_contains($pg['body'], 'Up to 30 questions a paper')
        && str_contains($pg['body'], '1 chosen chapter') && str_contains($pg['body'], 'Every chapter open to teachers') && !str_contains($pg['body'], "ZZ TSH Off $tag"));
    $co = http($t, 'tutor/products.php?buy=' . $p1);
    check('checkout shows the price, the refund rule and the licence', str_contains($co['body'], 'Pay ₹499 with Razorpay') && str_contains($co['body'], 'not refunded once it has started')
        && str_contains($co['body'], 'for my own students only'));
    http($t, 'tutor/products.php', ['_csrf' => csrf($co['body']), 'product' => $p1]);
    check('without the tick, nothing starts', !Db::value('SELECT 1 FROM payments WHERE tutor_id = ?', [$tid]));
    check('a product off sale cannot be paid for', threw(static fn() => Payments::startTutor($tid, $p3)));

    // ---- Razorpay: pay and come back ----------------------------------------------------------------------
    $r = http($t, 'tutor/products.php', ['_csrf' => csrf($co['body']), 'product' => $p1, 'agree' => '1']);
    $pay = Db::one('SELECT * FROM payments WHERE tutor_id = ? ORDER BY id DESC LIMIT 1', [$tid]);
    check('a payment row for the teacher, no student or plan, off to the link', $pay && $pay['status'] === 'created' && (int)$pay['amount_paise'] === 49900
        && $pay['student_id'] === null && $pay['plan_id'] === null && (int)$pay['product_id'] === $p1 && str_contains($r['loc'], 'pay_mock.php?pay=' . $pay['order_ref']), $r['loc']);
    $g = http($t, $r['loc'], null, true);
    $back = $g['loc'];
    $ret = http($t, $back, null, true);
    $pay = Payments::byRef($pay['order_ref']);
    $u1 = Db::one('SELECT * FROM tutor_purchases WHERE payment_id = ?', [(int)$pay['id']]);
    check('back on our page: paid, the product named, and the way to their papers', $pay['status'] === 'paid' && str_contains($ret['body'], 'Payment received')
        && str_contains($ret['body'], "ZZ TSH Starter $tag") && (str_contains($ret['body'], 'Make your first paper') || str_contains($ret['body'], 'Download your papers')) && str_contains($ret['body'], 'tutor/index.php'));
    check('a purchase of 30 days from today, ₹499 by payment; no plan purchase', $u1 && $u1['starts_on'] === date('Y-m-d') && $u1['ends_on'] === date('Y-m-d', strtotime('+29 days'))
        && (int)$u1['amount_paise'] === 49900 && $u1['source'] === 'payment' && $pay['purchase_id'] === null);
    http($t, $back, null, true);
    check('coming back again starts nothing more', (int)Db::value('SELECT COUNT(*) FROM tutor_purchases WHERE tutor_id = ?', [$tid]) === 1);
    $acc = Tutor::paperAccess(Tutor::find($tid));
    check('the paper builder is open with the product\'s numbers', $acc['open'] && $acc['until'] === $u1['ends_on'] && $acc['per_month'] === 5 && $acc['max_questions'] === 30);
    $who = Tutor::who(Tutor::find($tid));
    $chs = array_map('intval', array_column(PrintPaper::chapters($who), 'id'));
    check('only the product\'s chapter is offered', in_array($one, $chs, true) && !in_array($two, $chs, true) && !in_array($shut, $chs, true));

    // ---- the same product again, by the webhook -------------------------------------------------------------
    Notify::$allowExampleDomains = true;
    $go = Payments::startTutor($tid, $p1);
    $ref = (string)Db::value('SELECT order_ref FROM payments WHERE id = ?', [$go['payment']]);
    $body = json_encode(['event' => 'payment_link.paid', 'payload' => ['payment_link' => ['entity' => ['id' => 'plink_t', 'reference_id' => $ref]],
        'payment' => ['entity' => ['id' => 'pay_TW' . $tag, 'amount' => 100]]]]);
    Payments::razorpayWebhook($body, hash_hmac('sha256', $body, 'mockhook'));
    check('a webhook at the wrong amount starts nothing', Payments::byRef($ref)['status'] === 'created' && (int)Db::value('SELECT COUNT(*) FROM tutor_purchases WHERE tutor_id = ?', [$tid]) === 1);
    $body = str_replace('"amount":100', '"amount":49900', $body);
    Payments::razorpayWebhook($body, hash_hmac('sha256', $body, 'mockhook'));
    $u2 = Db::one('SELECT * FROM tutor_purchases WHERE payment_id = ?', [(int)$go['payment']]);
    check('the right webhook: the second starts the day after the first ends', $u2 && $u2['starts_on'] === date('Y-m-d', strtotime('+30 days'))
        && $u2['ends_on'] === date('Y-m-d', strtotime('+59 days')));
    $mail = (string)Db::value("SELECT body_text FROM mail_queue WHERE kind = 'receipt' AND ref = ?", ['pay:' . (int)$go['payment']]);
    check('a receipt email, with the product, its days and the reference', str_contains($mail, "ZZ TSH Starter $tag") && str_contains($mail, $ref)
        && str_contains($mail, date('j M Y', strtotime($u2['starts_on']))) && str_contains($mail, date('j M Y', strtotime($u2['ends_on']))), substr($mail, 0, 200));
    check('access now runs to the end of the second, without a gap', Tutor::paperAccess(Tutor::find($tid))['until'] === $u2['ends_on']);

    // ---- a second, different product, by PayU ------------------------------------------------------------------
    set_setting('pay_gateway', 'payu');
    set_setting('payu_key', 'PAYUKEY');
    set_setting('payu_salt', Secret::encrypt('payusalt'));
    settings_cache(true);
    $co = http($t, 'tutor/products.php?buy=' . $p2);
    check('PayU asks for a mobile when the account has none', str_contains($co['body'], 'name="phone"') && str_contains($co['body'], 'with PayU'));
    $f = http($t, 'tutor/products.php', ['_csrf' => csrf($co['body']), 'product' => $p2, 'agree' => '1', 'phone' => '9876501234'])['body'];
    preg_match_all('/name="([a-z0-9]+)" value="([^"]*)"/i', $f, $m);
    $ff = array_combine($m[1], array_map('html_entity_decode', $m[2]));
    check('the PayU form is signed, at ₹1,499, in the teacher\'s name', str_contains($f, 'pay_mock.php?payu=1') && ($ff['amount'] ?? '') === '1499.00'
        && ($ff['firstname'] ?? '') === 'Ravi' && hash_equals(Payments::payuRequestHash($ff, 'payusalt'), $ff['hash'] ?? ''));
    $res = ['key' => 'PAYUKEY', 'txnid' => $ff['txnid'], 'amount' => '1499.00', 'productinfo' => $ff['productinfo'], 'firstname' => $ff['firstname'],
        'email' => $ff['email'], 'udf1' => $ff['udf1'], 'udf2' => '', 'udf3' => '', 'udf4' => '', 'udf5' => '', 'status' => 'success', 'mihpayid' => 'PAYUT' . $tag];
    $res['hash'] = Payments::payuResponseHash($res, 'payusalt');
    $ret = http($jar(), 'pay/return.php?g=payu', $res);
    check('PayU success, without our cookie: paid, the way to their papers', str_contains($ret['body'], 'Payment received') && (str_contains($ret['body'], 'Make your first paper') || str_contains($ret['body'], 'Download your papers'))
        && Payments::byRef($ff['txnid'])['status'] === 'paid');
    $acc = Tutor::paperAccess(Tutor::find($tid));
    check('two products: papers added (5 + 20), questions the larger (80)', $acc['per_month'] === 25 && $acc['max_questions'] === 80);
    $chs = array_map('intval', array_column(PrintPaper::chapters($who), 'id'));
    check('a product for every chapter opens all the open ones, never a shut one', in_array($one, $chs, true) && in_array($two, $chs, true) && !in_array($shut, $chs, true));

    // ---- the super admin gives and ends ------------------------------------------------------------------------
    $sp = http($su, 'superadmin/admin/tutor_products.php');
    check('the page lists their purchases and payments', str_contains($sp['body'], 'Ravi Shop') && str_contains($sp['body'], $ff['txnid']) && str_contains($sp['body'], $ref));
    $r = http($su, 'superadmin/admin/tutor_products.php', ['_csrf' => csrf($sp['body']), 'action' => 'grant', 'email' => $email, 'product_id' => $p3, 'note' => '']);
    check('giving without a reason is refused', str_contains($r['body'], 'Say why') && (int)Db::value('SELECT COUNT(*) FROM tutor_purchases WHERE tutor_id = ? AND product_id = ?', [$tid, $p3]) === 0);
    $r = http($su, 'superadmin/admin/tutor_products.php', ['_csrf' => csrf($sp['body']), 'action' => 'grant', 'email' => "nobody.$tag@example.com", 'product_id' => $p3, 'note' => 'x']);
    check('an email that is no teacher is refused', str_contains($r['body'], 'No teacher user has that email'));
    http($su, 'superadmin/admin/tutor_products.php', ['_csrf' => csrf($sp['body']), 'action' => 'grant', 'email' => $email, 'product_id' => $p3, 'note' => 'Paid at the office']);
    $u3 = Db::one('SELECT * FROM tutor_purchases WHERE tutor_id = ? AND product_id = ?', [$tid, $p3]);
    check('given by hand: today for 7 days, nothing paid, logged', $u3 && $u3['source'] === 'staff' && (int)$u3['amount_paise'] === 0 && $u3['ends_on'] === date('Y-m-d', strtotime('+6 days'))
        && (int)Db::value("SELECT COUNT(*) FROM staff_audit WHERE action = 'tutor.grant' AND staff_id = ?", [$staff['su']]) === 1);
    http($su, 'superadmin/admin/tutor_products.php', ['_csrf' => csrf($sp['body']), 'action' => 'end', 'purchase_id' => (int)$u3['id'], 'note' => '']);
    check('ending without a reason is refused', Db::value('SELECT ends_on FROM tutor_purchases WHERE id = ?', [(int)$u3['id']]) === $u3['ends_on']);
    http($su, 'superadmin/admin/tutor_products.php', ['_csrf' => csrf($sp['body']), 'action' => 'end', 'purchase_id' => (int)$u3['id'], 'note' => 'Given by mistake']);
    check('ended: it covers up to yesterday, logged', Db::value('SELECT ends_on FROM tutor_purchases WHERE id = ?', [(int)$u3['id']]) === date('Y-m-d', strtotime('-1 day'))
        && (int)Db::value("SELECT COUNT(*) FROM staff_audit WHERE action = 'tutor.end' AND staff_id = ?", [$staff['su']]) === 1
        && Tutor::paperAccess(Tutor::find($tid))['per_month'] === 25);
    check('a product bought is never deleted', threw(static fn() => TutorShop::deleteProduct(['id' => $staff['su'], 'role' => ROLE_SUPER], $p1)) && TutorShop::product($p1) !== null);
    $p4 = TutorShop::saveProduct(['id' => $staff['su'], 'role' => ROLE_SUPER], ['name' => "ZZ TSH Gone $tag", 'price' => '10', 'days' => '1', 'papers_month' => '1', 'paper_questions' => '1']);
    $products[] = $p4;
    TutorShop::deleteProduct(['id' => $staff['su'], 'role' => ROLE_SUPER], $p4);
    check('one nobody bought is deleted', TutorShop::product($p4) === null);

    // ---- the super admin's own grant still wins ------------------------------------------------------------------
    Tutor::setAccess(['id' => $staff['su'], 'role' => ROLE_SUPER], $tid, date('Y-m-d', strtotime('+200 days')), '3', '');
    $acc = Tutor::paperAccess(Tutor::find($tid));
    check('their own limit wins over the products; the later end is shown', $acc['per_month'] === 3 && $acc['max_questions'] === 80 && $acc['until'] === date('Y-m-d', strtotime('+200 days')));
    Tutor::setAccess(['id' => $staff['su'], 'role' => ROLE_SUPER], $tid, '', '', '');

    // ---- teachers' money stays off the plans' pages ----------------------------------------------------------------
    check('Revenue (plans) does not count the teachers\' payments', Revenue::summary(date('Y-m-d'), date('Y-m-d'), true)['income'] === $revenueBefore);
    $staff['ad'] = Db::insert('admin_users', ['username' => "zz_tsh_ad_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ tsh ad', 'role' => ROLE_ADMIN]);
    $ad = $jar();
    $h = http($ad, 'login.php')['body'];
    http($ad, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_tsh_ad_$tag", 'password' => $pw]);
    $ap = http($ad, 'admin/payments.php');
    check('the admin\'s Payments page lists no teacher payment', $ap['code'] === 200 && !str_contains($ap['body'], $ref) && !str_contains($ap['body'], $ff['txnid']));
    check('the admin never opens the teacher products page', http($ad, 'superadmin/admin/tutor_products.php')['code'] !== 200);

    // ---- their page and their data -----------------------------------------------------------------------------
    $pg = http($t, 'tutor/products.php');
    check('their page lists what they bought, one waiting to start', str_contains($pg['body'], 'What you bought') && str_contains($pg['body'], '>Starts later<') && str_contains($pg['body'], 'Given by the institute'));
    $ex = Tutor::export($tid);
    check('their data download lists the purchases', count($ex['purchases'] ?? []) === 4 && ($ex['purchases'][0]['product'] ?? '') !== '');

    clearstatcache();
    $logged = is_file($logFile) ? (string)file_get_contents($logFile, false, null, $logAt) : '';
    check('no PHP warning was logged', !preg_match('/PHP (Warning|Notice|Deprecated|Fatal)/', $logged), substr($logged, 0, 300));
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    Notify::$allowExampleDomains = false;
    if ($tid) {
        Db::run('DELETE FROM mail_queue WHERE ref IN (SELECT CONCAT("pay:", id) FROM payments WHERE tutor_id = ?)', [$tid]);
        Db::run('DELETE FROM payments WHERE tutor_id = ?', [$tid]);
        Db::run('DELETE FROM tutor_purchases WHERE tutor_id = ?', [$tid]);
        Db::run("DELETE FROM print_papers WHERE owner_kind = 'tutor' AND owner_id = ?", [$tid]);
    }
    Db::run('DELETE FROM tutors WHERE email = ?', [$email]);
    foreach ($products as $id) {
        Db::run('DELETE FROM tutor_purchases WHERE product_id = ?', [$id]);
        Db::run('DELETE FROM tutor_products WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM tutor_products WHERE name LIKE ?', ["ZZ TSH % $tag"]);
    Db::run('DELETE FROM consents WHERE email = ?', [$email]);
    Db::run('DELETE FROM otp_codes WHERE target = ?', [$email]);
    foreach (glob(Mailer::outboxDir() . '/*_' . preg_replace('/[^a-z0-9.@_-]/i', '_', $email) . '.eml') ?: [] as $fl) {
        @unlink($fl);
    }
    foreach ($staff as $id) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM login_attempts WHERE username IN (?, ?)', ["zz_tsh_su_$tag", "zz_tsh_ad_$tag"]);
    foreach ($chapters as $id) {
        Db::run('DELETE FROM chapters WHERE id = ?', [$id]);
    }
    Db::run('UPDATE chapters SET tutor_open = 0');
    if ($openBefore) {
        Db::run('UPDATE chapters SET tutor_open = 1 WHERE id IN (' . implode(',', $openBefore) . ')');
    }
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    foreach ($jars as $j) {
        @unlink($j);
    }
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
