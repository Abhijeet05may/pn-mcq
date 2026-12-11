<?php
// The staff menu (includes/header.php, 1.90.0), over HTTP: groups by job, no
// group over nine items, pages that belong to an item shown as tabs above the
// page and never in the menu; the item stays marked on its tabs and counts
// what waits on them; a tab's name finds its item in the menu search; an item
// whose own page is locked gives its place to its first open tab; the
// teacher's and the super admin's menus in their groups; every page the
// super admin's menu or tabs link to opens. Removes its rows afterwards.
//
//     php tools/test_staff_menu.php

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
    // The menu's links are paths from the site's root ("/pn-mcq/...").
    $c = curl_init(str_starts_with($p, '/') ? 'http://localhost' . $p : BASE . $p);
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
/** The menu: group label => [item label => [href, current, badge, search]]. */
function menu(string $h): array
{
    $out = [];
    if (!preg_match('#<nav class="sidebar-nav".*?</nav>#s', $h, $nav)) {
        return $out;
    }
    preg_match_all('#<div class="nav-group[^"]*" data-group="([^"]+)"(?: data-open="1")?>(.*?)</ul>#s', $nav[0], $groups, PREG_SET_ORDER);
    foreach ($groups as [, $key, $body]) {
        $label = preg_match('#<span class="nav-head-text">([^<]*)</span>#', $body, $m) ? html_entity_decode($m[1]) : '';
        $label = $label === '' ? '(top)' : $label;
        preg_match_all('#<a href="([^"]+)"\s*( aria-current="page")?\s*title="[^"]*" data-search="([^"]*)">.*?<span class="nav-text">([^<]*)</span>(.*?)</a>#s', $body, $items, PREG_SET_ORDER);
        foreach ($items as [, $href, $cur, $search, $text, $rest]) {
            $out[$label][html_entity_decode($text)] = [html_entity_decode($href), $cur !== '', preg_match('#nav-badge[^>]*>(\d+)<#', $rest, $b) ? (int)$b[1] : 0, html_entity_decode($search)];
        }
    }
    return $out;
}
/** The tabs above the page: label => [href, current, badge]. */
function tabs(string $h): array
{
    $out = [];
    if (preg_match('#<nav class="page-tabs".*?</nav>#s', $h, $nav)) {
        preg_match_all('#<a href="([^"]+)"( aria-current="page")?>([^<]*)(.*?)</a>#s', $nav[0], $m, PREG_SET_ORDER);
        foreach ($m as [, $href, $cur, $text, $rest]) {
            $out[html_entity_decode($text)] = [html_entity_decode($href), $cur !== '', preg_match('#>(\d+)<#', $rest, $b) ? (int)$b[1] : 0];
        }
    }
    return $out;
}
function hrefs(array $menu): array
{
    $all = [];
    foreach ($menu as $items) {
        foreach ($items as [$href]) {
            $all[] = $href;
        }
    }
    return $all;
}
function linksTo(array $menu, string $file): bool
{
    foreach (hrefs($menu) as $h) {
        if (preg_match('#/' . preg_quote(basename($file, '.php'), '#') . '(\.php)?(\?|$)#', $h)) {
            return true;
        }
    }
    return false;
}

$tag = bin2hex(random_bytes(3));
$pw = 'Zz#' . bin2hex(random_bytes(4));
$saved = [];
foreach (['staff_2step', 'staff_alert_email'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
$staff = [];
$report = 0;

try {
    foreach (['ed' => ROLE_EDITOR, 'ad' => ROLE_ADMIN, 'te' => ROLE_TEACHER, 'su' => ROLE_SUPER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_mn_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ mn $k", 'role' => $role]);
    }
    $sign = static function (string $k) use ($pw, $tag): string {
        $page = $k === 'su' ? 'super/login.php' : 'login.php';
        $jar = (string)tempnam(sys_get_temp_dir(), 'mn');
        $h = http($jar, $page)['body'];
        http($jar, $page, ['_csrf' => csrf($h), 'username' => "zz_mn_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $q = (int)Db::value('SELECT id FROM questions ORDER BY id LIMIT 1');
    $report = Db::insert('question_reports', ['question_id' => $q, 'reason' => 'other', 'note' => "zz menu $tag"]);
    $openReports = (int)Db::value("SELECT COUNT(*) FROM question_reports WHERE status = 'open'");

    // ---- Admin
    $ad = $sign('ad');
    $h = http($ad, 'admin/dashboard.php')['body'];
    $m = menu($h);
    check('admin: signed in, the menu is drawn', count($m) >= 5, implode(', ', array_keys($m)));
    $want = ['Question bank', 'Students', 'Communication', 'Classes', 'Tests & results', 'Money', 'Settings'];
    check('admin: groups by job', !array_diff($want, array_keys($m)), implode(', ', array_keys($m)));
    check('admin: the old crowded groups are gone', !isset($m['Quality check']) && !isset($m['AI']) && !isset($m['Courses & batches']) && !isset($m['Plans & money']) && !isset($m['Admin']));
    $big = array_filter($m, static fn($items) => count($items) > 9);
    check('admin: no group over nine items', !$big, implode(', ', array_keys($big)));
    $total = array_sum(array_map('count', $m));
    check('admin: the menu is short (at most 50 items)', $total <= 50, (string)$total);
    $tabPages = ['admin/institute.php', 'qbank/chapter_levels.php', 'qbank/topics.php', 'qbank/topic_tagging.php', 'qbank/duplicate_question.php',
        'qbank/question_reports.php', 'qbank/trash.php', 'qbank/ai_review.php', 'qbank/ai_fixed.php', 'qbank/note_folders.php', 'admin/users.php',
        'admin/guests.php', 'admin/parents.php', 'admin/bulk.php', 'admin/subjects.php', 'admin/batch_promote.php', 'admin/calendar.php',
        'admin/leave.php', 'admin/challenges.php', 'admin/batch_sheet.php', 'admin/report_cards.php', 'admin/fee_structures.php', 'admin/control_access.php'];
    $inMenu = array_filter($tabPages, static fn($p) => linksTo($m, $p));
    check('admin: pages that are tabs are not in the menu', !$inMenu, implode(', ', $inMenu));
    check('admin: renamed items', isset($m['Communication']['Website messages']) && isset($m['Tests & results']['Exam patterns']) && !isset($m['Tests & results']['Marking']));
    check('admin: Feature access sits under Settings', isset($m['Settings']['Feature access']) && !isset($m['Money']['Feature access']));
    check('admin: a tab\'s name finds its item (Attendance finds Leave)', str_contains($m['Classes']['Attendance'][3] ?? '', 'leave'));

    // A tab page: its item is marked, the tabs show, this tab is current.
    $h = http($ad, 'admin/fee_structures.php')['body'];
    $m2 = menu($h);
    $t = tabs($h);
    check('admin: on Fee structures the menu marks Fees', ($m2['Money']['Fees'][1] ?? false) === true);
    check('admin: tabs Fees and Fee structures, the second current', array_keys($t) === ['Fees', 'Fee structures'] && $t['Fee structures'][1] && !$t['Fees'][1], json_encode($t));
    check('admin: the line above the title names the group', str_contains($h, '<div class="header-crumb"><span>Money</span>'));
    $h = http($ad, 'admin/fees.php')['body'];
    check('admin: on Fees itself the first tab is current', (tabs($h)['Fees'][1] ?? false) === true);
    $h = http($ad, 'admin/doubts.php')['body'];
    check('admin: a page with no tabs draws no tab row', !str_contains($h, 'class="page-tabs"'));

    // Counts: an item adds up what waits on its tabs; a tab shows its own.
    $h = http($ad, 'qbank/question_reports.php')['body'];
    $m3 = menu($h);
    $t = tabs($h);
    check('admin: Check questions counts open reports', ($m3['Question bank']['Check questions'][2] ?? 0) >= $openReports && $openReports > 0, (string)($m3['Question bank']['Check questions'][2] ?? 0));
    check('admin: the Reported tab shows its own count', ($t['Reported'][2] ?? 0) === $openReports && ($t['Reported'][1] ?? false));
    check('admin: the group heading counts it once', preg_match('#data-group="bank">.*?nav-head-badge[^>]*>(\d+)<#s', $h, $gb) === 1 && (int)$gb[1] === ($m3['Question bank']['Check questions'][2] ?? -1));

    // Students: tabs for the other kinds of account.
    $h = http($ad, 'admin/users.php')['body'];
    $t = tabs($h);
    check('admin: Users is a tab of Students', isset($t['Students'], $t['Users']) && $t['Users'][1] && (menu($h)['Students']['Students'][1] ?? false));

    // An item whose own page is locked: its first open tab takes its place.
    $su = Db::one('SELECT * FROM admin_users WHERE id = ?', [$staff['su']]);
    $r = StaffAccess::savePerson($staff['ad'], ['people.students' => 0], null, $su);
    check('setup: Students locked for this admin', $r['changed'] === 1, json_encode($r));
    $h = http($ad, 'admin/dashboard.php')['body'];
    $m4 = menu($h);
    check('admin: locked Students leaves the menu, Users takes its place', !isset($m4['Students']['Students']) && isset($m4['Students']['Users']) && str_contains($m4['Students']['Users'][0], 'users'));
    $t = tabs(http($ad, 'admin/users.php')['body']);
    check('admin: and the locked page is not a tab', !isset($t['Students']) && isset($t['Users']), json_encode(array_keys($t)));
    StaffAccess::savePerson($staff['ad'], ['people.students' => null], null, $su);

    // ---- Editor
    $ed = $sign('ed');
    $h = http($ed, 'qbank/questions.php')['body'];
    $m = menu($h);
    check('editor: the bank, never a student area', isset($m['Question bank']) && !isset($m['Students']) && !isset($m['Money']) && !isset($m['Communication']), implode(', ', array_keys($m)));
    $t = tabs(http($ed, 'qbank/topics.php')['body']);
    check('editor: Topics is a tab of Chapters', isset($t['Chapters'], $t['Topics']) && $t['Topics'][1]);

    // ---- Teacher
    $te = $sign('te');
    $h = http($te, 'teacher/index.php')['body'];
    $m = menu($h);
    check('teacher: groups', isset($m['(top)']['Dashboard']) && isset($m['My students']) && isset($m['Teaching']) && isset($m['My account']), implode(', ', array_keys($m)));
    check('teacher: the start of the day at the top', array_keys($m['(top)'] ?? []) === array_values(array_filter(['Dashboard', 'My classes', 'Punch in / out', 'Calendar'], static fn($l) => isset($m['(top)'][$l]))));
    $order = array_values(array_filter(['(top)', 'My students', 'Teaching', 'Question bank', 'Study material', 'My account'], static fn($g) => isset($m[$g])));
    check('teacher: groups in order, their own account last', array_keys($m) === $order, implode(', ', array_keys($m)));
    // With the bank opened to them, it comes before their account, not after.
    StaffAccess::savePerson($staff['te'], ['bank.view' => 1], null, $su);
    $mb = menu(http($te, 'teacher/index.php')['body']);
    $keys = array_keys($mb);
    check('teacher: the question bank opened to them sits above My account', in_array('Question bank', $keys, true) && end($keys) === 'My account'
        && array_search('Question bank', $keys, true) > array_search('Teaching', $keys, true), implode(', ', $keys));
    StaffAccess::savePerson($staff['te'], ['bank.view' => null], null, $su);
    $big = array_filter($m, static fn($items) => count($items) > 9);
    check('teacher: no group over nine items', !$big, implode(', ', array_keys($big)));
    check('teacher: no admin page', !array_filter(hrefs($m), static fn($u) => str_contains($u, '/admin/')));

    // ---- Super admin: grouped, and every page of the menu and its tabs opens.
    $sj = $sign('su');
    $h = http($sj, 'super/index.php')['body'];
    $m = menu($h);
    check('super: its own four groups', isset($m['Super admin'], $m['Security'], $m['AI settings'], $m['System']), implode(', ', array_keys($m)));
    check('super: Access guide is a tab of Control Panel', !linksTo($m, 'super/access_guide.php') && isset(tabs(http($sj, 'super/access_guide.php')['body'])['Control Panel']));
    $big = array_filter($m, static fn($items) => count($items) > 9);
    check('super: no group over nine items', !$big, implode(', ', array_keys($big)));
    $seen = [];
    $bad = [];
    $noTab = [];
    foreach (hrefs($m) as $href) {
        $r = http($sj, $href);
        $seen[$href] = true;
        if ($r['code'] !== 200 || str_contains($r['body'], '<b>Fatal error</b>')) {
            $bad[] = "$href {$r['code']}";
            continue;
        }
        foreach (tabs($r['body']) as [$th, $cur]) {
            if (isset($seen[$th])) {
                continue;
            }
            $seen[$th] = true;
            $rt = http($sj, $th);
            if ($rt['code'] !== 200 || str_contains($rt['body'], '<b>Fatal error</b>')) {
                $bad[] = "$th {$rt['code']}";
            } elseif (!array_filter(tabs($rt['body']), static fn($x) => $x[1])) {
                $noTab[] = $th;
            }
        }
    }
    check('super: every page of the menu and its tabs opens (' . count($seen) . ')', !$bad, implode('; ', $bad));
    check('super: every tab page marks itself', !$noTab, implode(', ', $noTab));
} finally {
    if ($report) {
        Db::run('DELETE FROM question_reports WHERE id = ?', [$report]);
    }
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM staff_permissions WHERE audience = ?', ['person:' . $id]);
        Db::run("DELETE FROM staff_audit WHERE action = 'access.person' AND target LIKE ?", ["ZZ mn %"]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ? OR username_tried = ?', [$id, "zz_mn_{$k}_$tag"]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_mn_{$k}_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
