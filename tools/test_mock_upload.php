<?php
// Full mock tests uploaded from a file (migration 089, lib/MockPaper.php):
// a file is read; each question is filed under its own Topic; saving makes a draft
// paper whose questions are private copies (never in the bank or practice);
// publishing puts it on the course's mock list with its subjects; every
// student gets the same questions in the same order; a second file adds a
// subject; once sat, questions and marking are locked; the pages work for an
// editor and refuse one whose part is locked. Cleans up.
//
// Run: php tools/test_mock_upload.php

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
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' — ' . substr($detail, 0, 400)) . "\n";
}
function http(string $jar, string $path, ?array $post = null, bool $multipart = false): array
{
    $c = curl_init(BASE . $path);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 120]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, true);
        curl_setopt($c, CURLOPT_POSTFIELDS, $multipart ? $post : http_build_query($post));
    }
    $raw = (string)curl_exec($c);
    $hs = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);
    return ['code' => (int)curl_getinfo($c, CURLINFO_HTTP_CODE), 'head' => substr($raw, 0, $hs), 'body' => substr($raw, $hs)];
}
function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }
function location(array $r): string { return preg_match('/^Location:\s*(\S+)/mi', $r['head'], $m) ? $m[1] : ''; }
function throws(callable $f, string $needle = ''): bool
{
    try {
        $f();
    } catch (InvalidArgumentException $e) {
        return $needle === '' || str_contains($e->getMessage(), $needle);
    }
    return false;
}
/** A CSV in the Excel import's format. */
function csv_file(array $rows): string
{
    $path = (string)tempnam(sys_get_temp_dir(), 'mk') . '.csv';
    $h = fopen($path, 'w');
    fputcsv($h, ['S.No', 'Type', 'Question', 'Question Image (SVG)', 'Option (a)', 'Option (b)', 'Option (c)', 'Option (d)', 'Correct Option', 'Solution', 'Topic'], ',', '"', '');
    foreach ($rows as $r) {
        fputcsv($h, $r, ',', '"', '');
    }
    fclose($h);
    return $path;
}

if (!MockPaper::ready()) {
    exit("Run migration 089 first.\n");
}

$course = 'IIT-JEE Mains';
$subject = (int)Db::value('SELECT id FROM subjects ORDER BY id LIMIT 1');
$exactChapter = Db::one("SELECT id, name FROM chapters WHERE category = ? AND is_visible = 1 ORDER BY id LIMIT 1", [$course]);
$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 40 20" width="40" height="20"><line x1="0" y1="0" x2="40" y2="20" stroke="black"/></svg>';
$rows = [
    [1, 'single', "ZZ mock $tag: a ball is thrown up. What is its speed at the top?", '', '$0$', '$g$', '$2g$', '$u$', '(a)', 'At the top $v = 0$.', $exactChapter['name']],
    [2, 'single', "ZZ mock $tag: the figure shows a line. Its slope is", $svg, '1/2', '1', '2', '4', '(a)', 'Rise over run.', "Zzz Unknown Topic $tag"],
    [3, 'multiple', "ZZ mock $tag: which are vectors?", '', 'Force', 'Mass', 'Velocity', 'Time', '(a), (c)', 'Force and velocity have direction.', $exactChapter['name']],
    [4, 'numerical', "ZZ mock $tag: $2 + 3 = ?$", '', '', '', '', '', '5', 'Five.', "Zzz Unknown Topic $tag"],
];
$files = [];
$students = $staff = $attempts = $jars = [];
$mockIds = [];
$madeChapters = [];
$saved = [];
foreach (['staff_2step'] as $k) {
    $saved[$k] = get_setting($k);
}

try {
    set_setting('staff_2step', '0');
    settings_cache(true);

    // ---- reading -------------------------------------------------------------------------
    $files[] = $f1 = csv_file($rows);
    $import = MockPaper::readPath($f1, 'test.csv', $course, $subject);
    check('a file is read: every question, in order', count($import['questions']) === 4 && array_column($import['questions'], 'question_type') === ['single', 'single', 'multiple', 'numerical'],
        json_encode(array_column($import['questions'], 'question_type')));
    check('no question has a problem', array_sum(array_map(static fn($q) => count($q['problems']), $import['questions'])) === 0,
        json_encode(array_column($import['questions'], 'problems')));
    check('each question keeps its Topic as written', array_column($import['questions'], 'topic_name') === [$exactChapter['name'], "Zzz Unknown Topic $tag", $exactChapter['name'], "Zzz Unknown Topic $tag"]);
    check('nothing is matched to a chapter by a guess', !isset($import['topics']) && !method_exists(MockPaper::class, 'matchChapter'));
    check('the figure is staged for the preview', !empty($import['questions'][1]['image']) && is_file(APP_ROOT . '/' . $import['questions'][1]['image']));
    check('a wrong course or subject is refused', throws(fn() => MockPaper::readPath($f1, 't.csv', 'No Such Course', $subject), 'course')
        && throws(fn() => MockPaper::readPath($f1, 't.csv', $course, 999999), 'subject'));

    $files[] = $bad = csv_file([[1, 'numerical', "ZZ mock $tag: no answer", '', '', '', '', '', '', '', '']]);
    $badImport = MockPaper::readPath($bad, 'bad.csv', $course, $subject);
    check('a question with no answer has a problem', count($badImport['questions'][0]['problems']) > 0);
    check('and the file cannot be saved', throws(fn() => MockPaper::save(['id' => 0, 'name' => 'test'], $badImport,
        MockPaper::details(['name' => 'x', 'course' => $course, 'duration_min' => 10], true)), 'problem'));
    MockPaper::discard($badImport);

    $realFile = APP_ROOT . '/Physics_JEE_Main_Full_Syllabus_Mock_Test.xlsx';
    if (is_file($realFile)) {
        $real = MockPaper::readPath($realFile, basename($realFile), $course, $subject);
        $rp = array_sum(array_map(static fn($q) => count($q['problems']), $real['questions']));
        check('the owner\'s JEE Main file reads as 25 questions with no problem', count($real['questions']) === 25 && $rp === 0, "problems $rp");
        MockPaper::discard($real);
    }

    // ---- saving a new paper -------------------------------------------------------------------
    $details = MockPaper::details(['name' => "ZZ Mock $TAG", 'course' => $course, 'duration_min' => 60, 'max_attempts' => 0], true);
    $marks = MockPaper::marks(['single' => ['correct' => 4, 'wrong' => -1], 'multiple' => ['correct' => 4, 'wrong' => -2, 'partial' => 1], 'numerical' => ['correct' => 4, 'wrong' => 0]], $course);
    $mid = MockPaper::save(['id' => 0, 'name' => 'test'], $import, $details, $marks);
    $mockIds[] = $mid;
    $m = MockPaper::find($mid);
    $pid = (int)$m['pattern_id'];
    check('a draft mock paper of the course is made', $m && $m['category'] === $course && (int)$m['is_active'] === 0
        && Db::value('SELECT mode FROM exam_patterns WHERE id = ?', [$pid]) === 'mock');
    $secs = MockPaper::sections($mid);
    check('a section per type, in the file\'s order, at the marking given', array_column($secs, 'question_type') === ['single', 'multiple', 'numerical']
        && (float)$secs[1]['marks_wrong'] === -2.0 && $secs[1]['partial_scheme'] === 'jee_adv_partial' && (float)$secs[2]['marks_wrong'] === 0.0
        && array_map('intval', array_column($secs, 'held')) === [2, 1, 1], json_encode($secs));
    $qs = MockPaper::questions($mid);
    $copies = array_map('intval', array_column($qs, 'id'));
    check('the questions are saved in the file\'s order', str_contains((string)$qs[0]['question'], 'speed at the top') && str_contains((string)$qs[1]['question'], 'slope')
        && str_contains((string)$qs[2]['question'], 'vectors') && $qs[3]['question_type'] === 'numerical');
    check('each is a private copy: source mock, never active', count(array_filter($qs, static fn($q) => $q['source'] === 'mock' && (int)$q['is_active'] === 0)) === 4);
    $in = implode(',', $copies);
    check('the bank\'s pages never see them', (int)Db::value("SELECT COUNT(*) FROM questions WHERE id IN ($in) AND " . Question::bankSql()) === 0);
    $newChapter = (int)$qs[1]['chapter_id'];
    $madeChapters[] = $newChapter;
    check('a Topic that is a chapter\'s name goes under that chapter', (int)$qs[0]['chapter_id'] === (int)$exactChapter['id'] && (int)$qs[2]['chapter_id'] === (int)$exactChapter['id']);
    check('a Topic with no chapter of its name gets one, by that name, hidden from practice', $newChapter !== (int)$exactChapter['id']
        && Db::value('SELECT name FROM chapters WHERE id = ?', [$newChapter]) === "Zzz Unknown Topic $tag"
        && (int)Db::value('SELECT is_visible FROM chapters WHERE id = ?', [$newChapter]) === 0);
    check('the same Topic twice makes one chapter, not two', (int)$qs[3]['chapter_id'] === $newChapter
        && (int)Db::value('SELECT COUNT(*) FROM chapters WHERE name = ?', ["Zzz Unknown Topic $tag"]) === 1);
    check('the figure moved out of staging with the question', !empty($qs[1]['image']) && !str_contains((string)$qs[1]['image'], 'temp/') && is_file(APP_ROOT . '/' . $qs[1]['image']));
    check('the staging folder is gone', !is_dir(UPLOAD_DIR . '/temp/' . $import['token']));
    check('its subjects are the file\'s', Pattern::subjectNames(['id' => $pid, 'category' => $course]) === [(string)Db::value('SELECT name FROM subjects WHERE id = ?', [$subject])]);
    check('the pattern pages leave it out', in_array($pid, MockPaper::patternIds(), true));

    // ---- a copy stays a copy -----------------------------------------------------------------
    $q0 = Question::find($copies[0]);
    Question::save(['is_active' => 1] + $q0, [], $copies[0]);
    check('the editor cannot make a copy visible', (int)Db::value('SELECT is_active FROM questions WHERE id = ?', [$copies[0]]) === 0);
    check('a copy is not offered for checking', Question::verifyBlock(['id' => -1], Question::find($copies[0])) !== null);
    $practice = Pattern::resolvePracticePattern($course);
    $dealt = $practice ? array_map('intval', array_column(Attempt::pickPaper((int)$practice['id'], [(int)$exactChapter['id']], $course, null, 500), 'question_id')) : [];
    check('practice never deals a copy', !array_intersect($dealt, $copies));

    // ---- publishing ------------------------------------------------------------------------------
    check('a draft is not on the students\' list', !in_array($pid, array_map('intval', array_column(Pattern::active('mock'), 'id')), true));
    MockPaper::publish(['id' => 0, 'name' => 'test'], $mid);
    check('published, it is', in_array($pid, array_map('intval', array_column(Pattern::active('mock'), 'id')), true));

    // ---- sitting it ---------------------------------------------------------------------------
    $fixed = MockPaper::paper($pid);
    check('the paper is the copies in order', array_column($fixed, 'question_id') === $copies);
    check('the instructions page counts the fixed paper', Attempt::countAvailable($pid, null, $course) === 4);
    foreach (['A', 'B'] as $x) {
        $students[$x] = Student::save(0, ['roll_no' => "ZZMK{$TAG}$x", 'name' => "ZZ Mk $x", 'is_active' => 1], $pw);
        consent_ok($students[$x]);
    }
    $orders = [];
    foreach (['A', 'B'] as $x) {
        $attempts[] = $aid = Attempt::start(['id' => $students[$x], 'name' => "ZZ Mk $x"], 'mock', $pid, null, $course);
        $orders[] = array_map('intval', array_column(Db::all('SELECT question_id FROM attempt_questions WHERE attempt_id = ? ORDER BY q_order', [$aid]), 'question_id'));
    }
    check('every student gets the same questions in the same order', $orders[0] === $copies && $orders[1] === $copies, json_encode($orders));
    check('full marks follow the sections', (float)Db::value('SELECT max_score FROM quiz_attempts WHERE id = ?', [$attempts[0]]) === 16.0);

    // ---- locked once sat -----------------------------------------------------------------------
    $m = MockPaper::find($mid);
    check('once sat, files are locked', MockPaper::lockedReason($m) !== null
        && throws(fn() => MockPaper::removeFile(['id' => 0, 'name' => 'test'], $mid, (int)MockPaper::files($mid)[0]['id']), 'started'));
    check('and it cannot be deleted', throws(fn() => MockPaper::delete(['id' => 0, 'name' => 'test'], $mid), 'cannot be deleted'));
    MockPaper::update(['id' => 0, 'name' => 'test'], $mid, ['name' => "ZZ Mock $TAG renamed", 'duration_min' => 90,
        'section' => [(int)$secs[0]['id'] => ['correct' => 10, 'wrong' => -5]]]);
    $m = MockPaper::find($mid);
    check('its name and time still change, its marking does not', $m['name'] === "ZZ Mock $TAG renamed" && (int)$m['duration_min'] === 90
        && (float)Db::value('SELECT marks_correct FROM exam_sections WHERE id = ?', [(int)$secs[0]['id']]) === 4.0);
    foreach ($attempts as $aid) {
        Db::run('DELETE FROM quiz_attempts WHERE id = ?', [$aid]);
    }
    $attempts = [];

    // ---- a second file ------------------------------------------------------------------------
    $files[] = $f2 = csv_file([[1, 'single', "ZZ mock $tag second file", '', 'p', 'q', 'r', 's', '(d)', '', "zzz unknown  TOPIC $tag"],
        [2, 'single', "ZZ mock $tag no topic", '', 'p', 'q', 'r', 's', '(a)', '', '']]);
    $second = MockPaper::readPath($f2, 'second.csv', $course, $subject);
    MockPaper::save(['id' => 0, 'name' => 'test'], $second, null, null, $mid);
    $sq = array_slice(MockPaper::questions($mid), -2);
    $subjectName = (string)Db::value('SELECT name FROM subjects WHERE id = ?', [$subject]);
    $noTopic = (int)$sq[1]['chapter_id'];
    $madeChapters[] = $noTopic;
    check('a later file finds the Topic\'s chapter again, whatever its case or spaces', (int)$sq[0]['chapter_id'] === $newChapter);
    check('a question with no Topic goes under "<subject> (no topic)", hidden', Db::value('SELECT name FROM chapters WHERE id = ?', [$noTopic]) === $subjectName . ' (no topic)'
        && (int)Db::value('SELECT is_visible FROM chapters WHERE id = ?', [$noTopic]) === 0);
    $secs2 = MockPaper::sections($mid);
    $fixed2 = MockPaper::paper($pid);
    check('a second file adds its own section after the others', count($secs2) === 4 && (int)end($secs2)['held'] === 2
        && count($fixed2) === 6 && str_contains((string)Question::find((int)$fixed2[4]['question_id'])['question'], 'second file'));
    check('two files on the paper', count(MockPaper::files($mid)) === 2);
    $f2id = (int)MockPaper::files($mid)[1]['id'];
    $secondQ = (int)end($fixed2)['question_id'];
    MockPaper::removeFile(['id' => 0, 'name' => 'test'], $mid, $f2id);
    check('removing a file takes its questions and section away', count(MockPaper::paper($pid)) === 4 && count(MockPaper::sections($mid)) === 3
        && !Question::find($secondQ) && !Question::findTrashed($secondQ));

    // ---- the pages -------------------------------------------------------------------------------
    $staff['ed'] = Db::insert('admin_users', ['username' => "zz_mk_ed_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ Mk editor', 'role' => ROLE_EDITOR]);
    $jars[] = $jar = (string)tempnam(sys_get_temp_dir(), 'mk');
    $h = http($jar, 'login.php')['body'];
    http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_mk_ed_$tag", 'password' => $pw]);
    $page = http($jar, 'qbank/mock_papers.php');
    check('an editor opens the page, with the paper listed', $page['code'] === 200 && str_contains($page['body'], "ZZ Mock $TAG renamed") && str_contains($page['body'], 'Read the file'), (string)$page['code']);
    $files[] = $f3 = csv_file($rows);
    $r = http($jar, 'qbank/mock_papers.php', ['_csrf' => csrf($page['body']), 'course' => $course, 'name' => "ZZ Mock web $TAG", 'subject_id' => (string)$subject,
        'duration_min' => '30', 'max_attempts' => '1', 'marks[single][correct]' => '4', 'marks[single][wrong]' => '-1',
        'sheet' => new CURLFile($f3, 'text/csv', 'web.csv')], true);
    check('reading a file goes to the preview', in_array($r['code'], [302, 303], true) && str_contains(location($r), 'mock_preview'), $r['code'] . ' ' . location($r));
    $pv = http($jar, 'qbank/mock_preview.php');
    check('the preview shows the questions with their Topics, and no chapter matching', $pv['code'] === 200 && str_contains($pv['body'], 'which are vectors?') && str_contains($pv['body'], "Zzz Unknown Topic $tag")
        && !str_contains($pv['body'], 'Topics and chapters') && !str_contains($pv['body'], 'name="chapter[')
        && substr_count($pv['body'], 'class="mq') >= 4, (string)$pv['code']);
    $r = http($jar, 'qbank/mock_preview.php', ['_csrf' => csrf($pv['body']), 'action' => 'save']);
    preg_match('/mock_paper\.php\?id=(\d+)/', location($r), $mm);
    $webId = (int)($mm[1] ?? 0);
    $mockIds[] = $webId;
    check('saving makes the paper and opens it', $webId > 0 && count(MockPaper::paper((int)MockPaper::find($webId)['pattern_id'])) === 4, location($r));
    $pp = http($jar, 'qbank/mock_paper.php?id=' . $webId);
    check('the paper\'s page shows its questions, sections and Publish', $pp['code'] === 200 && str_contains($pp['body'], 'Publish to') && str_contains($pp['body'], 'Section A'));
    $r = http($jar, 'qbank/mock_paper.php', ['_csrf' => csrf($pp['body']), 'id' => (string)$webId, 'action' => 'publish']);
    check('an editor publishes it', (int)MockPaper::find($webId)['is_active'] === 1);

    $sjar = $jars[] = (string)tempnam(sys_get_temp_dir(), 'mk');
    $h = http($sjar, 'student/login.php')['body'];
    http($sjar, 'student/login.php', captcha_add($sjar, 'student/login.php', ['_csrf' => csrf($h), 'roll_no' => "ZZMK{$TAG}A", 'password' => $pw]));
    $sel = http($sjar, 'student/select.php?mode=mock&exam=' . rawurlencode($course));
    $card = (string)strstr((string)strstr($sel['body'], "ZZ Mock web $TAG"), '</article>', true);
    check('the student sees it under the course\'s mock tests, with its subject badge', $sel['code'] === 200 && $card !== ''
        && str_contains($card, 's-xsubj') && str_contains($card, '4 questions'), substr(strip_tags($card), 0, 200));

    $ajar = $jars[] = (string)tempnam(sys_get_temp_dir(), 'mk');
    $staff['ad'] = Db::insert('admin_users', ['username' => "zz_mk_ad_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ Mk admin', 'role' => ROLE_ADMIN]);
    $h = http($ajar, 'login.php')['body'];
    http($ajar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_mk_ad_$tag", 'password' => $pw]);
    $pl = http($ajar, 'admin/patterns.php');
    check('the admin\'s pattern list leaves uploaded papers out', $pl['code'] === 200 && !str_contains($pl['body'], "ZZ Mock web $TAG"));
    $pe = http($ajar, 'admin/pattern_edit.php?id=' . (int)MockPaper::find($webId)['pattern_id']);
    check('opening one in the pattern editor goes to its own page', in_array($pe['code'], [302, 303], true) && str_contains(location($pe), 'mock_paper.php?id=' . $webId));

    StaffAccess::savePerson($staff['ed'], ['bank.mocks' => false], null, ['id' => 0, 'role' => ROLE_SUPER, 'name' => 'test']);
    StaffAccess::reset();
    check('an editor whose part is locked is refused', http($jar, 'qbank/mock_papers.php')['code'] === 403);

    // ---- deleting -------------------------------------------------------------------------------
    MockPaper::delete(['id' => 0, 'name' => 'test'], $mid);
    $mockIds = array_values(array_diff($mockIds, [$mid]));
    check('a paper nobody sat is deleted with its copies and their figures', !MockPaper::find($mid) && !Db::value("SELECT 1 FROM questions WHERE id IN ($in)")
        && !Db::value("SELECT 1 FROM questions_trash WHERE id IN ($in)") && !is_file(APP_ROOT . '/' . $qs[1]['image'])
        && !Db::value('SELECT 1 FROM exam_patterns WHERE id = ?', [$pid]));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($attempts as $aid) {
        Db::run('DELETE FROM quiz_attempts WHERE id = ?', [$aid]);
    }
    foreach ($students as $sid) {
        Db::run('DELETE FROM quiz_attempts WHERE student_id = ?', [$sid]);
        foreach (['student_logins', 'student_sessions', 'student_batches'] as $t) {
            try { Db::run("DELETE FROM $t WHERE student_id = ?", [$sid]); } catch (Throwable) {}
        }
        Db::run('DELETE FROM students WHERE id = ?', [$sid]);
    }
    foreach ($mockIds as $id) {
        if ($id && ($m = MockPaper::find($id))) {
            Db::run('DELETE FROM quiz_attempts WHERE pattern_id = ?', [(int)$m['pattern_id']]);
            try { MockPaper::delete(['id' => 0, 'name' => 'test'], $id); } catch (Throwable $e) { echo 'cleanup: ', $e->getMessage(), "\n"; }
        }
    }
    foreach ($madeChapters as $cid) {
        if (!Db::value('SELECT 1 FROM questions WHERE chapter_id = ?', [$cid])) {
            Db::run('DELETE FROM chapters WHERE id = ?', [$cid]);
        }
    }
    foreach ($staff as $id) {
        Db::run('DELETE FROM staff_permissions WHERE audience = ?', ['person:' . $id]);
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    Db::run("DELETE FROM staff_audit WHERE staff_name = 'test'");
    Db::run('DELETE FROM login_attempts WHERE username LIKE ? OR username LIKE ?', ["zz_mk_%_$tag", "ZZMK$TAG%"]);
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    foreach (array_merge($files, $jars) as $f) {
        @unlink($f);
        @unlink(preg_replace('/\.csv$/', '', $f));
    }
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
exit($fail ? 1 : 0);
