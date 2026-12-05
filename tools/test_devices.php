<?php
// Signed-in devices (migration 036; lib/Access.php, Student::signIn(),
// student/devices_choose.php, Profile > Devices, admin/student_view.php):
// each device keeps its IP; two devices by default, and a third sign-in
// asks which to sign out (cancel keeps everything); the student sees and
// signs out only their own devices; a new password signs out the rest; an
// idle device frees its place; a new device is emailed about; staff see
// every device with its IP behind the eye button and can sign one out;
// an editor cannot. Makes its own accounts.
//
//     php tools/test_devices.php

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
final class Browser
{
    private string $jar;
    public string $location = '';
    public function __construct(public string $ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36')
    {
        $this->jar = (string)tempnam(sys_get_temp_dir(), 'jar');
    }
    public function get(string $p): string { return $this->go($p, null); }
    public function post(string $p, array $f): string { return $this->go($p, $f); }
    private function go(string $p, ?array $f): string
    {
        $c = curl_init(BASE . $p);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_HEADER => true, CURLOPT_USERAGENT => $this->ua]);
        if ($f !== null) {
            $f = captcha_add($this->jar, $p, $f);
            curl_setopt($c, CURLOPT_POST, true);
            curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($f));
        }
        $raw = (string)curl_exec($c);
        $hs = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);
        curl_close($c);
        preg_match('/^Location:\s*(.+)$/mi', substr($raw, 0, $hs), $m);
        $this->location = trim($m[1] ?? '');
        return substr($raw, $hs);
    }
    public static function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }
}
function clean(string $h): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Something went wrong/i', $h); }
function signin(Browser $b, string $roll, string $pw): void
{
    $h = $b->get('student/login.php');
    $b->post('student/login.php', ['_csrf' => Browser::csrf($h), 'roll_no' => $roll, 'password' => $pw]);
}
function devices(int $sid): array
{
    return Db::all('SELECT id, device, ip_address, last_ip, method FROM student_sessions WHERE student_id = ? ORDER BY id', [$sid]);
}

$tag = strtolower(substr(str_shuffle('abcdefghijklmnopqrstuvwxyz'), 0, 6));
$keep = Db::all("SELECT * FROM feature_access WHERE audience = 'user' AND feature = 'devices'");
Db::run("DELETE FROM feature_access WHERE audience = 'user' AND feature = 'devices'");
$a = Student::createSelf('ZZ Device Asha', "zz.dev.$tag@devices.local", null, 'secret12');
$b = Student::createSelf('ZZ Device Bilal', "zz.dev2.$tag@devices.local", null, 'secret12');
consent_ok($a);
consent_ok($b);
$rollA = (string)Student::find($a)['roll_no'];
$rollB = (string)Student::find($b)['roll_no'];
$staff = [];

try {
    // ---- units -----------------------------------------------------------------------------------
    check('the default is two devices for a user', Access::deviceLimit($a) === 2);
    check('device names', Access::deviceLabel('Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 Chrome/120.0 Mobile Safari/537.36') === 'Chrome on Android phone'
        && Access::deviceLabel('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Version/17.0 Mobile/15E148 Safari/604.1') === 'Safari on iPhone'
        && Access::deviceLabel('Mozilla/5.0 (Windows NT 10.0) AppleWebKit/537.36 Chrome/120.0 Safari/537.36 Edg/120.0') === 'Edge on Windows'
        && Access::deviceLabel('') === 'Unknown device');
    $_SERVER['REMOTE_ADDR'] = '';
    check('no address, no IP', client_ip() === '');
    $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.1';
    check('a forwarded address is not believed without a trusted proxy', client_ip() === '203.0.113.7');
    $_SERVER['REMOTE_ADDR'] = 'not-an-ip';
    check('a malformed address is no IP', client_ip() === '');
    unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR']);

    // ---- two devices, then the question ---------------------------------------------------------------
    $pc = new Browser();
    signin($pc, $rollA, 'secret12');
    $phone = new Browser('Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 Chrome/120.0 Mobile Safari/537.36');
    signin($phone, $rollA, 'secret12');
    $d = devices($a);
    check('two devices sign in, each with its IP and how', count($d) === 2 && filter_var($d[0]['ip_address'], FILTER_VALIDATE_IP) && $d[1]['method'] === 'password', json_encode($d));
    check('a sign-in is recorded with its IP', (int)Db::value('SELECT COUNT(*) FROM student_logins WHERE student_id = ? AND ip_address <> ?', [$a, '']) === 2);
    check('the second, new device is emailed about', (bool)Db::value("SELECT 1 FROM mail_queue WHERE kind = 'new_device' AND to_email = ? AND body_text LIKE '%Android phone%'", ["zz.dev.$tag@devices.local"]));

    $tab = new Browser('Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Version/17.0 Mobile/15E148 Safari/604.1');
    signin($tab, $rollA, 'secret12');
    check('a third device is asked which to sign out', str_contains($tab->location, 'devices_choose.php'), $tab->location);
    $h = $tab->get('student/devices_choose.php');
    check('the question names both devices with their IPs', str_contains($h, 'Chrome on Windows') && str_contains($h, 'Chrome on Android phone') && substr_count($h, 'IP ') >= 2 && clean($h));
    $tab->get('student/home.php');
    check('the third is not signed in yet', count(devices($a)) === 2 && (bool)preg_match('#student/(login|info)\.php#', $tab->location), $tab->location);
    $h = $tab->get('student/devices_choose.php');
    $tab->post('student/devices_choose.php', ['_csrf' => Browser::csrf($h), 'action' => 'cancel']);
    check('cancel: not signed in, the others stay', str_contains($tab->location, 'login.php') && count(devices($a)) === 2
        && !str_contains($pc->get('student/home.php') . $pc->location, 'login.php'));

    signin($tab, $rollA, 'secret12');
    $h = $tab->get('student/devices_choose.php');
    $pcDev = (int)devices($a)[0]['id'];
    $tab->post('student/devices_choose.php', ['_csrf' => Browser::csrf($h), 'action' => 'revoke', 'device' => $pcDev]);
    check('choosing a device signs it out and this one in', str_contains($tab->location, 'home.php') && count(devices($a)) === 2
        && !in_array($pcDev, array_map('intval', array_column(devices($a), 'id')), true));
    $pc->get('student/home.php');
    check('the device signed out finds out on its next page', str_contains($pc->location, 'login.php'));
    $h = $tab->get('student/devices_choose.php');
    check('the question cannot be reused once answered', str_contains($tab->location, 'login.php'));

    // ---- the student's own Devices tab ---------------------------------------------------------------------
    $other = new Browser('Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/605.1.15 Version/17.0 Safari/605.1.15');
    signin($other, $rollB, 'secret12');
    $bDev = (int)devices($b)[0]['id'];
    $h = $tab->get('student/profile.php');
    check('Profile has a Devices tab with this device marked', str_contains($h, 'id="pf-devices"') && str_contains($h, 'This device') && str_contains($h, 'Safari on iPad') && clean($h));
    check('it shows only this account\'s devices', str_contains($h, 'Chrome on Android phone') && !str_contains($h, 'Safari on Mac'));
    check('and its recent sign-ins with their IPs', str_contains($h, 'Recent sign-ins'));
    $tab->post('student/profile.php', ['_csrf' => Browser::csrf($h), 'action' => 'device_out', 'device' => $bDev]);
    check('another account\'s device cannot be signed out from here', count(devices($b)) === 1);
    $phoneDev = (int)Db::value('SELECT id FROM student_sessions WHERE student_id = ? AND device LIKE ?', [$a, '%Android%']);
    $h = $tab->get('student/profile.php');
    $tab->post('student/profile.php', ['_csrf' => Browser::csrf($h), 'action' => 'device_out', 'device' => $phoneDev]);
    check('its own other device can', count(devices($a)) === 1 && str_contains($phone->get('student/home.php') . $phone->location, 'login'));

    signin($phone, $rollA, 'secret12');
    $h = $tab->get('student/profile.php');
    $tab->post('student/profile.php', ['_csrf' => Browser::csrf($h), 'action' => 'devices_others']);
    check('"every other device" keeps only this one', count(devices($a)) === 1 && str_contains((string)devices($a)[0]['device'], 'iPad'));

    signin($phone, $rollA, 'secret12');
    $h = $tab->get('student/profile.php');
    $tab->post('student/profile.php', ['_csrf' => Browser::csrf($h), 'action' => 'password', 'current' => 'secret12', 'new' => 'secret34x', 'again' => 'secret34x']);
    check('a new password signs out every other device', count(devices($a)) === 1 && !str_contains($tab->get('student/home.php') . $tab->location, 'login.php'));

    // ---- an idle device gives its place back -------------------------------------------------------------
    signin($phone, $rollA, 'secret34x');
    Db::run('UPDATE student_sessions SET last_seen_at = NOW() - INTERVAL ' . (Access::DEVICE_IDLE_DAYS + 1) . ' DAY WHERE student_id = ? AND device LIKE ?', [$a, '%Android%']);
    $pc2 = new Browser();
    signin($pc2, $rollA, 'secret34x');
    check('a device idle for ' . Access::DEVICE_IDLE_DAYS . ' days frees its place', str_contains($pc2->location, 'home.php') && count(devices($a)) === 2, $pc2->location);

    // ---- this device signs itself out from the list ------------------------------------------------------
    $h = $pc2->get('student/profile.php');
    $pane = preg_match('#id="pf-devices".*?</ul>#s', $h, $m) ? $m[0] : '';
    check('this device has its own Sign out, the menu\'s', (bool)preg_match('#<li class="pd-item is-this">.*?action="[^"]*/logout\.php".*?Sign out</button>#s', $pane), substr(strip_tags($pane), 0, 200));
    $pc2->post('student/logout.php', ['_csrf' => Browser::csrf($h)]);
    $out = $pc2->location;
    $home = $pc2->get('student/home.php');
    check('pressing it signs this device out and takes it off the list', count(devices($a)) === 1 && str_contains($out, 'login.php') && $pc2->location !== '' && !str_contains($home, 'Signed-in devices'),
        count(devices($a)) . ' | ' . $out . ' | ' . $pc2->location);
    signin($pc2, $rollA, 'secret34x');

    // ---- staff ----------------------------------------------------------------------------------------
    $pw = 'Dv#' . $tag . 'x1';
    foreach (['admin', 'editor'] as $role) {
        $staff[$role] = Db::insert('admin_users', ['username' => "zz_dev_{$role}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ', 'role' => $role]);
    }
    $ad = new Browser();
    $h = $ad->get('login.php');
    $ad->post('login.php', ['_csrf' => Browser::csrf($h), 'username' => "zz_dev_admin_$tag", 'password' => $pw]);
    $h = $ad->get('admin/users.php?q=' . urlencode('ZZ Device Asha'));
    check('the users list has an eye button per row', str_contains($h, 'admin/student_view.php?id=' . $a) && str_contains($h, 'data-view') && str_contains($h, 'id="sv-dialog"') && clean($h));
    check('so does the students list', str_contains($ad->get('admin/students.php'), 'sv-dialog'));
    $h = $ad->get('admin/student_view.php?id=' . $a);
    $ips = array_filter(array_column(devices($a), 'last_ip'));
    check('the details show every device with its IP', str_contains($h, 'Safari on iPad') && str_contains($h, 'Chrome on Windows') && $ips && str_contains($h, (string)reset($ips)) && clean($h));
    check('and the account, plan and sign-ins', str_contains($h, "zz.dev.$tag@devices.local") && str_contains($h, 'Free account') && str_contains($h, 'Recent sign-ins'));
    $part = $ad->get('admin/student_view.php?id=' . $a . '&part=1');
    check('the window gets the details alone', str_contains($part, 'class="sv"') && !str_contains($part, '<html'));
    $one = (int)devices($a)[0]['id'];
    $part = $ad->post('admin/student_view.php', ['_csrf' => Browser::csrf($h), 'id' => $a, 'action' => 'device_out', 'device' => $one, 'part' => '1']);
    check('staff can sign a device out', count(devices($a)) === 1 && str_contains($part, 'That device is signed out.'));
    $ad->post('admin/student_view.php', ['_csrf' => Browser::csrf($h), 'id' => $a, 'action' => 'devices_all']);
    check('or every device', count(devices($a)) === 0);

    $ed = new Browser();
    $h = $ed->get('login.php');
    $ed->post('login.php', ['_csrf' => Browser::csrf($h), 'username' => "zz_dev_editor_$tag", 'password' => $pw]);
    $h = $ed->get('admin/student_view.php?id=' . $a);
    check('an editor cannot see it', !str_contains($h, 'Signed-in devices'));
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ([$a, $b] as $id) {
        foreach (['student_sessions', 'student_logins', 'consents'] as $t) {
            Db::run("DELETE FROM $t WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM mail_queue WHERE to_email LIKE ?', ["zz.dev%.$tag@devices.local"]);
    Db::run("DELETE FROM feature_access WHERE audience = 'user' AND feature = 'devices'");
    foreach ($keep as $r) { unset($r['id']); Db::insert('feature_access', $r); }
    foreach ($staff as $id) {
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    Db::run("DELETE FROM login_attempts WHERE username LIKE ?", ["zz_dev_%"]);
}

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
