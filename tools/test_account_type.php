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
    check('the list has a Type column and filter', str_contains($h, '<th>Type</th>') && str_contains($h, 'name="type"') && clean($h));
    $h = $b->get('admin/students.php?q=ZZ+&type=user');
    check('filter User: the sign-up, not the staff account', str_contains($h, 'ZZ Self Made') && !str_contains($h, 'ZZ Staff Made'));
    $h = $b->get('admin/student_edit.php?id=' . $self);
    check('the edit page offers the type, showing User and how it was made', (bool)preg_match('/<option value="user" selected>/', $h)
        && str_contains($h, 'Made their own account (sign-up)') && clean($h));
    $f = ['_csrf' => Browser::csrf($h), 'id' => $self, 'roll_no' => Student::find($self)['roll_no'], 'name' => 'ZZ Self Made',
        'email' => "zz.type.$tag@example.com", 'is_active' => '1', 'password_choice' => 'keep', 'account_type' => 'student'];
    $b->post('admin/student_edit.php?id=' . $self, $f);
    check('a teacher makes the User an institute student', Student::type(Student::find($self)) === 'student' && Student::find($self)['signup_source'] === 'self');
    $h = $b->get('admin/students.php?q=ZZ+&type=student');
    check('and it is listed with the Students', str_contains($h, 'ZZ Self Made') && str_contains($h, 'ZZ Staff Made'));
    $b->post('admin/student_edit.php?id=' . $self, ['account_type' => 'teacher'] + $f);
    check('a type not on the list changes nothing', Student::type(Student::find($self)) === 'student');

    // ---- what the student sees ------------------------------------------------------------
    $s = new Browser();
    $h = $s->get('student/login.php');
    $s->post('student/login.php', ['_csrf' => Browser::csrf($h), 'roll_no' => Student::find($self)['roll_no'], 'password' => 'secret12']);
    $h = $s->get('student/profile.php');
    check('the Profile says "Institute student"', str_contains($h, 'Institute student') && clean($h));
    $b->post('admin/student_edit.php?id=' . $self, ['account_type' => 'user'] + $f);
    $h = $s->get('student/profile.php');
    check('changed back by the teacher: "Personal account" at once', str_contains($h, 'Personal account'));
    check('the data download names the type', MyData::export($self)['account']['account_type'] === 'personal account');
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($ids as $id) {
        Db::run('DELETE FROM student_logins WHERE student_id = ?', [$id]);
        Db::run('DELETE FROM consents WHERE student_id = ?', [$id]);
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    if ($uid) Db::run('DELETE FROM admin_users WHERE id = ?', [$uid]);
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
