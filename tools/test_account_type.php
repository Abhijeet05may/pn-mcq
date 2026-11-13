<?php
// Two kinds of account (migration 023): an institute Student and a User.
// How the type is worked out, the staff list's column and filter, the edit
// page that changes it, and what the student sees.
//     php tools/test_account_type.php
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
    public static function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }
}
function clean(string $h): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught |Something went wrong/i', $h); }

$tag = strtoupper(substr(str_shuffle('abcdefghijklmnopqrstuvwxyz'), 0, 5));
$ids = [];
$uid = 0;
try {
    // ---- working out the type ----------------------------------------------------
    check('made by staff: a Student', Student::type(['signup_source' => 'staff', 'account_type' => null]) === 'student');
    check('sign-up or Google: a User', Student::type(['signup_source' => 'self']) === 'user' && Student::type(['signup_source' => 'google']) === 'user');
    check('a teacher\'s choice wins, both ways', Student::type(['signup_source' => 'self', 'account_type' => 'student']) === 'student'
        && Student::type(['signup_source' => 'staff', 'account_type' => 'user']) === 'user');

    $staff = Student::save(0, ['roll_no' => 'ZZT' . $tag, 'name' => 'ZZ Staff Made', 'is_active' => 1], 'secret1');
    $self = Student::createSelf('ZZ Self Made', "zz.type.$tag@example.com", null, 'secret12');
    $ids = [$staff, $self];
    consent_ok($staff);
    consent_ok($self);
    check('a new staff account is a Student, a sign-up a User', Student::type(Student::find($staff)) === 'student' && Student::type(Student::find($self)) === 'user');
    $in = static fn(string $type, int $id): bool => (bool)Db::value('SELECT 1 FROM students s WHERE s.id = ? AND ' . Student::typeSql($type), [$id]);
    check('the SQL filter agrees', $in('student', $staff) && !$in('user', $staff) && $in('user', $self) && !$in('student', $self));

    // ---- staff pages ------------------------------------------------------------------
    $pw = 'Ty#' . bin2hex(random_bytes(3));
    $uid = Db::insert('admin_users', ['username' => 'zz_types', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ', 'role' => 'admin']);
    $b = new Browser();
    $h = $b->get('login.php');
    $b->post('login.php', ['_csrf' => Browser::csrf($h), 'username' => 'zz_types', 'password' => $pw]);
    $h = $b->get('admin/students.php?q=ZZ+');
    check('Students lists institute students only', str_contains($h, 'ZZ Staff Made') && !str_contains($h, 'ZZ Self Made') && clean($h));
    $h = $b->get('admin/users.php?q=ZZ+');
    check('Users lists the sign-up only, as Free, with no roll number', str_contains($h, 'ZZ Self Made') && !str_contains($h, 'ZZ Staff Made')
        && str_contains($h, '>Free<') && !str_contains($h, e(Student::find($self)['roll_no'])) && clean($h));
    $plan = Plans::all(true)[0] ?? null;
    if ($plan) {
        $pp = Plans::grant($self, (int)$plan['id'], 'staff', 0, null);
        $h = $b->get('admin/users.php?q=ZZ+&plan=paid');
        check('with a plan: shown under "On a paid plan" with its name', str_contains($h, 'ZZ Self Made') && str_contains($h, e($plan['name'])));
        $h = $b->get('admin/users.php?q=ZZ+&plan=free');
        check('and not under Free', !str_contains($h, 'ZZ Self Made'));
    }
    $h = $b->get('admin/student_edit.php?id=' . $self);
    check('a user\'s edit page is named and goes back to Users', str_contains($h, '← Back to users') && clean($h));
    check('the edit page offers the type, showing User and how it was made', (bool)preg_match('/<option value="user" selected>/', $h)
        && str_contains($h, 'Made their own account (sign-up)') && clean($h));
    $f = ['_csrf' => Browser::csrf($h), 'id' => $self, 'roll_no' => Student::find($self)['roll_no'], 'name' => 'ZZ Self Made',
        'email' => "zz.type.$tag@example.com", 'is_active' => '1', 'password_choice' => 'keep', 'account_type' => 'student'];
    $b->post('admin/student_edit.php?id=' . $self, $f);
    check('a teacher makes the User an institute student', Student::type(Student::find($self)) === 'student' && Student::find($self)['signup_source'] === 'self');
    $h = $b->get('admin/students.php?q=ZZ+');
    check('and it is listed with the Students', str_contains($h, 'ZZ Self Made') && str_contains($h, 'ZZ Staff Made'));
    $h = $b->get('admin/users.php?q=ZZ+');
    check('and no longer with the Users', !str_contains($h, 'ZZ Self Made'));
    // Back to a user, then "Make institute student" from the Users page.
    $b->post('admin/student_edit.php?id=' . $self, ['account_type' => 'user'] + $f);
    $h = $b->get('admin/users.php?q=ZZ+');
    $b->post('admin/users.php', ['_csrf' => Browser::csrf($h), 'action' => 'make_student', 'id' => $self]);
    check('"Make institute student" on the Users page moves them', Student::type(Student::find($self)) === 'student');
    $b->post('admin/users.php', ['_csrf' => Browser::csrf($h), 'action' => 'delete', 'id' => $staff]);
    check('the Users page cannot touch a student', (bool)Student::find($staff));
    $b->post('admin/student_edit.php?id=' . $self, ['account_type' => 'user'] + $f);
    $epw = 'Ed#' . bin2hex(random_bytes(3));
    $eid = Db::insert('admin_users', ['username' => 'zz_types_ed', 'password_hash' => password_hash($epw, PASSWORD_DEFAULT), 'display_name' => 'ZZ', 'role' => 'editor']);
    $ed = new Browser();
    $h = $ed->get('login.php');
    $ed->post('login.php', ['_csrf' => Browser::csrf($h), 'username' => 'zz_types_ed', 'password' => $epw]);
    $h = $ed->get('admin/users.php');
    Db::run('DELETE FROM admin_users WHERE id = ?', [$eid]);
    check('an editor cannot open Users', !str_contains($h, 'ZZ Self Made') && !str_contains($h, 'Make institute student'));
    $b->post('admin/student_edit.php?id=' . $self, ['account_type' => 'student'] + $f);
    $b->post('admin/student_edit.php?id=' . $self, ['account_type' => 'teacher'] + $f);
    check('a type not on the list changes nothing', Student::type(Student::find($self)) === 'student');

    // ---- what the student sees ------------------------------------------------------------
    $s = new Browser();
    $h = $s->get('student/login.php');
    $s->post('student/login.php', ['_csrf' => Browser::csrf($h), 'roll_no' => Student::find($self)['roll_no'], 'password' => 'secret12']);
    $h = $s->get('student/profile.php');
    $roll = (string)Student::find($self)['roll_no'];
    check('the Profile says "Institute student", with the roll number', str_contains($h, 'Institute student') && str_contains($h, e($roll)) && clean($h));
    $b->post('admin/student_edit.php?id=' . $self, ['account_type' => 'user'] + $f);
    $h = $s->get('student/profile.php');
    check('changed back by the teacher: "Personal account" at once', str_contains($h, 'Personal account'));
    check('a user is never shown the roll number: profile, menu', !str_contains($h, e($roll)) && str_contains($h, 'Sign in with'));
    $h = $s->get('student/home.php');
    check('nor on the dashboard', !str_contains($h, e($roll)) && clean($h));
    check('the welcome email words it without one', Student::showsRoll(Student::find($staff)) && !Student::showsRoll(Student::find($self)));
    check('the data download names the type', MyData::export($self)['account']['account_type'] === 'personal account');
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($ids as $id) {
        Db::run('DELETE FROM student_logins WHERE student_id = ?', [$id]);
        Db::run('DELETE FROM plan_purchases WHERE student_id = ?', [$id]);
        Db::run('DELETE FROM student_sessions WHERE student_id = ?', [$id]);
        Db::run('DELETE FROM consents WHERE student_id = ?', [$id]);
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    if ($uid) Db::run('DELETE FROM admin_users WHERE id = ?', [$uid]);
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
