<?php
// Staff salaries (migration 077, decision F31): the part is shut for admins
// until the super admin opens it; profiles (monthly, by teaching hours, by
// classes taught) from a day on, a later one replacing it; a month worked
// out from classes marked taught and approved unpaid leave (other leave not
// cut); a bonus or advance needs a note; worked out again keeping them; a
// slip below nothing stops "final"; final locks it; paid once, onto the book
// under Salaries; each staff member sees only their own final slips; an
// admin kept to a branch sees that branch's staff and cannot make a month
// final; the switch. Removes what it made.
//
//     php tools/test_payroll.php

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
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => substr($r, $hs)];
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

check('migration 077 has run here', Payroll::ready());

$tag = strtolower(bin2hex(random_bytes(3)));
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = $batches = $branches = $jars = $runs = [];
$saved = [];
foreach (['feature_payroll', 'feature_ledger', 'feature_timetable', 'feature_attendance', 'branches_enabled', 'staff_2step', 'staff_alert_email'] as $k) {
    $saved[$k] = get_setting($k);
}
foreach (['feature_payroll', 'feature_ledger', 'feature_timetable', 'feature_attendance'] as $k) {
    set_setting($k, '1');
}
set_setting('branches_enabled', '0');
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
settings_cache(true);
$savedPerm = Db::all("SELECT * FROM staff_permissions WHERE perm_key = 'money.payroll'");
// Two past months with no run yet (a month has one run, and this machine may hold real ones).
$free = [];
for ($i = 1; $i <= 36 && count($free) < 2; $i++) {
    $m = date('Y-m', strtotime('first day of -' . $i . ' months'));
    if (!Db::value('SELECT 1 FROM salary_runs WHERE month = ?', [$m])) {
        $free[] = $m;
    }
}
[$M, $M2] = $free;
$days = (int)date('t', strtotime($M . '-01'));
$jar = static function () use (&$jars): string {
    return $jars[] = (string)tempnam(sys_get_temp_dir(), 'py');
};

try {
    foreach (['ad' => ROLE_ADMIN, 'lim' => ROLE_ADMIN, 'ed' => ROLE_EDITOR, 't1' => ROLE_TEACHER, 't2' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_py_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ Py $k", 'role' => $role]);
    }
    $admin = ['id' => $staff['ad'], 'role' => ROLE_ADMIN, 'name' => 'ZZ Py ad'];
    $sign = static function (string $k) use ($pw, $tag, $jar): string {
        $j = $jar();
        $h = http($j, 'login.php')['body'];
        http($j, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_py_{$k}_$tag", 'password' => $pw]);
        return $j;
    };

    // ---- the part is shut until the super admin opens it ----------------------------------------------------
    Db::run("DELETE FROM staff_permissions WHERE perm_key = 'money.payroll'");
    StaffAccess::reset();
    $ja = $sign('ad');
    check('salaries are shut for admins by default', !StaffAccess::allows('money.payroll', $admin) && http($ja, 'admin/payroll.php')['code'] === 403);
    Db::insert('staff_permissions', ['audience' => 'role:admin', 'perm_key' => 'money.payroll', 'value' => 1]);
    StaffAccess::reset();
    check('the super admin opens them', StaffAccess::allows('money.payroll', $admin) && http($ja, 'admin/payroll.php')['code'] === 200);

    // ---- profiles -----------------------------------------------------------------------------------------------
    $start = date('Y-m-01', strtotime($M2 . '-01'));
    Payroll::setProfile($admin, $staff['ed'], ['kind' => 'monthly', 'rate' => '30000', 'allowances' => '2000', 'deductions' => '500', 'cut_unpaid_leave' => '1', 'starts_on' => $start]);
    Payroll::setProfile($admin, $staff['t1'], ['kind' => 'hourly', 'rate' => '400', 'starts_on' => $start]);
    Payroll::setProfile($admin, $staff['t2'], ['kind' => 'per_class', 'rate' => '500', 'starts_on' => $start]);
    check('a second profile from the same day is refused', refused(fn() => Payroll::setProfile($admin, $staff['t2'], ['kind' => 'per_class', 'rate' => '600', 'starts_on' => $start]), 'already'));
    check('a rate that is not money is refused', refused(fn() => Payroll::setProfile($admin, $staff['t2'], ['kind' => 'hourly', 'rate' => 'x', 'starts_on' => date('Y-m-d')]), 'an hour'));
    check('it is in Staff activity', (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'payroll.profile' AND staff_id = ?", [$staff['ad']]));

    // ---- the month's work ---------------------------------------------------------------------------------------
    $batches[] = $b = Batch::save(['name' => "ZZ PY $tag", 'is_active' => 1]);
    foreach ([['t1', 3, '10:00:00', '11:30:00'], ['t2', 4, '12:00:00', '13:00:00']] as [$k, $n, $s, $e]) {
        for ($i = 1; $i <= $n; $i++) {
            Db::insert('class_sessions', ['batch_id' => $b, 'class_date' => $M . '-' . str_pad((string)(2 + $i), 2, '0', STR_PAD_LEFT), 'starts_at' => $s, 'ends_at' => $e,
                'status' => 'done', 'marked_by_id' => $staff[$k], 'marked_at' => $M . '-10 18:00:00', 'created_by_id' => $staff['ad']]);
        }
    }
    foreach ([['unpaid', $M . '-15', $M . '-16'], ['sick', $M . '-20', $M . '-20']] as [$kind, $a, $z]) {
        Db::insert('staff_leaves', ['staff_id' => $staff['ed'], 'kind' => $kind, 'starts_on' => $a, 'ends_on' => $z, 'half_day' => 0, 'reason' => 'ZZ', 'status' => 'approved']);
    }
    $runs[] = $run = Payroll::startRun($admin, $M);
    $slips = array_column(Payroll::slips($run), null, 'staff_id');
    $ed = $slips[$staff['ed']] ?? null;
    $t1 = $slips[$staff['t1']] ?? null;
    $t2 = $slips[$staff['t2']] ?? null;
    $leave = (int)round(3000000 * 2 / $days);
    check('monthly: the salary, allowances and deductions, two unpaid days cut (not the sick day)', $ed && (float)$ed['leave_days'] === 2.0 && (int)$ed['leave_paise'] === $leave
        && (int)$ed['net_paise'] === 3000000 + 200000 - 50000 - $leave, json_encode($ed));
    check('by hours: three 90-minute classes are 4.5 hours', $t1 && (float)$t1['units'] === 4.5 && (int)$t1['base_paise'] === 180000);
    check('by classes: four classes taught', $t2 && (float)$t2['units'] === 4.0 && (int)$t2['net_paise'] === 200000);
    check('nobody without a profile gets a slip', !isset($slips[$staff['ad']]) && !isset($slips[$staff['lim']]));
    check('a month is worked out once; not one to come', refused(fn() => Payroll::startRun($admin, $M), 'already') && refused(fn() => Payroll::startRun($admin, date('Y-m', strtotime('first day of next month'))), 'earlier'));

    // ---- adjusting, working out again, final ----------------------------------------------------------------
    check('a bonus needs a note', refused(fn() => Payroll::adjust($admin, (int)$t1['id'], '500', '', ''), 'what the bonus'));
    Payroll::adjust($admin, (int)$t1['id'], '500', '', 'Extra doubt classes');
    check('a bonus is added', (int)Payroll::slip((int)$t1['id'])['net_paise'] === 230000);
    Db::insert('class_sessions', ['batch_id' => $b, 'class_date' => $M . '-25', 'starts_at' => '10:00:00', 'ends_at' => '11:30:00', 'status' => 'done',
        'marked_by_id' => $staff['t1'], 'marked_at' => $M . '-25 18:00:00', 'created_by_id' => $staff['ad']]);
    Payroll::refresh($admin, $run);
    check('worked out again: the new class counts, the bonus stays', (float)Payroll::slip((int)$t1['id'])['units'] === 6.0 && (int)Payroll::slip((int)$t1['id'])['net_paise'] === 290000);
    Payroll::adjust($admin, (int)$t2['id'], '', '5000', 'Advance given in October');
    check('a slip below nothing stops "final"', refused(fn() => Payroll::finalise($admin, $run), 'less than nothing'));
    Payroll::adjust($admin, (int)$t2['id'], '', '1000', 'Advance given in October');
    check('paying before final is refused', refused(fn() => Payroll::markPaid($admin, (int)$ed['id'], ['paid_on' => date('Y-m-d'), 'method' => 'bank']), 'final'));
    Payroll::finalise($admin, $run);
    check('final locks the figures', Payroll::run($run)['status'] === 'final' && refused(fn() => Payroll::adjust($admin, (int)$t1['id'], '1', '', 'x'), 'final')
        && refused(fn() => Payroll::refresh($admin, $run), 'draft') && refused(fn() => Payroll::deleteRun($admin, $run), 'draft'));

    // ---- paying -------------------------------------------------------------------------------------------------
    $entry = Payroll::markPaid($admin, (int)$ed['id'], ['paid_on' => date('Y-m-d'), 'method' => 'bank', 'reference' => 'NEFT9']);
    $le = $entry ? Ledger::find($entry) : null;
    check('paid: onto the book under Salaries, at the net', $le && $le['category'] === 'Salaries' && (int)$le['amount_paise'] === (int)$ed['net_paise']
        && $le['source'] === 'salary' && (int)$le['source_id'] === (int)$ed['id'] && (int)Payroll::slip((int)$ed['id'])['ledger_entry_id'] === $entry);
    check('paid once', refused(fn() => Payroll::markPaid($admin, (int)$ed['id'], ['paid_on' => date('Y-m-d'), 'method' => 'bank']), 'already paid')
        && (int)Db::value("SELECT COUNT(*) FROM ledger_entries WHERE source = 'salary' AND source_id = ?", [(int)$ed['id']]) === 1);

    // ---- a later profile -----------------------------------------------------------------------------------------
    Payroll::setProfile($admin, $staff['ed'], ['kind' => 'monthly', 'rate' => '35000', 'starts_on' => date('Y-m-01')]);
    check('a later profile replaces it from its day; the old month keeps the old', (int)Payroll::profile($staff['ed'], date('Y-m-d'))['rate_paise'] === 3500000
        && (int)Payroll::profile($staff['ed'], date('Y-m-t', strtotime($M . '-01')))['rate_paise'] === 3000000 && (int)Payroll::slip((int)$ed['id'])['rate_paise'] === 3000000);

    // ---- each sees their own --------------------------------------------------------------------------------------
    check('a staff member\'s own final slips', count(Payroll::mine($staff['t1'])) === 1 && Payroll::mySlip($staff['t1'], (int)$t2['id']) === null);
    $jt = $sign('t1');
    $mine = http($jt, 'teacher/my_salary.php');
    check('the teacher\'s page lists their slip, and the menu offers it', $mine['code'] === 200 && str_contains($mine['body'], date('F Y', strtotime($M . '-01'))) && str_contains($mine['body'], 'My salary slips'));
    $doc = http($jt, 'teacher/my_salary.php?slip=' . (int)$t1['id']);
    check('their slip prints, with the hours and the bonus', $doc['code'] === 200 && str_contains($doc['body'], 'Net pay') && str_contains($doc['body'], '6 hours at') && str_contains($doc['body'], 'Extra doubt classes')
        && str_contains($doc['body'], 'rupees only.') && !str_contains($doc['body'], 'only only'));
    check('never another\'s slip', http($jt, 'teacher/my_salary.php?slip=' . (int)$t2['id'])['code'] === 404 && http($jt, 'admin/payroll_slip.php?id=' . (int)$t2['id'])['code'] !== 200);
    $je = $sign('ed');
    check('an editor sees their own on the bank side', str_contains(http($je, 'editor/my_salary.php')['body'], date('F Y', strtotime($M . '-01'))));
    $ap = http($ja, 'admin/payroll.php?run=' . $run);
    check('the admin\'s month shows every slip, paid and not', $ap['code'] === 200 && str_contains($ap['body'], 'ZZ Py t1') && str_contains($ap['body'], 'Paid ' . date('j M Y')));
    check('the admin opens a slip', str_contains(http($ja, 'admin/payroll_slip.php?id=' . (int)$t2['id'])['body'], 'Advance recovered'));

    // ---- an admin kept to a branch -----------------------------------------------------------------------------------
    set_setting('branches_enabled', '1');
    settings_cache(true);
    $branches[] = $bx = Branch::save(['name' => "ZZ PyX $tag", 'is_active' => 1]);
    $branches[] = $by = Branch::save(['name' => "ZZ PyY $tag", 'is_active' => 1]);
    Branch::setStaff($staff['lim'], [$bx]);
    Branch::setStaff($staff['t1'], [$by]);
    $runs[] = $run2 = Payroll::startRun($admin, $M2);
    $jl = $sign('lim');
    $lp = http($jl, 'admin/payroll.php?run=' . $run);
    check('a kept admin sees their staff (and staff of no branch), not another branch\'s', $lp['code'] === 200 && !str_contains($lp['body'], 'ZZ Py t1') && str_contains($lp['body'], 'ZZ Py t2'));
    $lf = http($jl, 'admin/payroll.php?run=' . $run2);
    $lf2 = http($jl, 'admin/payroll.php', ['_csrf' => csrf($lf['body']), 'run' => (string)$run2, 'action' => 'final']);
    check('and cannot make a month final', str_contains($lf2['body'], 'admin of every branch') && Payroll::run($run2)['status'] === 'draft');
    set_setting('branches_enabled', '0');
    settings_cache(true);
    Payroll::deleteRun($admin, $run2);
    check('a draft month can be deleted', Payroll::run($run2) === null);

    // ---- the switch -------------------------------------------------------------------------------------------------------
    set_setting('feature_payroll', '0');
    settings_cache(true);
    check('switched off: the pages answer not available', http($ja, 'admin/payroll.php')['code'] === 404 && http($jt, 'teacher/my_salary.php')['code'] === 404);
    set_setting('feature_payroll', '1');
    settings_cache(true);
} finally {
    set_setting('branches_enabled', '0');
    Db::run("DELETE FROM staff_permissions WHERE perm_key = 'money.payroll'");
    foreach ($savedPerm as $row) {
        Db::insert('staff_permissions', $row);
    }
    StaffAccess::reset();
    foreach ($runs as $id) {
        foreach (Db::all('SELECT ledger_entry_id FROM salary_slips WHERE run_id = ? AND ledger_entry_id IS NOT NULL', [$id]) as $r) {
            Db::run('DELETE FROM ledger_entries WHERE id = ?', [(int)$r['ledger_entry_id']]);
        }
        Db::run('DELETE FROM salary_runs WHERE id = ?', [$id]);
    }
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM salary_profiles WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_leaves WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM ledger_entries WHERE created_by = ?', [$id]);
        Db::run('DELETE FROM staff_branches WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_py_{$k}_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    foreach ($batches as $id) {
        Db::run('DELETE FROM class_sessions WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM batches WHERE id = ?', [$id]);
    }
    foreach ($branches as $id) {
        Db::run('DELETE FROM branches WHERE id = ?', [$id]);
    }
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    settings_cache(true);
    foreach ($jars as $j) {
        @unlink($j);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
