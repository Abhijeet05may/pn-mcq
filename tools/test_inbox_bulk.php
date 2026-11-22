<?php
// Students' and parents' inbox, and messages to many (migration 072): the
// inbox lists what is new for a student from the tables that hold it
// (homework of their batch, a class of theirs cancelled, a doubt answered,
// notices of their batch or of everyone) and never another batch's; a
// parent's lists their child's, with absent marks, and not the child's
// doubts; opening it marks everything seen and the count beside it falls to
// none. A message to many reaches exactly a batch's students or parents,
// every institute student, or enquiries in a state; a notice only where it
// can go; one email per address with the stop link honoured; the site's
// daily limit; the two steps on the page; an admin kept to a branch reaches
// only that branch; a teacher cannot open it; the switch closes it.
// Removes what it made.
//
//     php tools/test_inbox_bulk.php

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
function http(string $jar, string $p, ?array $post = null): array
{
    $c = curl_init(BASE . $p);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1,
        CURLOPT_HTTPHEADER => ['Accept: text/html', 'Sec-Fetch-Dest: document']]);
    if ($post !== null) {
        $post = captcha_add($jar, $p, $post);
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $r = (string)curl_exec($c);
    $hs = curl_getinfo($c, CURLINFO_HEADER_SIZE);
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}
function refused(callable $f, string $needle = ''): bool
{
    try {
        $f();
    } catch (RuntimeException | InvalidArgumentException $e) {
        return $needle === '' || str_contains($e->getMessage(), $needle);
    }
    return false;
}
$titles = static fn(array $items): array => array_column($items, 'title');
$texts = static fn(array $items): string => implode(' | ', array_column($items, 'text'));

check('migration 072 has run here', Inbox::ready() && Bulk::ready());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$batches = [];
$students = [];
$parents = [];
$branches = [];
$enquiries = [];
$jars = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'student_login', 'feature_bulk', 'feature_parents', 'feature_homework', 'feature_timetable',
          'feature_doubts', 'feature_crm', 'branches_enabled'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('student_login', 'optional');
foreach (['feature_bulk', 'feature_parents', 'feature_homework', 'feature_timetable', 'feature_doubts', 'feature_crm'] as $k) {
    set_setting($k, '1');
}
set_setting('branches_enabled', '0');
Notify::$allowExampleDomains = true;
$emailA = "zz-ib-$tag@example.com";
$emailB = "zz-ibb-$tag@example.com";
$emailP = "zz-ibp-$tag@example.com";
$emailL = "zz-ibl-$tag@example.com";
$emailL2 = "zz-ibl2-$tag@example.com";
$fakeCap = 0;

try {
    foreach (['ad' => ROLE_ADMIN, 'lim' => ROLE_ADMIN, 't' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_ib_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ Ib $k", 'role' => $role]);
    }
    $admin = ['id' => $staff['ad'], 'role' => ROLE_ADMIN, 'name' => 'ZZ Ib ad'];
    $b1 = Batch::save(['name' => "ZZ IB1 $tag", 'is_active' => 1]);
    $b2 = Batch::save(['name' => "ZZ IB2 $tag", 'is_active' => 1]);
    array_push($batches, $b1, $b2);
    $students['A'] = $sA = Student::save(0, ['roll_no' => "ZZIB{$TAG}A", 'name' => 'ZZ Ib A', 'email' => $emailA, 'batch_id' => $b1, 'is_active' => 1], 'secret123');
    $students['B'] = $sB = Student::save(0, ['roll_no' => "ZZIB{$TAG}B", 'name' => 'ZZ Ib B', 'email' => $emailB, 'batch_id' => $b2, 'is_active' => 1], 'secret123');
    foreach ($students as $id) {
        consent_ok($id);
    }
    Guardian::link($admin, $sA, ['name' => 'ZZ Ib Parent', 'email' => $emailP, 'phone' => '9810033333', 'relation' => 'father']);
    $parents[] = $pid = (int)Db::value('SELECT parent_id FROM parent_students WHERE student_id = ?', [$sA]);
    $parent = Guardian::find($pid);

    // ---- the inbox -------------------------------------------------------------------------------
    Db::insert('homework', ['batch_id' => $b1, 'title' => "ZZ Vectors sheet $tag", 'due_at' => date('Y-m-d H:i:s', strtotime('+3 days')), 'max_marks' => 10, 'is_active' => 1, 'created_by_id' => $staff['t']]);
    Db::insert('homework', ['batch_id' => $b2, 'title' => "ZZ Optics sheet $tag", 'due_at' => date('Y-m-d H:i:s', strtotime('+3 days')), 'max_marks' => 10, 'is_active' => 1, 'created_by_id' => $staff['t']]);
    Db::insert('announcements', ['title' => "ZZ B2 notice $tag", 'batch_id' => $b2, 'created_by' => 'ZZ']);
    Db::insert('announcements', ['title' => "ZZ All notice $tag", 'batch_id' => null, 'created_by' => 'ZZ']);
    $tomorrow = date('Y-m-d', strtotime('+1 day'));
    Db::insert('class_sessions', ['batch_id' => $b1, 'class_date' => $tomorrow, 'starts_at' => '10:00:00', 'ends_at' => '11:00:00', 'status' => 'cancelled',
        'note' => 'Teacher unwell', 'marked_at' => date('Y-m-d H:i:s'), 'created_by_id' => $staff['ad']]);
    $past = Db::insert('class_sessions', ['batch_id' => $b1, 'class_date' => date('Y-m-d'), 'starts_at' => '00:00:00', 'ends_at' => '00:30:00', 'status' => 'taught',
        'marked_at' => date('Y-m-d H:i:s'), 'created_by_id' => $staff['ad']]);
    Db::insert('student_attendance', ['session_id' => $past, 'student_id' => $sA, 'status' => 'absent', 'marked_by_id' => $staff['t'], 'marked_at' => date('Y-m-d H:i:s')]);
    Db::insert('doubts', ['student_id' => $sA, 'body' => 'ZZ doubt', 'reply' => 'ZZ reply', 'status' => 'answered', 'replied_at' => date('Y-m-d H:i:s')]);

    $ia = Inbox::student($sA);
    $ib = Inbox::student($sB);
    check('a student sees their batch\'s homework, not another batch\'s', str_contains($texts($ia), "ZZ Vectors sheet $tag") && !str_contains($texts($ia), "ZZ Optics sheet $tag"), $texts($ia));
    check('a class of theirs cancelled, with the reason', in_array('Class cancelled', $titles($ia), true) && str_contains($texts($ia), 'Teacher unwell'));
    check('a doubt answered', in_array('Doubt answered', $titles($ia), true));
    check('notices of everyone, not of another batch', str_contains($texts($ia), "ZZ All notice $tag") && !str_contains($texts($ia), "ZZ B2 notice $tag"));
    check('the other student sees their own batch\'s', str_contains($texts($ib), "ZZ B2 notice $tag") && str_contains($texts($ib), "ZZ Optics sheet $tag")
        && !in_array('Class cancelled', $titles($ib), true) && !in_array('Doubt answered', $titles($ib), true));
    check('a student\'s inbox has no absent mark', !in_array('Absent', $titles($ia), true));
    $ip = Inbox::parent($parent);
    check('a parent sees the child\'s homework, cancelled class and absent mark', str_contains($texts($ip), "ZZ Vectors sheet $tag")
        && in_array('Class cancelled', $titles($ip), true) && in_array('Absent', $titles($ip), true));
    check('a parent does not see the child\'s doubts, nor another batch\'s work', !in_array('Doubt answered', $titles($ip), true) && !str_contains($texts($ip), "ZZ Optics sheet $tag"));
    check('a parent\'s links go to the parent\'s pages', !array_filter($ip, static fn($it) => !str_starts_with((string)$it['link'], 'parent/')));
    check('newest first', $ia === Inbox::student($sA) && strcmp((string)$ia[0]['at'], (string)end($ia)['at']) >= 0);

    Db::run('UPDATE students SET notices_seen_at = NULL WHERE id = ?', [$sA]);
    check('never opened: everything is new', Inbox::newCount($ia, Inbox::seenAt('student', $sA)) === count($ia) && count($ia) >= 4);
    Inbox::markSeen('student', $sA);
    check('opened: nothing is new', Inbox::newCount(Inbox::student($sA), Inbox::seenAt('student', $sA)) === 0);
    Db::run('UPDATE students SET notices_seen_at = NOW() - INTERVAL 1 HOUR WHERE id = ?', [$sA]);
    Db::run("UPDATE announcements SET created_at = NOW() - INTERVAL 2 HOUR WHERE title = ?", ["ZZ All notice $tag"]);
    $n = Inbox::newCount(Inbox::student($sA), Inbox::seenAt('student', $sA));
    check('only what came after the last look is new', $n === count(Inbox::student($sA)) - 1, (string)$n);

    // ---- the pages --------------------------------------------------------------------------------
    Db::run('UPDATE students SET notices_seen_at = NULL WHERE id = ?', [$sA]);
    $ja = (string)tempnam(sys_get_temp_dir(), 'ib');
    $jars[] = $ja;
    $l = http($ja, 'student/login.php')['body'];
    http($ja, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => "ZZIB{$TAG}A", 'password' => 'secret123']);
    $home = http($ja, 'student/home.php');
    check('the bell shows the count and the menu has Inbox', $home['code'] === 200 && str_contains($home['body'], 's-bell-n') && str_contains($home['body'], 'student/inbox.php'), (string)$home['code']);
    $page = http($ja, 'student/inbox.php');
    check('the inbox page lists the news', $page['code'] === 200 && str_contains($page['body'], "ZZ Vectors sheet $tag") && str_contains($page['body'], 'Teacher unwell'));
    check('opening it marks it seen', Inbox::seenAt('student', $sA) !== null);
    check('afterwards the bell has no count', !str_contains(http($ja, 'student/home.php')['body'], 's-bell-n'));
    $jg = (string)tempnam(sys_get_temp_dir(), 'ib');
    $jars[] = $jg;
    check('a parent\'s inbox needs a parent\'s sign-in', http($jg, 'parent/inbox.php')['code'] === 302);

    // ---- messages to many: who it reaches -------------------------------------------------------------
    $r = Bulk::recipients('batch_students', $b1);
    check('a batch\'s students: exactly them', $r['people'] === 1 && array_column($r['emails'], 1) === [$emailA], json_encode($r));
    $r = Bulk::recipients('batch_parents', $b1);
    check('a batch\'s parents: exactly theirs', $r['people'] === 1 && array_column($r['emails'], 1) === [$emailP], json_encode($r));
    $all = array_column(Bulk::recipients('all_students')['emails'], 1);
    check('every institute student', in_array($emailA, $all, true) && in_array($emailB, $all, true) && !in_array($emailP, $all, true));
    $enquiries[] = Enquiry::create($admin, ['name' => 'ZZ Ib Lead', 'email' => $emailL, 'phone' => '9810044444']);
    $enquiries[] = $lost = Enquiry::create($admin, ['name' => 'ZZ Ib Lost', 'email' => $emailL2, 'phone' => '9810055555']);
    Db::run("UPDATE enquiries SET status = 'lost' WHERE id = ?", [$lost]);
    $open = array_column(Bulk::recipients('leads')['emails'], 1);
    check('open enquiries: not the lost one', in_array($emailL, $open, true) && !in_array($emailL2, $open, true));
    check('enquiries in a state', array_column(Bulk::recipients('leads', 0, 'lost')['emails'], 1) === [$emailL2] || in_array($emailL2, array_column(Bulk::recipients('leads', 0, 'lost')['emails'], 1), true));
    check('admitted enquiries are students, refused', refused(fn() => Bulk::recipients('leads', 0, 'admitted'), 'which enquiries'));

    // ---- checks -------------------------------------------------------------------------------------
    $base = ['audience' => 'batch_students', 'batch_id' => $b1, 'subject' => "ZZ Holiday $tag", 'body' => "No class on Monday.\n\nSee you Tuesday.", 'as_notice' => 1, 'as_email' => 1];
    check('a subject is needed', refused(fn() => Bulk::check(['subject' => ''] + $base), 'subject'));
    check('a notice or an email is needed', refused(fn() => Bulk::check(['as_notice' => 0, 'as_email' => 0] + $base), 'both'));
    check('no notice to every parent', refused(fn() => Bulk::check(['audience' => 'all_parents'] + $base), 'by email'));
    check('no notice to enquiries', refused(fn() => Bulk::check(['audience' => 'leads'] + $base), 'by email'));
    $c = Bulk::check($base);
    check('the check counts people and emails', $c['people'] === 1 && $c['emails'] === 1);

    // ---- sending ------------------------------------------------------------------------------------
    $id = Bulk::send($base, $admin);
    $m = Db::one('SELECT * FROM bulk_messages WHERE id = ?', [$id]);
    $ann = Db::one('SELECT * FROM announcements WHERE id = ?', [(int)$m['announcement_id']]);
    check('sent: recorded, with the notice for the batch', $m && (int)$m['recipients'] === 1 && (int)$m['emailed'] === 1
        && $ann && (int)$ann['batch_id'] === $b1 && (int)$ann['created_by_id'] === $staff['ad']);
    $mail = Db::one("SELECT * FROM mail_queue WHERE to_email = ? AND kind = 'bulk'", [$emailA]);
    check('one email, kind bulk, with the stop link', $mail && $mail['ref'] === 'bulk:' . $id && str_contains((string)$mail['body_text'], 'See you Tuesday') && str_contains((string)$mail['body_text'], 'unsubscribe'));
    check('the notice is in the student\'s inbox, not the other batch\'s', str_contains($texts(Inbox::student($sA)), "ZZ Holiday $tag") && !str_contains($texts(Inbox::student($sB)), "ZZ Holiday $tag"));
    check('and in the parent\'s', str_contains($texts(Inbox::parent($parent)), "ZZ Holiday $tag"));
    check('it is in Staff activity', (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'bulk.send' AND staff_id = ?", [$staff['ad']]));
    Db::run('INSERT IGNORE INTO mail_optouts (email, kind) VALUES (?, ?)', [$emailP, 'bulk']);
    $id2 = Bulk::send(['audience' => 'batch_parents', 'as_notice' => 0] + $base, $admin);
    check('an address that stopped these emails is left out', (int)Db::value('SELECT emailed FROM bulk_messages WHERE id = ?', [$id2]) === 0
        && !Db::value("SELECT 1 FROM mail_queue WHERE to_email = ? AND kind = 'bulk'", [$emailP]));
    $fakeCap = Db::insert('bulk_messages', ['audience' => 'all_students', 'as_email' => 1, 'subject' => "ZZ cap $tag", 'body' => 'x', 'emailed' => Bulk::DAILY_EMAILS, 'sent_by' => $staff['ad']]);
    check('the site\'s daily limit stops more emails', refused(fn() => Bulk::check($base), 'more can go today'));
    check('a notice alone still goes', Bulk::check(['as_email' => 0] + $base)['people'] === 1);
    Db::run('DELETE FROM bulk_messages WHERE id = ?', [$fakeCap]);

    // ---- the page -----------------------------------------------------------------------------------
    $sign = static function (string $k) use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'ib');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_ib_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $jad = $sign('ad');
    $p = http($jad, 'admin/bulk.php');
    check('the admin\'s page has the form and the messages sent', $p['code'] === 200 && str_contains($p['body'], 'Check who it reaches') && str_contains($p['body'], "ZZ Holiday $tag"));
    $p2 = http($jad, 'admin/bulk.php', ['_csrf' => csrf($p['body']), 'action' => 'check', 'audience' => 'batch_students', 'batch_id' => (string)$b2,
        'subject' => "ZZ Page $tag", 'body' => 'Bring your notebook.', 'as_notice' => '1']);
    check('step one: who it reaches, nothing sent yet', $p2['code'] === 200 && str_contains($p2['body'], 'Ready to send')
        && !Db::value('SELECT 1 FROM bulk_messages WHERE subject = ?', ["ZZ Page $tag"]));
    preg_match('/name="token" value="([^"]+)"/', $p2['body'], $tm);
    $bad = http($jad, 'admin/bulk.php', ['_csrf' => csrf($p2['body']), 'action' => 'send', 'token' => 'nope']);
    check('a wrong token sends nothing', str_contains($bad['body'], 'Check the message again') && !Db::value('SELECT 1 FROM bulk_messages WHERE subject = ?', ["ZZ Page $tag"]));
    $p2 = http($jad, 'admin/bulk.php', ['_csrf' => csrf($bad['body']), 'action' => 'check', 'audience' => 'batch_students', 'batch_id' => (string)$b2,
        'subject' => "ZZ Page $tag", 'body' => 'Bring your notebook.', 'as_notice' => '1']);
    preg_match('/name="token" value="([^"]+)"/', $p2['body'], $tm);
    $p3 = http($jad, 'admin/bulk.php', ['_csrf' => csrf($p2['body']), 'action' => 'send', 'token' => $tm[1] ?? '']);
    check('step two: sent', $p3['code'] === 302 && (bool)Db::value('SELECT 1 FROM bulk_messages WHERE subject = ? AND batch_id = ?', ["ZZ Page $tag", $b2]));
    $jt = $sign('t');
    check('a teacher cannot open it', http($jt, 'admin/bulk.php')['code'] !== 200);

    // ---- an admin kept to a branch -------------------------------------------------------------------
    set_setting('branches_enabled', '1');
    $branches[] = $brX = Branch::save(['name' => "ZZ IbX $tag", 'is_active' => 1]);
    $branches[] = $brY = Branch::save(['name' => "ZZ IbY $tag", 'is_active' => 1]);
    Db::run('UPDATE batches SET branch_id = ? WHERE id = ?', [$brX, $b1]);
    Db::run('UPDATE batches SET branch_id = ? WHERE id = ?', [$brY, $b2]);
    Db::run('UPDATE students SET branch_id = ? WHERE id = ?', [$brX, $sA]);
    Db::run('UPDATE students SET branch_id = ? WHERE id = ?', [$brY, $sB]);
    Branch::setStaff($staff['lim'], [$brX]);
    $jl = $sign('lim');
    $pl = http($jl, 'admin/bulk.php');
    check('a kept admin is offered only their branch\'s batches', $pl['code'] === 200 && str_contains($pl['body'], "ZZ IB1 $tag") && !str_contains($pl['body'], "ZZ IB2 $tag"));
    $pl2 = http($jl, 'admin/bulk.php', ['_csrf' => csrf($pl['body']), 'action' => 'check', 'audience' => 'batch_students', 'batch_id' => (string)$b2,
        'subject' => "ZZ Lim $tag", 'body' => 'x', 'as_email' => '1']);
    check('and cannot write to another branch\'s batch', str_contains($pl2['body'], 'Choose a batch of yours'));
    $pl3 = http($jl, 'admin/bulk.php', ['_csrf' => csrf($pl2['body']), 'action' => 'check', 'audience' => 'all_students',
        'subject' => "ZZ Lim $tag", 'body' => 'x', 'as_notice' => '1']);
    check('nor post a notice to every student', str_contains($pl3['body'], 'for an admin of every branch'));
    $pl4 = http($jl, 'admin/bulk.php', ['_csrf' => csrf($pl3['body']), 'action' => 'check', 'audience' => 'all_students',
        'subject' => "ZZ Lim $tag", 'body' => 'x', 'as_email' => '1']);
    check('"every student" by email means every student of their branch', str_contains($pl4['body'], 'Ready to send') && preg_match('/<li>(\d+) (person|people)<\/li>/', $pl4['body'], $pm)
        && (int)$pm[1] === (int)Db::value("SELECT COUNT(*) FROM students s WHERE s.is_active = 1 AND s.deleted_at IS NULL AND s.branch_id = ? AND " . Student::typeSql(Student::TYPE_STUDENT, 's'), [$brX]));
    set_setting('branches_enabled', '0');

    // ---- the switch -------------------------------------------------------------------------------------
    set_setting('feature_bulk', '0');
    check('switched off: the page answers not available', http($jad, 'admin/bulk.php')['code'] === 404);
    check('and nothing can be sent', refused(fn() => Bulk::check($base), 'switched off'));
    set_setting('feature_bulk', '1');
} finally {
    set_setting('branches_enabled', '0');
    foreach ($staff as $id) {
        foreach (Db::all('SELECT announcement_id FROM bulk_messages WHERE sent_by = ? AND announcement_id IS NOT NULL', [$id]) as $r) {
            Db::run('DELETE FROM announcements WHERE id = ?', [(int)$r['announcement_id']]);
        }
        Db::run('DELETE FROM bulk_messages WHERE sent_by = ?', [$id]);
    }
    if ($fakeCap) {
        Db::run('DELETE FROM bulk_messages WHERE id = ?', [$fakeCap]);
    }
    Db::run('DELETE FROM announcements WHERE title LIKE ?', ["%$tag"]);
    foreach ($enquiries as $id) {
        Db::run('DELETE FROM enquiry_notes WHERE enquiry_id = ?', [$id]);
        Db::run('DELETE FROM enquiries WHERE id = ?', [$id]);
    }
    foreach ($parents as $id) {
        Db::run('DELETE FROM parent_students WHERE parent_id = ?', [$id]);
        Db::run('DELETE FROM parents WHERE id = ?', [$id]);
    }
    foreach ([$emailA, $emailB, $emailP, $emailL, $emailL2] as $m) {
        Db::run('DELETE FROM mail_queue WHERE to_email = ?', [$m]);
        Db::run('DELETE FROM mail_optouts WHERE email = ?', [$m]);
    }
    foreach ($students as $id) {
        Db::run('DELETE FROM doubts WHERE student_id = ?', [$id]);
        Db::run('DELETE FROM student_attendance WHERE student_id = ?', [$id]);
        foreach (['consents', 'student_logins', 'student_sessions', 'student_batches', 'staff_data_views'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    foreach ($batches as $id) {
        Db::run('DELETE FROM class_sessions WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM homework WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM batch_teachers WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM batches WHERE id = ?', [$id]);
    }
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM staff_branches WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_ib_{$k}_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    foreach ($branches as $id) {
        Db::run('DELETE FROM branches WHERE id = ?', [$id]);
    }
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    foreach ($jars as $j) {
        @unlink($j);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
