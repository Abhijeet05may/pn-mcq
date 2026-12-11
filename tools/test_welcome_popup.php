<?php
// The welcome on the first visit to the dashboard (migration 087,
// lib/Welcome.php): shown once per account on whichever device, worded for
// an institute student or a user, listing only what is on for them, with
// the admin's own note from Settings. Puts back every setting it changes.
//     php tools/test_welcome_popup.php
require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';
const BASE = 'http://localhost/pn-mcq/';
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok || $d === '' ? '' : "  -- $d") . "\n"; }
final class Browser
{
    private string $jar;
    public function __construct() { $this->jar = tempnam(sys_get_temp_dir(), 'jar'); }
    public function get(string $p): string { return $this->go($p, null); }
    public function post(string $p, array $f): string { return $this->go($p, $f); }
    private function go(string $p, ?array $f): string
    {
        if ($f !== null) { $f = captcha_add($this->jar, $p, $f); }
        $c = curl_init(BASE . $p);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_FOLLOWLOCATION => true]);
        if ($f !== null) { curl_setopt($c, CURLOPT_POST, true); curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($f)); }
        $raw = (string)curl_exec($c);
        curl_close($c);
        return $raw;
    }
    public function signIn(string $roll, string $pw): string
    {
        $h = $this->get('student/login.php');
        // Signing in lands on the dashboard: that page is the first visit.
        return $this->post('student/login.php', ['_csrf' => self::csrf($h), 'roll_no' => $roll, 'password' => $pw]);
    }
    public static function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }
}
function clean(string $h): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught |Something went wrong/i', $h); }
/** Only the welcome window's own markup, or ''. */
function win(string $h): string { return preg_match('#<dialog class="welcome".*?</dialog>#s', $h, $m) ? $m[0] : ''; }

$tag = strtoupper(substr(str_shuffle('abcdefghijklmnopqrstuvwxyz'), 0, 5));
$ids = [];
$batchId = 0;
$uid = 0;
$keepNotes = [];
// Every setting this run changes, read raw, so a missing one is put back missing.
foreach ([...array_values(Welcome::NOTE_KEYS), 'feature_notebook', 'feature_timetable'] as $key) {
    $keepNotes[$key] = Db::value('SELECT setting_value FROM app_settings WHERE setting_key = ?', [$key]);
}
$keepNotebook = Features::on('notebook');
try {
    check('migration 087 is marked and has run', isset(Migrator::MARKERS['087_welcome.sql']) && Welcome::ready());

    $batchId = Batch::save(['name' => 'ZZ Welcome ' . $tag]);
    $stu = Student::save(0, ['roll_no' => 'ZZW' . $tag, 'name' => 'Zara Welcome', 'is_active' => 1, 'batch_id' => $batchId], 'secret12');
    $usr = Student::createSelf('Yusuf Welcome', "zz.welcome.$tag@example.com", null, 'secret12');
    $old = Student::save(0, ['roll_no' => 'ZZO' . $tag, 'name' => 'Omar Welcomed', 'is_active' => 1], 'secret12');
    $ids = [$stu, $usr, $old];
    foreach ($ids as $id) {
        consent_ok($id);
    }
    // An account in use before 087: the migration marked it.
    Db::update('students', ['welcomed_at' => date('Y-m-d H:i:s', time() - 86400)], 'id = ?', [$old]);
    check('a new account starts not welcomed', Db::value('SELECT welcomed_at FROM students WHERE id = ?', [$stu]) === null);

    Welcome::saveNotes(['student' => "Classes start on Monday.\nBring <b>your ID</b>.", 'user' => 'Start with chapter one.']);
    Features::set('timetable', true);

    // ---- an institute student ------------------------------------------------------------------
    $s = new Browser();
    $h = $s->signIn('ZZW' . $tag, 'secret12');
    $w = win($h);
    check('the first visit shows the welcome', $w !== '' && clean($h), substr(strip_tags($h), 0, 200));
    check('it greets by first name and names the site', str_contains($w, 'Hello, Zara') && str_contains($w, e(brand_name())));
    check('an institute student sees their roll number and batch', str_contains($w, 'ZZW' . $tag) && str_contains($w, 'ZZ Welcome ' . $tag));
    check('the admin\'s note for students, escaped, with its line break', str_contains($w, 'Classes start on Monday.<br') && str_contains($w, '&lt;b&gt;your ID&lt;/b&gt;')
        && !str_contains($w, 'Start with chapter one.'));
    check('it lists practice, and the classes of their batch', str_contains($w, 'Practice tests') && str_contains($w, '/classes.php'));
    check('no plans for an institute student', !str_contains($w, 'See plans'));
    check('the account is marked welcomed', Db::value('SELECT welcomed_at FROM students WHERE id = ?', [$stu]) !== null);
    $h = $s->get('student/home.php');
    check('the second visit shows no welcome', win($h) === '' && str_contains($h, 'Zara') && clean($h));
    $s2 = new Browser();
    $h = $s2->signIn('ZZW' . $tag, 'secret12');
    check('nor on another device', win($h) === '' && clean($h));
    check('claim() is true once only', Welcome::claim($stu) === false);

    // ---- a user ----------------------------------------------------------------------------------
    Features::set('notebook', false);
    $u = new Browser();
    $h = $u->signIn("zz.welcome.$tag@example.com", 'secret12');
    $w = win($h);
    check('a user is welcomed too', $w !== '' && str_contains($w, 'Hello, Yusuf') && clean($h));
    $uRoll = (string)Student::find($usr)['roll_no'];
    check('a user is never shown a roll number', !str_contains($w, e($uRoll)) && !str_contains($w, 'Roll number'));
    check('the admin\'s note for users, not the students\' one', str_contains($w, 'Start with chapter one.') && !str_contains($w, 'Classes start'));
    check('a feature switched off is not offered', !str_contains($w, 'Notebook') && str_contains($w, 'Practice tests'));
    check('nothing of a batch for someone in none', !str_contains($w, '/classes.php') && !str_contains($w, 'Class tests'));
    $who = ['id' => $usr, 'type' => Student::TYPE_USER];
    check('notes only when the account may read them', str_contains($w, 'Study notes') === Notes::canRead($who));
    $limit = Access::value('tests', $who);
    check('the daily tests line follows Feature access', $limit === null ? !str_contains($w, 'a day.') : str_contains($w, $limit . ($limit === 1 ? ' test' : ' tests') . ' a day.'));
    check('"See plans" only while a plan is on sale', str_contains($w, 'See plans') === (bool)Plans::all(true));
    check('it can be closed without script, and as a modal with it', str_contains($w, 'method="dialog"') && str_contains($h, 'showModal()'));
    Features::set('notebook', $keepNotebook);

    // ---- an account already in use -----------------------------------------------------------
    $o = new Browser();
    $h = $o->signIn('ZZO' . $tag, 'secret12');
    check('an account in use before is not welcomed', win($h) === '' && str_contains($h, 'Omar') && clean($h));

    // ---- the admin's Settings --------------------------------------------------------------------
    $pw = 'Wl#' . bin2hex(random_bytes(3));
    $uid = Db::insert('admin_users', ['username' => 'zz_welcome', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ', 'role' => 'admin']);
    $a = new Browser();
    $h = $a->get('login.php');
    $a->post('login.php', ['_csrf' => Browser::csrf($h), 'username' => 'zz_welcome', 'password' => $pw]);
    $h = $a->get('admin/settings.php');
    check('Settings has the welcome message, with both notes', str_contains($h, 'id="welcome"') && str_contains($h, 'Start with chapter one.')
        && str_contains($h, '&lt;b&gt;your ID&lt;/b&gt;') && clean($h));
    $a->post('admin/settings.php', ['_csrf' => Browser::csrf($h), 'action' => 'welcome_note',
        'welcome' => ['student' => str_repeat('x', Welcome::NOTE_MAX + 50), 'user' => "  Hello\r\n\r\n\r\n\r\nthere  "]]);
    settings_cache(true);
    check('saving keeps the limit and tidies line breaks', mb_strlen(Welcome::note('student')) === Welcome::NOTE_MAX && Welcome::note('user') === "Hello\n\nthere");
    check('the change is in Staff activity', (bool)Db::value("SELECT 1 FROM staff_audit WHERE staff_id = ? AND action = 'settings.welcome'", [$uid]));
    $a->post('admin/settings.php', ['action' => 'welcome_note', 'welcome' => ['user' => 'no token']]);
    settings_cache(true);
    check('a post without the form token changes nothing', Welcome::note('user') === "Hello\n\nthere");
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($keepNotes as $key => $v) {
        if ($v === null) { Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$key]); } else { set_setting($key, $v); }
    }
    foreach ($ids as $id) {
        foreach (['student_logins', 'student_sessions', 'student_batches', 'consents', 'plan_purchases'] as $t) {
            Db::run("DELETE FROM $t WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    if ($batchId) Db::run('DELETE FROM batches WHERE id = ?', [$batchId]);
    if ($uid) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$uid]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$uid]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$uid]);
    }
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
