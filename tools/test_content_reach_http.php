<?php
// Who sees what staff and teachers upload: notes, DPPs and recorded
// lectures, through the real pages end to end. A teacher and staff upload;
// an editor or admin approves a teacher's upload; then each kind of person
// opens the file's own page and their list:
//   institute student in the batch, in another batch, in no batch,
//   a user (made their own account) without a plan, a user with a plan,
//   and a guest.
// Turns notes and lectures on for the run and puts every setting back;
// deletes everything it made.
//
//     php tools/test_content_reach_http.php > out.txt   (never pipe into head)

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
function http(string $jar, string $p, $post = null, bool $files = false): array
{
    $c = curl_init(BASE . $p);
    if (is_array($post) && !$files) {
        $post = http_build_query(captcha_add($jar, $p, $post));
    }
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
        CURLOPT_FOLLOWLOCATION => 1, CURLOPT_MAXREDIRS => 6, CURLOPT_HTTPHEADER => ['Accept: text/html', 'Sec-Fetch-Dest: document']]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, $post);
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

$own = (new ReflectionClass('Features'))->getConstant('OWN_SETTING');
$keys = [$own['notes'], $own['videos'], 'student_login', 'guest_verify'];
$saved = [];
foreach ($keys as $k) {
    $saved[$k] = Db::value('SELECT setting_value FROM app_settings WHERE setting_key = ?', [$k]);
}
// Whether teachers publish without review is the admin's choice (Control access);
// the run takes the review path, and puts the admin's choice back after.
$publishRows = Db::all("SELECT * FROM staff_permissions WHERE audience = 'role:teacher' AND perm_key IN ('teach.publish', 'teach.lectures_publish', 'teach.materials')");
$tag = substr(str_shuffle('abcdefghijklmnopqrstuvwxyz'), 0, 6);
$T = 'ZZReach ' . $tag;
$pw = 'Reach#' . $tag . '9x';
$made = ['staff' => [], 'students' => [], 'batches' => [], 'section' => 0];
$pdf = (string)tempnam(sys_get_temp_dir(), 'pdf');
file_put_contents($pdf, "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");
$jars = [];

$cleanup = static function () use (&$made, $T): void {
    foreach (Db::all('SELECT id FROM notes WHERE title LIKE ?', [$T . '%']) as $n) {
        Notes::delete((int)$n['id']);
    }
    Db::run('DELETE FROM lectures WHERE title LIKE ?', [$T . '%']);
    if ($made['section']) {
        $cats = array_column(Db::all('SELECT id FROM note_categories WHERE section_id = ?', [$made['section']]), 'id');
        foreach ($cats as $c) {
            Db::run('DELETE FROM note_chapters WHERE category_id = ?', [$c]);
        }
        Db::run('DELETE FROM note_categories WHERE section_id = ?', [$made['section']]);
        Db::run('DELETE FROM note_sections WHERE id = ?', [$made['section']]);
    }
    if ($made['students']) {
        $in = implode(',', array_map('intval', $made['students']));
        Db::run('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach (Db::all("SELECT DISTINCT TABLE_NAME AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'student_id'") as $t) {
                Db::run("DELETE FROM `{$t['t']}` WHERE student_id IN ($in)");
            }
            Db::run("DELETE FROM students WHERE id IN ($in)");
        } finally {
            Db::run('SET FOREIGN_KEY_CHECKS = 1');
        }
    }
    foreach ($made['batches'] as $b) {
        Db::run('DELETE FROM batch_teachers WHERE batch_id = ?', [$b]);
        Db::run('DELETE FROM student_batches WHERE batch_id = ?', [$b]);
        Db::run('DELETE FROM batches WHERE id = ?', [$b]);
    }
    foreach ($made['staff'] as $id) {
        foreach (['staff_logins' => 'admin_user_id', 'batch_teachers' => 'admin_user_id', 'staff_audit' => 'staff_id'] as $t => $col) {
            Db::run("DELETE FROM $t WHERE $col = ?", [$id]);
        }
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    Db::run("DELETE FROM login_attempts WHERE username LIKE 'zz_reach_%' OR username LIKE 'ZZREACH%'");
    Db::run("DELETE FROM quiz_attempts WHERE student_name = 'Reach Guest' AND student_id IS NULL");
    Db::run("DELETE FROM consents WHERE name = 'Reach Guest' AND student_id IS NULL");
};

try {
    set_setting($own['notes'], '1');
    set_setting($own['videos'], '1');
    set_setting('student_login', 'optional');
    set_setting('guest_verify', 'off');
    settings_cache(true);
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher' AND perm_key IN ('teach.publish', 'teach.lectures_publish', 'teach.materials')");
    if ($publishRows) {
        echo 'note: on this machine teachers ' . implode(', ', array_map(static fn($r) => $r['perm_key'] . ' = ' . $r['value'], $publishRows))
            . " (Control access); the run uses the starting values (review first).\n";
    }
    // A teacher's uploads are off until the admin opens them (090); this run opens them.
    Db::insert('staff_permissions', ['audience' => 'role:teacher', 'perm_key' => 'teach.materials', 'value' => 1]);

    // ---- people ---------------------------------------------------------------------------------
    $staff = [];
    foreach (['admin' => 'admin', 'editor' => 'editor', 'teacher' => 'teacher'] as $who => $role) {
        $made['staff'][] = $staff[$who] = Db::insert('admin_users', ['username' => "zz_reach_{$who}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT),
            'display_name' => 'ZZ Reach ' . ucfirst($who), 'role' => $role, 'is_active' => 1]);
    }
    $course = (string)(Course::names(true)[0] ?? 'IIT-JEE Mains');
    $made['batches'][] = $bA = Batch::save(['name' => $T . ' A', 'category' => $course, 'is_active' => 1]);
    $made['batches'][] = $bB = Batch::save(['name' => $T . ' B', 'category' => $course, 'is_active' => 1]);
    Batch::addTeacher($bA, $staff['teacher'], 0);
    $people = [
        'student in batch A'  => ['ZZREACHA' . strtoupper($tag), $bA, false],
        'student in batch B'  => ['ZZREACHB' . strtoupper($tag), $bB, false],
        'student in no batch' => ['ZZREACHN' . strtoupper($tag), 0, false],
        'user, no plan'       => ['ZZREACHU' . strtoupper($tag), 0, true],
        'user with a plan'    => ['ZZREACHP' . strtoupper($tag), 0, true],
    ];
    $ids = [];
    foreach ($people as $who => [$roll, $batch, $self]) {
        $id = Student::save(0, ['roll_no' => $roll, 'name' => 'Reach ' . $who, 'is_active' => 1] + ($batch ? ['batch_id' => $batch] : []), $pw);
        if ($self) {
            Db::update('students', ['signup_source' => 'self'], 'id = ?', [$id]);
        }
        consent_ok($id);
        $made['students'][] = $ids[$who] = $id;
    }
    $plan = Plans::all(true)[0] ?? null;
    if ($plan) {
        Plans::grant($ids['user with a plan'], (int)$plan['id'], 'staff', 0, null, 'reach test', 'test');
    }

    // The notes tree, with a bank chapter of the batch's course.
    $made['section'] = Db::insert('note_sections', ['name' => $T, 'is_active' => 1]);
    $cat = Db::insert('note_categories', ['section_id' => $made['section'], 'name' => $T . ' cat', 'is_active' => 1]);
    $chap = Db::insert('note_chapters', ['category_id' => $cat, 'name' => $T . ' chapter', 'is_active' => 1]);

    // ---- signing in ---------------------------------------------------------------------------------
    foreach (['admin', 'editor', 'teacher'] as $who) {
        $j = $jars[$who] = (string)tempnam(sys_get_temp_dir(), 'rc');
        $h = http($j, 'login.php')['body'];
        $r = http($j, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_reach_{$who}_$tag", 'password' => $pw]);
        check("$who signs in", !str_contains($r['url'], 'login.php'), $r['url']);
    }
    foreach ($people as $who => [$roll]) {
        $j = $jars[$who] = (string)tempnam(sys_get_temp_dir(), 'rc');
        $h = http($j, 'student/login.php')['body'];
        $r = http($j, 'student/login.php', ['_csrf' => csrf($h), 'roll_no' => $roll, 'password' => $pw]);
        check("$who signs in", !str_contains($r['url'], 'login.php'), $r['url']);
    }
    $j = $jars['guest'] = (string)tempnam(sys_get_temp_dir(), 'rc');
    $h = http($j, 'student/info.php')['body'];
    $r = http($j, 'student/info.php', ['_csrf' => csrf($h), 'name' => 'Reach Guest', 'phone' => '9' . random_int(100000000, 999999999)]);
    check('a guest fills the guest form', !str_contains($r['url'], 'info.php'), $r['url']);
    $viewers = array_merge(array_keys($people), ['guest']);

    // ---- uploads --------------------------------------------------------------------------------------
    $upload = static function (string $jar, string $page, array $fields) use ($pdf): array {
        $h = http($jar, $page)['body'];
        return http($jar, $page, ['_csrf' => csrf($h)] + $fields + ['file' => new CURLFile($pdf, 'application/pdf', 'reach.pdf')], true);
    };
    $noteId = static fn(string $title): int => (int)Db::value('SELECT id FROM notes WHERE title = ?', [$title]);

    $upload($jars['editor'], 'qbank/notes.php', ['action' => 'save', 'id' => 0, 'note_chapter_id' => $chap, 'title' => "$T N1 note for all",
        'kind' => 'note', 'batch_id' => 0, 'opens_at' => '', 'is_active' => 1]);
    $upload($jars['admin'], 'qbank/notes.php', ['action' => 'save', 'id' => 0, 'note_chapter_id' => $chap, 'title' => "$T N2 DPP for batch A",
        'kind' => 'dpp', 'batch_id' => $bA, 'opens_at' => '', 'is_active' => 1]);
    $upload($jars['editor'], 'qbank/notes.php', ['action' => 'save', 'id' => 0, 'note_chapter_id' => $chap, 'title' => "$T N3 note opening tomorrow",
        'kind' => 'note', 'batch_id' => 0, 'opens_at' => date('Y-m-d\TH:i', time() + 86400), 'is_active' => 1]);
    $upload($jars['teacher'], 'teacher/materials.php', ['action' => 'upload', 'place' => 'h:' . $chap, 'title' => "$T N4 teacher DPP",
        'kind' => 'dpp', 'batch_id' => $bA, 'opens_at' => '', 'description' => '']);
    $upload($jars['teacher'], 'teacher/materials.php', ['action' => 'upload', 'place' => 'h:' . $chap, 'title' => "$T N5 teacher DPP sent back",
        'kind' => 'dpp', 'batch_id' => $bA, 'opens_at' => '', 'description' => '']);
    $n = [];
    foreach (['N1 note for all', 'N2 DPP for batch A', 'N3 note opening tomorrow', 'N4 teacher DPP', 'N5 teacher DPP sent back'] as $t) {
        $n[substr($t, 0, 2)] = $noteId("$T $t");
    }
    check('every upload was saved (staff 3, teacher 2)', !in_array(0, $n, true), json_encode($n));
    check('the teacher\'s uploads wait for review', Db::value('SELECT status FROM notes WHERE id = ?', [$n['N4']]) === 'pending');

    // Lectures: the admin's for every institute student and for batch A; the teacher's for batch A.
    $addLecture = static function (string $jar, string $page, string $title, int $batch): void {
        $h = http($jar, $page)['body'];
        http($jar, $page, ['_csrf' => csrf($h), 'action' => 'add', 'title' => $title, 'provider' => 'youtube',
            'video' => 'https://youtu.be/dQw4w9WgXcQ', 'batch_id' => $batch, 'chapter_id' => 0]);
    };
    $addLecture($jars['admin'], 'admin/lectures.php', "$T L1 lecture for every student", 0);
    $addLecture($jars['admin'], 'admin/lectures.php', "$T L2 lecture for batch A", $bA);
    $addLecture($jars['teacher'], 'teacher/lectures.php', "$T L3 teacher lecture", $bA);
    $l = [];
    foreach (['L1 lecture for every student', 'L2 lecture for batch A', 'L3 teacher lecture'] as $t) {
        $l[substr($t, 0, 2)] = (int)Db::value('SELECT id FROM lectures WHERE title = ?', ["$T $t"]);
    }
    check('every lecture was saved', !in_array(0, $l, true), json_encode($l));
    check('the teacher\'s lecture waits for review', Db::value('SELECT status FROM lectures WHERE id = ?', [$l['L3']]) === 'pending');

    // ---- who sees what, before review -------------------------------------------------------------
    $sees = static function (string $who, string $kind, int $id) use (&$jars): bool {
        $r = http($jars[$who], $kind === 'note' ? "student/note.php?id=$id" : "student/lecture.php?id=$id");
        $title = (string)Db::value($kind === 'note' ? 'SELECT title FROM notes WHERE id = ?' : 'SELECT title FROM lectures WHERE id = ?', [$id]);
        return $r['code'] === 200 && str_contains($r['body'], htmlspecialchars($title, ENT_QUOTES));
    };
    $listed = static function (string $who, string $kind, string $title) use (&$jars, $chap): bool {
        // A file is listed on its own kind's page (090): a DPP on student/dpp.php.
        $page = $kind === 'note' ? Notes::PAGES[Notes::pageOf((string)Db::value('SELECT kind FROM notes WHERE title = ?', [$title]))][2] : '';
        $r = http($jars[$who], $kind === 'note' ? "$page?chapter=$chap" : 'student/lectures.php');
        return $r['code'] === 200 && str_contains($r['body'], htmlspecialchars($title, ENT_QUOTES));
    };
    $expect = static function (string $label, string $kind, int $id, array $yes) use ($viewers, $sees, $listed): void {
        $title = (string)Db::value($kind === 'note' ? 'SELECT title FROM notes WHERE id = ?' : 'SELECT title FROM lectures WHERE id = ?', [$id]);
        $wrong = [];
        foreach ($viewers as $v) {
            $want = in_array($v, $yes, true);
            $open = $sees($v, $kind, $id);
            $inList = $v === 'guest' && $kind === 'lecture' ? $open : $listed($v, $kind, $title);
            if ($open !== $want || $inList !== $want) {
                $wrong[] = "$v: opens " . ($open ? 'yes' : 'no') . ', listed ' . ($inList ? 'yes' : 'no') . ', should ' . ($want ? 'see it' : 'not');
            }
        }
        check("$label: seen by " . ($yes ? implode(', ', $yes) : 'nobody'), !$wrong, implode('; ', $wrong));
    };
    $insts = ['student in batch A', 'student in batch B', 'student in no batch'];
    $readers = array_merge($insts, ['user with a plan']);
    $expect('N1 staff note for everyone', 'note', $n['N1'], $readers);
    $expect('N2 staff DPP for batch A', 'note', $n['N2'], ['student in batch A']);
    $expect('N3 staff note opening tomorrow', 'note', $n['N3'], []);
    $expect('N4 teacher DPP before review', 'note', $n['N4'], []);
    $expect('L1 admin lecture for every student', 'lecture', $l['L1'], $insts);
    $expect('L2 admin lecture for batch A', 'lecture', $l['L2'], ['student in batch A']);
    $expect('L3 teacher lecture before review', 'lecture', $l['L3'], []);

    // ---- review ------------------------------------------------------------------------------------
    $h = http($jars['editor'], 'qbank/notes_review.php')['body'];
    check('the editor sees the teacher\'s DPP waiting for review', str_contains($h, "$T N4 teacher DPP"));
    http($jars['editor'], 'qbank/notes_review.php', ['_csrf' => csrf($h), 'action' => 'approve', 'id' => $n['N4'], 'note' => '']);
    http($jars['editor'], 'qbank/notes_review.php', ['_csrf' => csrf($h), 'action' => 'reject', 'id' => $n['N5'], 'note' => 'Wrong chapter']);
    $h = http($jars['admin'], 'admin/lectures.php')['body'];
    check('the admin sees the teacher\'s lecture waiting', str_contains($h, "$T L3 teacher lecture"));
    http($jars['admin'], 'admin/lectures.php', ['_csrf' => csrf($h), 'action' => 'approve', 'id' => $l['L3'], 'note' => '']);
    $expect('N4 teacher DPP after approval', 'note', $n['N4'], ['student in batch A']);
    $expect('N5 teacher DPP sent back', 'note', $n['N5'], []);
    $expect('L3 teacher lecture after approval', 'lecture', $l['L3'], ['student in batch A']);
    $t = http($jars['teacher'], 'teacher/materials.php')['body'];
    check('the teacher sees approved and sent back, with the reason', str_contains($t, "$T N4 teacher DPP") && str_contains($t, 'Wrong chapter'));

    // ---- the menu: Notes and Lectures where they can be opened ------------------------------------
    foreach ($viewers as $v) {
        $home = http($jars[$v], 'student/home.php')['body'];
        $menu = [str_contains($home, 'notes.php') ? 'Notes' : null, str_contains($home, 'lectures.php') ? 'Lectures' : null];
        echo "info: $v's menu: " . (implode(', ', array_filter($menu)) ?: 'neither') . "\n";
    }
} finally {
    foreach ($saved as $k => $v) {
        if ($v === null) {
            Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]);
        } else {
            set_setting($k, (string)$v);
        }
    }
    settings_cache(true);
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher' AND perm_key IN ('teach.publish', 'teach.lectures_publish', 'teach.materials')");
    foreach ($publishRows as $row) {
        Db::insert('staff_permissions', $row);
    }
    $cleanup();
    foreach ($jars as $j) {
        @unlink($j);
    }
    @unlink($pdf);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
