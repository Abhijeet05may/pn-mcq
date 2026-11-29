<?php
// The Control Panel (lib/Features.php, super/control.php): a feature
// switched off is gone for students, admins and staff (menus, pages,
// public pages, Feature access, plan cards, codes, reminders) and back
// when switched on; the super admin alone still opens it, under a band.
//     php tools/test_control_panel.php
require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';
const BASE = 'http://localhost/pn-mcq/';
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok || $d === '' ? '' : "  -- $d") . "\n"; }
final class Browser
{
    private string $jar;
    public int $status = 0;
    public function __construct() { $this->jar = tempnam(sys_get_temp_dir(), 'jar'); }
    public function get(string $p): string { return $this->go($p, null); }
    public function post(string $p, array $f, bool $captcha = false): string { return $this->go($p, $captcha ? captcha_add($this->jar, $p, $f) : $f); }
    private function go(string $p, ?array $f): string
    {
        $c = curl_init(BASE . $p);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_FOLLOWLOCATION => true]);
        if ($f !== null) { curl_setopt($c, CURLOPT_POST, true); curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($f)); }
        $r = (string)curl_exec($c);
        $this->status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        curl_close($c);
        return $r;
    }
    public static function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }
}
function clean(string $h): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught /i', $h); }

// Every setting the panel writes, as it was, to put back.
$keys = [];
foreach (array_keys(Features::LIST) as $k) {
    $keys[] = ['notes' => 'notes_enabled', 'ai_generator' => 'aigen_enabled', 'ai_fixer' => 'aifix_enabled'][$k] ?? 'feature_' . $k;
}
$before = [];
foreach ($keys as $k) {
    $before[$k] = Db::value('SELECT setting_value FROM app_settings WHERE setting_key = ?', [$k]);
}
$staff = []; $sid = 0;
$pw = 'Zz#' . bin2hex(random_bytes(4));

try {
    // ---- the switches ---------------------------------------------------------------
    Db::run("DELETE FROM app_settings WHERE setting_key LIKE 'feature\\_%'");
    settings_cache(true);
    check('a feature never switched is on, so an updated site looks as before', Features::on('blog') && Features::on('plans') && Features::on('doubts'));
    check('a feature with its own older switch reads that switch', Features::on('notes') === (get_setting('notes_enabled') === '1'));
    Features::set('progress', false);
    settings_cache(true);
    check('a switch is kept', !Features::on('progress') && get_setting('feature_progress') === '0');
    $inst = ['id' => 0];
    check('a feature off reads as none in Feature access, for everyone', Access::value('progress', ['id' => 0]) === 0 && Access::value('progress') === 0);
    check('a Feature access value of a feature that is on is untouched', Access::value('mock_papers', ['id' => 0]) === Access::audienceValue('guest', 'mock_papers'));
    $plan = Db::value('SELECT id FROM plans ORDER BY id LIMIT 1');
    if ($plan) {
        check('a plan card leaves out a feature switched off', !in_array('Progress map and weak chapters', Plans::features((int)$plan, false), true));
    }
    Features::set('plans', false);
    settings_cache(true);
    check('with plans off, none is on sale', Plans::all(true) === [] && Plans::all() !== [] || !$plan);
    Features::set('coupons', false);
    settings_cache(true);
    $threw = false;
    try { Coupons::apply('ANY', ['id' => 1, 'price_paise' => 100], 1); } catch (RuntimeException $e) { $threw = str_contains($e->getMessage(), 'not available'); }
    check('with codes off, a code is refused', $threw);
    Features::set('group_tests', false);
    settings_cache(true);
    check('with group tests off, no reminders are queued', GroupTest::queueReminders() === 0);
    check('and a group paper cannot be started', GroupTest::startBlock(['id' => 0], 1) === 'Group tests are not available.');
    // A shared link opened by someone not signed in is gone too (it was only for accounts before 1.61.3).
    $groupCode = 'ZZCP' . strtoupper(bin2hex(random_bytes(3)));
    $groupId = Db::insert('group_tests', ['code' => $groupCode, 'title' => 'ZZ panel group ' . $groupCode, 'made_by' => 'staff', 'category' => 'IIT-JEE Mains',
        'pattern_id' => (int)Db::value("SELECT id FROM exam_patterns WHERE mode <> 'teacher' ORDER BY id LIMIT 1"), 'question_count' => 5,
        'starts_at' => date('Y-m-d H:i:s', time() + 7200), 'duration_min' => 30, 'ends_at' => date('Y-m-d H:i:s', time() + 9000), 'status' => 'scheduled']);
    $visitor = new Browser();
    $h = $visitor->get('student/group.php?c=' . $groupCode);
    check('with group tests off, the shared link is not available to a visitor', $visitor->status === 404 && !str_contains($h, 'ZZ panel group'), (string)$visitor->status);
    Features::set('blog', false);
    settings_cache(true);
    check('a public page of a feature off is not offered (menus, sitemap)', !PublicSite::has('blog'));

    // ---- over HTTP ------------------------------------------------------------------
    foreach (['admin' => 'zz_cp_admin', 'editor' => 'zz_cp_ed', 'superadmin' => 'zz_cp_su'] as $role => $u) {
        $staff[$role] = Db::insert('admin_users', ['username' => $u, 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ ' . $role, 'role' => $role]);
    }
    $signin = static function (string $u, bool $super = false) use ($pw): Browser {
        $b = new Browser();
        $page = $super ? 'super/login.php' : 'login.php';
        $h = $b->get($page);
        $b->post($page, ['_csrf' => Browser::csrf($h), 'username' => $u, 'password' => $pw]);
        return $b;
    };
    $ad = $signin('zz_cp_admin');
    $h = $ad->get('admin/dashboard.php');
    check('an admin\'s menu has no item of a feature off', $ad->status === 200 && !str_contains($h, 'admin/blog.php') && !str_contains($h, 'admin/plans.php') && str_contains($h, 'admin/attempts.php') && clean($h));
    $ad->get('admin/blog.php');
    check('an admin opening a page of a feature off: not available', $ad->status === 404);
    $ad->get('admin/group_tests.php');
    check('the same for group tests', $ad->status === 404);
    $h = $ad->get('super/control.php');
    check('an admin cannot open the Control Panel', !str_contains($h, 'role="switch"') && !str_contains($h, 'name="feature"'), (string)$ad->status);
    $ed = $signin('zz_cp_ed');
    Features::set('notes', true);
    Features::set('notes', false);
    settings_cache(true);
    $h = $ed->get('qbank/questions.php');
    check('an editor\'s menu has no notes while notes are off', !str_contains($h, 'qbank/notes.php'));
    $ed->get('qbank/notes.php');
    check('and the notes page is not available to them', $ed->status === 404);

    $su = $signin('zz_cp_su', true);
    $h = $su->get('admin/blog.php');
    check('the super admin still opens it, under the band', $su->status === 200 && str_contains($h, 'is switched off') && str_contains($h, 'Control Panel') && clean($h));
    $h = $su->get('admin/dashboard.php');
    check('and sees it in the menu, marked off', str_contains($h, 'Blog (off)'));
    $h = $su->get('super/control.php');
    check('the Control Panel lists every feature with its switch', $su->status === 200 && substr_count($h, 'role="switch"') === count(Features::LIST) && clean($h));
    check('the warning before switching off names what is in use', !str_contains($h, 'data-confirm="Switch off Blog') && str_contains($h, 'data-confirm="Switch off Daily revision'));
    $su->post('super/control.php', ['_csrf' => Browser::csrf($h), 'feature' => 'blog', 'on' => '1']);
    settings_cache(true);
    check('the super admin switches it on from the panel', Features::on('blog'));
    $h = $su->get('super/control.php');
    $su->post('super/control.php', ['_csrf' => Browser::csrf($h), 'feature' => 'nonsense', 'on' => '1']);
    check('an unknown feature is refused', get_setting('feature_nonsense') === null);

    $anon = new Browser();
    Features::set('blog', false);
    Features::set('contact', false);
    settings_cache(true);
    $anon->get('blog/');
    check('the public blog is not available while off', $anon->status === 404);
    $anon->get('contact.php');
    check('nor the contact page', $anon->status === 404);
    $h = $anon->get('');
    check('the homepage no longer links to them', !str_contains($h, 'href="' . url('contact') . '"') && !str_contains($h, '/blog/"'));

    // ---- a student ------------------------------------------------------------------
    $sid = Student::save(0, ['roll_no' => 'ZZCP' . strtoupper(bin2hex(random_bytes(3))), 'name' => 'Zz Panel', 'is_active' => 1], 'secret12');
    consent_ok($sid);
    Features::set('doubts', false);
    Features::set('notebook', false);
    settings_cache(true);
    $st = new Browser();
    $h = $st->get('student/login.php');
    $st->post('student/login.php', ['_csrf' => Browser::csrf($h), 'roll_no' => Student::find($sid)['roll_no'], 'password' => 'secret12'], true);
    $h = $st->get('student/home.php');
    check('a student\'s menu and dashboard have no feature switched off', $st->status === 200 && !str_contains($h, 'student/progress.php') && !str_contains($h, 'student/doubts.php')
        && !str_contains($h, 'student/notebook.php') && !str_contains($h, 'student/groups.php') && clean($h));
    $st->get('student/progress.php');
    check('a student opening a page of a feature off: not available', $st->status === 404);
    $st->get('student/doubts.php');
    check('the same for doubts', $st->status === 404);

    // ---- back on ---------------------------------------------------------------------
    foreach (['progress', 'plans', 'coupons', 'group_tests', 'blog', 'contact', 'doubts', 'notebook'] as $k) {
        Features::set($k, true);
    }
    settings_cache(true);
    $h = $st->get('student/home.php');
    check('switched on again, it is all back', str_contains($h, 'student/progress.php') && str_contains($h, 'student/doubts.php') && str_contains($h, 'student/notebook.php'));
    $st->get('student/progress.php');
    check('and its page opens', $st->status === 200);
} finally {
    foreach ($before as $k => $v) {
        if ($v === null) {
            Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]);
        } else {
            set_setting($k, (string)$v);
        }
    }
    foreach ($staff as $id) {
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    if (!empty($groupId)) {
        Db::run('DELETE FROM group_tests WHERE id = ?', [$groupId]);
    }
    Db::run("DELETE FROM login_attempts WHERE username LIKE 'zz_cp_%'");
    if ($sid) {
        foreach (['student_sessions', 'student_logins', 'consents'] as $t) {
            Db::run("DELETE FROM $t WHERE student_id = ?", [$sid]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$sid]);
    }
    echo "settings restored\n";
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
