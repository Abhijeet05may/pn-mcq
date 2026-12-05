<?php
// The AI teacher's own page (migration 088, lib/AiTutor.php): a student asks
// a question, typed or as a photo, and the conversation is kept; a follow-up
// carries what came before; nobody reads or writes another's conversation;
// never while a test runs; the daily limit holds; an answer goes to a teacher
// once; staff read only their branches' students; download, erase and the
// six-month clean-up. Against tools/ai_mock.php; cleans up.
//
// Run: php tools/scratch/run_with_mock.php tools/test_ai_teacher.php

declare(strict_types=1);

require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';
if (AI_API_URL === null || !str_contains(AI_API_URL, 'ai_mock.php')) {
    exit("Point 'ai' => ['api_url' => ...ai_mock.php] in credentials.local.php first.\n");
}
const BASE = 'http://localhost/pn-mcq/';

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' — ' . substr($detail, 0, 300)) . "\n";
}
/** $post as an array with a CURLFile goes as multipart; otherwise as a form. */
function http(string $jar, string $path, ?array $post = null, bool $multipart = false): array
{
    $c = curl_init(BASE . $path);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 60]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, true);
        curl_setopt($c, CURLOPT_POSTFIELDS, $multipart ? $post : http_build_query($post));
    }
    $raw = (string)curl_exec($c);
    $hs = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);
    return ['code' => (int)curl_getinfo($c, CURLINFO_HTTP_CODE), 'head' => substr($raw, 0, $hs), 'body' => substr($raw, $hs)];
}
function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }
function as_staff(array $row): void
{
    $_SESSION['staff'] = ['id' => (int)$row['id'], 'role' => (string)$row['role'], 'name' => (string)$row['display_name'], 'username' => (string)$row['username']];
    StaffAccess::reset();
}
function throws(callable $f, string $needle = ''): bool
{
    try {
        $f();
    } catch (InvalidArgumentException $e) {
        return $needle === '' || str_contains($e->getMessage(), $needle);
    }
    return false;
}
$calls = static fn(int $sid): int => (int)Db::value('SELECT COALESCE(SUM(calls), 0) FROM ai_usage WHERE who = ? AND day = CURDATE()', ['student:' . $sid]);
$count = static fn(int $chat): int => (int)Db::value('SELECT COUNT(*) FROM ai_chat_messages WHERE chat_id = ?', [$chat]);

if (!AiTutor::ready()) {
    exit("Run migration 088 first.\n");
}

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$settingsBackup = Db::all('SELECT setting_key, setting_value FROM app_settings');
$usageBackup = Db::all('SELECT * FROM ai_usage WHERE day = CURDATE()');
$students = $batches = $branches = $staff = $jars = $doubts = $attempts = [];
$png = (static function (): string {
    $im = imagecreatetruecolor(40, 20);
    imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
    ob_start();
    imagepng($im);
    return (string)ob_get_clean();
})();
$pngFile = (string)tempnam(sys_get_temp_dir(), 'atp');
file_put_contents($pngFile, $png);

try {
    foreach (['ai_key_gemini' => Ai::encrypt('test-key-gemini'), 'ai_provider' => 'gemini', 'ai_enabled' => '1', 'ai_daily_limit' => '50',
              'student_login' => 'optional', 'branches_enabled' => '1', 'feature_ai_ask' => '1', 'feature_ai_teacher' => '1',
              'feature_doubts' => '1', 'staff_2step' => '0'] as $k => $v) {
        set_setting($k, $v);
    }
    settings_cache(true);

    $branches[] = $br1 = Branch::save(['name' => "ZZ AT One $tag", 'is_active' => 1]);
    $branches[] = $br2 = Branch::save(['name' => "ZZ AT Two $tag", 'is_active' => 1]);
    $batches[] = $b1 = Batch::save(['name' => "ZZ AT B1 $tag", 'is_active' => 1, 'branch_id' => $br1, 'category' => 'NEET']);
    $students['A'] = $A = Student::save(0, ['roll_no' => "ZZAT{$TAG}A", 'name' => 'ZZ At A', 'batch_id' => $b1, 'branch_id' => $br1, 'is_active' => 1], $pw);
    $students['B'] = $B = Student::save(0, ['roll_no' => "ZZAT{$TAG}B", 'name' => 'ZZ At B', 'branch_id' => $br2, 'is_active' => 1], $pw);
    consent_ok($A);
    consent_ok($B);
    foreach (['lim' => ROLE_ADMIN, 'all' => ROLE_ADMIN] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_at_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ at $k", 'role' => $role]);
    }
    Branch::setStaff($staff['lim'], [$br1]);
    $row = static fn(string $k) => Db::one('SELECT * FROM admin_users WHERE id = ?', [$staff[$k]]);

    // ---- who may use it ---------------------------------------------------------------------
    check('an institute student may use it', AiTutor::canUse($A));
    check('no student, no page', !AiTutor::canUse(null));
    $topics = AiTutor::topics($A);
    $subj = $topics[0]['id'] ?? 0;
    $chap = null;
    foreach ($topics as $t) {
        if ($t['chapters']) { $subj = $t['id']; $chap = $t['chapters'][0]['id']; break; }
    }
    check('a batch student is offered their course\'s subjects', $subj > 0, json_encode($topics));
    check('a topic not offered is not kept', AiTutor::parseTopic($A, 's:999999') === [null, null] && AiTutor::parseTopic($A, 'x') === [null, null]);
    check('a subject offered is kept', AiTutor::parseTopic($A, "s:$subj") === [$subj, null]);

    // ---- asking -----------------------------------------------------------------------------
    $before = $calls($A);
    $r = AiTutor::ask($A, 0, "  Why does a ball thrown up come down? $tag  ", null, $subj, null);
    $chat = AiTutor::chat($A, $r['chat']);
    $msgs = AiTutor::messages($r['chat']);
    check('a new question makes a conversation named after it', $chat !== null && $chat['title'] === "Why does a ball thrown up come down? $tag" && (int)$chat['subject_id'] === $subj);
    check('the question and the answer are both kept', count($msgs) === 2 && $msgs[0]['role'] === 'student' && $msgs[1]['role'] === 'ai' && str_contains((string)$msgs[1]['body'], 'MOCK'), json_encode($msgs));
    check('one AI answer counts once against the day', $calls($A) === $before + 1, "$before -> " . $calls($A));
    $r2 = AiTutor::ask($A, $r['chat'], 'And on the Moon?', null, null, null);
    $last = AiTutor::messages($r['chat'])[3]['body'] ?? '';
    check('a follow-up carries the conversation so far', $r2['chat'] === $r['chat'] && str_contains((string)$last, 'Earlier in this conversation'), (string)$last);
    check('a follow-up keeps the conversation\'s subject', (int)AiTutor::chat($A, $r['chat'])['subject_id'] === $subj);
    if ($chap) {
        $rc = AiTutor::ask($A, 0, 'Explain this chapter', null, $subj, $chap);
        check('a chapter picked is told to the AI', str_contains((string)(AiTutor::messages($rc['chat'])[1]['body'] ?? ''), 'Chapter:'));
    }

    $rp = AiTutor::ask($A, 0, '', AiTutor::photoBytes($png), null, null);
    $pm = AiTutor::messages($rp['chat']);
    check('a photo alone is a question, and reaches the AI', ($pm[0]['had_photo'] ?? 0) == 1 && str_contains((string)($pm[1]['body'] ?? ''), '[images: 1]'), json_encode($pm));
    check('a photo question is named as one', AiTutor::chat($A, $rp['chat'])['title'] === 'Question from a photo');
    check('the photo itself is not kept', !preg_match('/data:|base64|\x89PNG/', (string)$pm[0]['body']));
    check('a file that is not a picture is refused', throws(fn() => AiTutor::photoBytes('%PDF-1.4 nope'), 'JPG, PNG or WEBP'));
    check('nothing typed and no photo is refused', throws(fn() => AiTutor::ask($A, 0, '   ', null, null, null), 'Type your question'));
    check('a question past the limit is refused', throws(fn() => AiTutor::ask($A, 0, str_repeat('a', AiTutor::BODY_MAX + 1), null, null, null), 'under'));

    // ---- another student's conversation -----------------------------------------------------
    check('another student cannot open it', AiTutor::chat($B, $r['chat']) === null);
    $n = $count($r['chat']);
    check('nor write into it', throws(fn() => AiTutor::ask($B, $r['chat'], 'hello', null, null, null), 'not yours') && $count($r['chat']) === $n);
    check('nor delete it', throws(fn() => AiTutor::delete($B, $r['chat']), 'not yours') && AiTutor::chat($A, $r['chat']) !== null);

    // ---- a test running --------------------------------------------------------------------
    $attempts[] = $att = Db::insert('quiz_attempts', ['student_id' => $A, 'student_name' => 'ZZ At A', 'mode' => 'practice', 'status' => 'in_progress',
        'started_at' => date('Y-m-d H:i:s'), 'deadline_at' => date('Y-m-d H:i:s', time() + 1800), 'total_questions' => 5]);
    $before = $calls($A);
    check('a running test shuts the AI teacher', AiTutor::testBlock($A) !== null
        && throws(fn() => AiTutor::ask($A, $r['chat'], 'What is the answer to Q3?', null, null, null), 'test running') && $calls($A) === $before && $count($r['chat']) === $n);
    Db::update('quiz_attempts', ['deadline_at' => date('Y-m-d H:i:s', time() - 3600)], 'id = ?', [$att]);
    check('a paper whose time ran out long ago does not', AiTutor::testBlock($A) === null);
    Db::update('quiz_attempts', ['mode' => 'daily', 'deadline_at' => null], 'id = ?', [$att]);
    check('the daily set is not a test here', AiTutor::testBlock($A) === null);

    // ---- the daily limit -------------------------------------------------------------------
    Db::run('UPDATE ai_usage SET calls = 20 WHERE who = ? AND day = CURDATE()', ['student:' . $A]);
    check('a student who used today\'s answers is told so', Ai::remaining($A) === 0 && throws(fn() => AiTutor::ask($A, $r['chat'], 'One more', null, null, null), 'today') && $count($r['chat']) === $n);
    Db::run('UPDATE ai_usage SET calls = 3 WHERE who = ? AND day = CURDATE()', ['student:' . $A]);
    Access::save('person:' . $B, ['ai_per_day' => '0'], 'test');
    Access::forget();
    check('a student whose access gives no AI cannot use it', !AiTutor::canUse($B) && throws(fn() => AiTutor::ask($B, 0, 'hi there', null, null, null)));
    Db::run('DELETE FROM feature_access WHERE audience = ?', ['person:' . $B]);
    Access::forget();

    // ---- a conversation long enough --------------------------------------------------------
    $rl = AiTutor::ask($A, 0, "Long one $tag", null, null, null);
    for ($i = $count($rl['chat']); $i < AiTutor::CHAT_MAX; $i++) {
        Db::insert('ai_chat_messages', ['chat_id' => $rl['chat'], 'role' => $i % 2 ? 'ai' : 'student', 'body' => 'filler']);
    }
    check('a full conversation asks for a new one', throws(fn() => AiTutor::ask($A, $rl['chat'], 'more', null, null, null), 'Start a new'));

    // ---- to a teacher ----------------------------------------------------------------------
    $ansId = $r['answer'];
    check('a student of a batch may send an answer to a teacher', AiTutor::teacherBlock($A) === null, (string)AiTutor::teacherBlock($A));
    $doubts[] = $did = AiTutor::askTeacher($A, $ansId, $subj, 0);
    $d = Db::one('SELECT * FROM doubts WHERE id = ?', [$did]);
    check('it becomes a doubt with the question and the AI\'s answer from the conversation', $d && (int)$d['student_id'] === $A && str_contains((string)$d['body'], "Why does a ball thrown up come down? $tag")
        && (string)$d['ai_reply'] === (string)$msgs[1]['body'] && (int)$d['subject_id'] === $subj);
    check('the answer is marked as sent', (int)Db::value('SELECT doubt_id FROM ai_chat_messages WHERE id = ?', [$ansId]) === $did);
    check('and goes only once', throws(fn() => AiTutor::askTeacher($A, $ansId, $subj, 0), 'already'));
    check('a student\'s own question cannot be sent as an answer', throws(fn() => AiTutor::askTeacher($A, $r['question'], $subj, 0), 'not yours'));
    check('another student cannot send it', throws(fn() => AiTutor::askTeacher($B, $r2['answer'], $subj, 0), 'not yours'));
    $rb = AiTutor::ask($B, 0, "B asks $tag", null, null, null);
    check('a student in no batch is not offered a teacher', AiTutor::teacherBlock($B) !== null && throws(fn() => AiTutor::askTeacher($B, $rb['answer'], $subj, 0)));

    // ---- staff -----------------------------------------------------------------------------
    as_staff($row('lim'));
    $seen = array_column(AiTutor::forStaff(['days' => 30]), 'id');
    check('an admin kept to a branch sees its students\' conversations', in_array($r['chat'], $seen, true) || in_array((string)$r['chat'], array_map('strval', $seen), true));
    check('and not another branch\'s', !in_array((string)$rb['chat'], array_map('strval', $seen), true) && AiTutor::oneForStaff($rb['chat']) === null);
    check('a search finds by the question', count(AiTutor::forStaff(['q' => "ball thrown up come down? $tag"])) === 1);
    check('the counts follow the branch', AiTutor::stats()['students'] >= 1);
    as_staff($row('all'));
    check('an admin of every branch sees both', AiTutor::oneForStaff($rb['chat']) !== null && AiTutor::oneForStaff($r['chat']) !== null);
    unset($_SESSION['staff']);

    // ---- the pages -------------------------------------------------------------------------
    $jars[] = $jar = (string)tempnam(sys_get_temp_dir(), 'at');
    $h = http($jar, 'student/login.php')['body'];
    http($jar, 'student/login.php', captcha_add($jar, 'student/login.php', ['_csrf' => csrf($h), 'roll_no' => "ZZAT{$TAG}A", 'password' => $pw]));
    $p = http($jar, 'student/ai_teacher.php?t=' . $r['chat']);
    check('the page opens with the conversation', $p['code'] === 200 && str_contains($p['body'], 'data-at-form') && str_contains($p['body'], "ball thrown up come down? $tag"), (string)$p['code']);
    check('the menu offers it', str_contains($p['body'], 'AI teacher'));
    $before = $calls($A);
    $j = http($jar, 'student/ai_teacher.php', ['_csrf' => csrf($p['body']), 'action' => 'ask', 'ajax' => '1', 't' => (string)$r['chat'], 'body' => 'Photo too',
        'photo' => new CURLFile($pngFile, 'image/png', 'q.png')], true);
    $json = json_decode($j['body'], true);
    check('asking in place answers with JSON and the new messages', is_array($json) && ($json['ok'] ?? false) && str_contains((string)($json['html'] ?? ''), '[images: 1]') && $calls($A) === $before + 1, $j['body']);
    $j = http($jar, 'student/ai_teacher.php', ['_csrf' => csrf($p['body']), 'action' => 'ask', 'ajax' => '1', 't' => (string)$rb['chat'], 'body' => 'into B'], true);
    $json = json_decode($j['body'], true);
    check('asking into another\'s conversation is refused', is_array($json) && empty($json['ok']) && $count($rb['chat']) === 2, $j['body']);
    $j = http($jar, 'student/ai_teacher.php', ['_csrf' => 'wrong', 'action' => 'ask', 'ajax' => '1', 't' => '0', 'body' => 'no token'], true);
    check('a post without the token is refused', !str_contains($j['body'], '"ok":true') && (int)Db::value('SELECT COUNT(*) FROM ai_chats c JOIN ai_chat_messages m ON m.chat_id = c.id WHERE c.student_id = ? AND m.body = ?', [$A, 'no token']) === 0);
    $j = http($jar, 'student/ai_teacher.php', ['_csrf' => csrf($p['body']), 'action' => 'delete', 't' => (string)$rl['chat']]);
    check('the student deletes their own conversation', in_array($j['code'], [302, 303], true) && AiTutor::chat($A, $rl['chat']) === null, (string)$j['code']);

    set_setting('feature_ai_ask', '0');
    settings_cache(true);
    check('with the page switched off it is not there', http($jar, 'student/ai_teacher.php')['code'] === 404 && !AiTutor::canUse($A));
    check('and not in the menu', !str_contains(http($jar, 'student/home.php')['body'], 'ai_teacher.php'));
    set_setting('feature_ai_ask', '1');
    settings_cache(true);

    $sjar = $jars[] = (string)tempnam(sys_get_temp_dir(), 'at');
    $h = http($sjar, 'login.php')['body'];
    http($sjar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_at_lim_$tag", 'password' => $pw]);
    $l = http($sjar, 'admin/ai_chats.php?days=1');
    check('the admin\'s list shows their branch\'s conversations', $l['code'] === 200 && str_contains($l['body'], "ball thrown up come down? $tag") && !str_contains($l['body'], "B asks $tag"), (string)$l['code']);
    $o = http($sjar, 'admin/ai_chats.php?id=' . $rb['chat']);
    check('another branch\'s conversation does not open', in_array($o['code'], [302, 303], true));
    $views = (int)Db::value('SELECT COUNT(*) FROM staff_data_views WHERE student_id = ?', [$A]);
    $o = http($sjar, 'admin/ai_chats.php?id=' . $r['chat']);
    check('their own opens, whole', $o['code'] === 200 && str_contains($o['body'], 'And on the Moon?') && str_contains($o['body'], 'Sent to a teacher as a doubt') && str_contains($o['body'], 'Sent a photo'));
    check('opening it is noted for the super admin', (int)Db::value('SELECT COUNT(*) FROM staff_data_views WHERE student_id = ?', [$A]) === $views + 1);
    set_setting('feature_ai_ask', '0');
    settings_cache(true);
    check('with the page switched off the staff list is gone too', http($sjar, 'admin/ai_chats.php')['code'] === 404);
    set_setting('feature_ai_ask', '1');
    settings_cache(true);

    // ---- personal data ---------------------------------------------------------------------
    $ex = AiTutor::exportFor($A);
    $one = array_values(array_filter($ex, fn($c) => $c['title'] === "Why does a ball thrown up come down? $tag"))[0] ?? null;
    check('the download has the conversations, as the student sees them', $one !== null && $one['messages'][0]['from'] === 'You' && $one['messages'][1]['from'] === 'AI teacher' && $one['messages'][1]['sent_to_teacher'] === true);
    check('the full data download carries them', isset(MyData::export($A)['ai_teacher']));
    $others = (int)Db::value('SELECT COUNT(*) FROM ai_chats WHERE updated_at < NOW() - INTERVAL ' . Privacy::AI_CHAT_MONTHS . ' MONTH AND student_id NOT IN (?, ?)', [$A, $B]);
    Db::run('UPDATE ai_chats SET updated_at = NOW() - INTERVAL ' . (Privacy::AI_CHAT_MONTHS + 1) . ' MONTH WHERE id = ?', [$rp['chat']]);
    $gone = AiTutor::purgeOld(date('Y-m-d H:i:s', strtotime('-' . Privacy::AI_CHAT_MONTHS . ' months')));
    check('a conversation silent for six months is deleted, with its messages', AiTutor::chat($A, $rp['chat']) === null && $count($rp['chat']) === 0 && $gone === 1 + $others);
    check('a recent one stays', AiTutor::chat($A, $r['chat']) !== null);
    AiTutor::eraseStudent($B);
    check('erasing an account deletes its conversations', AiTutor::chats($B) === [] && $count($rb['chat']) === 0);
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($doubts as $id) {
        Db::run('DELETE FROM doubts WHERE id = ?', [$id]);
    }
    foreach ($attempts as $id) {
        Db::run('DELETE FROM quiz_attempts WHERE id = ?', [$id]);
    }
    foreach ($students as $id) {
        Db::run('DELETE FROM doubts WHERE student_id = ?', [$id]);
        Db::run('DELETE FROM staff_data_views WHERE student_id = ?', [$id]);
        Db::run('DELETE FROM feature_access WHERE audience = ?', ['person:' . $id]);
        foreach (['student_batches', 'student_logins', 'student_sessions', 'consents'] as $t) {
            try { Db::run("DELETE FROM $t WHERE student_id = ?", [$id]); } catch (Throwable) {}
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    foreach ($batches as $id) {
        Db::run('DELETE FROM batches WHERE id = ?', [$id]);
    }
    foreach ($staff as $id) {
        Db::run('DELETE FROM staff_permissions WHERE audience = ?', ['person:' . $id]);
        Db::run('DELETE FROM staff_branches WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    foreach ($branches as $id) {
        Db::run('DELETE FROM branches WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM login_attempts WHERE username LIKE ? OR username LIKE ?', ["zz_at_%_$tag", "ZZAT$TAG%"]);
    Db::run('DELETE FROM app_settings');
    foreach ($settingsBackup as $s) {
        Db::insert('app_settings', $s);
    }
    Db::run('DELETE FROM ai_usage WHERE day = CURDATE()');
    foreach ($usageBackup as $u) {
        Db::insert('ai_usage', $u);
    }
    foreach ($jars as $j) {
        @unlink($j);
    }
    @unlink($pngFile);
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
exit($fail ? 1 : 0);
