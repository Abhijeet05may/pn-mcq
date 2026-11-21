<?php
// A topic on each question (migration 061): the editor saves a topic of the
// question's own chapter only; a save that sends no topic leaves it; a new
// chapter takes it off; the list filters by topic and "no topic", and its
// bulk action puts a topic on that chapter's questions only, each kept in
// History; moving chapter and deleting a topic take it off; the recycle bin
// keeps it; the tagging page with "Suggest with AI" (the mock) fills the
// choices and saves only on Save, dropping a topic the AI made up; the
// result report and publishing by name. Run through the AI mock:
//
//     php tools/scratch/run_with_mock.php tools/test_question_topics.php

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
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1, CURLOPT_TIMEOUT => 120,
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

check('migration 061 has run here', Question::topicReady());

$tag = strtolower(bin2hex(random_bytes(3)));
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$jars = [];
$chapters = [];
$qids = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'aigen_enabled'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('aigen_enabled', '1');
settings_cache(true);
$savedPerm = Db::all("SELECT * FROM staff_permissions WHERE audience = 'role:editor'");
$logFile = APP_ROOT . '/logs/app-error.log';
clearstatcache();
$logAt = is_file($logFile) ? filesize($logFile) : 0;

try {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:editor'");
    StaffAccess::reset();
    $staff['ed'] = Db::insert('admin_users', ['username' => "zz_tq_ed_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ tq ed', 'role' => ROLE_EDITOR]);
    $course = Course::names()[0] ?? 'IIT-JEE Mains';
    $chapters = [
        Db::insert('chapters', ['name' => "ZZ TQ motion $tag", 'category' => $course, 'is_visible' => 1]),
        Db::insert('chapters', ['name' => "ZZ TQ heat $tag", 'category' => $course, 'is_visible' => 1]),
    ];
    [$ch, $ch2] = $chapters;
    Topic::addMany($ch, ['Projectile motion', 'Relative velocity', 'Graphs of motion']);
    Topic::addMany($ch2, ['Calorimetry']);
    $tp = array_column(Topic::forChapter($ch), 'id', 'name');
    $heat = (int)Topic::forChapter($ch2)[0]['id'];
    $mk = static function (string $text, int $chapter) use ($course, &$qids): int {
        return $qids[] = Db::insert('questions', ['chapter_id' => $chapter, 'category' => $course, 'question_type' => 'single', 'question' => $text,
            'option1' => 'a', 'option2' => 'b', 'option3' => 'c', 'option4' => 'd', 'correct_options' => '1', 'difficulty' => 'medium', 'is_active' => 1, 'source' => 'manual']);
    };
    $q1 = $mk("ZZ TQ A ball thrown at an angle: Projectile motion $tag", $ch);
    $q2 = $mk("ZZ TQ Two trains: Relative velocity $tag", $ch);
    $q3 = $mk("ZZ TQ MOCKTOPIC:none a question about nothing $tag", $ch);
    $q4 = $mk("ZZ TQ MOCKTOPIC:bogus odd one $tag", $ch);
    $q5 = $mk("ZZ TQ hot water $tag", $ch2);

    $jar = (string)tempnam(sys_get_temp_dir(), 'tq');
    $jars[] = $jar;
    $h = http($jar, 'login.php')['body'];
    http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_tq_ed_$tag", 'password' => $pw]);

    // ---- the editor ------------------------------------------------------------------------------
    $ed = http($jar, 'editor/question_edit.php?id=' . $q1);
    check('the editor offers the chapter\'s topics', str_contains($ed['body'], 'id="f-topic"') && str_contains($ed['body'], '>Projectile motion</option>') && !str_contains($ed['body'], '>Calorimetry</option>'));
    $row = Question::find($q1);
    $post = static function (array $f) use ($jar, $ed, $q1, $row): array {
        return http($jar, 'editor/question_edit.php?id=' . $q1, $f + ['_csrf' => csrf($ed['body']), 'question_type' => 'single', 'question' => $row['question'],
            'option1' => 'a', 'option2' => 'b', 'option3' => 'c', 'option4' => 'd', 'correct_options' => ['1'], 'chapter_id' => $row['chapter_id'],
            'category' => $row['category'], 'difficulty' => 'medium', 'is_active' => '1', 'force_duplicate_save' => '1']);
    };
    $post(['topic_id' => $tp['Projectile motion']]);
    check('the editor saves a topic', (int)Question::find($q1)['topic_id'] === $tp['Projectile motion']);
    $post(['topic_id' => $heat]);
    check('a topic of another chapter is not kept', Question::find($q1)['topic_id'] === null);
    $post(['topic_id' => $tp['Projectile motion']]);
    $r = Question::find($q1);
    unset($r['topic_id']);
    Question::save($r + ['question_type' => 'single'], [], $q1);
    check('a save that sends no topic leaves it', (int)Question::find($q1)['topic_id'] === $tp['Projectile motion']);
    $r['chapter_id'] = $ch2;
    Question::save($r, [], $q1);
    check('a save to another chapter takes it off', Question::find($q1)['topic_id'] === null);
    Db::update('questions', ['chapter_id' => $ch], 'id = ?', [$q1]);

    // ---- the list and its bulk action --------------------------------------------------------------
    Question::setTopic([$q1], $tp['Projectile motion'], 'test');
    $list = http($jar, 'editor/questions.php?chapter_id=' . $ch);
    check('with a chapter chosen, the list offers its topics with counts', str_contains($list['body'], 'name="topic"') && str_contains($list['body'], 'Projectile motion (1)') && str_contains($list['body'], 'No topic yet (3)'));
    $none = http($jar, 'editor/questions.php?chapter_id=' . $ch . '&topic=none');
    check('"No topic yet" shows only those', str_contains($none['body'], "Two trains") && !str_contains($none['body'], 'A ball thrown'));
    check('a row shows its topic', str_contains(http($jar, 'editor/questions.php?chapter_id=' . $ch . '&topic=' . $tp['Projectile motion'])['body'], 'Projectile motion</span>'));
    $before = (int)Db::value('SELECT COUNT(*) FROM question_revisions WHERE question_id = ?', [$q2]);
    http($jar, 'editor/questions_bulk.php', ['_csrf' => csrf($list['body']), 'action' => 'topic', 'topic_id' => $tp['Relative velocity'], 'ids' => [$q2, $q5]]);
    check('the bulk action puts the topic on that chapter\'s questions only, each in its History', (int)Question::find($q2)['topic_id'] === $tp['Relative velocity']
        && Question::find($q5)['topic_id'] === null && (int)Db::value('SELECT COUNT(*) FROM question_revisions WHERE question_id = ?', [$q2]) === $before + 1);
    http($jar, 'editor/questions_bulk.php', ['_csrf' => csrf($list['body']), 'action' => 'topic', 'topic_id' => 'none', 'ids' => [$q2]]);
    check('and takes it off', Question::find($q2)['topic_id'] === null);
    Question::setTopic([$q2], $tp['Relative velocity'], 'test');
    http($jar, 'editor/questions_bulk.php', ['_csrf' => csrf($list['body']), 'action' => 'move', 'chapter_id' => $ch2, 'ids' => [$q2]]);
    check('moving to another chapter takes the topic off', Question::find($q2)['topic_id'] === null && (int)Question::find($q2)['chapter_id'] === $ch2);
    Db::update('questions', ['chapter_id' => $ch], 'id = ?', [$q2]);

    // ---- deleting a topic, the recycle bin ----------------------------------------------------------
    $tmp = Topic::addMany($ch, ['ZZ to delete']);
    $tmpId = (int)Db::value('SELECT id FROM topics WHERE chapter_id = ? AND name = ?', [$ch, 'ZZ to delete']);
    Question::setTopic([$q4], $tmpId, 'test');
    Topic::delete($tmpId);
    check('deleting a topic takes it off its questions', Question::find($q4)['topic_id'] === null);
    Question::delete($q1, 'ZZ');
    check('the recycle bin keeps the topic', (int)(Question::findTrashed($q1)['topic_id'] ?? 0) === $tp['Projectile motion']);
    Question::restore($q1);
    check('and a restore brings it back', (int)Question::find($q1)['topic_id'] === $tp['Projectile motion']);

    // ---- the tagging page with the AI ----------------------------------------------------------------
    $tg = http($jar, 'editor/topic_tagging.php?chapter_id=' . $ch);
    check('the tagging page lists the chapter\'s questions with no topic', $tg['code'] === 200 && str_contains($tg['body'], 'Two trains') && str_contains($tg['body'], 'odd one')
        && !str_contains($tg['body'], 'A ball thrown') && str_contains($tg['body'], 'Suggest with AI'));
    http($jar, 'editor/topic_tagging.php?chapter_id=' . $ch, ['_csrf' => csrf($tg['body']), 'action' => 'suggest', 'chapter_id' => $ch, 'shown' => [$q2, $q3, $q4]]);
    check('suggesting saves nothing', Question::find($q2)['topic_id'] === null);
    $tg = http($jar, 'editor/topic_tagging.php?chapter_id=' . $ch);
    $sel = static function (string $html, int $qid): string {
        return preg_match('~name="topic\[' . $qid . '\]".*?</select>~s', $html, $m) && preg_match('~<option value="(\d*)" selected~', $m[0], $o) ? $o[1] : '';
    };
    check('the AI\'s choices fill the page: a match, none, and a made-up topic dropped', $sel($tg['body'], $q2) === (string)$tp['Relative velocity']
        && $sel($tg['body'], $q3) === '' && $sel($tg['body'], $q4) === '' && str_contains($tg['body'], 'Suggested by the AI') && str_contains($tg['body'], 'The AI found no topic that fits'));
    http($jar, 'editor/topic_tagging.php?chapter_id=' . $ch, ['_csrf' => csrf($tg['body']), 'action' => 'save', 'chapter_id' => $ch,
        'topic' => [$q2 => $tp['Relative velocity'], $q3 => '', $q4 => $heat]]);
    check('Save puts on the chosen topics only, never another chapter\'s', (int)Question::find($q2)['topic_id'] === $tp['Relative velocity']
        && Question::find($q3)['topic_id'] === null && Question::find($q4)['topic_id'] === null);
    check('the AI\'s answer is checked: rows it was not asked about are dropped', count(Topic::sortQuestions($ch, [$q3, $q4])) === 2);

    // ---- the result report -----------------------------------------------------------------------
    $rep = Attempt::report(['mode' => 'practice', 'started_at' => date('Y-m-d H:i:s', time() - 600), 'submitted_at' => date('Y-m-d H:i:s'), 'pattern_id' => null, 'score' => 0],
        [['id' => 1, 'chapter_name' => 'C', 'topic_name' => 'Ta', 'marks_correct' => 4], ['id' => 2, 'chapter_name' => 'C', 'topic_name' => 'Tb', 'marks_correct' => 4],
         ['id' => 3, 'chapter_name' => 'C', 'topic_name' => 'Tb', 'marks_correct' => 4], ['id' => 4, 'chapter_name' => 'C', 'marks_correct' => 4]],
        [1 => ['result' => 'correct', 'marks_awarded' => 4], 2 => ['result' => 'wrong', 'marks_awarded' => -1], 3 => ['result' => 'correct', 'marks_awarded' => 4], 4 => ['result' => 'wrong', 'marks_awarded' => -1]]);
    check('the result report groups by topic, weakest first, questions without a topic left out', count($rep['topics']) === 2 && $rep['topics'][0]['name'] === 'Tb'
        && $rep['topics'][0]['attempted'] === 2 && $rep['topics'][1]['correct'] === 1, json_encode($rep['topics']));

    // ---- publishing by name -------------------------------------------------------------------------
    $plain = Question::find($q3);
    check('a question without a topic hashes as before', PublishSync::hash($plain) === PublishSync::hash($plain + ['topic_name' => '']) && PublishSync::topicName($plain) === '');
    $withTopic = Question::find($q2);
    check('a topic changes the hash, by its name', PublishSync::topicName($withTopic) === 'Relative velocity' && PublishSync::hash($withTopic) !== PublishSync::hash(['topic_id' => null] + $withTopic));
    $found = PublishSync::topicFor($ch, 'Relative velocity');
    $made = PublishSync::topicFor($ch, 'ZZ arrived from elsewhere');
    check('live finds a topic by name in the chapter, or makes it', $found === $tp['Relative velocity'] && $made !== null
        && Db::value('SELECT chapter_id FROM topics WHERE id = ?', [$made]) == $ch && PublishSync::topicFor($ch, '') === null);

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
    if ($qids) {
        $in = implode(',', array_map('intval', $qids));
        Db::run("DELETE FROM question_revisions WHERE question_id IN ($in)");
        Db::run("DELETE FROM questions_trash WHERE id IN ($in)");
        Db::run("DELETE FROM questions WHERE id IN ($in)");
    }
    foreach ($chapters as $id) {
        Db::run('DELETE FROM topics WHERE chapter_id = ?', [$id]);
        Db::run('DELETE FROM chapters WHERE id = ?', [$id]);
    }
    foreach ($staff as $id) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_tq_ed_$tag"]);
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    foreach ($jars as $j) {
        @unlink($j);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
