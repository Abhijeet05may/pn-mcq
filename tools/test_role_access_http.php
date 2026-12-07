<?php
// Who may open what, tried as each kind of person, through the address
// itself (a typed link or a hand-made POST), not only through the menu.
//
//   A. Each door: every kind of person opens a page of every other area
//      (question bank, admin, super admin, teacher, student, parent, teacher
//      user) and the sign-in pages that are not theirs.
//   B. Students: a guest, a free user, a user with a plan and an institute
//      student try what Feature access limits (mock papers, several
//      chapters, tests a day, questions a test, the first chapter, retry,
//      progress, daily set, doubts, group tests, AI teacher, Exam Center,
//      devices) by posting the forms straight to the server.
//   C. Whose data: a teacher, a parent, a student, a teacher user and an
//      admin kept to one branch ask for someone else's record by its id.
//   D. Control access: every part of StaffAccess::PERMS, for every role
//      that can hold it, as it starts, locked (each page answers 403 and the
//      menu drops it) and, where it starts shut, opened; plus a person's own
//      value, one that ended, the admins' ceiling over editors, salaries and
//      the parts of the whole institute.
//   E. Control Panel: every feature switched off in turn; each page that
//      calls Features::guard() for it must stop opening for the person it is
//      for, its link must leave their menu, and the super admin still opens
//      it. Switched back on, it opens again.
//
// Runs with the owner's starting values: Feature access rows of guest, user
// and student and the role rows of Control access are set aside for the run
// and put back exactly, as are the settings it switches. Everything it makes
// is deleted.
//
//     php tools/test_role_access_http.php > out.txt   (never pipe into head)

declare(strict_types=1);

require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';

const BASE = 'http://localhost/pn-mcq/';

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;
$fails = [];
$section = '';
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail, $fails, $section;
    $ok ? $pass++ : $fail++;
    if (!$ok) {
        $fails[] = "[$section] $name" . ($detail !== '' ? ' — ' . $detail : '');
    }
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
}
function part(string $s): void
{
    global $section;
    $section = $s;
    echo "\n== $s\n";
}
function http(string $jar, string $p, ?array $post = null, array $headers = []): array
{
    $c = curl_init(str_starts_with($p, 'http') ? $p : BASE . $p);
    if ($post !== null) {
        $post = captcha_add($jar, $p, $post);
    }
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
        CURLOPT_FOLLOWLOCATION => 1, CURLOPT_MAXREDIRS => 6, CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => array_merge(['Accept: text/html', 'Sec-Fetch-Dest: document'], $headers)]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $body = (string)curl_exec($c);
    $r = ['code' => (int)curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => $body, 'url' => (string)curl_getinfo($c, CURLINFO_EFFECTIVE_URL)];
    curl_close($c);
    return $r;
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}
function lastCode(string $to): string
{
    $files = glob(Mailer::outboxDir() . '/*_' . preg_replace('/[^a-z0-9.@_-]/i', '_', $to) . '.eml') ?: [];
    sort($files);
    $f = end($files);
    if (!$f) {
        return '';
    }
    $raw = (string)file_get_contents($f);
    if (preg_match('/text\/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n([A-Za-z0-9+\/=\r\n]+)/', $raw, $m)) {
        $raw = base64_decode(preg_replace('/\s+/', '', $m[1]));
    }
    return preg_match('/\b(\d{6})\b/', $raw, $m) ? $m[1] : '';
}
/** The app path the request ended on. */
function landed(array $r): string
{
    return ltrim(substr((string)parse_url($r['url'], PHP_URL_PATH), strlen((string)parse_url(BASE, PHP_URL_PATH))), '/');
}
function stem(string $p): string
{
    return preg_replace('/\.php$/', '', basename(explode('?', $p)[0]));
}
/** The page asked for was shown (whatever the address says about the person). */
function opened(array $r, string $asked): bool
{
    $end = landed($r);
    // The same page, at any address a kind of person may see it under.
    $want = preg_replace('/\.php$/', '', explode('?', $asked)[0]);
    $got = preg_replace('/\.php$/', '', explode('?', $end)[0]);
    $forms = [$want];
    foreach (['admin', 'editor', 'teacher', 'super', 'user', 'guest'] as $w) {
        $forms[] = preg_replace('/\.php$/', '', alias($w, explode('?', $asked)[0]));
    }
    return $r['code'] === 200 && in_array($got, $forms, true)
        && !preg_match('#(^|/)(login|signin|info|consent|confirm)(\.php)?$#', explode('?', $end)[0]);
}
function short(array $r): string
{
    return 'HTTP ' . $r['code'] . ' at ' . landed($r);
}
function phpError(array $r): string
{
    if ($r['code'] >= 500) {
        return 'HTTP ' . $r['code'];
    }
    if (preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>:?\s*(.{0,160})/s', $r['body'], $m)) {
        return $m[1] . ': ' . trim(strip_tags($m[2]));
    }
    return str_contains($r['body'], 'Something went wrong') ? 'Something went wrong' : '';
}
/** Where a real path shows for this kind of person (lib/RoleUrl.php). */
function alias(string $who, string $page): string
{
    $map = [
        'admin'   => ['qbank/' => 'admin/qbank/'],
        'editor'  => ['qbank/' => 'editor/'],
        'teacher' => ['qbank/' => 'teacher/qbank/'],
        'super'   => ['super/' => 'superadmin/', 'admin/' => 'superadmin/admin/', 'qbank/' => 'superadmin/qbank/'],
        'user'    => ['student/' => 'user/'],
        'planuser' => ['student/' => 'user/'],
        'guest'   => ['student/' => 'guest/'],
    ];
    foreach ($map[$who] ?? [] as $from => $to) {
        if (str_starts_with($page, $from)) {
            return $to . substr($page, strlen($from));
        }
    }
    return $page;
}
/** Does this page of the person's carry a link to the page? */
function links_to(string $body, string $who, string $page): bool
{
    $a = alias($who, $page);
    $a = preg_replace('/\.php$/', '', $a);
    if (str_ends_with($a, '/index')) {
        $a = substr($a, 0, -5);
        return (bool)preg_match('#href="[^"]*/' . preg_quote($a, '#') . '(index(\.php)?)?["?\#]#', $body);
    }
    return (bool)preg_match('#href="[^"]*/' . preg_quote($a, '#') . '(\.php)?["?\#]#', $body);
}

// ---- what the run changes, kept to put back ---------------------------------------------------
$own = (new ReflectionClass('Features'))->getConstant('OWN_SETTING');
$featureSetting = [];
foreach (array_keys(Features::LIST) as $k) {
    $featureSetting[$k] = $own[$k] ?? 'feature_' . $k;
}
$settingKeys = array_merge(array_values($featureSetting), ['student_login', 'student_signup', 'guest_verify', 'show_result_to_student', 'tutor_free_papers_month']);
$saved = [];
foreach ($settingKeys as $k) {
    $saved[$k] = Db::value('SELECT setting_value FROM app_settings WHERE setting_key = ?', [$k]);
}
$roleRows = Db::all("SELECT * FROM staff_permissions WHERE audience LIKE 'role:%'");
$accessRows = Db::all("SELECT * FROM feature_access WHERE audience IN ('guest', 'user', 'student')");
$logFile = APP_LOG;
$logStart = is_file($logFile) ? filesize($logFile) : 0;

$tag = substr(str_shuffle('abcdefghijklmnopqrstuvwxyz'), 0, 6);
$T = 'ZZAcc' . $tag;
$pw = 'Acc#' . $tag . '9x';
$made = ['staff' => [], 'students' => [], 'parents' => [], 'tutors' => [], 'batches' => [], 'branches' => [], 'papers' => []];
$mail = static fn(string $who): string => "zz.acc.$who.$tag@example.com";
$mails = array_map($mail, ['parent', 'waiting', 'tutor', 'tutor0', 'user', 'user2', 'user3', 'plan', 'a', 'b']);
$guestName = 'Acc Guest ' . ucfirst($tag);

$cleanup = static function () use (&$made, $mails, $guestName, $T): void {
    $sids = $made['students'];
    Db::run('SET FOREIGN_KEY_CHECKS = 0');
    try {
        $aids = $sids ? array_map('intval', array_column(Db::all('SELECT id FROM quiz_attempts WHERE student_id IN (' . implode(',', array_map('intval', $sids)) . ')'), 'id')) : [];
        $aids = array_merge($aids, array_map('intval', array_column(Db::all('SELECT id FROM quiz_attempts WHERE student_id IS NULL AND student_name = ?', [$guestName]), 'id')));
        if ($aids) {
            $ain = implode(',', $aids);
            foreach (Db::all("SELECT DISTINCT TABLE_NAME AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'attempt_id'") as $t) {
                Db::run("DELETE FROM `{$t['t']}` WHERE attempt_id IN ($ain)");
            }
            Db::run("DELETE FROM quiz_attempts WHERE id IN ($ain)");
        }
        Db::run('DELETE FROM consents WHERE name = ? AND student_id IS NULL', [$guestName]);
        if ($sids) {
            $in = implode(',', array_map('intval', $sids));
            Db::run("DELETE FROM group_tests WHERE owner_student_id IN ($in)");
            foreach (Db::all("SELECT DISTINCT TABLE_NAME AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'student_id'") as $t) {
                Db::run("DELETE FROM `{$t['t']}` WHERE student_id IN ($in)");
            }
            foreach ($sids as $s) {
                Db::run('DELETE FROM feature_access WHERE audience = ?', ['person:' . (int)$s]);
            }
            Db::run("DELETE FROM students WHERE id IN ($in)");
        }
    } finally {
        Db::run('SET FOREIGN_KEY_CHECKS = 1');
    }
    foreach ($made['parents'] as $p) {
        Db::run('DELETE FROM parent_students WHERE parent_id = ?', [$p]);
        Db::run('DELETE FROM parents WHERE id = ?', [$p]);
    }
    foreach ($made['tutors'] as $t) {
        Db::run('DELETE FROM print_papers WHERE owner_kind = ? AND owner_id = ?', ['tutor', $t]);
        Db::run('DELETE FROM tutors WHERE id = ?', [$t]);
    }
    foreach ($made['papers'] as $p) {
        Db::run('DELETE FROM print_paper_items WHERE paper_id = ?', [$p]);
        Db::run('DELETE FROM print_papers WHERE id = ?', [$p]);
    }
    foreach ($made['batches'] as $b) {
        Db::run('DELETE FROM batch_teachers WHERE batch_id = ?', [$b]);
        Db::run('DELETE FROM student_batches WHERE batch_id = ?', [$b]);
        Db::run('DELETE FROM batches WHERE id = ?', [$b]);
    }
    foreach ($made['staff'] as $id) {
        foreach (['staff_logins' => 'admin_user_id', 'batch_teachers' => 'admin_user_id', 'staff_branches' => 'admin_user_id',
                  'staff_recovery_codes' => 'admin_user_id', 'staff_audit' => 'staff_id', 'staff_data_views' => 'staff_id',
                  'staff_punches' => 'staff_id', 'staff_leaves' => 'staff_id'] as $t => $col) {
            Db::run("DELETE FROM $t WHERE $col = ?", [$id]);
        }
        Db::run('DELETE FROM staff_permissions WHERE audience = ?', ['person:' . $id]);
        Db::run('DELETE FROM print_papers WHERE owner_kind = ? AND owner_id = ?', ['staff', $id]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    foreach ($made['branches'] as $b) {
        Db::run('DELETE FROM branches WHERE id = ?', [$b]);
    }
    foreach ($mails as $m) {
        Db::run('DELETE FROM otp_codes WHERE target = ?', [$m]);
        Db::run('DELETE FROM consents WHERE email = ?', [$m]);
        Db::run('DELETE FROM mail_queue WHERE to_email = ?', [$m]);
        foreach (glob(Mailer::outboxDir() . '/*_' . preg_replace('/[^a-z0-9.@_-]/i', '_', $m) . '.eml') ?: [] as $f) {
            @unlink($f);
        }
    }
    Db::run("DELETE FROM login_attempts WHERE username LIKE 'zz_acc_%' OR username LIKE 'ZZACC%' OR username LIKE 'zz.acc.%'");
};

$jars = [];
$jar = static function (string $who) use (&$jars): string {
    return $jars[$who] ??= (string)tempnam(sys_get_temp_dir(), 'ac');
};
$resetStaffAccess = static function (): void {
    $p = new ReflectionProperty('StaffAccess', 'rows');
    $p->setAccessible(true);
    $p->setValue(null, null);
};

try {
    // ---- the starting values: every feature on, the owner's defaults ----------------------------
    foreach ($featureSetting as $k => $s) {
        Features::set($k, true);
    }
    set_setting('student_login', 'optional');
    set_setting('student_signup', '1');
    set_setting('guest_verify', 'off');
    set_setting('show_result_to_student', '1');
    settings_cache(true);
    Db::run("DELETE FROM staff_permissions WHERE audience LIKE 'role:%'");
    Db::run("DELETE FROM feature_access WHERE audience IN ('guest', 'user', 'student')");
    $resetStaffAccess();
    if ($roleRows || $accessRows) {
        echo 'note: this machine has ' . count($roleRows) . ' Control access role rows and ' . count($accessRows)
            . " Feature access rows of its own; the run uses the starting values and puts them back after.\n";
    }

    // ---- people -----------------------------------------------------------------------------------
    $staff = [];
    foreach (['super' => 'superadmin', 'admin' => 'admin', 'admin2' => 'admin', 'editor' => 'editor', 'teacher' => 'teacher'] as $who => $role) {
        $made['staff'][] = $staff[$who] = Db::insert('admin_users', ['username' => "zz_acc_{$who}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT),
            'display_name' => 'ZZ Acc ' . ucfirst($who), 'role' => $role, 'is_active' => 1, 'email' => $mail($who)]);
    }
    $staffRow = static fn(string $who): array => ['id' => $staff[$who], 'role' => (string)Db::value('SELECT role FROM admin_users WHERE id = ?', [$staff[$who]])];

    // Chapters: an exam with two chapters that have questions, and its first chapter.
    $cats = Db::all("SELECT c.category, GROUP_CONCAT(c.id ORDER BY c.id) AS ids FROM chapters c
                      WHERE c.is_visible = 1 AND (SELECT COUNT(*) FROM questions q WHERE q.chapter_id = c.id AND q.is_active = 1
                            AND q.question_type IN ('single','multiple','numerical')) >= 25
                      GROUP BY c.category HAVING COUNT(*) >= 2 ORDER BY COUNT(*) DESC");
    $cat = '';
    $first = null;
    $chA = $chB = 0;
    foreach ($cats as $row) {
        $ids = array_map('intval', explode(',', $row['ids']));
        $f = Access::firstChapter((string)$row['category']);
        if ($f !== null && in_array($f, $ids, true)) {
            $cat = (string)$row['category'];
            $first = $f;
            $others = array_values(array_diff($ids, [$f]));
            [$chA, $chB] = [$others[0], $others[1] ?? $f];
            break;
        }
    }
    if ($cat === '') {
        throw new RuntimeException('No exam with two chapters of 25 questions each and a first chapter with questions on this machine.');
    }
    echo "note: exam \"$cat\", first chapter $first, chapters $chA and $chB\n";

    // Branches X and Y; batch A (X, the teacher's) and batch B (Y).
    $made['branches'][] = $brX = Branch::save(['name' => "$T X", 'code' => 'ZX' . strtoupper(substr($tag, 0, 4))]);
    $made['branches'][] = $brY = Branch::save(['name' => "$T Y", 'code' => 'ZY' . strtoupper(substr($tag, 0, 4))]);
    $made['batches'][] = $bA = Batch::save(['name' => "$T A", 'category' => $cat, 'is_active' => 1, 'branch_id' => $brX]);
    $made['batches'][] = $bB = Batch::save(['name' => "$T B", 'category' => $cat, 'is_active' => 1, 'branch_id' => $brY]);
    Batch::addTeacher($bA, $staff['teacher'], 0);
    Branch::setStaff($staff['admin2'], [$brX]);

    $phoneA = '98' . random_int(10000000, 99999999);
    $people = [
        'A'        => ['ZZACCA' . strtoupper($tag), "Acc Student A$tag", $mail('a'), $bA, 'student', $phoneA],
        'B'        => ['ZZACCB' . strtoupper($tag), "Acc Student B$tag", $mail('b'), $bB, 'student', ''],
        'user'     => ['ZZACCU' . strtoupper($tag), "Acc User $tag", $mail('user'), 0, 'self', ''],
        'user2'    => ['ZZACCV' . strtoupper($tag), "Acc User2 $tag", $mail('user2'), 0, 'self', ''],
        'user3'    => ['ZZACCW' . strtoupper($tag), "Acc User3 $tag", $mail('user3'), 0, 'self', ''],
        'planuser' => ['ZZACCP' . strtoupper($tag), "Acc Plan $tag", $mail('plan'), 0, 'self', ''],
    ];
    $sid = [];
    foreach ($people as $k => [$roll, $name, $email, $batch, $src, $phone]) {
        $sid[$k] = Student::save(0, ['roll_no' => $roll, 'name' => $name, 'email' => $email, 'phone' => $phone, 'is_active' => 1, 'batch_id' => $batch ?: null], $pw);
        $made['students'][] = $sid[$k];
        if ($src === 'self') {
            Db::update('students', ['signup_source' => 'self'], 'id = ?', [$sid[$k]]);
        }
        consent_ok($sid[$k]);
    }
    Db::update('students', ['branch_id' => $brX], 'id = ?', [$sid['A']]);
    Db::update('students', ['branch_id' => $brY], 'id = ?', [$sid['B']]);
    $plan = Plans::all(true)[0] ?? null;
    if ($plan) {
        Plans::grant($sid['planuser'], (int)$plan['id'], 'staff', 0, null, 'access test', 'test');
    }
    // Closed papers: A, B and the free user each have one.
    $paper = static function (string $k, string $type) use ($sid, $people, $cat, $chA): int {
        [$roll, $name, $email] = $people[$k];
        $s = ['id' => $sid[$k], 'type' => $type, 'roll_no' => $roll, 'name' => $name, 'phone' => '', 'email' => $email];
        $pat = Pattern::resolvePracticePattern($cat);
        $aid = Attempt::start($s, 'practice', (int)$pat['id'], [$chA], $cat, 'mixed', 10);
        Attempt::submit($aid);
        return $aid;
    };
    $attA = $paper('A', 'student');
    $attB = $paper('B', 'student');
    $attU = $paper('user', 'user');
    $qOfU = (int)Db::value('SELECT question_id FROM attempt_questions WHERE attempt_id = ? LIMIT 1', [$attU]);
    $qOfA = (int)Db::value('SELECT question_id FROM attempt_questions WHERE attempt_id = ? LIMIT 1', [$attA]);

    // Parents: one confirmed for A, one waiting for B (named by the student, not yet confirmed).
    $made['parents'][] = $parentP = Db::insert('parents', ['name' => 'Acc Parent', 'email' => $mail('parent'), 'created_by' => $staff['admin']]);
    Db::insert('parent_students', ['parent_id' => $parentP, 'student_id' => $sid['A'], 'relation' => 'mother', 'source' => 'staff', 'confirmed_at' => date('Y-m-d H:i:s')]);
    $made['parents'][] = $parentW = Db::insert('parents', ['name' => 'Parent of B', 'email' => $mail('waiting')]);
    Db::insert('parent_students', ['parent_id' => $parentW, 'student_id' => $sid['B'], 'relation' => 'father', 'source' => 'student']);
    // Teacher users: one with access, one without.
    $made['tutors'][] = $tutor1 = Db::insert('tutors', ['name' => 'Acc Tutor', 'email' => $mail('tutor'), 'status' => 'active',
        'consent_version' => Privacy::VERSION, 'consent_at' => date('Y-m-d H:i:s'), 'access_until' => date('Y-m-d', strtotime('+30 days'))]);
    $made['tutors'][] = $tutor0 = Db::insert('tutors', ['name' => 'Acc Tutor None', 'email' => $mail('tutor0'), 'status' => 'active',
        'consent_version' => Privacy::VERSION, 'consent_at' => date('Y-m-d H:i:s')]);
    $made['papers'][] = $staffPaper = Db::insert('print_papers', ['owner_id' => $staff['admin'], 'owner_kind' => 'staff', 'kind' => 'dpp', 'title' => "$T staff paper"]);

    // ---- signing in -------------------------------------------------------------------------------
    $staffIn = static function (string $who, string $page = 'login.php', ?string $as = null) use ($jar, $tag, $pw): array {
        $j = $jar($as ?? $who);
        $h = http($j, $page)['body'];
        return http($j, $page, ['_csrf' => csrf($h), 'username' => "zz_acc_{$who}_$tag", 'password' => $pw]);
    };
    $studentIn = static function (string $as, string $ident) use ($jar, $pw): array {
        $j = $jar($as);
        $h = http($j, 'student/login.php')['body'];
        return http($j, 'student/login.php', ['_csrf' => csrf($h), 'roll_no' => $ident, 'password' => $pw]);
    };
    $codeIn = static function (string $as, string $door, string $email) use ($jar): array {
        $j = $jar($as);
        $h = http($j, "$door/login.php")['body'];
        http($j, "$door/login.php", ['_csrf' => csrf($h), 'step' => 'email', 'email' => $email]);
        $h = http($j, "$door/login.php")['body'];
        return http($j, "$door/login.php", ['_csrf' => csrf($h), 'step' => 'code', 'code' => lastCode($email)]);
    };
    $guestIn = static function () use ($jar, $guestName): array {
        $j = $jar('guest');
        $h = http($j, 'student/info.php')['body'];
        return http($j, 'student/info.php', ['_csrf' => csrf($h), 'name' => $guestName, 'phone' => '9' . random_int(100000000, 999999999)]);
    };

    part('Signing in');
    foreach (['admin', 'admin2', 'editor', 'teacher'] as $who) {
        $r = $staffIn($who);
        check("$who signs in at login.php", !preg_match('#login#', landed($r)), short($r));
    }
    $r = $staffIn('super', 'super/login.php');
    check('super admin signs in at super/login.php', !preg_match('#login#', landed($r)), short($r));
    foreach (['A' => $people['A'][0], 'B' => $people['B'][0], 'user' => $mail('user'), 'user2' => $mail('user2'), 'planuser' => $mail('plan')] as $who => $ident) {
        $r = $studentIn($who, $ident);
        check("$who signs in", !preg_match('#login|consent#', landed($r)), short($r));
    }
    $r = $guestIn();
    check('a guest fills the guest form', !str_contains(landed($r), 'info'), short($r));
    $r = $codeIn('parent', 'parent', $mail('parent'));
    check('parent signs in with an email code', !preg_match('#login|confirm#', landed($r)), short($r));
    $r = $codeIn('waiting', 'parent', $mail('waiting'));
    check('a parent named by a student signs in and is sent to confirm first', str_contains(landed($r), 'confirm'), short($r));
    $r = $codeIn('tutor', 'tutor', $mail('tutor'));
    check('teacher user signs in with an email code', !preg_match('#login|consent|signup#', landed($r)), short($r));
    $r = $codeIn('tutor0', 'tutor', $mail('tutor0'));
    check('teacher user without access signs in', !preg_match('#login|consent|signup#', landed($r)), short($r));
    $jar('visitor');

    // ---- A. each door -----------------------------------------------------------------------------
    part('A. Each door');
    $areas = ['qbank' => 'qbank/questions.php', 'admin' => 'admin/dashboard.php', 'super' => 'super/index.php',
              'teacher' => 'teacher/index.php', 'student' => 'student/select.php', 'parent' => 'parent/index.php', 'tutor' => 'tutor/index.php'];
    $mayEnter = [
        'super' => ['qbank', 'admin', 'super'], 'admin' => ['qbank', 'admin'], 'editor' => ['qbank'], 'teacher' => ['teacher'],
        'A' => ['student'], 'user' => ['student'], 'planuser' => ['student'], 'guest' => ['student'],
        'parent' => ['parent'], 'tutor' => ['tutor'], 'visitor' => [],
    ];
    $doors = [];
    foreach ($mayEnter as $who => $open) {
        foreach ($areas as $area => $page) {
            $r = http($jars[$who], $page);
            $in = opened($r, $page);
            $doors[$who][$area] = $in;
            $want = in_array($area, $open, true);
            check("$who " . ($want ? 'opens' : 'is kept out of') . " $area/", $in === $want, short($r));
        }
    }
    // Pages that are more than their folder.
    foreach ([['admin', 'admin/reset.php', false], ['admin', 'super/signin.php', false], ['admin', 'super/admins.php', false],
              ['admin', 'admin/payroll.php', false], ['editor', 'admin/students.php', false], ['editor', 'admin/fees.php', false],
              ['teacher', 'admin/students.php', false], ['teacher', 'qbank/notes.php', false], ['editor', 'teacher/batch.php', false],
              ['super', 'admin/reset.php', true], ['super', 'admin/payroll.php', true]] as [$who, $page, $want]) {
        $r = http($jars[$who], $page);
        check("$who " . ($want ? 'opens' : 'cannot open') . " $page", opened($r, $page) === $want, short($r));
    }
    // Each sign-in page takes only its own people.
    $r = $staffIn('editor', 'super/login.php', 'x1');
    check('an editor cannot sign in at super/login.php', preg_match('#login#', landed($r)) === 1 && !opened(http($jars['x1'], 'super/index.php'), 'super/index.php'), short($r));
    $r = $staffIn('admin', 'super/login.php', 'x2');
    check('an admin cannot sign in at super/login.php', !opened(http($jars['x2'], 'super/index.php'), 'super/index.php'), short($r));
    $r = $staffIn('super', 'login.php', 'x3');
    check('the super admin cannot sign in at login.php', !opened(http($jars['x3'], 'super/index.php'), 'super/index.php')
        && !opened(http($jars['x3'], 'admin/dashboard.php'), 'admin/dashboard.php'), short($r));
    $j = $jar('x4');
    $h = http($j, 'login.php')['body'];
    http($j, 'login.php', ['_csrf' => csrf($h), 'username' => $people['A'][0], 'password' => $pw]);
    check('a student\'s roll number and password do not open the staff side', !opened(http($j, 'admin/dashboard.php'), 'admin/dashboard.php')
        && !opened(http($j, 'qbank/questions.php'), 'qbank/questions.php'));
    $r = http($jars['waiting'], 'parent/index.php');
    check('a waiting parent sees nothing of the child before confirming', str_contains(landed($r), 'confirm'), short($r));
    $r = http($jars['waiting'], 'parent/report_card.php?child=' . $sid['B']);
    check('a waiting parent cannot open a report card by its address', !opened($r, 'parent/report_card.php'), short($r));

    // ---- B. students' limits, tried straight at the server ----------------------------------------
    part('B. Students: Feature access');
    $start = static function (string $who, array $post) use ($jars, $first, $cat): array {
        // A guest's select page has no form that posts; the instructions page has.
        $h = http($jars[$who], 'student/select.php')['body'];
        if (csrf($h) === '') {
            $h = http($jars[$who], 'student/instructions.php?' . http_build_query(['mode' => 'practice', 'chapters' => $first, 'level' => 'mixed', 'count' => 10, 'category' => $cat]))['body'];
        }
        return http($jars[$who], 'student/start.php', $post + ['_csrf' => csrf($h), 'existing' => 'end']);
    };
    $newest = static function (?int $studentId, string $name = '') {
        return $studentId ? Db::one('SELECT * FROM quiz_attempts WHERE student_id = ? ORDER BY id DESC LIMIT 1', [$studentId])
            : Db::one('SELECT * FROM quiz_attempts WHERE student_id IS NULL AND student_name = ? ORDER BY id DESC LIMIT 1', [$name]);
    };
    $mock = Db::one("SELECT id, category FROM exam_patterns WHERE mode = 'mock' AND is_active = 1 AND (opens_at IS NULL OR opens_at <= NOW())
                      AND (closes_at IS NULL OR closes_at > NOW()) ORDER BY id LIMIT 1");
    $mockCat = (string)($mock['category'] ?? '') ?: $cat;
    $mockPost = ['mode' => 'mock', 'pattern_id' => (int)($mock['id'] ?? 0), 'category' => $mockCat];

    // Mock papers: guest and free user refused, the institute student and a plan with mock papers let through.
    foreach (['guest' => false, 'user' => false, 'A' => true, 'planuser' => (bool)Access::allows('mock_papers', ['id' => $sid['planuser']], $mockCat)] as $who => $want) {
        if (!$mock) {
            break;
        }
        $before = $newest($sid[$who] ?? null, $guestName)['id'] ?? 0;
        $r = $start($who, $mockPost);
        $after = $newest($sid[$who] ?? null, $guestName)['id'] ?? 0;
        $refused = str_contains($r['body'], 'Mock papers are');
        if ($want) {
            check("$who may start a mock paper", !$refused, short($r) . ' ' . strip_tags(substr($r['body'], 0, 160)));
        } else {
            check("$who is refused a mock paper posted straight to start.php", $refused && $after === $before, short($r));
        }
    }
    // Several chapters, questions a test, tests a day: a fresh free user.
    $r = $start('user2', ['mode' => 'practice', 'chapters' => "$chA,$chB", 'level' => 'mixed', 'count' => 10, 'category' => $cat]);
    check('free user is refused a test from two chapters', str_contains($r['body'], 'several chapters') && !$newest($sid['user2']), short($r));
    $r = $start('user2', ['mode' => 'practice', 'chapters' => (string)$chA, 'level' => 'mixed', 'count' => 45, 'category' => $cat]);
    $a = $newest($sid['user2']);
    $n = $a ? (int)Db::value('SELECT COUNT(*) FROM attempt_questions WHERE attempt_id = ?', [$a['id']]) : 0;
    $maxQ = Access::value('max_questions', ['id' => $sid['user2']], $cat);
    check("free user asking for 45 questions gets at most $maxQ", $a && $n > 0 && $n <= (int)$maxQ, "$n questions, " . short($r));
    if ($a) {
        Attempt::submit((int)$a['id']);
    }
    $r = $start('user2', ['mode' => 'practice', 'chapters' => (string)$chA, 'level' => 'mixed', 'count' => 10, 'category' => $cat]);
    check('free user\'s second test of the day is refused', str_contains($r['body'], 'test') && str_contains($r['body'], 'today') && $newest($sid['user2'])['id'] === $a['id'], short($r));
    $r = $start('A', ['mode' => 'practice', 'chapters' => "$chA,$chB", 'level' => 'mixed', 'count' => 10, 'category' => $cat]);
    $a = $newest($sid['A']);
    check('institute student may start a test from two chapters', str_contains(landed($r), 'quiz') && $a && Attempt::chapterIds($a) === [$chA, $chB], short($r));
    // The guest: the first chapter only, one test in all, no retry.
    $r = $start('guest', ['mode' => 'practice', 'chapters' => (string)$chA, 'level' => 'mixed', 'count' => 10, 'category' => $cat]);
    check('guest is refused a chapter other than the first', str_contains($r['body'], 'Without an account you can practise') && !$newest(null, $guestName), short($r));
    $r = $start('guest', ['mode' => 'practice', 'chapters' => (string)$first, 'level' => 'mixed', 'count' => 30, 'category' => $cat]);
    $g = $newest(null, $guestName);
    $n = $g ? (int)Db::value('SELECT COUNT(*) FROM attempt_questions WHERE attempt_id = ?', [$g['id']]) : 0;
    check('guest may start the first chapter, at most ' . Access::DEFAULTS['guest']['max_questions'] . ' questions', $g && $n > 0 && $n <= Access::DEFAULTS['guest']['max_questions'], "$n questions, " . short($r));
    if ($g) {
        Attempt::submit((int)$g['id']);
        $h = http($jars['guest'], 'student/result.php')['body'];
        $r = http($jars['guest'], 'student/retry.php', ['_csrf' => csrf($h)]);
        check('guest is refused a retry posted straight to retry.php', str_contains($r['body'], 'Retrying wrong answers') && $newest(null, $guestName)['id'] === $g['id'], short($r));
        $r = $start('guest', ['mode' => 'practice', 'chapters' => (string)$first, 'level' => 'mixed', 'count' => 10, 'category' => $cat]);
        check('guest\'s second test is refused', $newest(null, $guestName)['id'] === $g['id'] && !str_contains(landed($r), 'quiz'), short($r));
    }
    // Progress map: users without it are sent back, the institute student opens it.
    foreach (['guest' => false, 'user' => false, 'A' => true] as $who => $want) {
        $r = http($jars[$who], 'student/progress.php');
        check("$who " . ($want ? 'opens' : 'cannot open') . ' the progress map by its address', opened($r, 'student/progress.php') === $want, short($r));
    }
    // Daily set: a guest posting the start makes nothing.
    $h = http($jars['guest'], 'student/select.php')['body'];
    http($jars['guest'], 'student/daily.php', ['_csrf' => csrf($h)]);
    check('guest posting the daily set start makes no set', !Db::value("SELECT 1 FROM quiz_attempts WHERE student_id IS NULL AND student_name = ? AND mode = 'daily'", [$guestName]));
    // Doubts: the free user (none a day) is refused even posting the form; the institute student may ask.
    foreach (['user' => [$qOfU, $attU, false], 'A' => [$qOfA, $attA, true]] as $who => [$q, $att, $want]) {
        $h = http($jars[$who], 'student/doubts.php?question_id=' . $q . '&attempt_id=' . $att)['body'];
        $r = http($jars[$who], 'student/doubts.php', ['_csrf' => csrf($h), 'question_id' => $q, 'attempt_id' => $att, 'body' => 'Why is the answer (b)? ' . $tag]);
        $asked = (bool)Db::value('SELECT 1 FROM doubts WHERE student_id = ? AND body LIKE ?', [$sid[$who], '%' . $tag]);
        check("$who " . ($want ? 'may ask' : 'is refused') . ' a doubt posted straight to doubts.php', $asked === $want, short($r));
    }
    // Group tests: a guest cannot make one.
    $before = (int)Db::value('SELECT COUNT(*) FROM group_tests');
    $h = http($jars['guest'], 'student/groups.php')['body'];
    http($jars['guest'], 'student/groups.php', ['_csrf' => csrf($h) ?: csrf(http($jars['guest'], 'student/select.php')['body']), 'title' => "$T group", 'category' => $cat,
        'chapters' => 'all', 'level' => 'mixed', 'count' => 10, 'starts_at' => date('Y-m-d\TH:i', strtotime('+1 day'))]);
    check('guest posting a group test makes none', (int)Db::value('SELECT COUNT(*) FROM group_tests') === $before);
    // AI teacher: the free user has none a day (checked in lib, as student/ai.php asks it first).
    check('free user has no AI teacher (Ai::forStudent)', !Ai::forStudent($sid['user']));
    check('institute student has the AI teacher when AI is set up', !Ai::enabled() || Ai::forStudent($sid['A']));
    if (!Ai::enabled()) {
        echo "note: no AI key on this machine, so student/ai.php answers \"switched off\" to everyone; the limit was read in lib only.\n";
    }
    // Exam Center taken away from one person: a posted ui_mode is ignored.
    Access::save('person:' . $sid['planuser'], ['exam_center' => '0'], 'access test');
    $r = $start('planuser', ['mode' => 'practice', 'chapters' => (string)$chA, 'level' => 'mixed', 'count' => 10, 'category' => $cat, 'ui_mode' => 'exam_center', 'ec_ready' => '1']);
    $a = $newest($sid['planuser']);
    check('Exam Center switched off for one person: posting ui_mode=exam_center still gives Modern', $a && $a['ui_mode'] !== 'exam_center', ($a['ui_mode'] ?? 'no paper') . ', ' . short($r));
    if ($a) {
        Attempt::submit((int)$a['id']);
    }
    $r = $start('A', ['mode' => 'practice', 'chapters' => (string)$chA, 'level' => 'mixed', 'count' => 10, 'category' => $cat, 'ui_mode' => 'exam_center', 'ec_ready' => '1']);
    $a = $newest($sid['A']);
    check('institute student posting ui_mode=exam_center gets Exam Center', $a && $a['ui_mode'] === 'exam_center', ($a['ui_mode'] ?? 'no paper') . ', ' . short($r));
    // Devices: a free user signs in on a third browser and must choose one to sign out.
    for ($i = 1; $i <= 3; $i++) {
        $r = $studentIn("dev$i", $mail('user3'));
    }
    check('free user\'s third device is asked to sign one out', str_contains(landed($r), 'devices_choose'), short($r));
    // Notes for a free user: the page says locked, a note's file never comes.
    $note = Db::one("SELECT id FROM notes WHERE status = 'published' AND is_active = 1 AND batch_id IS NULL LIMIT 1");
    if ($note) {
        $r = http($jars['user'], 'student/note_file.php?id=' . $note['id']);
        check('free user cannot fetch a note\'s file by its address', $r['code'] !== 200 || str_contains($r['body'], '<html'), short($r));
        $r = http($jars['A'], 'student/note_file.php?id=' . $note['id']);
        echo "info: institute student fetching the same file: " . short($r) . "\n";
    }

    // ---- C. someone else's record by its id --------------------------------------------------------
    part('C. Whose data');
    $r = http($jars['teacher'], 'teacher/student.php?id=' . $sid['A']);
    check('teacher opens their own student', opened($r, 'teacher/student.php') && str_contains($r['body'], $people['A'][1]), short($r));
    check('the teacher\'s page shows no mobile number or email', !str_contains($r['body'], $phoneA) && !str_contains($r['body'], $people['A'][2]));
    $r = http($jars['teacher'], 'teacher/student.php?id=' . $sid['B']);
    check('teacher cannot open a student of another batch', !str_contains($r['body'], $people['B'][1]), short($r));
    $r = http($jars['teacher'], 'teacher/attempt.php?id=' . $attB);
    check('teacher cannot open another batch\'s paper', !opened($r, 'teacher/attempt.php') || !str_contains($r['body'], $people['B'][1]), short($r));
    $r = http($jars['teacher'], 'teacher/attempt.php?id=' . $attA);
    check('teacher opens their student\'s paper', opened($r, 'teacher/attempt.php'), short($r));
    $r = http($jars['teacher'], 'teacher/student_photo.php?id=' . $sid['B']);
    check('teacher cannot fetch another batch\'s student photo', $r['code'] !== 200 || str_contains($r['body'], '<html'), short($r));
    $r = http($jars['parent'], 'parent/index.php');
    check('parent sees their child', str_contains($r['body'], $people['A'][1]), short($r));
    $r = http($jars['parent'], 'parent/index.php?child=' . $sid['B']);
    check('parent asking for another student by id sees nothing of them', !str_contains($r['body'], $people['B'][1]), short($r));
    $r = http($jars['parent'], 'parent/report_card.php?child=' . $sid['B'] . '&id=1');
    check('parent cannot open another student\'s report card', !str_contains($r['body'], $people['B'][1]), short($r));
    $h = http($jars['A'], 'student/home.php')['body'];
    $r = http($jars['A'], 'student/open_attempt.php', ['_csrf' => csrf($h), 'id' => $attB]);
    check('student posting another student\'s paper id to open_attempt.php is refused', !str_contains(landed($r), 'result') && !str_contains($r['body'], $people['B'][1]), short($r));
    $r = http($jars['tutor'], 'tutor/papers.php');
    check('teacher user with access opens their papers', opened($r, 'tutor/papers.php'), short($r));
    $r = http($jars['tutor'], 'tutor/paper.php?id=' . $staffPaper);
    check('teacher user cannot open a staff paper by its id', !str_contains($r['body'], "$T staff paper"), short($r));
    $r = http($jars['tutor'], 'tutor/paper_out.php?id=' . $staffPaper);
    check('teacher user cannot print a staff paper by its id', !str_contains($r['body'], "$T staff paper"), short($r));
    set_setting('tutor_free_papers_month', '0');
    $h = http($jars['tutor0'], 'tutor/papers.php')['body'];
    http($jars['tutor0'], 'tutor/papers.php', ['_csrf' => csrf($h) ?: csrf(http($jars['tutor0'], 'tutor/index.php')['body']), 'kind' => 'dpp', 'title' => "$T no access"]);
    check('teacher user without access posting a new paper makes none', !Db::value('SELECT 1 FROM print_papers WHERE owner_kind = ? AND owner_id = ?', ['tutor', $tutor0]));
    $r = http($jars['admin2'], 'admin/student_edit.php?id=' . $sid['A']);
    check('admin kept to branch X opens a student of X', opened($r, 'admin/student_edit.php') && str_contains($r['body'], $people['A'][1]), short($r));
    $r = http($jars['admin2'], 'admin/student_edit.php?id=' . $sid['B']);
    check('admin kept to branch X cannot open a student of Y', !str_contains($r['body'], $people['B'][1]), short($r));
    $r = http($jars['admin2'], 'admin/attempt_view.php?id=' . $attB);
    check('admin kept to branch X cannot open a paper of Y', !str_contains($r['body'], $people['B'][1]), short($r));
    $r = http($jars['admin2'], 'admin/students.php');
    check('admin kept to branch X: the students list leaves Y out', str_contains($r['body'], $people['A'][1]) && !str_contains($r['body'], $people['B'][1]), short($r));
    $r = http($jars['admin'], 'admin/students.php');
    check('admin of every branch sees both', str_contains($r['body'], $people['A'][1]) && str_contains($r['body'], $people['B'][1]), short($r));
    $r = http($jars['editor'], 'qbank/questions.php');
    check('the question bank shows editors no student', !str_contains($r['body'], $people['A'][1]) && !str_contains($r['body'], $phoneA));

    // ---- D. Control access ---------------------------------------------------------------------------
    part('D. Control access');
    $homes = ['admin' => 'admin/dashboard.php', 'editor' => 'qbank/notifications.php', 'teacher' => 'teacher/index.php'];
    $byKey = [];
    foreach (StaffAccess::PAGES as $page => $key) {
        // publish.php is reached from a chapter, so it needs one (without, it goes to the Chapters page).
        $byKey[$key][] = $page === 'qbank/publish.php' ? $page . '?id=' . $chA : $page;
    }
    $parentOf = (new ReflectionClass('StaffAccess'))->getConstant('PARENT');
    $setRow = static function (string $aud, string $key, ?int $v, ?string $ends = null) use ($resetStaffAccess): void {
        if ($v === null) {
            Db::run('DELETE FROM staff_permissions WHERE audience = ? AND perm_key = ?', [$aud, $key]);
        } else {
            Db::run('INSERT INTO staff_permissions (audience, perm_key, value, ends_at) VALUES (?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE value = VALUES(value), ends_at = VALUES(ends_at)', [$aud, $key, $v, $ends]);
        }
        $resetStaffAccess();
    };
    $matrix = [];   // key => role => [start, locked, link gone]
    // Pages that check a second part besides their own.
    $alsoNeeds = ['qbank/mock_ai.php' => 'ai.checker'];
    foreach (StaffAccess::PERMS as $key => [$label]) {
        foreach (['admin', 'editor', 'teacher'] as $role) {
            if (!StaffAccess::mayHold($role, $key) || empty($byKey[$key])) {
                continue;
            }
            $pages = $byKey[$key];
            $who = $role;
            $resetStaffAccess();
            $startsOpen = StaffAccess::allows($key, $staffRow($who));
            // As it starts.
            $bad = [];
            foreach ($pages as $p) {
                $r = http($jars[$who], $p);
                if ($startsOpen ? ($r['code'] === 403 || phpError($r) !== '' || preg_match('#(^|/)login#', landed($r))) : ($r['code'] !== 403 && opened($r, $p))) {
                    $bad[] = "$p (" . short($r) . (phpError($r) ? ', ' . phpError($r) : '') . ')';
                }
            }
            check("$role, $key as it starts (" . ($startsOpen ? 'open' : 'shut') . ')', !$bad, implode('; ', $bad));
            $cell = ['start' => $startsOpen ? 'open' : 'shut', 'turned' => '', 'menu' => ''];
            if ($startsOpen) {
                // Locked for the role: every page 403, its links gone from the menu.
                $setRow('role:' . $role, $key, 0);
                $bad = [];
                foreach ($pages as $p) {
                    $r = http($jars[$who], $p);
                    if ($r['code'] !== 403) {
                        $bad[] = "$p (" . short($r) . ')';
                    }
                }
                check("$role, $key locked: its pages answer 403", !$bad, implode('; ', $bad));
                $home = http($jars[$who], $homes[$who])['body'];
                $shown = array_values(array_filter($pages, static fn($p) => links_to($home, $who, $p)));
                check("$role, $key locked: no link to it on the start page", !$shown, implode(', ', $shown));
                $cell['turned'] = $bad ? 'NOT locked' : 'locked';
                $cell['menu'] = $shown ? 'link stays' : 'gone';
                $setRow('role:' . $role, $key, null);
            } else {
                // Shut as it starts: opened for the role, the pages open.
                $setRow('role:' . $role, $key, 1);
                // Every part above it too (Publish sits under Chapters, under the bank).
                $above = [];
                for ($k = $key; isset($parentOf[$k]); $k = $parentOf[$k]) {
                    $above[] = $parentOf[$k];
                    $setRow('role:' . $role, $parentOf[$k], 1);
                }
                if ($role === 'admin' || in_array($key, StaffAccess::ADMIN_OFF, true)) {
                    $setRow('role:admin', $key, 1);
                }
                foreach ($pages as $p) {
                    if (isset($alsoNeeds[$p]) && StaffAccess::mayHold($role, $alsoNeeds[$p])) {
                        $above[] = $alsoNeeds[$p];
                        $setRow('role:' . $role, $alsoNeeds[$p], 1);
                    }
                }
                $bad = [];
                foreach ($pages as $p) {
                    $r = http($jars[$who], $p);
                    if ($r['code'] === 403 || phpError($r) !== '' || preg_match('#(^|/)login#', landed($r))) {
                        $bad[] = "$p (" . short($r) . (phpError($r) ? ', ' . phpError($r) : '') . ')';
                    }
                }
                check("$role, $key opened: its pages open", !$bad, implode('; ', $bad));
                $cell['turned'] = $bad ? 'NOT opened' : 'opens';
                foreach (['role:' . $role => $key, 'role:admin' => $key] as $aud => $k) {
                    $setRow($aud, $k, null);
                }
                foreach ($above as $k) {
                    $setRow('role:' . $role, $k, null);
                }
            }
            $matrix[$key][$role] = $cell;
        }
    }
    // A POST to a locked page is refused too.
    $setRow('role:admin', 'people.students', 0);
    $r = http($jars['admin'], 'admin/students.php', ['_csrf' => 'x', 'action' => 'delete', 'id' => $sid['A']], ['Accept: application/json']);
    check('a POST to a locked page answers 403', $r['code'] === 403, short($r));
    $setRow('role:admin', 'people.students', null);
    // The admins' ceiling: locked for admins, an editor loses it too.
    $setRow('role:admin', 'bank.import', 0);
    $r = http($jars['editor'], 'qbank/bulk_upload.php');
    check('a part locked for admins is locked for editors too', $r['code'] === 403, short($r));
    $setRow('role:admin', 'bank.import', null);
    // The parent part: the bank shut, deleting is shut with it.
    $setRow('role:editor', 'bank.view', 0);
    $r = http($jars['editor'], 'qbank/trash.php');
    check('the bank locked for editors locks the recycle bin under it', $r['code'] === 403, short($r));
    $setRow('role:editor', 'bank.view', null);
    // Publish is reached only from the Chapters page, so it goes with it.
    $setRow('role:editor', 'bank.chapters', 0);
    $r = http($jars['editor'], 'qbank/publish.php?id=' . $chA);
    check('Chapters locked for editors locks Publish under it', $r['code'] === 403, short($r));
    $setRow('role:editor', 'bank.chapters', null);
    $setRow('role:editor', 'bank.publish', 0);
    // The page opens on the first course; the test's chapters are in $cat.
    $chaptersPage = 'qbank/chapters.php?category=' . urlencode($cat);
    $r = http($jars['editor'], $chaptersPage);
    check('Publish locked: the Chapters page opens and has no Publish button', opened($r, 'qbank/chapters.php') && !links_to($r['body'], 'editor', 'qbank/publish.php'), short($r));
    $setRow('role:editor', 'bank.publish', null);
    $r = http($jars['editor'], $chaptersPage);
    check('Publish open: the Chapters page has the Publish button', links_to($r['body'], 'editor', 'qbank/publish.php'), short($r));
    // A form with a wrong token is refused as 403, not a server error.
    $r = http($jars['admin'], 'admin/students.php', ['_csrf' => 'wrong', 'action' => 'delete', 'id' => $sid['A']]);
    check('a wrong form token answers 403 "This form expired"', $r['code'] === 403 && str_contains($r['body'], 'This form expired')
        && Db::value('SELECT 1 FROM students WHERE id = ?', [$sid['A']]), short($r));
    // One person's own value, and one that has ended.
    $setRow('person:' . $staff['editor'], 'bank.edit', 0);
    $r = http($jars['editor'], 'qbank/question_edit.php');
    check('one editor\'s own lock holds', $r['code'] === 403, short($r));
    $setRow('person:' . $staff['editor'], 'bank.edit', 0, date('Y-m-d H:i:s', strtotime('-1 day')));
    $r = http($jars['editor'], 'qbank/question_edit.php');
    check('an own lock that has ended no longer holds', $r['code'] !== 403, short($r));
    $setRow('person:' . $staff['editor'], 'bank.edit', null);
    $setRow('person:' . $staff['teacher'], 'bank.view', 1);
    $r = http($jars['teacher'], 'qbank/questions.php');
    check('a teacher given the bank opens it', opened($r, 'qbank/questions.php'), short($r));
    $setRow('person:' . $staff['teacher'], 'bank.view', null);
    // Salaries: shut for admins until the super admin opens them.
    $r = http($jars['admin'], 'admin/payroll.php');
    check('salaries are shut for admins as it starts', $r['code'] === 403, short($r));
    // The whole institute's parts for an admin kept to a branch.
    foreach (StaffAccess::WHOLE_INSTITUTE as $key) {
        foreach ($byKey[$key] ?? [] as $p) {
            $r = http($jars['admin2'], $p);
            check("admin kept to a branch: $p ($key) answers 403", $r['code'] === 403, short($r));
        }
    }
    $setRow('person:' . $staff['admin2'], 'people.users', 1);
    $r = http($jars['admin2'], 'admin/users.php');
    check('admin kept to a branch, given Users by the super admin, opens it', opened($r, 'admin/users.php'), short($r));
    $setRow('person:' . $staff['admin2'], 'people.users', null);
    // Who may change what (lib, as admin/control_access.php calls it).
    $adminActor = $staffRow('admin');
    $res = StaffAccess::saveRole('admin', ['bank.view' => false], $adminActor);
    check('an admin cannot change what admins may open', $res['changed'] === 0 && $res['refused'], implode('; ', $res['refused']));
    $setRow('role:admin', 'bank.import', 0);
    $setRow('role:editor', 'bank.import', 0);
    $res = StaffAccess::saveRole('editor', ['bank.import' => true], $adminActor);
    check('an admin cannot give editors a part they do not have', $res['changed'] === 0 && $res['refused'], implode('; ', $res['refused']));
    $setRow('role:admin', 'bank.import', null);
    $setRow('role:editor', 'bank.import', null);
    $res = StaffAccess::saveRole('editor', ['bank.publish' => false], $staffRow('editor'));
    check('an editor cannot change Control access', $res['changed'] === 0 && $res['refused'], implode('; ', $res['refused']));
    Db::run("DELETE FROM staff_permissions WHERE audience LIKE 'role:%'");
    $resetStaffAccess();

    // ---- E. Control Panel --------------------------------------------------------------------------
    part('E. Control Panel');
    $guarded = [];
    $folders = ['', 'blog/', 'courses/', 'student/', 'parent/', 'tutor/', 'teacher/', 'admin/', 'qbank/', 'super/'];
    foreach ($folders as $d) {
        foreach (glob($root . '/' . $d . '*.php') ?: [] as $f) {
            if (preg_match_all("/Features::guard\('([a-z_]+)'\)/", (string)file_get_contents($f), $m)) {
                foreach (array_unique($m[1]) as $k) {
                    $guarded[$k][] = $d . basename($f);
                }
            }
        }
    }
    $personFor = static function (string $page, string $feature): string {
        $dir = str_contains($page, '/') ? explode('/', $page)[0] . '/' : '';
        return match ($dir) {
            'student/' => in_array($feature, ['plans', 'coupons'], true) ? 'user' : 'A',
            'parent/' => 'parent', 'tutor/' => 'tutor', 'teacher/' => 'teacher', 'admin/' => 'admin',
            'qbank/' => 'editor', 'super/' => 'super', default => 'visitor',
        };
    };
    $homesAll = ['A' => 'student/home.php', 'user' => 'student/home.php', 'parent' => 'parent/index.php', 'tutor' => 'tutor/index.php',
                 'teacher' => 'teacher/index.php', 'admin' => 'admin/dashboard.php', 'editor' => 'qbank/notifications.php', 'visitor' => 'index.php'];
    $skipPage = static fn(string $p): bool => (bool)preg_match('#logout|google|_file\.php|_photo\.php|webhook#', $p);
    // The two whose switch signs their people out go last.
    $order = array_keys($guarded);
    usort($order, static fn($a, $b) => (int)in_array($a, ['parents', 'tutors'], true) <=> (int)in_array($b, ['parents', 'tutors'], true));
    $panel = [];
    foreach ($order as $feature) {
        // questions.php guards the generator only when included as ai_questions.php.
        $list = array_map(static fn($p) => $feature === 'ai_generator' && $p === 'qbank/questions.php' ? 'qbank/ai_questions.php' : $p, $guarded[$feature]);
        $pages = array_values(array_filter(array_unique($list), static fn($p) => !$skipPage($p)));
        if (!$pages) {
            continue;
        }
        // On: who opens what.
        $on = [];
        foreach ($pages as $p) {
            $on[$p] = opened(http($jars[$personFor($p, $feature)], $p), $p);
            if (preg_match('#^(admin|qbank|super)/#', $p)) {
                $on['super:' . $p] = opened(http($jars['super'], $p), $p);
            }
        }
        Features::set($feature, false);
        settings_cache(true);
        $still = [];
        $codes = [];
        $superLost = [];
        foreach ($pages as $p) {
            $who = $personFor($p, $feature);
            if ($who === 'super') {
                continue;
            }
            $r = http($jars[$who], $p);
            $codes[] = $r['code'];
            if (opened($r, $p) && !str_contains($r['body'], 'not available')) {
                $still[] = "$p as $who (" . short($r) . ')';
            }
        }
        foreach ($pages as $p) {
            if (!empty($on['super:' . $p]) && !opened(http($jars['super'], $p), $p)) {
                $superLost[] = $p;
            }
        }
        $linksLeft = [];
        foreach (array_unique(array_map(static fn($p) => $personFor($p, $feature), $pages)) as $who) {
            if (!isset($homesAll[$who])) {
                continue;
            }
            $home = http($jars[$who], $homesAll[$who])['body'];
            foreach ($pages as $p) {
                if ($personFor($p, $feature) === $who && links_to($home, $who === 'A' ? 'A' : $who, $p)) {
                    $linksLeft[] = "$p on $who's " . $homesAll[$who];
                }
            }
        }
        check("$feature off: its pages stop opening (" . count($pages) . ' pages)', !$still, implode('; ', $still));
        check("$feature off: no link to it on its people's start page", !$linksLeft, implode('; ', $linksLeft));
        check("$feature off: the super admin still opens its staff pages", !$superLost, implode(', ', $superLost));
        Features::set($feature, true);
        settings_cache(true);
        $back = [];
        foreach ($pages as $p) {
            if (!empty($on[$p]) && !opened(http($jars[$personFor($p, $feature)], $p), $p)) {
                $back[] = $p;
            }
        }
        if (in_array($feature, ['parents', 'tutors'], true)) {
            // Their people were signed out by the switch: sign in again first.
            $feature === 'parents' ? $codeIn('parent', 'parent', $mail('parent')) : $codeIn('tutor', 'tutor', $mail('tutor'));
            $back = array_values(array_filter($back, static fn($p) => !opened(http($jars[$personFor($p, $feature)], $p), $p)));
        }
        check("$feature on again: what opened opens again", !$back, implode(', ', $back));
        $panel[$feature] = ['pages' => count($pages), 'still' => $still, 'links' => $linksLeft, 'superLost' => $superLost,
            'codes' => array_count_values(array_map('strval', $codes))];
    }

    // ---- what the server logged ----------------------------------------------------------------------
    clearstatcache();
    $new = '';
    if (is_file($logFile) && filesize($logFile) > $logStart) {
        $fh = fopen($logFile, 'rb');
        fseek($fh, $logStart);
        $new = (string)stream_get_contents($fh);
        fclose($fh);
    }
    $logged = [];
    foreach (preg_split('/\R/', $new) as $line) {
        if (preg_match('/PHP (Fatal|Warning|Notice|Deprecated|Parse)|Uncaught/', $line)) {
            $logged[preg_replace('/^\[[^\]]*\] /', '', $line)] = true;
        }
    }
    part('Log');
    echo implode("\n", array_keys($logged)) . "\n";
    check('no PHP warning or error was logged during the run', !$logged, count($logged) . ' lines');

    // For the report.
    file_put_contents(sys_get_temp_dir() . '/pn_role_access.json', json_encode(['doors' => $doors, 'matrix' => $matrix, 'panel' => $panel, 'fails' => $fails], JSON_PRETTY_PRINT));
} finally {
    foreach ($saved as $k => $v) {
        if ($v === null) {
            Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]);
        } else {
            set_setting($k, (string)$v);
        }
    }
    settings_cache(true);
    Db::run("DELETE FROM staff_permissions WHERE audience LIKE 'role:%'");
    foreach ($roleRows as $row) {
        Db::insert('staff_permissions', $row);
    }
    Db::run("DELETE FROM feature_access WHERE audience IN ('guest', 'user', 'student')");
    foreach ($accessRows as $row) {
        unset($row['id']);
        Db::insert('feature_access', $row);
    }
    $cleanup();
    foreach ($jars as $j) {
        @unlink($j);
    }
}
echo "\n$pass passed, $fail failed\n";
if ($fails) {
    echo "\nFailed:\n" . implode("\n", $fails) . "\n";
}
exit($fail ? 1 : 0);
