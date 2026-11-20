<?php
// What editors and admins may open (lib/StaffAccess.php, migration 041,
// admin/control_access.php, super/staff_activity.php).
//
// Every qbank/ and admin/ page is mapped to a part or listed as open; the
// steps (Control Panel, the super admin's admin ceiling, the admin's
// editor values, one person's own until a date) give the right answer;
// an admin cannot give what they lack nor touch admins; a locked parent
// locks its children; an ended person value is ignored; changes are
// audited. Over HTTP: a locked page answers 403 (JSON to a fetch), the
// menu and the Questions list drop what is locked, the bell drops its
// news, the pages save as each role may. Puts every row back.
//
//     php tools/test_staff_access.php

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
function http(string $jar, string $p, ?array $post = null, array $headers = []): array
{
    $c = curl_init(BASE . $p);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1, CURLOPT_HTTPHEADER => $headers]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $r = (string)curl_exec($c);
    $hs = curl_getinfo($c, CURLINFO_HEADER_SIZE);
    preg_match('/^Location:\s*(.+)$/mi', substr($r, 0, $hs), $m);
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'loc' => trim($m[1] ?? ''), 'body' => substr($r, $hs)];
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}

// ---- every page is mapped --------------------------------------------------
$unmapped = [];
foreach (['qbank', 'admin', 'teacher'] as $dir) {
    foreach (glob(APP_ROOT . "/$dir/*.php") as $file) {
        $page = $dir . '/' . strtolower(basename($file));
        if (!isset(StaffAccess::PAGES[$page]) && !in_array($page, StaffAccess::OPEN_PAGES, true)) {
            $unmapped[] = $page;
        }
    }
}
check('every qbank/ and admin/ page is in PAGES or OPEN_PAGES', $unmapped === [], implode(', ', $unmapped));
$badKeys = array_filter(StaffAccess::PAGES, static fn($k) => !isset(StaffAccess::PERMS[$k]));
check('every page names a known part', $badKeys === [], implode(', ', array_keys($badKeys)));
$missing = array_filter(array_keys(StaffAccess::PAGES), static fn($p) => !is_file(APP_ROOT . '/' . $p));
check('every mapped page exists', $missing === [], implode(', ', $missing));
$badFeat = array_filter(StaffAccess::FEATURE, static fn($f) => !isset(Features::LIST[$f]));
check('every Control Panel link names a real feature', $badFeat === [], implode(', ', array_keys($badFeat)));

// ---- set up ------------------------------------------------------------------
$tag = bin2hex(random_bytes(3));
$pw = 'Zz#' . bin2hex(random_bytes(4));
$savedRoles = Db::all("SELECT * FROM staff_permissions WHERE audience IN ('role:admin', 'role:editor')");
$savedSettings = [];
foreach (['staff_2step', 'staff_alert_email', 'feature_doubts'] as $k) {
    $savedSettings[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
$ids = [];
$reportId = 0;

try {
    Db::run("DELETE FROM staff_permissions WHERE audience IN ('role:admin', 'role:editor')");
    StaffAccess::reset();
    foreach (['e1' => ROLE_EDITOR, 'e2' => ROLE_EDITOR, 'a1' => ROLE_ADMIN, 'a2' => ROLE_ADMIN, 'su' => ROLE_SUPER] as $k => $role) {
        $ids[$k] = Db::insert('admin_users', ['username' => "zz_sa_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ sa $k", 'role' => $role]);
    }
    $who = static fn(string $k): array => ['id' => $ids[$k], 'role' => match ($k[0]) { 'e' => ROLE_EDITOR, 'a' => ROLE_ADMIN, default => ROLE_SUPER }, 'name' => "ZZ sa $k"];
    [$E1, $E2, $A1, $A2, $SU] = [$who('e1'), $who('e2'), $who('a1'), $who('a2'), $who('su')];

    // ---- the steps -----------------------------------------------------------
    check('with nothing saved an editor has the bank', StaffAccess::allows('bank.delete', $E1) && StaffAccess::allows('ai.checker', $E1));
    check('an editor never has the admin side', !StaffAccess::allows('people.students', $E1));
    check('an admin has everything by default', StaffAccess::allows('people.students', $A1) && StaffAccess::allows('bank.delete', $A1));
    check('a page not in the map is open', StaffAccess::allowsPage('qbank/notices.php', $E1) && StaffAccess::allowsPage('super/index.php', $E1));
    check('a page is matched without its query', !StaffAccess::allowsPage('admin/students.php?x=1', $E1));

    $r = StaffAccess::saveRole(ROLE_EDITOR, ['bank.delete' => false], $A1);
    check('an admin locks a part for editors', $r['changed'] === 1 && !StaffAccess::allows('bank.delete', $E1) && !StaffAccess::allows('bank.delete', $E2));
    check('the rest of the bank stays open', StaffAccess::allows('bank.edit', $E1));
    $r = StaffAccess::savePerson($ids['e2'], ['bank.delete' => true], null, $A1);
    check('one editor can be given it back', $r['changed'] === 1 && StaffAccess::allows('bank.delete', $E2) && !StaffAccess::allows('bank.delete', $E1));

    $r = StaffAccess::saveRole(ROLE_ADMIN, ['bank.delete' => true], $A1);
    check('an admin cannot change admins', $r['changed'] === 0 && count($r['refused']) === 0, json_encode($r));
    $r = StaffAccess::saveRole(ROLE_ADMIN, ['bank.delete' => false], $A1);
    check('an admin cannot lock admins either', $r['changed'] === 0 && $r['refused'] !== [] && StaffAccess::allows('bank.delete', $A1));

    $r = StaffAccess::saveRole(ROLE_ADMIN, ['bank.delete' => false], $SU);
    check('the super admin locks a part for admins', $r['changed'] === 1 && !StaffAccess::allows('bank.delete', $A1) && !StaffAccess::allows('bank.delete', $A2));
    check('which locks it for every editor, own value or not', !StaffAccess::allows('bank.delete', $E2));
    $r = StaffAccess::saveRole(ROLE_EDITOR, ['bank.delete' => true], $A1);
    check('an admin cannot give editors what admins lack', $r['changed'] === 0 && $r['refused'] !== []);
    $r = StaffAccess::savePerson($ids['a2'], ['bank.delete' => true], null, $SU);
    check('the super admin can open it for one admin', $r['changed'] === 1 && StaffAccess::allows('bank.delete', $A2) && !StaffAccess::allows('bank.delete', $A1));
    check('one admin opened does not open editors', !StaffAccess::allows('bank.delete', $E2));
    check('the super admin is never limited', StaffAccess::allows('bank.delete', $SU));

    $r = StaffAccess::savePerson($ids['e1'], ['people.students' => true], null, $SU);
    check('editors cannot be given the admin side, even by the super admin', $r['changed'] === 0 && $r['refused'] !== [] && !StaffAccess::allows('people.students', $E1));

    StaffAccess::saveRole(ROLE_EDITOR, ['bank.view' => false], $A1);
    check('a locked question bank locks its parts', !StaffAccess::allows('bank.edit', $E1) && !StaffAccess::allows('ai.checker', $E1) && !StaffAccess::allows('bank.import', $E1));
    check('notes are not part of the bank', StaffAccess::allows('notes.upload', $E1));
    StaffAccess::saveRole(ROLE_EDITOR, ['bank.view' => true], $A1);

    // A person's own value ends.
    Db::run('INSERT INTO staff_permissions (audience, perm_key, value, ends_at) VALUES (?, ?, 0, ?)', ['person:' . $ids['e1'], 'bank.import', date('Y-m-d H:i:s', time() - 60)]);
    StaffAccess::reset();
    check('an ended value is ignored', StaffAccess::allows('bank.import', $E1) && !isset(StaffAccess::personValues($ids['e1'])['bank.import']));
    $r = StaffAccess::savePerson($ids['e1'], ['bank.import' => false], date('Y-m-d', time() - 86400), $A1);
    check('an end date in the past is refused', $r['changed'] === 0 && $r['refused'] !== []);
    $r = StaffAccess::savePerson($ids['e1'], ['bank.import' => false], date('Y-m-d', time() + 7 * 86400), $A1);
    $own = StaffAccess::personValues($ids['e1']);
    check('a value until a date is kept with its end', $r['changed'] === 1 && !StaffAccess::allows('bank.import', $E1) && str_starts_with((string)($own['bank.import'][1] ?? ''), date('Y-m-d', time() + 7 * 86400)));
    $r = StaffAccess::clearPerson($ids['e1'], $A1);
    check('back to the role clears their own values', $r['changed'] === 1 && StaffAccess::personValues($ids['e1']) === [] && StaffAccess::allows('bank.import', $E1));

    $r = StaffAccess::savePerson($ids['su'], ['bank.view' => false], null, $SU);
    check('the super admin cannot be limited', $r['changed'] === 0);

    StaffAccess::saveRole(ROLE_ADMIN, ['admin.control' => false], $SU);
    $r = StaffAccess::saveRole(ROLE_EDITOR, ['notes.upload' => false], $A1);
    check('an admin without Control access changes nothing', $r['changed'] === 0 && $r['refused'] !== []);
    StaffAccess::saveRole(ROLE_ADMIN, ['admin.control' => true], $SU);

    // Where an editor lands.
    $_SESSION['staff'] = $E1;
    StaffAccess::saveRole(ROLE_EDITOR, ['bank.view' => false], $A1);
    check('an editor without the bank lands on Notes', Auth::homeFor(ROLE_EDITOR) === 'qbank/notes.php');
    StaffAccess::saveRole(ROLE_EDITOR, ['notes.upload' => false], $A1);
    check('an editor with nothing lands on notifications', Auth::homeFor(ROLE_EDITOR) === 'qbank/notifications.php');
    StaffAccess::saveRole(ROLE_EDITOR, ['bank.view' => true, 'notes.upload' => true], $A1);
    check('an editor with the bank lands on Questions', Auth::homeFor(ROLE_EDITOR) === 'qbank/questions.php');
    unset($_SESSION['staff']);

    $audit = (int)Db::value('SELECT COUNT(*) FROM staff_audit WHERE staff_id IN (' . implode(',', array_map('intval', $ids)) . ')');
    check('every change is in the staff audit', $audit >= 10, (string)$audit);
    $line = Db::one("SELECT * FROM staff_audit WHERE staff_id = ? AND action = 'access.person' ORDER BY id LIMIT 1", [$ids['a1']]);
    check('a line says what moved', $line && in_array('Delete and the recycle bin: as their role → open', StaffAudit::describe($line), true), json_encode($line ? StaffAudit::describe($line) : null));

    // ---- over HTTP ----------------------------------------------------------
    $sign = static function (string $k) use ($pw, $tag): string {
        $page = $k === 'su' ? 'super/login.php' : 'login.php';
        $jar = (string)tempnam(sys_get_temp_dir(), 'sa');
        $h = http($jar, $page)['body'];
        http($jar, $page, ['_csrf' => csrf($h), 'username' => "zz_sa_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $jars = ['e1' => $sign('e1'), 'a1' => $sign('a1'), 'su' => $sign('su')];

    StaffAccess::saveRole(ROLE_EDITOR, ['bank.delete' => false], $SU);
    StaffAccess::saveRole(ROLE_ADMIN, ['bank.delete' => true], $SU);
    $r = http($jars['e1'], 'qbank/trash.php');
    check('a locked page answers 403', $r['code'] === 403 && str_contains($r['body'], 'is locked'), (string)$r['code']);
    $r = http($jars['e1'], 'qbank/trash.php', null, ['Accept: application/json']);
    check('a fetch of a locked page gets JSON', $r['code'] === 403 && (json_decode($r['body'], true)['ok'] ?? null) === false);
    $r = http($jars['e1'], 'qbank/question_delete.php', ['id' => 1]);
    check('a POST to a locked page is refused before the token', $r['code'] === 403);
    $r = http($jars['e1'], 'qbank/questions.php');
    check('the Questions list opens', $r['code'] === 200);
    check('without delete: no recycle bin, no delete option, no Del button',
        !str_contains($r['body'], 'href="trash.php"') && !str_contains($r['body'], 'value="delete"') && !str_contains($r['body'], '>Del</button>'));
    check('the menu drops the recycle bin', !str_contains($r['body'], 'qbank/trash.php'));
    $tok = csrf($r['body']);
    $qid = (int)Db::value('SELECT id FROM questions ORDER BY id LIMIT 1');
    $r = http($jars['e1'], 'qbank/questions_bulk.php', ['_csrf' => $tok, 'action' => 'delete', 'ids' => [$qid]]);
    check('bulk delete is refused for the editor', $r['code'] === 403 && Db::value('SELECT 1 FROM questions WHERE id = ?', [$qid]));

    // The bell drops news about a locked part.
    $reportId = Db::insert('question_reports', ['question_id' => $qid, 'reason' => 'answer']);
    $bellText = static fn(string $jar): string => implode(' ', array_map(static fn($i) => $i['title'], json_decode(http($jar, 'qbank/notices.php')['body'], true)['items'] ?? []));
    check('the bell shows a report while the part is open', str_contains($bellText($jars['e1']), 'Question reported'));
    StaffAccess::saveRole(ROLE_EDITOR, ['bank.reports' => false], $SU);
    check('and not once it is locked', !str_contains($bellText($jars['e1']), 'Question reported'));
    StaffAccess::saveRole(ROLE_EDITOR, ['bank.reports' => true], $SU);

    // The admin's page.
    $r = http($jars['a1'], 'admin/control_access.php');
    check('the admin opens Control access', $r['code'] === 200 && str_contains($r['body'], '>Editors</th>') && !str_contains($r['body'], '>Admins</th>'));
    $r = http($jars['a1'], 'admin/control_access.php', ['_csrf' => csrf($r['body']), 'action' => 'roles',
        'v' => ['editor' => ['bank.import' => '0', 'bank.delete' => '0'], 'admin' => ['people.guests' => '0']]]);
    StaffAccess::reset();
    check('the admin saves editors\' values', !StaffAccess::allows('bank.import', $E1));
    check('and cannot save admins\' values from the form', StaffAccess::allows('people.guests', $A1));
    check('a locked import page answers 403', http($jars['e1'], 'qbank/bulk_upload.php')['code'] === 403);
    $r = http($jars['a1'], 'admin/control_access.php?person=' . $ids['e1']);
    check('one person opens on the page', $r['code'] === 200 && str_contains($r['body'], 'Save for ZZ sa e1'));
    $r = http($jars['a1'], 'admin/control_access.php', ['_csrf' => csrf($r['body']), 'action' => 'person', 'person' => $ids['e1'], 'p' => ['bank.import' => '1'], 'ends' => '']);
    StaffAccess::reset();
    check('the admin opens a part for one editor', StaffAccess::allows('bank.import', $E1));
    check('which the editor can now open', http($jars['e1'], 'qbank/bulk_upload.php')['code'] === 200);
    $r = http($jars['a1'], 'admin/control_access.php?person=' . $ids['a2']);
    check('an admin cannot pick another admin', !str_contains($r['body'], 'Save for ZZ sa a2'));

    // The super admin's.
    $r = http($jars['su'], 'admin/control_access.php');
    check('the super admin sees the Admins column', $r['code'] === 200 && str_contains($r['body'], '>Admins</th>'));
    http($jars['su'], 'admin/control_access.php', ['_csrf' => csrf($r['body']), 'action' => 'roles', 'v' => ['admin' => ['people.guests' => '0']]]);
    StaffAccess::reset();
    check('the super admin locks a part for admins', !StaffAccess::allows('people.guests', $A1));
    $r = http($jars['a1'], 'admin/guests.php');
    check('the admin is locked out of it', $r['code'] === 403);
    $r = http($jars['a1'], 'admin/dashboard.php');
    check('the dashboard stays open and its menu drops Guests', $r['code'] === 200 && !str_contains($r['body'], 'admin/guests.php'));
    $r = http($jars['su'], 'super/staff_activity.php');
    check('Staff activity lists the changes', $r['code'] === 200 && str_contains($r['body'], 'ZZ sa a1') && str_contains($r['body'], 'Changed access'));
    check('an admin cannot open Staff activity', http($jars['a1'], 'super/staff_activity.php')['code'] !== 200 || !str_contains(http($jars['a1'], 'super/staff_activity.php')['body'], 'Changed access'));
    $r = http($jars['su'], 'admin/staff.php');
    check('the Staff list links each editor to Access', str_contains($r['body'], 'control_access.php?person=' . $ids['e1']));
} finally {
    Db::run("DELETE FROM staff_permissions WHERE audience IN ('role:admin', 'role:editor')");
    foreach ($savedRoles as $row) {
        Db::insert('staff_permissions', $row);
    }
    if ($ids) {
        $in = implode(',', array_map('intval', $ids));
        Db::run("DELETE FROM staff_permissions WHERE audience IN ('person:" . implode("','person:", array_map('intval', $ids)) . "')");
        Db::run("DELETE FROM staff_audit WHERE staff_id IN ($in)");
        Db::run("DELETE FROM staff_logins WHERE admin_user_id IN ($in)");
        foreach (array_keys($ids) as $k) {
            Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_sa_{$k}_$tag"]);
        }
        Db::run("DELETE FROM admin_users WHERE id IN ($in)");
    }
    if ($reportId) {
        Db::run('DELETE FROM question_reports WHERE id = ?', [$reportId]);
    }
    foreach ($savedSettings as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    foreach ($jars ?? [] as $j) {
        @unlink($j);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
