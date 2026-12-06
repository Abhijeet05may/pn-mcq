<?php
// Teacher users, 1.77.0: printing is part of the plan. A paper, its Set B
// and its answer key print only while access runs, or the super admin's days
// after it; the papers stay. A print made on the free trial carries the
// trial's mark on every page, a paid one or the super admin's own grant does
// not. Home warns three days before access ends and once it has; the email
// goes once for each stage and end date, never while a renewal already
// follows on. Removes everything it made, and puts settings back.
//
//     php tools/test_tutor_print_plan.php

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
$day = static fn(int $n): string => date('Y-m-d', strtotime(($n >= 0 ? '+' : '') . $n . ' days'));

if (MAIL_CRED !== null || APP_ENV !== 'development') {
    echo "This test needs a development machine with no mail in the credentials file.\n";
    exit(1);
}

$tag = strtolower(bin2hex(random_bytes(3)));
$pw = 'Zz#' . bin2hex(random_bytes(4));
$emails = ["zz.pp1.$tag@example.com", "zz.pp2.$tag@example.com"];
$staffId = 0;
$chapter = 0;
$qids = [];
$products = [];
$jars = [];
$saved = [];
foreach (['tutor_free_papers_month', 'staff_2step', 'staff_alert_email', 'tutors_enabled', 'tutor_print_grace_days', 'tutor_papers_month', 'tutor_paper_questions', 'mail_driver', 'mail_host', 'site_address'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('tutors_enabled', '1');
set_setting('mail_driver', 'smtp');
set_setting('mail_host', '');
Db::run("DELETE FROM app_settings WHERE setting_key = 'tutor_print_grace_days'");
// These checks are about accounts with no free plan (1.79.0 adds one; tools/test_tutor_free_plan.php covers it).
set_setting('tutor_free_papers_month', '0');
settings_cache(true);
$openBefore = array_map('intval', array_column(Db::all('SELECT id FROM chapters WHERE tutor_open = 1'), 'id'));
$jar = static function () use (&$jars): string {
    $j = (string)tempnam(sys_get_temp_dir(), 'pp');
    $jars[] = $j;
    return $j;
};
$signIn = static function (string $email) use ($jar): string {
    $j = $jar();
    $lg = http($j, 'tutor/login.php');
    http($j, 'tutor/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'email', 'email' => $email]);
    $lg = http($j, 'tutor/login.php');
    http($j, 'tutor/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'code', 'code' => lastCode($email)]);
    return $j;
};

try {
    $staffId = Db::insert('admin_users', ['username' => "zz_pp_su_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ pp su', 'role' => ROLE_SUPER]);
    $su = (array)Db::one('SELECT * FROM admin_users WHERE id = ?', [$staffId]);
    $course = Course::names()[0] ?? 'IIT-JEE Mains';
    $chapter = Db::insert('chapters', ['name' => "ZZ PP chapter $tag", 'category' => $course, 'is_visible' => 1, 'tutor_open' => 1]);
    for ($i = 1; $i <= 3; $i++) {
        $qids[] = Db::insert('questions', ['chapter_id' => $chapter, 'category' => $course, 'question_type' => 'single', 'question' => "ZZ PP q$i $tag",
            'option1' => 'a', 'option2' => 'b', 'option3' => 'c', 'option4' => 'd', 'correct_options' => '2', 'difficulty' => 'medium', 'is_active' => 1, 'source' => 'manual']);
    }
    $products['trial'] = Db::insert('tutor_products', ['name' => "ZZ PP trial $tag", 'price_paise' => 100, 'days' => 7, 'papers_month' => 3, 'paper_questions' => 10, 'is_active' => 0]);
    $products['paid'] = Db::insert('tutor_products', ['name' => "ZZ PP paid $tag", 'price_paise' => 25000, 'days' => 30, 'papers_month' => 10, 'paper_questions' => 30, 'is_active' => 1]);

    // ---- the free trial: prints carry its mark ------------------------------------------------------
    $tid = Tutor::create($emails[0], ['name' => 'Kavya Nair', 'institute_name' => "ZZ Kavya Classes $tag", 'consent' => 1]);
    $trialBuy = TutorShop::grant($tid, $products['trial'], 'staff', 0, null, TutorShop::TRIAL_NOTE, null);
    $who = Tutor::who(Tutor::find($tid));
    $pid = PrintPaper::create($who, ['kind' => 'dpp', 'title' => "ZZ PP paper $tag", 'header_name' => 'ZZ Kavya']);
    PrintPaper::addRandom($who, $pid, $chapter, '', '', 2);
    $t = $signIn($emails[0]);
    check('on the free trial, prints are open and marked as the trial\'s', Tutor::printBlock(Tutor::find($tid)) === null && Tutor::printsAsTrial(Tutor::find($tid)));
    $out = http($t, 'tutor/paper_out.php?id=' . $pid);
    $key = http($t, 'tutor/paper_out.php?id=' . $pid . '&key=1');
    check('every printed page carries the mark, the answer key too, and the foot says so', $out['code'] === 200 && str_contains($out['body'], 'class="trial-mark"')
        && str_contains($out['body'], 'Free trial · ' . e(brand_name())) && str_contains($out['body'], 'Made on a free trial') && str_contains($key['body'], 'class="trial-mark"'));
    $pg = http($t, 'tutor/paper.php?id=' . $pid);
    check('the paper page says the trial\'s prints are marked', str_contains($pg['body'], 'carries a "Free trial" mark') && str_contains($pg['body'], 'tutor/paper_out.php?id=' . $pid));

    // ---- Home warns before the end -----------------------------------------------------------------
    Db::run('UPDATE tutor_purchases SET ends_on = ? WHERE id = ?', [$day(2), $trialBuy]);
    $r = Tutor::renewState(Tutor::find($tid));
    check('with two days left the state is "soon", and says it is the trial', $r !== null && $r['stage'] === 'soon' && $r['days'] === 2 && $r['until'] === $day(2) && $r['trial'], json_encode($r));
    $home = http($t, 'tutor/index.php');
    check('Home shows the band with the day and a Renew button', str_contains($home['body'], 'tp-renew-band soon') && str_contains($home['body'], 'Your free trial ends in 2 days')
        && str_contains($home['body'], '>Renew</a>'));

    // ---- a paid purchase: no mark; a renewal waiting stops the warning -------------------------------
    $paidBuy = TutorShop::grant($tid, $products['paid'], 'staff', 0, null, 'ZZ paid by hand', $su);
    check('with a paid purchase running, prints carry no mark', !Tutor::printsAsTrial(Tutor::find($tid))
        && !str_contains(http($t, 'tutor/paper_out.php?id=' . $pid)['body'], 'class="trial-mark"'));
    Db::run('UPDATE tutor_purchases SET starts_on = ?, ends_on = ? WHERE id = ?', [$day(3), $day(32), $paidBuy]);
    check('a renewal that starts the day after carries the end on, so there is no warning', Tutor::renewState(Tutor::find($tid)) === null
        && !str_contains(http($t, 'tutor/index.php')['body'], 'tp-renew-band'));
    Db::run('DELETE FROM tutor_purchases WHERE id = ?', [$paidBuy]);

    // ---- the reminder emails -------------------------------------------------------------------------
    Notify::$allowExampleDomains = true;
    set_setting('site_address', 'http://localhost/pn-mcq');
    settings_cache(true);
    $before = (int)Db::value("SELECT COUNT(*) FROM mail_queue WHERE kind = 'tutor_access' AND to_email = ?", [$emails[0]]);
    $n = Tutor::queueRenewReminders();
    $row = Db::one("SELECT * FROM mail_queue WHERE kind = 'tutor_access' AND to_email = ? ORDER BY id DESC LIMIT 1", [$emails[0]]);
    check('an email is queued three days or less before the end, naming the day', $n >= 1 && $row !== null && $row['ref'] === 'tutorend:' . $tid . ':' . $day(2)
        && str_contains((string)$row['subject'], 'Your free trial ends on ' . date('j M', strtotime($day(2)))), json_encode($row));
    Tutor::queueRenewReminders();
    check('it is queued once for that end date', (int)Db::value("SELECT COUNT(*) FROM mail_queue WHERE kind = 'tutor_access' AND to_email = ?", [$emails[0]]) === $before + 1);

    // ---- access ended: nothing prints, the papers stay ------------------------------------------------
    Db::run('UPDATE tutor_purchases SET starts_on = ?, ends_on = ? WHERE id = ?', [$day(-7), $day(-1), $trialBuy]);
    $tu = Tutor::find($tid);
    check('once access ended, printing is closed with the reason', str_contains((string)Tutor::printBlock($tu), 'Your access ended on ' . date('j M Y', strtotime($day(-1)))));
    foreach (['', '&set=B', '&key=1'] as $q) {
        $o = http($t, 'tutor/paper_out.php?id=' . $pid . $q);
        check('the print page' . ($q ?: ' (paper)') . ' sends them back to the paper', $o['code'] === 302 && str_contains($o['loc'], 'tutor/paper.php?id=' . $pid));
    }
    $pg = http($t, 'tutor/paper.php?id=' . $pid);
    check('the paper page offers Buy access in place of printing, and the paper is kept', str_contains($pg['body'], 'Renew it to print') && str_contains($pg['body'], 'tutor/products.php')
        && !str_contains($pg['body'], 'tutor/paper_out.php') && (bool)PrintPaper::find($pid));
    $pl = http($t, 'tutor/papers.php');
    check('My papers says so too, with "Renew to print" on the card', str_contains($pl['body'], 'Renew to print') && str_contains($pl['body'], 'class="tp-renew"'));
    $home = http($t, 'tutor/index.php');
    check('Home shows the "ended" band', str_contains($home['body'], 'tp-renew-band ended') && str_contains($home['body'], 'Your free trial ended on'));
    Tutor::queueRenewReminders();
    check('and the "ended" email is queued, once', (int)Db::value("SELECT COUNT(*) FROM mail_queue WHERE kind = 'tutor_access' AND to_email = ? AND ref = ?", [$emails[0], 'tutorended:' . $tid . ':' . $day(-1)]) === 1);

    // ---- the super admin's days after the end --------------------------------------------------------
    $sj = $jar();
    $h = http($sj, 'super/login.php')['body'];
    http($sj, 'super/login.php', ['_csrf' => csrf($h), 'username' => "zz_pp_su_$tag", 'password' => $pw]);
    $sp = http($sj, 'superadmin/admin/tutors.php');
    check('the usual limits ask for the days papers still print', str_contains($sp['body'], 'name="tutor_print_grace_days"'));
    $r = http($sj, 'superadmin/admin/tutors.php', ['_csrf' => csrf($sp['body']), 'action' => 'defaults', 'tutor_papers_month' => '20', 'tutor_paper_questions' => '60', 'tutor_print_grace_days' => '31']);
    settings_cache(true);
    check('more than 30 days is refused', Tutor::printGraceDays() === 0);
    http($sj, 'superadmin/admin/tutors.php', ['_csrf' => csrf($sp['body']), 'action' => 'defaults', 'tutor_papers_month' => '20', 'tutor_paper_questions' => '60', 'tutor_print_grace_days' => '2']);
    settings_cache(true);
    check('with 2 days, a paper ended yesterday still prints (still marked as the trial\'s)', Tutor::printGraceDays() === 2 && Tutor::printBlock(Tutor::find($tid)) === null
        && Tutor::printsAsTrial(Tutor::find($tid)) && str_contains(http($t, 'tutor/paper_out.php?id=' . $pid)['body'], 'class="trial-mark"'));
    Db::run('UPDATE tutor_purchases SET ends_on = ? WHERE id = ?', [$day(-3), $trialBuy]);
    check('but not three days after', Tutor::printBlock(Tutor::find($tid)) !== null && http($t, 'tutor/paper_out.php?id=' . $pid)['code'] === 302);

    // ---- the super admin's own grant: no mark ------------------------------------------------------
    $tid2 = Tutor::create($emails[1], ['name' => 'Arjun Rao', 'institute_name' => "ZZ Arjun $tag", 'consent' => 1]);
    Tutor::setAccess($su, $tid2, $day(20), '', '');
    check('a grant of the super admin\'s own prints without the trial\'s mark, and has no warning yet', Tutor::printBlock(Tutor::find($tid2)) === null
        && !Tutor::printsAsTrial(Tutor::find($tid2)) && Tutor::renewState(Tutor::find($tid2)) === null);
} finally {
    Notify::$allowExampleDomains = false;
    Db::run('UPDATE chapters SET tutor_open = 0');
    if ($openBefore) {
        Db::run('UPDATE chapters SET tutor_open = 1 WHERE id IN (' . implode(',', $openBefore) . ')');
    }
    foreach ($emails as $em) {
        foreach (Db::all('SELECT id FROM tutors WHERE email = ?', [$em]) as $row) {
            Db::run("DELETE i FROM print_paper_items i JOIN print_papers p ON p.id = i.paper_id WHERE p.owner_kind = 'tutor' AND p.owner_id = ?", [$row['id']]);
            Db::run("DELETE FROM print_papers WHERE owner_kind = 'tutor' AND owner_id = ?", [$row['id']]);
            Db::run('DELETE FROM tutor_purchases WHERE tutor_id = ?', [$row['id']]);
            Db::run('DELETE FROM tutors WHERE id = ?', [$row['id']]);
        }
        Db::run('DELETE FROM consents WHERE email = ?', [$em]);
        Db::run('DELETE FROM otp_codes WHERE target = ?', [$em]);
        Db::run('DELETE FROM mail_queue WHERE to_email = ?', [$em]);
        foreach (glob(Mailer::outboxDir() . '/*_' . preg_replace('/[^a-z0-9.@_-]/i', '_', $em) . '.eml') ?: [] as $fl) {
            @unlink($fl);
        }
    }
    foreach ($products as $id) {
        Db::run('DELETE FROM tutor_purchases WHERE product_id = ?', [$id]);
        Db::run('DELETE FROM tutor_products WHERE id = ?', [$id]);
    }
    if ($qids) {
        Db::run('DELETE FROM questions WHERE id IN (' . implode(',', array_map('intval', $qids)) . ')');
    }
    if ($chapter) {
        Db::run('DELETE FROM chapters WHERE id = ?', [$chapter]);
    }
    if ($staffId) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$staffId]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$staffId]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$staffId]);
    }
    Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_pp_su_$tag"]);
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    foreach ($jars as $j) {
        @unlink($j);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
