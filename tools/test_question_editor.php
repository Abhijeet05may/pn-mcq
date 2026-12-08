<?php
// The question editor (qbank/question_edit.php, teacher/question_edit.php,
// 1.99.0): the live preview is on both pages, the form is in four numbered
// steps, (a) to (d) have no Remove button and (e) and (f) do, the fields and
// ids qbank.js needs are all still there, and a fifth option taken off is
// saved empty. Puts every row and setting back.
//
//     php tools/test_question_editor.php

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
function http(string $jar, string $p, ?array $post = null): array
{
    $c = curl_init(BASE . $p);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1, CURLOPT_FOLLOWLOCATION => 1,
        CURLOPT_HTTPHEADER => ['Accept: text/html', 'Sec-Fetch-Dest: document']]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $r = (string)curl_exec($c);
    $hs = curl_getinfo($c, CURLINFO_HEADER_SIZE);
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => substr($r, $hs)];
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}
function clean(string $h): bool
{
    return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught |Something went wrong/i', $h);
}
/** The inline display qbank.js reads on an option row. */
function rowDisplay(string $h, int $i): string
{
    return preg_match('/id="option-row-' . $i . '" style="display: (\w+);"/', $h, $m) ? $m[1] : '';
}

$tag = strtolower(bin2hex(random_bytes(3)));
$pw = 'Zz#' . bin2hex(random_bytes(4));
$jar = (string)tempnam(sys_get_temp_dir(), 'qe');
$tjar = (string)tempnam(sys_get_temp_dir(), 'qt');
$staff = [];
$questions = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');

try {
    $chapter = Db::one('SELECT id, category FROM chapters ORDER BY id LIMIT 1');
    check('a chapter to file the test question in', (bool)$chapter);

    $staff[] = $su = Db::insert('admin_users', ['username' => "zz_qe_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ qe', 'role' => ROLE_SUPER]);
    $h = http($jar, 'super/login.php')['body'];
    http($jar, 'super/login.php', ['_csrf' => csrf($h), 'username' => "zz_qe_$tag", 'password' => $pw]);

    // ---- a new question ------------------------------------------------------------------------
    $r = http($jar, 'qbank/question_edit.php');
    $h = $r['body'];
    check('the editor opens', $r['code'] === 200 && clean($h), (string)$r['code']);
    check('the live preview is on the page', str_contains($h, 'id="qe-live"') && str_contains($h, 'id="qe-live-body"') && str_contains($h, 'id="qe-live-key"'));
    check('its script is loaded after qbank.js', (int)strpos($h, 'assets/js/question-preview.js') > (int)strpos($h, 'assets/js/qbank.js') && str_contains($h, 'assets/js/qbank.js'));
    check('a phone opens it from the bar at the foot', str_contains($h, 'data-qe-live-open') && str_contains($h, 'data-qe-live-close'));
    check('Save, Cancel and Visible are in the bar at the top', (bool)preg_match('/class="qe-top".*name="is_active".*Cancel.*qe-save-btn/s', $h));
    foreach (['Where it goes', 'Question', 'Options &amp; answer', 'Solution'] as $n => $step) {
        check('step ' . ($n + 1) . ' is ' . html_entity_decode($step), (bool)preg_match('/<span class="qe-step">' . ($n + 1) . '<\/span> ' . preg_quote($step, '/') . '/', $h));
    }
    check('Where it goes comes before the question text', strpos($h, 'id="f-chap"') < strpos($h, 'id="f-question"'));

    for ($i = 1; $i <= MIN_OPTIONS; $i++) {
        check("option ($i) has no Remove button", !str_contains($h, 'data-remove-option="' . $i . '"'));
    }
    for ($i = MIN_OPTIONS + 1; $i <= MAX_OPTIONS; $i++) {
        check("option ($i) has a Remove button, hidden until it is shown", (bool)preg_match('/data-remove-option="' . $i . '"[^>]*hidden/', $h));
    }
    check('a new question shows (a) to (d) only', rowDisplay($h, 4) === 'flex' && rowDisplay($h, 5) === 'none' && rowDisplay($h, 6) === 'none');
    check('the add button names (e)', str_contains($h, '+ Add option e'));

    // Every name the server reads and every id qbank.js switches.
    $names = ['question_type', 'passage_id', 'chapter_id', 'category', 'difficulty', 'question', 'image', 'options_in_figure',
        'correct_options[]', 'numerical_answer', 'numerical_tolerance', 'solution', 'solution_image', 'is_active'];
    for ($i = 1; $i <= MAX_OPTIONS; $i++) {
        $names[] = "option$i";
        $names[] = "option{$i}_image";
    }
    if (Question::topicReady()) {
        $names[] = 'topic_id';
    }
    $missing = array_filter($names, static fn($n) => !str_contains($h, 'name="' . $n . '"'));
    check('every field the server reads is in the form', !$missing, implode(', ', $missing));
    $ids = ['question-form', 'options-area', 'numerical-area', 'passage-select-wrap', 'add-option-wrap', 'f-options-in-figure', 'f-question', 'f-solution',
        'preview-question', 'preview-solution', 'f-num-ans', 'f-num-tol', 'f-passage', 'f-chap', 'f-cat-field', 'qe-key-hint', 'qe-opt-missing'];
    for ($i = 1; $i <= MAX_OPTIONS; $i++) {
        array_push($ids, "option-row-$i", "f-opt$i", "preview-opt$i");
    }
    $missing = array_filter($ids, static fn($id) => !str_contains($h, 'id="' . $id . '"'));
    check('every id qbank.js and the preview use is there', !$missing, implode(', ', $missing));
    check('#options-area and #numerical-area keep their inline display for qbank.js', str_contains($h, 'id="numerical-area" style="display: none;"'));

    preg_match('/<script type="application\/json" id="qe-passage-data">(.*?)<\/script>/s', $h, $m);
    $pdata = json_decode($m[1] ?? 'null', true);
    check('the passages are there for the preview, as JSON', is_array($pdata));
    $onePassage = Db::value('SELECT id FROM passages LIMIT 1');
    if ($onePassage) {
        check('each passage carries its text', isset($pdata[(int)$onePassage]['c']));
    }

    // ---- a question with five options -----------------------------------------------------------
    $questions[] = $qid = Question::save(array_merge(Question::blank(), [
        'question_type' => 'multiple', 'chapter_id' => (int)$chapter['id'], 'category' => (string)$chapter['category'], 'difficulty' => 'easy',
        'question' => "ZZ qe $tag which are vectors?", 'option1' => 'Force', 'option2' => 'Mass', 'option3' => 'Velocity', 'option4' => 'Time',
        'option5' => 'Momentum', 'correct_options' => '1,3,5', 'is_active' => 0,
    ]), [], null);
    $h = http($jar, 'qbank/question_edit.php?id=' . $qid)['body'];
    check('a question with five options opens with (e) shown', rowDisplay($h, 5) === 'flex' && rowDisplay($h, 6) === 'none');
    check('and the add button names (f)', str_contains($h, '+ Add option f'));

    $post = ['_csrf' => csrf($h), 'question_type' => 'multiple', 'chapter_id' => (int)$chapter['id'], 'category' => (string)$chapter['category'],
        'difficulty' => 'easy', 'question' => "ZZ qe $tag which are vectors?", 'option1' => 'Force', 'option2' => 'Mass', 'option3' => 'Velocity',
        'option4' => 'Time', 'option5' => '', 'correct_options' => [1, 3], 'numerical_answer' => '', 'numerical_tolerance' => '', 'solution' => ''];
    // Option (c) empty: the server refuses it too, whatever the browser did.
    $r = http($jar, 'qbank/question_edit.php?id=' . $qid, array_merge($post, ['option3' => '']));
    check('an empty option (c) is refused by the server', str_contains($r['body'], 'Could not save') && Db::value('SELECT option3 FROM questions WHERE id = ?', [$qid]) === 'Velocity');
    // (e) taken off, as the Remove button leaves it.
    $r = http($jar, 'qbank/question_edit.php?id=' . $qid, $post);
    $row = Db::one('SELECT option5, correct_options FROM questions WHERE id = ?', [$qid]);
    check('(e) taken off is saved empty, with its tick gone', $row && $row['option5'] === '' && $row['correct_options'] === '1,3', json_encode($row));
    $h = http($jar, 'qbank/question_edit.php?id=' . $qid)['body'];
    check('and the question opens with (a) to (d) again', rowDisplay($h, 5) === 'none');

    // ---- the teacher's editor ---------------------------------------------------------------------
    $staff[] = $tu = Db::insert('admin_users', ['username' => "zz_qt_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ qt', 'role' => ROLE_TEACHER]);
    $h = http($tjar, 'login.php')['body'];
    http($tjar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_qt_$tag", 'password' => $pw]);
    $r = http($tjar, 'teacher/question_edit.php');
    $h = $r['body'];
    if (!Features::on('class_tests')) {
        check('the teacher editor is shut with class tests off', $r['code'] === 404);
    } else {
        check('the teacher editor opens', $r['code'] === 200 && clean($h), (string)$r['code']);
        check('it has the live preview and its script', str_contains($h, 'id="qe-live"') && str_contains($h, 'assets/js/question-preview.js'));
        check('it has the four steps', substr_count($h, '<span class="qe-step">') >= 4);
        check('its four options have no Remove button', !str_contains($h, 'data-remove-option'));
        check('Save is in the bar at the top', (bool)preg_match('/class="qe-top".*qe-save-btn/s', $h));
    }

    // ---- the help box -------------------------------------------------------------------------------
    $help = Help::forPage('qbank/question_edit.php');
    $text = $help ? implode(' ', (array)$help[1]) : '';
    check('the help box explains the live preview and Remove', str_contains($text, 'Live preview') && str_contains($text, 'Remove button'));
} finally {
    foreach ($questions as $id) {
        Db::run('DELETE FROM question_revisions WHERE question_id = ?', [$id]);
        Db::run('DELETE FROM questions WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM staff_logins WHERE admin_user_id IN (' . implode(',', array_map('intval', $staff ?: [0])) . ') OR username_tried IN (?, ?)', ["zz_qe_$tag", "zz_qt_$tag"]);
    Db::run('DELETE FROM login_attempts WHERE username IN (?, ?)', ["zz_qe_$tag", "zz_qt_$tag"]);
    foreach ($staff as $id) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    @unlink($jar);
    @unlink($tjar);
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
