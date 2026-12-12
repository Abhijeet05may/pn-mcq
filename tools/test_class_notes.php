<?php
// Class notes (migration 099, lib/ClassNotes.php): the teacher who took a
// class leaves a note and photos or PDFs; the batch's students see them on
// their Classes page and in their inbox, at once. Who may write (the class's
// runner only, once it has begun, never on a cancelled class), files by their
// content, five at most, kept and taken off, another batch's student and
// another teacher refused a file, parents never shown them, the admin's list
// and Remove with a reason, the switches (Control Panel and Control access),
// an extra class with notes not removed, and a batch deleted taking the files.
// Uses the clock: run between 01:00 and 22:00. Removes every row and file it
// made and puts settings back.
//
//     php tools/test_class_notes.php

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
/** A request; an array with a CURLFile in it goes as multipart, as a browser sends a file. */
function http(string $jar, string $p, $post = null): array
{
    $c = curl_init(BASE . $p);
    $multi = is_array($post) && array_filter($post, static fn($v) => $v instanceof CURLFile);
    if (is_array($post) && !$multi) {
        $post = http_build_query(captcha_add($jar, $p, $post));
    }
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1,
        CURLOPT_HTTPHEADER => ['Accept: text/html', 'Sec-Fetch-Dest: document']]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, $post);
    }
    $r = (string)curl_exec($c);
    $hs = curl_getinfo($c, CURLINFO_HEADER_SIZE);
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}
function threw(callable $f, string $want = ''): bool
{
    try {
        $f();
        return false;
    } catch (InvalidArgumentException $e) {
        return $want === '' || str_contains($e->getMessage(), $want);
    }
}

$hour = (int)date('G');
if ($hour < 1 || $hour >= 22) {
    exit("Run this between 01:00 and 22:00: it needs a class earlier today.\n");
}
check('migration 099 has run here', ClassNotes::ready());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#cn' . $tag . '9';
$staff = [];
$batches = [];
$students = [];
$jars = [];
$tmp = [];
$saved = [];
foreach (['student_login', 'feature_timetable', 'feature_class_notes'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('student_login', 'optional');
set_setting('feature_timetable', '1');
set_setting('feature_class_notes', '1');
settings_cache(true);
$today = date('Y-m-d');
$yesterday = date('Y-m-d', strtotime('-1 day'));
$tomorrow = date('Y-m-d', strtotime('+1 day'));
$keptFiles = [];

// Small real files: a PNG, a PDF, and a text file named like a photo.
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
$pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
$file = static function (string $name, string $bytes) use (&$tmp): array {
    $path = (string)tempnam(sys_get_temp_dir(), 'cn');
    file_put_contents($path, $bytes);
    $tmp[] = $path;
    return ['name' => $name, 'type' => '', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes)];
};
$curl = static function (string $name, string $bytes, string $mime) use (&$tmp): CURLFile {
    $path = (string)tempnam(sys_get_temp_dir(), 'cn');
    file_put_contents($path, $bytes);
    $tmp[] = $path;
    return new CURLFile($path, $mime, $name);
};

try {
    foreach (['t' => ROLE_TEACHER, 't2' => ROLE_TEACHER, 't3' => ROLE_TEACHER, 'ad' => ROLE_ADMIN] as $k => $role) {
        $staff[$k] = (int)Db::insert('admin_users', ['username' => "zz_cn_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT),
            'display_name' => "ZZ Cn $k $tag", 'role' => $role, 'is_active' => 1]);
    }
    $b1 = $batches[] = Batch::save(['name' => "ZZ CN Batch $tag", 'is_active' => 1]);
    $b2 = $batches[] = Batch::save(['name' => "ZZ CN Other $tag", 'is_active' => 1]);
    foreach (['t' => $b1, 't2' => $b1, 't3' => $b2] as $k => $b) {
        Db::insert('batch_teachers', ['batch_id' => $b, 'admin_user_id' => $staff[$k], 'subject_id' => 0]);
    }
    foreach (['a' => $b1, 'b' => $b2] as $x => $b) {
        $students[$x] = Student::save(0, ['roll_no' => "ZZCN$TAG$x", 'name' => "ZZ Cn $x", 'batch_id' => $b, 'is_active' => 1], 'secret123');
        consent_ok($students[$x]);
    }
    $sess = static function (int $batch, string $date, string $start, string $end, array $more = []) use ($staff): int {
        return (int)Db::insert('class_sessions', $more + ['batch_id' => $batch, 'class_date' => $date, 'starts_at' => $start, 'ends_at' => $end,
            'teacher_id' => $staff['t'], 'status' => 'scheduled']);
    };
    $yest = $sess($b1, $yesterday, '09:00:00', '10:00:00', ['status' => 'done', 'topic' => "Lenses $tag"]);
    $fut = $sess($b1, $tomorrow, '09:00:00', '10:00:00');
    $off = $sess($b1, $yesterday, '11:00:00', '12:00:00', ['status' => 'cancelled', 'note' => 'Unwell']);
    // A weekly class earlier today with no row yet: the notes make its row.
    $start = date('H:i:00', strtotime('-50 minutes'));
    $end = date('H:i:00', strtotime('-10 minutes'));
    if ($start > $end) {
        $start = '00:00:00';
    }
    $slot = (int)Db::insert('class_slots', ['batch_id' => $b1, 'teacher_id' => $staff['t'], 'weekday' => (int)date('N'), 'starts_at' => $start, 'ends_at' => $end,
        'valid_from' => $yesterday, 'is_active' => 1]);
    $me = ['id' => $staff['t'], 'role' => ROLE_TEACHER, 'display_name' => "ZZ Cn t $tag"];
    $kYest = 'session-' . $yest;
    $kSlot = 'slot-' . $slot . '-' . $today;

    // ---- who and when ---------------------------------------------------------------------------
    $cY = Timetable::byKey($kYest);
    check('the class\'s teacher may leave notes on it', ClassNotes::whyNot($staff['t'], $cY) === null);
    check('another teacher of the batch may not (the class names its teacher)', ClassNotes::whyNot($staff['t2'], $cY) !== null);
    check('a class still to come is refused', str_contains((string)ClassNotes::whyNot($staff['t'], Timetable::byKey('session-' . $fut)), 'once it has begun'));
    if ($hour < 21) {
        $soon = $sess($b1, $today, date('H:i:00', strtotime('+40 minutes')), date('H:i:00', strtotime('+90 minutes')));
        check('so is a class later today, before it begins', str_contains((string)ClassNotes::whyNot($staff['t'], Timetable::byKey('session-' . $soon)), 'once it has begun'));
        Db::run('DELETE FROM class_sessions WHERE id = ?', [$soon]);
    }
    check('a cancelled class is refused', str_contains((string)ClassNotes::whyNot($staff['t'], Timetable::byKey('session-' . $off)), 'cancelled'));
    check('saving on another teacher\'s class is refused', threw(fn() => ClassNotes::save(['id' => $staff['t2'], 'role' => ROLE_TEACHER], $kYest, 'x', [], []), 'Only the teacher'));
    check('nothing to save is refused', threw(fn() => ClassNotes::save($me, $kYest, '  ', [], []), 'Write a note'));
    check('a text file named like a photo is refused', threw(fn() => ClassNotes::save($me, $kYest, 'x', [], [$file('board.jpg', 'not a picture')]), 'photos'));
    check('more than five files are refused', threw(fn() => ClassNotes::save($me, $kYest, 'x', [], array_fill(0, 6, $file('b.png', $png))), 'At most'));

    // ---- writing ----------------------------------------------------------------------------------
    $id = ClassNotes::save($me, $kYest, "Did lenses $tag. Sheet Q4 to Q10.", [], [$file('board photo.png', $png), $file('sheet.pdf', $pdf)]);
    $n = ClassNotes::one($id);
    check('notes are kept with their files', $n && $n['body'] === "Did lenses $tag. Sheet Q4 to Q10." && count($n['files']) === 2);
    check('files by their content and our own names', $n['files'][0]['ext'] === 'png' && $n['files'][1]['ext'] === 'pdf'
        && !str_contains($n['files'][0]['path'], 'board') && str_starts_with($n['files'][0]['path'], 'uploads/class_notes/') && is_file(APP_ROOT . '/' . $n['files'][0]['path']));
    $first = $n['files'];
    $again = ClassNotes::save($me, $kYest, "Did lenses $tag. Sheet Q4 to Q12.", [1], [$file('extra.png', $png)]);
    $n2 = ClassNotes::one($again);
    check('one note a class: saving again changes it', $again === $id && $n2['body'] === "Did lenses $tag. Sheet Q4 to Q12.");
    check('a file unticked is taken off and deleted; the kept one stays', count($n2['files']) === 2 && $n2['files'][0]['path'] === $first[1]['path']
        && !is_file(APP_ROOT . '/' . $first[0]['path']) && is_file(APP_ROOT . '/' . $first[1]['path']));
    $slotId = ClassNotes::save($me, $kSlot, "Today's class $tag", [], []);
    $sRow = ClassNotes::one($slotId);
    $kNow = 'session-' . (int)$sRow['session_id'];
    check('a weekly class with no row yet gets one for its notes', $sRow && (int)Db::value('SELECT slot_id FROM class_sessions WHERE id = ?', [(int)$sRow['session_id']]) === $slot);

    // ---- what students see ------------------------------------------------------------------------
    $sign = static function (string $x) use ($TAG, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'cn');
        $jars[] = $jar;
        $l = http($jar, 'student/login.php')['body'];
        http($jar, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => "ZZCN$TAG$x", 'password' => 'secret123']);
        return $jar;
    };
    $staffJar = static function (string $k) use ($tag, $pw, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'cn');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_cn_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $a = $sign('a');
    $pastUrl = 'student/classes.php?tab=past&month=' . date('Y-m', strtotime($yesterday));
    $pa = http($a, $pastUrl)['body'];
    check('the student sees the notes on the class', str_contains($pa, 'Class notes') && str_contains($pa, "Did lenses $tag. Sheet Q4 to Q12.") && str_contains($pa, 'id="cl-' . $kYest . '"'));
    check('with each file as a link', str_contains($pa, 'student/class_note_file.php?n=' . $id . '&amp;i=0') && str_contains($pa, 'sheet.pdf'));
    $wn = http($a, $pastUrl . '&notes=1')['body'];
    check('"With notes" keeps only classes with notes', str_contains($wn, 'With notes (') && str_contains($wn, "Did lenses $tag") && !str_contains($wn, 'Unwell'));
    $fA = http($a, 'student/class_note_file.php?n=' . $id . '&i=0');
    check('the student opens a file', $fA['code'] === 200 && str_starts_with($fA['body'], '%PDF-'), $fA['code'] . ' ' . substr($fA['head'] . $fA['body'], 0, 400));
    $b = $sign('b');
    check('a student of another batch cannot', http($b, 'student/class_note_file.php?n=' . $id . '&i=0')['code'] === 404);
    check('nor sees the notes', !str_contains(http($b, $pastUrl)['body'], "Did lenses $tag"));
    $home = http($a, 'student/home.php')['body'];
    check('today\'s class carries its notes on the dashboard', str_contains($home, "Today&#039;s class $tag") || str_contains($home, "Today's class $tag"));
    $inbox = Inbox::student($students['a']);
    $item = array_values(array_filter($inbox, static fn($i) => $i['key'] === 'class-notes'));
    check('the inbox says notes came', count($item) === 2 && str_contains($item[0]['link'], '#cl-session-'));
    check('a parent\'s list never has them', !array_filter(Inbox::forStudent($students['a'], true), static fn($i) => $i['key'] === 'class-notes'));
    $parentCode = '';
    foreach (glob(APP_ROOT . '/parent/*.php') ?: [] as $pf) {
        $parentCode .= (string)file_get_contents($pf);
    }
    check('no parent page reads class notes', !str_contains($parentCode, 'ClassNotes') && !str_contains($parentCode, 'class_note'));

    // ---- teachers' pages ----------------------------------------------------------------------------
    $tj = $staffJar('t');
    $week = Timetable::monday($yesterday);
    $tp = http($tj, 'teacher/classes.php?week=' . $week);
    check('My classes offers Edit notes on the class and shows it has notes', $tp['code'] === 200 && str_contains($tp['body'], 'Edit notes') && str_contains($tp['body'], 'Notes · 2 files'));
    check('the window lists the files, each to keep or take off', str_contains($tp['body'], 'name="keep[]" value="0"') && str_contains($tp['body'], 'teacher/class_note_file.php?n=' . $id));
    check('no notes button on a class still to come', !str_contains($tp['body'], 'id="pp-n-session-' . $fut . '"'));
    $post = http($tj, 'teacher/classes.php', ['_csrf' => csrf($tp['body']), 'action' => 'notes', 'key' => $kYest, 'week' => $week,
        'body' => "Did lenses $tag. Sheet Q4 to Q12. Test Friday.", 'keep[0]' => '0', 'keep[1]' => '1', 'files[0]' => $curl('graph.png', $png, 'image/png')]);
    $n3 = ClassNotes::one($id);
    check('the page saves a note with a new file', str_contains($post['head'], 'Location:') && count($n3['files']) === 3 && str_contains((string)$n3['body'], 'Test Friday'));
    $bad = http($tj, 'teacher/classes.php', ['_csrf' => csrf($tp['body']), 'action' => 'notes', 'key' => 'session-' . $fut, 'week' => $week, 'body' => 'early']);
    check('a refused save reopens the window with the reason', $bad['code'] === 200 && str_contains($bad['body'], 'Notes go on a class once it has begun'), $bad['code'] . ' ' . substr($bad['head'], 0, 300));
    check('another teacher of the batch opens the file', http($staffJar('t2'), 'teacher/class_note_file.php?n=' . $id . '&i=0')['code'] === 200);
    check('a teacher of another batch cannot', http($staffJar('t3'), 'teacher/class_note_file.php?n=' . $id . '&i=0')['code'] === 404);
    $dash = http($tj, 'teacher/index.php')['body'];
    check('the dashboard offers notes on today\'s class once over', str_contains($dash, 'Notes for students') && str_contains($dash, '&amp;notes=' . $kNow), preg_match('/.{200}Notes for students.{100}/s', $dash, $mm) ? $mm[0] : 'no link; ' . $start . '-' . $end);
    $fromDash = http($tj, 'teacher/classes.php?week=' . Timetable::monday($today) . '&notes=' . $kNow);
    check('and opens that class\'s window, to come back home', (bool)preg_match('#id="pp-n-' . $kNow . '"[^>]*open#', $fromDash['body']) && str_contains($fromDash['body'], 'name="back" value="home"'));

    // ---- an extra class with notes ------------------------------------------------------------------
    $x = $sess($b1, $today, $start, $end, ['created_by_id' => $staff['t']]);
    ClassNotes::save($me, 'session-' . $x, "Extra $tag", [], []);
    check('an extra class with notes is not removed', threw(fn() => Timetable::deleteExtra($staff['t'], $x), 'notes'));
    ClassNotes::delete($me, 'session-' . $x);
    check('the teacher deletes their notes, logged', !ClassNotes::exists($x) && (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'classnote.delete' AND staff_id = ?", [$staff['t']]));

    // ---- the admin --------------------------------------------------------------------------------
    $aj = $staffJar('ad');
    $al = http($aj, 'admin/class_notes.php');
    check('the admin lists class notes', $al['code'] === 200 && str_contains($al['body'], "Did lenses $tag") && str_contains($al['body'], "ZZ CN Batch $tag"));
    check('a tab of Timetable', str_contains($al['body'], 'admin/timetable.php') && str_contains($al['body'], 'page-tabs'));
    check('the admin opens a file', http($aj, 'admin/class_note_file.php?n=' . $id . '&i=0')['code'] === 200);
    $noWhy = http($aj, 'admin/class_notes.php', ['_csrf' => csrf($al['body']), 'id' => (string)$slotId, 'reason' => ' ']);
    check('Remove needs a reason, shown in its window', str_contains($noWhy['body'], 'Say why') && ClassNotes::one($slotId) !== null);
    $keptFiles = array_column(ClassNotes::one($id)['files'], 'path');
    http($aj, 'admin/class_notes.php', ['_csrf' => csrf($al['body']), 'id' => (string)$id, 'reason' => "Wrong batch $tag"]);
    // Windows keeps a deleted file in sight while a handle on it closes
    // (the web server just sent it); give it a moment.
    for ($w = 0; $w < 20 && array_filter($keptFiles, static fn($p) => is_file(APP_ROOT . '/' . $p)); $w++) {
        usleep(100000);
        clearstatcache();
    }
    check('Remove takes the note and its files off', ClassNotes::one($id) === null && !array_filter($keptFiles, static fn($p) => is_file(APP_ROOT . '/' . $p)),
        json_encode([ClassNotes::one($id) !== null, array_values(array_filter($keptFiles, static fn($p) => is_file(APP_ROOT . '/' . $p))), $keptFiles]));
    check('and Staff activity keeps the reason', (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'classnote.remove' AND staff_id = ? AND detail LIKE ?", [$staff['ad'], "%Wrong batch $tag%"]));
    check('the student no longer sees it', !str_contains(http($a, $pastUrl)['body'], "Did lenses $tag"));

    // ---- the switches ------------------------------------------------------------------------------
    Db::run("REPLACE INTO staff_permissions (audience, perm_key, value) VALUES (?, 'teach.class_notes', 0)", ['person:' . $staff['t']]);
    StaffAccess::reset();
    $locked = http($tj, 'teacher/classes.php?week=' . Timetable::monday($today));
    check('Control access off: no notes button', $locked['code'] === 200 && !str_contains($locked['body'], 'id="pp-n-') && !str_contains($locked['body'], 'value="notes"'));
    $refused = http($tj, 'teacher/classes.php', ['_csrf' => csrf($locked['body']), 'action' => 'notes', 'key' => $kSlot, 'body' => 'x']);
    check('and a save is refused', $refused['code'] === 403);
    Db::run("DELETE FROM staff_permissions WHERE audience = ?", ['person:' . $staff['t']]);
    StaffAccess::reset();
    set_setting('feature_class_notes', '0');
    settings_cache(true);
    check('Control Panel off: students see no notes', !str_contains(http($a, 'student/classes.php')['body'], "Today&#039;s class $tag"));
    check('their files answer 404', http($a, 'student/class_note_file.php?n=' . $slotId . '&i=0')['code'] === 404);
    $offT = http($tj, 'teacher/classes.php?week=' . Timetable::monday($today))['body'];
    check('teachers see no button', !str_contains($offT, 'id="pp-n-') && !str_contains($offT, 'value="notes"'));
    check('the admin page is gone', http($aj, 'admin/class_notes.php')['code'] === 404);
    check('the notes stay', ClassNotes::one($slotId) !== null);
    set_setting('feature_class_notes', '1');
    settings_cache(true);

    // ---- a batch deleted takes the files --------------------------------------------------------
    $last = ClassNotes::save($me, $kYest, "Again $tag", [], [$file('last.png', $png)]);
    $lastFile = ClassNotes::one($last)['files'][0]['path'];
    Batch::delete($b1);
    $batches = array_values(array_diff($batches, [$b1]));
    check('deleting a batch deletes its class notes and their files', !ClassNotes::one($last) && !is_file(APP_ROOT . '/' . $lastFile));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($batches as $id) {
        ClassNotes::forgetBatch($id);
    }
    foreach ($students as $id) {
        foreach (['consents', 'student_logins', 'student_sessions', 'student_batches', 'student_attendance'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    foreach ($batches as $id) {
        Db::run('DELETE FROM batches WHERE id = ?', [$id]);
    }
    foreach ($staff as $id) {
        foreach (['staff_audit' => 'staff_id', 'staff_logins' => 'admin_user_id', 'batch_teachers' => 'admin_user_id'] as $tb => $col) {
            try {
                Db::run("DELETE FROM $tb WHERE $col = ?", [$id]);
            } catch (PDOException $e) {
            }
        }
        Db::run("DELETE FROM staff_permissions WHERE audience = ?", ['person:' . $id]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    StaffAccess::reset();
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
