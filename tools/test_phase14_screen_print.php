<?php
// 1.55.0: strict mode on the test screen, grades on report cards, a passage
// on a printed paper, and the List match template. Builds its own data and
// cleans up.
//     php tools/test_phase14_screen_print.php
require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';
const BASE = 'http://localhost/pn-mcq/';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "  -- $detail") . "\n";
}
function http(string $jar, string $path, ?array $post = null): array
{
    $c = curl_init(BASE . $path);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 120]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, true);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $raw = (string)curl_exec($c);
    $hs = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);
    curl_close($c);
    preg_match('/^Location:\s*(.+)$/mi', substr($raw, 0, $hs), $m);
    return ['loc' => trim($m[1] ?? ''), 'body' => substr($raw, $hs)];
}
function follow(string $jar, array $r): array
{
    for ($i = 0; $i < 4 && $r['loc'] !== ''; $i++) {
        $r = http($jar, ltrim(substr($r['loc'], strpos($r['loc'], '/pn-mcq/') + 8), '/'));
    }
    return $r;
}
function csrf(string $html): string { preg_match('/name="_csrf" value="([^"]+)"/', $html, $m); return $m[1] ?? ''; }
function clean(string $html): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught /i', $html); }

$tag = bin2hex(random_bytes(3));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$chapterId = $patternId = $passageId = $paperId = 0;
$staff = $students = $jars = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'student_login', 'report_grades', 'report_grades_custom'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('student_login', 'optional');
settings_cache(true);
access_open();

try {
    // ---- grades on report cards
    check('grades are off to begin with', (static function (): bool { set_setting('report_grades', ''); return ReportCard::gradeBands() === [] && ReportCard::grade(80.0) === null; })());
    ReportCard::saveGrades('cbse9', '');
    check('CBSE nine-point', ReportCard::grade(91.0) === 'A1' && ReportCard::grade(90.9) === 'A2' && ReportCard::grade(33.0) === 'D' && ReportCard::grade(12.0) === 'E');
    ReportCard::saveGrades('af', '');
    check('A to F', ReportCard::grade(100.0) === 'A' && ReportCard::grade(74.9) === 'C' && ReportCard::grade(0.0) === 'F');
    ReportCard::saveGrades('custom', 'A+ 95, A 85, B 70, C 50, D 0');
    check('our own scale', ReportCard::grade(96.0) === 'A+' && ReportCard::grade(85.0) === 'A' && ReportCard::grade(49.0) === 'D' && ReportCard::bandsWords(ReportCard::gradeBands()) === 'A+ 95%+ · A 85%+ · B 70%+ · C 50%+ · D 0%+');
    foreach (['B 70, A 85, D 0' => 'highest first', 'A 90, B 60' => 'last at 0', 'A ninety, B 0' => 'a number', 'A 120, B 0' => 'over 100', 'A 90, A 80, B 0' => 'one grade twice'] as $bad => $why) {
        try { ReportCard::saveGrades('custom', $bad); check("refused: $why", false); } catch (InvalidArgumentException $e) { check("refused: $why", true); }
    }
    check('a refused scale changes nothing', ReportCard::grade(96.0) === 'A+');
    check('one Staff activity line a change', (int)Db::value("SELECT COUNT(*) FROM staff_audit WHERE action = 'report.grades' AND created_at >= NOW() - INTERVAL 1 MINUTE") >= 3);

    // ---- a passage on a printed paper
    $course = Course::names()[0] ?? 'IIT-JEE Mains';
    $chapterId = Db::insert('chapters', ['name' => "ZZ print $tag", 'category' => $course, 'is_visible' => 1]);
    $passageId = Db::insert('passages', ['title' => "ZZ passage $tag", 'content' => "ZZ passage text $tag: a block on an incline.", 'chapter_id' => $chapterId, 'category' => $course]);
    $mk = static function (array $o) use ($chapterId, $course): int {
        return Db::insert('questions', $o + ['chapter_id' => $chapterId, 'category' => $course, 'option1' => 'p1', 'option2' => 'p2', 'option3' => 'p3', 'option4' => 'p4',
            'difficulty' => 'medium', 'is_active' => 1, 'source' => 'manual', 'question_type' => 'single', 'correct_options' => '1']);
    };
    $pq = [];
    foreach ([2, 1, 3] as $order) {
        $pq[$order] = $mk(['question' => "ZZ passage q$order $tag", 'question_type' => 'passage', 'passage_id' => $passageId, 'passage_order' => $order, 'correct_options' => (string)$order]);
    }
    $solo = [];
    for ($i = 1; $i <= 4; $i++) {
        $solo[] = $mk(['question' => "ZZ solo $i $tag"]);
    }
    $staff['ed'] = Db::insert('admin_users', ['username' => "zz_pp_ed_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ pp editor', 'role' => ROLE_EDITOR]);
    $ed = Db::one('SELECT * FROM admin_users WHERE id = ?', [$staff['ed']]);
    $paperId = PrintPaper::create($ed, ['title' => "ZZ paper $tag", 'kind' => 'test']);
    check('passage questions are not single picks', !Db::value('SELECT 1 FROM questions q WHERE q.id = ? AND ' . PrintPaper::bankSql('q'), [$pq[1]]));
    check('the chapter lists the passage with its questions', ($ps = PrintPaper::passages($ed, $chapterId)) && (int)$ps[0]['id'] === $passageId && (int)$ps[0]['n'] === 3);
    PrintPaper::addBank($ed, $paperId, [$solo[0], $solo[1]]);
    check('a passage goes on whole, in its order', PrintPaper::addPassage($ed, $paperId, $passageId) === 3
        && array_map('intval', array_column(Db::all('SELECT bank_question_id FROM print_paper_items WHERE paper_id = ? ORDER BY pos', [$paperId]), 'bank_question_id')) === [$solo[0], $solo[1], $pq[1], $pq[2], $pq[3]]);
    PrintPaper::addBank($ed, $paperId, [$solo[2], $solo[3]]);
    try { PrintPaper::addPassage($ed, $paperId, $passageId); check('not twice', false); } catch (InvalidArgumentException $e) { check('not twice', str_contains($e->getMessage(), 'already')); }
    $p = PrintPaper::find($paperId);
    $A = PrintPaper::layout($p, 'A');
    $rows = $A['sections'][0]['rows'];
    $first = array_values(array_filter($rows, static fn($r) => $r['passage'] !== null));
    check('Set A: the passage once, above its questions 3 to 5', count($first) === 1 && $first[0]['n'] === 3 && $first[0]['passage']['from'] === 3 && $first[0]['passage']['to'] === 5);
    check('passage questions print their options', count($rows[2]['order']) === 4);
    check('the key reads a passage question', $A['key'][4] === '(b)' && $A['key'][5] === '(c)', json_encode($A['key']));
    $B = PrintPaper::layout($p, 'B');
    $bRows = $B['sections'][0]['rows'];
    $at = array_search($pq[1], array_map(static fn($r) => (int)$r['q']['id'], $bRows), true);
    check('Set B: the passage block stays whole and in its order', $at !== false && (int)$bRows[$at + 1]['q']['id'] === $pq[2] && (int)$bRows[$at + 2]['q']['id'] === $pq[3]
        && $bRows[$at]['passage'] !== null && $bRows[$at]['passage']['from'] === $bRows[$at]['n']);
    check('Set B: the same every time', json_encode(PrintPaper::layout($p, 'B')['key']) === json_encode($B['key']));
    check('Set B: the key follows the moved options', $B['key'][$bRows[$at]['n']] === PrintPaper::answer($bRows[$at]['q'], $bRows[$at]['order']));

    $ej = (string)tempnam(sys_get_temp_dir(), 'pp');
    $jars[] = $ej;
    $h = http($ej, 'login.php')['body'];
    http($ej, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_pp_ed_$tag", 'password' => $pw]);
    $out = http($ej, "qbank/print_paper_out.php?id=$paperId")['body'];
    check('the print: the passage once, before its questions', clean($out) && substr_count($out, "ZZ passage text $tag") === 1 && str_contains($out, 'Passage for questions 3–5')
        && strpos($out, "ZZ passage text $tag") < strpos($out, "ZZ passage q1 $tag"));
    $builder = http($ej, "qbank/print_paper.php?id=$paperId&chapter=$chapterId")['body'];
    check('the builder offers the chapter\'s passage', clean($builder) && str_contains($builder, 'Add a passage with its questions') && str_contains($builder, 'name="passage_id" value="' . $passageId . '"'));

    // ---- strict mode
    check('strict mode is there (migration 080)', Attempt::strictReady());
    $patternId = Db::insert('exam_patterns', ['name' => "ZZ strict $tag", 'code' => "zz_st_$tag", 'mode' => 'mock', 'is_active' => 0, 'category' => $course, 'strict_mode' => 1, 'duration_min' => 30]);
    $sec = Db::insert('exam_sections', ['pattern_id' => $patternId, 'section_no' => 1, 'name' => 'All', 'question_type' => 'single', 'question_count' => 2,
        'marks_correct' => 4, 'marks_wrong' => -1, 'marks_unattempted' => 0]);
    $students['A'] = Student::save(0, ['roll_no' => "ZZST{$TAG}A", 'name' => 'ZZ St A', 'is_active' => 1], 'secret123');
    consent_ok($students['A']);
    $att = Db::insert('quiz_attempts', ['student_id' => $students['A'], 'student_name' => 'ZZ', 'mode' => 'mock', 'pattern_id' => $patternId, 'category' => $course,
        'total_questions' => 2, 'max_score' => 8, 'status' => 'in_progress', 'started_at' => date('Y-m-d H:i:s'), 'deadline_at' => date('Y-m-d H:i:s', time() + 1800), 'ui_mode' => 'modern']);
    foreach ([$solo[0], $solo[1]] as $o => $qid) {
        Db::insert('attempt_questions', ['attempt_id' => $att, 'question_id' => $qid, 'section_id' => $sec, 'q_order' => $o]);
    }
    check('a strict pattern makes a strict paper', Attempt::isStrict(Attempt::find($att)));
    $sj = (string)tempnam(sys_get_temp_dir(), 'pp');
    $jars[] = $sj;
    $l = http($sj, 'student/login.php')['body'];
    http($sj, 'student/login.php', captcha_add($sj, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => "ZZST{$TAG}A", 'password' => 'secret123']));
    $home = follow($sj, http($sj, 'student/home.php'))['body'];
    $quiz = follow($sj, http($sj, 'student/open_attempt.php', ['_csrf' => csrf($home), 'id' => $att]))['body'];
    check('the screen is told, and loads the cover', clean($quiz) && str_contains($quiz, 'strict: true') && str_contains($quiz, 'assets/js/strict_mode.js') && str_contains($quiz, 'id="submit-fs"'));
    preg_match('/csrfToken: "([^"]+)"/', $quiz, $ct);
    $r = http($sj, 'student/save_answer.php', ['csrf_token' => $ct[1] ?? '', 'attempt_id' => $att, 'items' => '[]', 'tab_switches' => 1, 'fullscreen_exits' => 3]);
    check('a save carries the count', (int)Db::value('SELECT fullscreen_exits FROM quiz_attempts WHERE id = ?', [$att]) === 3, substr($r['body'], 0, 200));
    http($sj, 'student/save_answer.php', ['csrf_token' => $ct[1] ?? '', 'attempt_id' => $att, 'items' => '[]', 'fullscreen_exits' => 1]);
    check('it never goes down', (int)Db::value('SELECT fullscreen_exits FROM quiz_attempts WHERE id = ?', [$att]) === 3);
    Db::update('exam_patterns', ['strict_mode' => 0], 'id = ?', [$patternId]);
    $plain = http($sj, 'student/quiz.php')['body'];
    check('a paper not strict: no cover', str_contains($plain, 'strict: false') && !str_contains($plain, 'strict_mode.js'));
    Db::update('exam_patterns', ['strict_mode' => 1], 'id = ?', [$patternId]);
    Attempt::submit($att);
    Attempt::recordFullscreenExits($att, 9);
    check('a closed paper\'s count does not move', (int)Db::value('SELECT fullscreen_exits FROM quiz_attempts WHERE id = ?', [$att]) === 3);
    check('the marks ignore it', (float)Db::value('SELECT score FROM quiz_attempts WHERE id = ?', [$att]) === 0.0);
    check('Exam Center says so in its own words', str_contains(ExamCenterText::t('other.strict'), 'full screen'));

    $staff['ad'] = Db::insert('admin_users', ['username' => "zz_pp_ad_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ pp admin', 'role' => ROLE_ADMIN]);
    $aj = (string)tempnam(sys_get_temp_dir(), 'pp');
    $jars[] = $aj;
    $h = http($aj, 'login.php')['body'];
    http($aj, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_pp_ad_$tag", 'password' => $pw]);
    $view = http($aj, "admin/attempt_view.php?id=$att")['body'];
    check('staff see the count beside tab switches', clean($view) && str_contains($view, 'strict mode: left full screen 3 times'));
    $pe = http($aj, "admin/pattern_edit.php?id=$patternId")['body'];
    check('the pattern has the switch, on', preg_match('/name="strict_mode" value="1"\s+checked/', $pe) === 1);
    $rc = http($aj, 'admin/report_cards.php')['body'];
    check('report cards: the grades form, the scale named', clean($rc) && str_contains($rc, 'Grades: A+ 95%+') && str_contains($rc, 'Grades on the cards') && str_contains($rc, 'name="grades_custom"'));
    $bad = http($aj, 'admin/report_cards.php', ['_csrf' => csrf($rc), 'action' => 'grades', 'grades' => 'custom', 'grades_custom' => 'A 50, B 90, C 0']);
    check('a wrong scale is refused on the page', str_contains($bad['body'], 'highest first') && ReportCard::grade(96.0) === 'A+');
    http($aj, 'admin/report_cards.php', ['_csrf' => csrf($rc), 'action' => 'grades', 'grades' => '']);
    settings_cache(true);
    check('grades switched off from the page', ReportCard::gradeBands() === []);

    check('the editor gets the List match button', str_contains((string)file_get_contents(APP_ROOT . '/assets/js/rich-editor.js'), "'List match (List-I / List-II)'"));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    if ($paperId) {
        Db::run('DELETE FROM print_paper_items WHERE paper_id = ?', [$paperId]);
        Db::run('DELETE FROM print_papers WHERE id = ?', [$paperId]);
    }
    if ($patternId) {
        Db::run('DELETE FROM quiz_attempts WHERE pattern_id = ?', [$patternId]);
        Db::run('DELETE FROM exam_sections WHERE pattern_id = ?', [$patternId]);
        Db::run('DELETE FROM exam_patterns WHERE id = ?', [$patternId]);
    }
    foreach ($students as $id) {
        Db::run('DELETE FROM quiz_attempts WHERE student_id = ?', [$id]);
        foreach (['consents', 'student_logins', 'student_sessions', 'student_batches', 'student_questions'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    if ($chapterId) {
        Db::run('DELETE FROM questions WHERE chapter_id = ?', [$chapterId]);
        Db::run('DELETE FROM passages WHERE chapter_id = ?', [$chapterId]);
        Db::run('DELETE FROM chapters WHERE id = ?', [$chapterId]);
    }
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_pp_{$k}_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    Db::run("DELETE FROM staff_audit WHERE action = 'report.grades' AND created_at >= NOW() - INTERVAL 10 MINUTE AND staff_id IS NULL");
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    foreach ($jars as $j) @unlink($j);
}
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
