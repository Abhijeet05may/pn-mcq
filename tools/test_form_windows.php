<?php
// The add and edit forms of the list pages as windows (1.93.0 admin, 1.94.0
// question bank and teacher panel), over HTTP as the super admin (who opens
// every staff page) and as a teacher on a batch: each page draws its window
// (dialog.pp) and a button that opens it, keeps it closed on a plain visit,
// prints it open when asked for (?open=, the way in without script), and a
// refused save opens it again with the reason inside. Removes its rows.
//
//     php tools/test_form_windows.php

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
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1, CURLOPT_FOLLOWLOCATION => 1,
        CURLOPT_HTTPHEADER => ['Accept: text/html', 'Sec-Fetch-Dest: document']]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $r = (string)curl_exec($c);
    $hs = curl_getinfo($c, CURLINFO_HEADER_SIZE);
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => substr($r, $hs)];
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}
/** One page's window: drawn closed, a button opens it, its form inside, printed open when asked for. */
function fw_window(string $jar, string $p, string $id): void
{
    $plain = http($jar, $p);
    $w = win($plain['body'], $id);
    $ready = $plain['code'] === 200 && $w !== null;
    check("$p: the window is drawn, closed", $ready && !$w['open'], (string)$plain['code']);
    check("$p: a button opens it", preg_match('#data-pp="pp-' . preg_quote($id, '#') . '"#', $plain['body']) === 1);
    check("$p: its form is inside, with Cancel and a submit", $ready && str_contains($w['body'], '<form method="post"') && str_contains($w['body'], 'pp-close') && str_contains($w['body'], 'type="submit"'));
    $asked = win(http($jar, $p . (str_contains($p, '?') ? '&' : '?') . 'open=' . $id)['body'], $id);
    check("$p: asked for, it is printed open (the way in without script)", $asked !== null && $asked['open']);
}

/** The window's own markup: its dialog tag (open or not) and what is inside it. */
function win(string $h, string $id): ?array
{
    if (!preg_match('#<dialog class="pp[^"]*" id="pp-' . preg_quote($id, '#') . '"[^>]*?( open)?>(.*?)</dialog>#s', $h, $m)) {
        return null;
    }
    return ['open' => $m[1] !== '', 'body' => $m[2]];
}

$tag = bin2hex(random_bytes(3));
$pw = 'Zz#' . bin2hex(random_bytes(4));
$saved = [];
foreach (['staff_2step', 'staff_alert_email'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
$su = 0;
$teacher = 0;
$batch = 0;
$chapter = 0;

try {
    $su = Db::insert('admin_users', ['username' => "zz_fw_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ fw', 'role' => ROLE_SUPER]);
    $batch = Batch::save(['name' => "ZZ FW $tag", 'category' => '', 'session_label' => '', 'starts_on' => '', 'ends_on' => '', 'description' => '', 'is_active' => 1], 0);
    $jar = (string)tempnam(sys_get_temp_dir(), 'fw');
    $h = http($jar, 'super/login.php')['body'];
    http($jar, 'super/login.php', ['_csrf' => csrf($h), 'username' => "zz_fw_$tag", 'password' => $pw]);

    // page => [window id, query to open it]
    $pages = [
        'admin/batches.php' => ['batch', 'open=batch'],
        'admin/calendar.php' => ['event', 'open=event'],
        'admin/timetable.php?batch=' . $batch => ['slot', 'open=slot'],
        'admin/lectures.php' => ['lecture', 'open=lecture'],
        'admin/enquiries.php' => ['enquiry', 'open=enquiry'],
        'admin/announcements.php' => ['notice', 'open=notice'],
        'admin/surveys.php' => ['survey', 'open=survey'],
        'admin/ptm.php' => ['ptm', 'open=ptm'],
        'admin/plans.php' => ['plan', 'open=plan'],
        'admin/coupons.php' => ['coupon', 'open=coupon'],
        'admin/fee_structures.php' => ['fee', 'open=fee'],
        'admin/ledger.php' => ['entry', 'open=entry'],
        'admin/payroll.php?tab=profiles' => ['profile', 'open=profile'],
        'admin/tutor_products.php' => ['product', 'open=product'],
        'admin/posters.php' => ['poster', 'open=poster'],
        'super/branches.php' => ['branch', 'open=branch'],
        // 1.94.0
        'qbank/chapters.php' => ['chapter', 'open=chapter'],
        'qbank/mock_papers.php' => ['mock', 'open=mock'],
        'admin/offline_tests.php' => ['offline', 'open=offline'],
        'admin/report_cards.php' => ['term', 'open=term'],
    ];
    $chapter = (int)Db::value('SELECT id FROM chapters ORDER BY id LIMIT 1');
    if ($chapter) {
        $pages['qbank/topics.php?chapter=' . $chapter] = ['topics', 'open=topics'];
    }
    foreach ($pages as $p => [$id]) {
        fw_window($jar, $p, $id);
    }
    $rc = http($jar, 'admin/report_cards.php')['body'];
    check('report cards: the grades window and its button', win($rc, 'grades') !== null && str_contains($rc, 'data-pp="pp-grades"'));

    // The teacher's pages, as a teacher on the batch.
    $teacher = Db::insert('admin_users', ['username' => "zz_fwt_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ fwt', 'role' => ROLE_TEACHER]);
    Batch::addTeacher($batch, $teacher, 0);
    $suRow = Db::one('SELECT * FROM admin_users WHERE id = ?', [$su]);
    StaffAccess::savePerson($teacher, ['teach.materials' => 1], null, $suRow);
    $tj = (string)tempnam(sys_get_temp_dir(), 'fwt');
    $h = http($tj, 'login.php')['body'];
    http($tj, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_fwt_$tag", 'password' => $pw]);
    $teacherPages = ['teacher/homework.php' => 'homework', 'teacher/notices.php' => 'notice', 'teacher/tests.php' => 'test',
        'teacher/offline_tests.php' => 'offline', 'teacher/leave.php' => 'leave', 'teacher/classes.php' => 'extra'];
    if (Features::on('videos')) {
        $teacherPages['teacher/lectures.php'] = 'lecture';
    }
    if (Notes::tree(true)) {
        $teacherPages['teacher/materials.php'] = 'material';
    }
    foreach ($teacherPages as $p => $id) {
        fw_window($tj, $p, $id);
    }
    $page = http($tj, 'teacher/leave.php')['body'];
    $r = http($tj, 'teacher/leave.php', ['_csrf' => csrf($page), 'kind' => 'casual', 'starts_on' => '', 'ends_on' => '', 'reason' => "ZZ leave $tag"]);
    $back = win($r['body'], 'leave');
    check('teacher: a refused leave request comes back open with the reason and the words typed', $back !== null && $back['open'] && str_contains($back['body'], 'notice-error') && str_contains($back['body'], "ZZ leave $tag"));
    // The extra windows on two pages.
    $cp = http($jar, 'admin/coupons.php')['body'];
    check('codes: the redeem window and its button', win($cp, 'redeem') !== null && str_contains($cp, 'data-pp="pp-redeem"'));
    $tp = http($jar, 'admin/tutor_products.php')['body'];
    check('teacher products: the code window and its button', win($tp, 'pcode') !== null && str_contains($tp, 'data-pp="pp-pcode"'));

    // Edit opens the window with the batch in it.
    $ed = win(http($jar, 'admin/batches.php?edit=' . $batch)['body'], 'batch');
    check('Edit: the window is printed open with the batch', $ed !== null && $ed['open'] && str_contains($ed['body'], "ZZ FW $tag") && str_contains($ed['body'], 'Change batch'));

    // A refused save opens the window again with the reason inside it.
    $page = http($jar, 'admin/announcements.php')['body'];
    $r = http($jar, 'admin/announcements.php', ['_csrf' => csrf($page), 'action' => 'save', 'title' => '', 'batch_id' => '', 'body' => "ZZ body $tag"]);
    $back = win($r['body'], 'notice');
    check('a refusal: the window comes back open with the reason inside', $back !== null && $back['open'] && str_contains($back['body'], 'notice-error') && str_contains($back['body'], "ZZ body $tag"));
    $page = http($jar, 'admin/batches.php')['body'];
    $r = http($jar, 'admin/batches.php', ['_csrf' => csrf($page), 'action' => 'save', 'id' => 0, 'name' => '', 'is_active' => 1]);
    $back = win($r['body'], 'batch');
    check('a refusal of a batch: the window comes back open', $back !== null && $back['open'] && str_contains($back['body'], 'notice-error'));
} finally {
    if ($batch) {
        Batch::delete($batch);
    }
    Db::run('DELETE FROM announcements WHERE body = ?', ["ZZ body $tag"]);
    if ($teacher) {
        Db::run('DELETE FROM staff_permissions WHERE audience = ?', ['person:' . $teacher]);
        Db::run("DELETE FROM staff_audit WHERE action = 'access.person' AND target LIKE ?", ['ZZ fwt%']);
        Db::run('DELETE FROM staff_leaves WHERE staff_id = ?', [$teacher]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ? OR username_tried = ?', [$teacher, "zz_fwt_$tag"]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_fwt_$tag"]);
        Db::run('DELETE FROM batch_teachers WHERE admin_user_id = ?', [$teacher]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$teacher]);
    }
    if ($su) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$su]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ? OR username_tried = ?', [$su, "zz_fw_$tag"]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_fw_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$su]);
    }
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
