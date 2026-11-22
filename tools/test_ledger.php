<?php
// The income and expense book (migration 076, decision F49): heads (added,
// renamed, switched off, never two of a name); an entry with its bill, kept
// by our own name and served only through its page; what is refused (a day
// to come, a head of the other kind, a head switched off); a cancelled entry
// stays, struck out, and leaves the sums; the month's statement adds fees
// received (read from the fees, not copied) to the book; an admin kept to a
// branch sees and enters only that branch's money; teachers never see it;
// the switch. Removes what it made.
//
//     php tools/test_ledger.php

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
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'type' => (string)curl_getinfo($c, CURLINFO_CONTENT_TYPE), 'body' => substr($r, $hs)];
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
$head = static fn(string $kind, string $name): int => (int)Db::value('SELECT id FROM ledger_categories WHERE kind = ? AND name = ?', [$kind, $name]);
$net = static fn(array $s): array => ['income' => $s['income'], 'expense' => $s['expense']];

check('migration 076 has run here', Ledger::ready());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = $students = $branches = $jars = $tmp = [];
$saved = [];
foreach (['feature_ledger', 'feature_fees', 'branches_enabled', 'staff_2step', 'staff_alert_email'] as $k) {
    $saved[$k] = get_setting($k);
}
$counter = Db::value("SELECT value FROM fee_counters WHERE name = 'receipt'");
set_setting('feature_ledger', '1');
set_setting('feature_fees', '1');
set_setting('branches_enabled', '0');
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
settings_cache(true);
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
$upload = static function (string $name, string $bytes) use (&$tmp): array {
    $p = (string)tempnam(sys_get_temp_dir(), 'lg');
    file_put_contents($p, $bytes);
    $tmp[] = $p;
    return ['name' => $name, 'tmp_name' => $p, 'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes)];
};
$jar = static function () use (&$jars): string {
    return $jars[] = (string)tempnam(sys_get_temp_dir(), 'lg');
};

try {
    foreach (['ad' => ROLE_ADMIN, 'lim' => ROLE_ADMIN, 't' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_lg_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ Lg $k", 'role' => $role]);
    }
    $admin = ['id' => $staff['ad'], 'role' => ROLE_ADMIN, 'name' => 'ZZ Lg ad'];
    $today = date('Y-m-d');
    $month = date('Y-m');
    $before = Ledger::statement($month);

    // ---- heads ---------------------------------------------------------------------------------------------
    check('the starting heads are there', $head('expense', 'Rent') > 0 && $head('income', 'Other income') > 0);
    $h = Ledger::saveCategory($admin, 0, 'expense', "ZZ Generator $tag");
    check('a head of the same name is refused', refused(fn() => Ledger::saveCategory($admin, 0, 'expense', "ZZ Generator $tag"), 'already'));
    Ledger::saveCategory($admin, $h, 'income', "ZZ Generator diesel $tag");
    check('renamed; its kind stays', Db::value('SELECT kind FROM ledger_categories WHERE id = ?', [$h]) === 'expense'
        && Db::value('SELECT name FROM ledger_categories WHERE id = ?', [$h]) === "ZZ Generator diesel $tag");
    Ledger::setCategoryActive($admin, $h, false);
    check('a head switched off takes no entry', refused(fn() => Ledger::add($admin, ['kind' => 'expense', 'category_id' => $h, 'amount' => '100', 'entry_date' => $today, 'method' => 'cash']), 'Choose a head'));
    Ledger::setCategoryActive($admin, $h, true);

    // ---- entries --------------------------------------------------------------------------------------------
    $rent = Ledger::add($admin, ['kind' => 'expense', 'category_id' => $head('expense', 'Rent'), 'amount' => '15000', 'entry_date' => $today, 'method' => 'bank',
        'party' => "ZZ Landlord $tag", 'reference' => 'NEFT123'], $upload('rent bill.png', $png));
    $e = Ledger::find($rent);
    check('an expense with its bill, kept by our name', $e && (int)$e['amount_paise'] === 1500000 && $e['bill_ext'] === 'png' && !str_contains((string)$e['bill_path'], 'rent bill')
        && str_starts_with((string)$e['bill_path'], 'uploads/ledger/') && is_file(APP_ROOT . '/' . $e['bill_path']));
    check('it is in Staff activity', (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'ledger.add' AND staff_id = ?", [$staff['ad']]));
    $books = Ledger::add($admin, ['kind' => 'income', 'category_id' => $head('income', 'Books and material sold'), 'amount' => '2000', 'entry_date' => $today, 'method' => 'cash']);
    $gen = Ledger::add($admin, ['kind' => 'expense', 'category_id' => $h, 'amount' => '800', 'entry_date' => $today, 'method' => 'upi']);
    check('a day to come is refused', refused(fn() => Ledger::add($admin, ['kind' => 'expense', 'category_id' => $h, 'amount' => '1', 'entry_date' => date('Y-m-d', strtotime('+1 day')), 'method' => 'cash']), 'today or earlier'));
    check('a head of the other kind is refused', refused(fn() => Ledger::add($admin, ['kind' => 'income', 'category_id' => $h, 'amount' => '1', 'entry_date' => $today, 'method' => 'cash']), 'Choose a head'));
    check('an amount that is not money is refused', refused(fn() => Ledger::add($admin, ['kind' => 'expense', 'category_id' => $h, 'amount' => 'ten', 'entry_date' => $today, 'method' => 'cash']), 'rupees'));
    check('a file that is not a photo or PDF is refused', refused(fn() => Ledger::add($admin, ['kind' => 'expense', 'category_id' => $h, 'amount' => '1', 'entry_date' => $today, 'method' => 'cash'],
        $upload('bill.png', 'MZ not a picture')), 'photo'));

    // ---- the month's statement --------------------------------------------------------------------------------
    $students['A'] = $sA = Student::save(0, ['roll_no' => "ZZLG{$TAG}A", 'name' => 'ZZ Lg A', 'is_active' => 1], 'secret123');
    $fee = Fees::addManual($admin, $sA, ['title' => "ZZ Lg fee $tag", 'total' => '500']);
    Fees::pay($admin, $fee, ['amount' => '500', 'method' => 'cash', 'paid_on' => $today]);
    $after = Ledger::statement($month);
    check('the statement adds the book and the fees received', $after['income'] - $before['income'] === 200000 + 50000 && $after['expense'] - $before['expense'] === 1500000 + 80000,
        json_encode([$net($before), $net($after)]));
    $heads = array_column($after['expense_lines'], 'paise', 'head');
    check('expenses by head', ($heads["ZZ Generator diesel $tag"] ?? 0) === 80000 && ($heads['Rent'] ?? 0) - (array_column($before['expense_lines'], 'paise', 'head')['Rent'] ?? 0) === 1500000);
    check('fees are read from the fees, not entered in the book', in_array('Fees received', array_column($after['income_lines'], 'head'), true)
        && !Db::value('SELECT 1 FROM ledger_entries WHERE note LIKE ? OR party LIKE ?', ['%fee%' . $tag, '%ZZ Lg A%']));
    check('last month is beside it', isset($after['prev']['net']) && $after['prev']['month'] === date('Y-m', strtotime(date('Y-m-01') . ' -1 month')));

    // ---- cancelling -------------------------------------------------------------------------------------------
    check('cancelling needs a reason', refused(fn() => Ledger::cancel($admin, $gen, ''), 'why'));
    Ledger::cancel($admin, $gen, 'Entered twice');
    $s2 = Ledger::statement($month);
    check('a cancelled entry stays, and leaves the sums', Ledger::find($gen)['cancelled_at'] !== null && $s2['expense'] === $after['expense'] - 80000
        && in_array($gen, array_map('intval', array_column(Ledger::entries($today, $today), 'id')), true));
    check('once only, and in Staff activity', refused(fn() => Ledger::cancel($admin, $gen, 'again'), 'already')
        && (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'ledger.cancel' AND staff_id = ?", [$staff['ad']]));

    // ---- pages ------------------------------------------------------------------------------------------------
    $sign = static function (string $k) use ($pw, $tag, $jar): string {
        $j = $jar();
        $h = http($j, 'login.php')['body'];
        http($j, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_lg_{$k}_$tag", 'password' => $pw]);
        return $j;
    };
    $ja = $sign('ad');
    $p = http($ja, 'admin/ledger.php');
    check('the book lists the entries, the cancelled one struck out', $p['code'] === 200 && str_contains($p['body'], "ZZ Landlord $tag") && str_contains($p['body'], 'Entered twice'));
    check('a CSV of the month', str_starts_with(http($ja, 'admin/ledger.php?csv=1')['body'], 'Date,Kind,Head'));
    $m = http($ja, 'admin/ledger.php?tab=month');
    check('the month\'s statement shows fees received and the net', $m['code'] === 200 && str_contains($m['body'], 'Fees received') && str_contains($m['body'], 'Net'));
    $bill = http($ja, "admin/ledger_bill.php?id=$rent");
    check('the bill opens for the admin', $bill['code'] === 200 && str_contains($bill['type'], 'image/png'));
    check('the uploads folder never serves it', in_array(http($ja, (string)$e['bill_path'])['code'], [403, 404], true));
    $jt = $sign('t');
    check('a teacher cannot open the book', http($jt, 'admin/ledger.php')['code'] !== 200 && http($jt, "admin/ledger_bill.php?id=$rent")['code'] !== 200);

    // ---- an admin kept to a branch -------------------------------------------------------------------------------
    set_setting('branches_enabled', '1');
    settings_cache(true);
    $branches[] = $bx = Branch::save(['name' => "ZZ LgX $tag", 'is_active' => 1]);
    $branches[] = $by = Branch::save(['name' => "ZZ LgY $tag", 'is_active' => 1]);
    Branch::setStaff($staff['lim'], [$bx]);
    $ex = Ledger::add($admin, ['kind' => 'expense', 'category_id' => $head('expense', 'Electricity and water'), 'amount' => '300', 'entry_date' => $today, 'method' => 'cash', 'branch_id' => $bx, 'party' => "ZZ X power $tag"]);
    $ey = Ledger::add($admin, ['kind' => 'expense', 'category_id' => $head('expense', 'Electricity and water'), 'amount' => '400', 'entry_date' => $today, 'method' => 'cash', 'branch_id' => $by, 'party' => "ZZ Y power $tag"],
        $upload('y.png', $png));
    $jl = $sign('lim');
    $lp = http($jl, 'admin/ledger.php');
    check('a kept admin sees their branch\'s money only', $lp['code'] === 200 && str_contains($lp['body'], "ZZ X power $tag") && !str_contains($lp['body'], "ZZ Y power $tag")
        && !str_contains($lp['body'], "ZZ Landlord $tag"));
    $la = http($jl, 'admin/ledger.php', ['_csrf' => csrf($lp['body']), 'action' => 'add', 'category_id' => (string)$head('expense', 'Rent'), 'amount' => '10', 'entry_date' => $today, 'method' => 'cash', 'branch_id' => '0']);
    check('and cannot enter the whole institute\'s', str_contains($la['body'], 'Choose one of your branches'));
    check('nor open another branch\'s bill', http($jl, "admin/ledger_bill.php?id=$ey")['code'] === 404);
    $lc = http($jl, 'admin/ledger.php', ['_csrf' => csrf($la['body']), 'action' => 'cancel', 'id' => (string)$ey, 'reason' => 'not mine']);
    check('nor cancel another branch\'s entry', str_contains($lc['body'], 'not one you can change') && Ledger::find($ey)['cancelled_at'] === null);
    set_setting('branches_enabled', '0');
    settings_cache(true);

    // ---- the switch ------------------------------------------------------------------------------------------------
    set_setting('feature_ledger', '0');
    settings_cache(true);
    check('switched off: the book answers not available', http($ja, 'admin/ledger.php')['code'] === 404);
    set_setting('feature_ledger', '1');
    settings_cache(true);
} finally {
    set_setting('branches_enabled', '0');
    foreach ($staff as $id) {
        foreach (Db::all('SELECT bill_path FROM ledger_entries WHERE created_by = ? AND bill_path IS NOT NULL', [$id]) as $r) {
            @unlink(APP_ROOT . '/' . $r['bill_path']);
        }
        Db::run('DELETE FROM ledger_entries WHERE created_by = ?', [$id]);
    }
    Db::run('DELETE FROM ledger_categories WHERE name LIKE ?', ["%$tag"]);
    foreach ($students as $id) {
        Db::run('DELETE FROM fee_payments WHERE student_id = ?', [$id]);
        Db::run('DELETE FROM student_fees WHERE student_id = ?', [$id]);
        foreach (['consents', 'student_logins', 'student_sessions', 'student_batches'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    $counter === null || $counter === false
        ? Db::run("DELETE FROM fee_counters WHERE name = 'receipt'")
        : Db::run("UPDATE fee_counters SET value = ? WHERE name = 'receipt'", [(int)$counter]);
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM staff_branches WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_lg_{$k}_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    foreach ($branches as $id) {
        Db::run('DELETE FROM branches WHERE id = ?', [$id]);
    }
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    settings_cache(true);
    foreach (array_merge($jars, $tmp) as $j) {
        @unlink($j);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
