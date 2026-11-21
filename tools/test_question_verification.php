<?php
// Checking questions (migration 062): whoever changes a question last is its
// editor and never checks it; another person verifies it or sends it back
// with a note (which the writer sees in the list, the editor and the bell);
// a change to what a student sees takes the verification and the note off,
// a change of level or visibility does not; a restored version does not carry
// its old verification; with "Only checked questions in papers" on, the
// paper pickers draw verified questions only, and it is off by default. Removes
// everything it made, and puts settings back.
//
//     php tools/test_question_verification.php

declare(strict_types=1);

require __DIR__ . '/../config/config.php';

const BASE = 'http://localhost/pn-mcq/';
$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
}
function http(string $jar, string $p, $post = null): array
{
    $c = curl_init(BASE . $p);
    if (is_array($post)) {
        $post = http_build_query($post);
    }
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1,
        CURLOPT_HTTPHEADER => ['Accept: text/html', 'Sec-Fetch-Dest: document']]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, $post);
    }
    $r = (string)curl_exec($c);
    $hs = curl_getinfo($c, CURLINFO_HEADER_SIZE);
    preg_match('/^Location:\s*(\S+)/mi', substr($r, 0, $hs), $m);
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => substr($r, $hs), 'loc' => $m[1] ?? ''];
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}
function threw(callable $f): bool
{
    try {
        $f();
    } catch (InvalidArgumentException $e) {
        return true;
    }
    return false;
}

check('migration 062 has run here', Question::verifyReady());
check('"Only checked questions in papers" is off by default', get_setting('verified_only') !== '1' && Question::verifiedSql('q') === '');

$tag = strtolower(bin2hex(random_bytes(3)));
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$jars = [];
$chapters = [];
$qids = [];
$patterns = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'verified_only'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
settings_cache(true);
$savedPerm = Db::all("SELECT * FROM staff_permissions WHERE audience = 'role:editor'");
$logFile = APP_ROOT . '/logs/app-error.log';
clearstatcache();
$logAt = is_file($logFile) ? filesize($logFile) : 0;

try {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:editor'");
    StaffAccess::reset();
    foreach (['e1' => ROLE_EDITOR, 'e2' => ROLE_EDITOR, 'ad' => ROLE_ADMIN] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_vq_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ vq $k", 'role' => $role]);
    }
    $me = static fn(string $k) => ['id' => $staff[$k], 'role' => $k === 'ad' ? ROLE_ADMIN : ROLE_EDITOR];
    $course = Course::names()[0] ?? 'IIT-JEE Mains';
    $chapters = [Db::insert('chapters', ['name' => "ZZ VQ optics $tag", 'category' => $course, 'is_visible' => 1])];
    $ch = $chapters[0];
    $sign = static function (string $k) use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'vq');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_vq_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $e1 = $sign('e1');
    $e2 = $sign('e2');

    // ---- writing ----------------------------------------------------------------------------------
    $new = http($e1, 'editor/question_edit.php');
    $form = static fn(array $f) => $f + ['question_type' => 'single', 'option1' => 'apple', 'option2' => 'banana', 'option3' => 'cherry', 'option4' => 'damson',
        'correct_options' => ['2'], 'chapter_id' => $ch, 'category' => $course, 'difficulty' => 'medium', 'is_active' => '1', 'force_duplicate_save' => '1'];
    http($e1, 'editor/question_edit.php', $form(['_csrf' => csrf($new['body']), 'question' => "ZZ VQ a ray of light $tag"]));
    $qid = (int)Db::value('SELECT id FROM questions WHERE question = ?', ["ZZ VQ a ray of light $tag"]);
    $qids[] = $qid;
    $q = Question::find($qid);
    check('a new question records its writer and waits to be checked', $qid > 0 && (int)$q['edited_by'] === $staff['e1'] && $q['verified_at'] === null && $q['verify_note'] === null);

    // ---- nobody checks their own -------------------------------------------------------------------
    check('its writer cannot verify it', threw(static fn() => Question::verify($me('e1'), $qid)) && threw(static fn() => Question::sendBack($me('e1'), $qid, 'x')));
    $v1 = http($e1, 'editor/verify.php?chapter_id=' . $ch);
    check('nor is it offered to them', $v1['code'] === 200 && !str_contains($v1['body'], "a ray of light $tag") && str_contains($v1['body'], 'you changed last'));
    $v2 = http($e2, 'editor/verify.php?chapter_id=' . $ch);
    check('another editor is shown it whole, with its key', str_contains($v2['body'], "a ray of light $tag") && str_contains($v2['body'], '>key</span>'));

    // ---- sent back ------------------------------------------------------------------------------------
    http($e2, 'editor/verify.php?chapter_id=' . $ch, ['_csrf' => csrf($v2['body']), 'action' => 'back', 'id' => $qid, 'note' => '']);
    check('sending back needs a note', Question::find($qid)['verify_note'] === null);
    http($e2, 'editor/verify.php?chapter_id=' . $ch, ['_csrf' => csrf($v2['body']), 'action' => 'back', 'id' => $qid, 'note' => 'The key should be (c), not (b).']);
    $q = Question::find($qid);
    check('sent back with the note, by whom', $q['verify_note'] === 'The key should be (c), not (b).' && (int)$q['verified_by'] === $staff['e2'] && $q['verified_at'] === null);
    check('the list shows it under "Sent back"', str_contains(http($e1, 'editor/questions.php?chapter_id=' . $ch . '&verified=back')['body'], "a ray of light $tag"));
    $ed = http($e1, 'editor/question_edit.php?id=' . $qid);
    check('the editor shows the checker\'s note', str_contains($ed['body'], 'Sent back by ZZ vq e2') && str_contains($ed['body'], 'The key should be (c), not (b).'));
    $bell = Notices::forStaff($me('e1'));
    check('the writer\'s bell says so', (bool)array_filter($bell, static fn($i) => $i['key'] === 'verify' && str_contains($i['text'], 'came back')), json_encode(array_slice($bell, 0, 2)));

    // ---- put right, then verified -------------------------------------------------------------------------
    http($e1, 'editor/question_edit.php?id=' . $qid, $form(['_csrf' => csrf($ed['body']), 'question' => "ZZ VQ a ray of light $tag", 'correct_options' => ['3']]));
    $q = Question::find($qid);
    check('a change to the key takes the note off and it waits again', $q['verify_note'] === null && $q['verified_at'] === null && (int)$q['edited_by'] === $staff['e1'] && $q['correct_options'] === '3');
    $v2 = http($e2, 'editor/verify.php?chapter_id=' . $ch);
    http($e2, 'editor/verify.php?chapter_id=' . $ch, ['_csrf' => csrf($v2['body']), 'action' => 'verify', 'id' => $qid]);
    $q = Question::find($qid);
    check('another person verifies it', $q['verified_at'] !== null && (int)$q['verified_by'] === $staff['e2']);
    check('the list marks it Verified', str_contains(http($e1, 'editor/questions.php?chapter_id=' . $ch . '&verified=yes')['body'], 'title="Checked and passed by another person">Verified'));

    // ---- what takes a verification off, and what does not ---------------------------------------------------
    $ed = http($e1, 'editor/question_edit.php?id=' . $qid);
    http($e1, 'editor/question_edit.php?id=' . $qid, $form(['_csrf' => csrf($ed['body']), 'question' => "ZZ VQ a ray of light $tag", 'correct_options' => ['3'], 'difficulty' => 'hard']));
    check('a change of level keeps it verified', Question::find($qid)['verified_at'] !== null && Question::find($qid)['difficulty'] === 'hard');
    Db::run('UPDATE questions SET is_active = 0 WHERE id = ?', [$qid]);
    check('hiding keeps it verified', Question::find($qid)['verified_at'] !== null);
    Db::run('UPDATE questions SET is_active = 1 WHERE id = ?', [$qid]);
    $ed = http($e2, 'editor/question_edit.php?id=' . $qid);
    check('the editor says it is verified', str_contains($ed['body'], 'Verified by ZZ vq e2'));
    http($e2, 'editor/question_edit.php?id=' . $qid, $form(['_csrf' => csrf($ed['body']), 'question' => "ZZ VQ a ray of light, bent $tag", 'correct_options' => ['3'], 'difficulty' => 'hard']));
    $q = Question::find($qid);
    check('a change of wording takes it off, and its new writer cannot verify it', $q['verified_at'] === null && (int)$q['edited_by'] === $staff['e2']
        && threw(static fn() => Question::verify($me('e2'), $qid)));
    Question::verify($me('e1'), $qid);
    $rev = (int)Db::value("SELECT id FROM question_revisions WHERE question_id = ? ORDER BY id LIMIT 1", [$qid]);
    Question::restoreRevision($rev);
    $q = Question::find($qid);
    check('restoring an earlier version takes the verification off and does not bring back an old one', $q['verified_at'] === null && $q['verify_note'] === null);
    $copy = $qids[] = Db::insert('questions', ['chapter_id' => $ch, 'category' => $course, 'question_type' => 'single', 'question' => "ZZ VQ copy $tag",
        'option1' => 'a', 'option2' => 'b', 'correct_options' => '1', 'difficulty' => 'easy', 'is_active' => 0, 'source' => 'teacher']);
    check('a class test\'s copy is not checked', threw(static fn() => Question::verify($me('e1'), $copy)));

    // ---- only checked questions in papers ------------------------------------------------------------------
    $pool = [];
    for ($i = 1; $i <= 6; $i++) {
        $pool[] = $qids[] = Db::insert('questions', ['chapter_id' => $ch, 'category' => $course, 'question_type' => 'single', 'question' => "ZZ VQ pool $i $tag",
            'option1' => 'a', 'option2' => 'b', 'correct_options' => '1', 'difficulty' => 'medium', 'is_active' => 1, 'source' => 'manual']);
    }
    Question::verify($me('e1'), $pool[0]);
    Question::verify($me('e1'), $pool[1]);
    Question::verify($me('e1'), $qid);
    $pid = $patterns[] = Db::insert('exam_patterns', ['name' => "ZZ VQ pattern $tag", 'code' => "zzvq$tag", 'mode' => 'practice', 'category' => $course, 'duration_min' => 30, 'is_active' => 0]);
    Db::insert('exam_sections', ['pattern_id' => $pid, 'section_no' => 1, 'name' => 'S', 'question_type' => 'single', 'question_count' => 20, 'marks_correct' => 4, 'marks_wrong' => -1, 'marks_unattempted' => 0]);
    $picked = static fn() => array_map(static fn($p) => (int)$p['question_id'], Attempt::pickPaper($pid, [$ch], $course, 'mixed', 20));
    $all = $picked();
    check('off: papers draw every question of the chapter', count($all) === 7, json_encode($all));
    $ad = $sign('ad');
    $st = http($ad, 'admin/settings.php');
    check('the admin\'s settings offer the switch, with the count', str_contains($st['body'], 'Only checked questions in papers') && str_contains($st['body'], 'name="verified_only"'));
    preg_match_all('/<input type="hidden" name="([a-z_]+)" value="0">/', $st['body'], $hm);
    $post = ['_csrf' => csrf($st['body'])];
    foreach ($hm[1] as $k) {
        $post[$k] = (string)(get_setting($k) ?? '0') === '1' ? '1' : '0';
    }
    $post['verified_only'] = '1';
    http($ad, 'admin/settings.php', $post);
    settings_cache(true);
    check('the admin turns it on', get_setting('verified_only') === '1');
    $only = $picked();
    sort($only);
    $want = [$pool[0], $pool[1], $qid];
    sort($want);
    check('on: papers draw verified questions only', $only === $want, json_encode($only));
    check('and so do papers to print and class tests\' bank questions', str_contains(PrintPaper::bankSql('q'), 'verified_at IS NOT NULL'));
    set_setting('verified_only', (string)($saved['verified_only'] ?? '0'));
    settings_cache(true);

    clearstatcache();
    $logged = is_file($logFile) ? (string)file_get_contents($logFile, false, null, $logAt) : '';
    check('no PHP warning was logged', !preg_match('/PHP (Warning|Notice|Deprecated|Fatal)/', $logged), substr($logged, 0, 300));
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:editor'");
    foreach ($savedPerm as $row) {
        Db::insert('staff_permissions', $row);
    }
    foreach ($patterns as $id) {
        Db::run('DELETE FROM exam_sections WHERE pattern_id = ?', [$id]);
        Db::run('DELETE FROM exam_patterns WHERE id = ?', [$id]);
    }
    if ($qids) {
        $in = implode(',', array_map('intval', $qids));
        Db::run("DELETE FROM question_revisions WHERE question_id IN ($in)");
        Db::run("DELETE FROM questions WHERE id IN ($in)");
    }
    foreach ($chapters as $id) {
        Db::run('DELETE FROM chapters WHERE id = ?', [$id]);
    }
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_vq_{$k}_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    foreach ($jars as $j) {
        @unlink($j);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
