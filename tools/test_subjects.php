<?php
// Subjects (lib/Subject.php, admin/subjects.php, 1.97.0): a subject is added
// with the courses that teach it; "Set these up" joins a known course to its
// usual subjects and removes nothing; a subject with chapters is never
// deleted; the bank's pages put chapters under their subject and the
// Questions list filters by subject. Puts every row and setting back.
//
//     php tools/test_subjects.php

declare(strict_types=1);

require __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/chapter_options.php';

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
$threw = static function (callable $f, string $needle = ''): bool {
    try {
        $f();
    } catch (InvalidArgumentException $e) {
        return $needle === '' || str_contains($e->getMessage(), $needle);
    }
    return false;
};

$tag = strtolower(bin2hex(random_bytes(3)));
$pw = 'Zz#' . bin2hex(random_bytes(4));
$jar = (string)tempnam(sys_get_temp_dir(), 'sj');
$su = 0;
$subjects = [];
$courses = [];
$chapters = [];
$questions = [];
$attempts = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'exam_banks'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
$namesBefore = array_map('mb_strtolower', array_column(Db::all('SELECT name FROM subjects'), 'name'));

try {
    // ---- the library ---------------------------------------------------------------------------
    check('a subject needs a name', $threw(fn() => Subject::save(['name' => '  ', 'is_active' => 1]), 'name'));
    check('the same name twice is refused, whatever its case', $threw(fn() => Subject::save(['name' => mb_strtoupper((string)Subject::find(Subject::DEFAULT_ID)['name']), 'is_active' => 1]), 'already'));
    check('the first subject cannot be switched off', $threw(fn() => Subject::save(['name' => (string)Subject::find(Subject::DEFAULT_ID)['name'], 'is_active' => 0], Subject::DEFAULT_ID), 'cannot be switched off'));

    // A real course, taken before the test adds its own (which would sort first).
    $course = Course::first();
    $courses[] = $cid = Course::save(['name' => "ZZ Course $tag", 'is_active' => 1, 'subject_ids' => [Subject::DEFAULT_ID]]);
    $subjects[] = $sid = Subject::save(['name' => "ZZ Subj $tag", 'is_active' => 1, 'course_ids' => [$cid]]);
    check('a subject is added with the courses that teach it', Course::ofSubject($sid) === [$cid]);
    $names = array_column(Course::subjects($cid), 'name');
    check('it goes last in the course, which keeps its other subjects', $names === [(string)Subject::find(Subject::DEFAULT_ID)['name'], "ZZ Subj $tag"], json_encode($names));
    Subject::save(['name' => "ZZ Subj $tag", 'is_active' => 1, 'course_ids' => []], $sid);
    check('unticking a course takes only that subject off it', Course::ofSubject($sid) === [] && count(Course::subjects($cid)) === 1);
    check('more than one subject in use: pages show subjects', Subject::many());

    $chapters[] = $chId = Chapter::save(['name' => "ZZ Chem chapter $tag", 'category' => $course, 'is_visible' => 1, 'sort_order' => 0, 'subject_id' => $sid]);
    check('a subject with a chapter cannot be deleted', $threw(fn() => Subject::delete($sid), 'still holds'));
    $questions[] = $qid = Question::save(['question_type' => 'single', 'question' => "ZZ subject question $tag", 'category' => $course, 'chapter_id' => $chId,
        'option1' => 'A', 'option2' => 'B', 'option3' => 'C', 'option4' => 'D', 'correct_options' => '1', 'difficulty' => 'easy', 'is_active' => 0]);
    $row = array_values(array_filter(Subject::all(), static fn($s) => (int)$s['id'] === $sid))[0] ?? [];
    check('the subject counts its chapter and question', (int)($row['chapter_count'] ?? 0) === 1 && (int)($row['question_count'] ?? 0) === 1, json_encode($row));

    $rows = Subject::chapters();
    $mine = array_values(array_filter($rows, static fn($r) => (int)$r['id'] === $chId))[0] ?? null;
    check('a chapter list carries each chapter\'s subject', $mine !== null && $mine['subject_name'] === "ZZ Subj $tag");
    $html = chapter_options($rows, $chId);
    check('chapters of two subjects sit under their subject', str_contains($html, '<optgroup label="ZZ Subj ' . $tag . '">') && str_contains($html, 'value="' . $chId . '" data-category'));
    check('the chosen chapter is selected', preg_match('#value="' . $chId . '"[^>]*selected#', $html) === 1);
    $one = chapter_options(array_values(array_filter($rows, static fn($r) => (int)$r['subject_id'] === Subject::DEFAULT_ID)));
    check('chapters of one subject: no headings, as before', !str_contains($one, '<optgroup'));
    // 2.10.6: 'grouped' puts the course in a heading, never after each name.
    $two = [['id' => 1, 'name' => 'Optics', 'category' => 'NEET', 'subject_id' => 1, 'subject_name' => 'Physics'],
            ['id' => 2, 'name' => 'Waves', 'category' => 'IIT-JEE Mains', 'subject_id' => 1, 'subject_name' => 'Physics']];
    $g = chapter_options($two, 2, 'grouped');
    check('grouped: a heading per course, names alone', str_contains($g, '<optgroup label="NEET">') && str_contains($g, '<optgroup label="IIT-JEE Mains">')
        && str_contains($g, '>Optics</option>') && !str_contains($g, ' — ') && preg_match('#value="2"[^>]*selected#', $g) === 1);
    check('grouped with one course: no heading', !str_contains(chapter_options([$two[0]], 0, 'grouped'), '<optgroup'));
    $two[1]['subject_id'] = 2; $two[1]['subject_name'] = 'Chemistry';
    check('grouped across subjects: subject · course', str_contains(chapter_options($two, 0, 'grouped'), '<optgroup label="Chemistry · IIT-JEE Mains">'));
    [$w, $p] = Question::listWhere(['subject_id' => $sid]);
    check('the list filters by subject through the chapter',
        (int)Db::value("SELECT COUNT(*) FROM questions q LEFT JOIN chapters c ON c.id = q.chapter_id WHERE $w", $p) === 1);

    // "Set these up": a known course missing its usual subjects. Run only when the
    // real courses already have theirs, so the test changes nothing of the site's.
    $known = null;
    foreach (array_keys(SiteProfile::COURSES) as $name) {
        if (!Course::exists($name)) {
            $known = $name;
            break;
        }
    }
    if ($known !== null && !Subject::setupPlan()) {
        $courses[] = $kid = Course::save(['name' => $known, 'is_active' => 1, 'subject_ids' => []]);
        $plan = Subject::setupPlan();
        $want = SiteProfile::COURSES[$known][4];
        check('the plan names a known course and its usual subjects', count($plan) === 1 && $plan[0]['course_id'] === $kid
            && array_column($plan[0]['missing'], 'name') == $want, json_encode($plan));
        check('the plan changes nothing', !Course::subjects($kid));
        $added = Subject::applySetup();
        check('Set these up joins them all', $added === count($want) && count(Course::subjects($kid)) === count($want));
        check('and a second press has nothing left to do', !Subject::setupPlan() && Subject::applySetup() === 0);
    } else {
        echo "note  the site's own courses still miss subjects, or every known course exists: setup not tried\n";
    }

    // ---- the pages, as the super admin ------------------------------------------------------------
    $su = Db::insert('admin_users', ['username' => "zz_sj_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ sj', 'role' => ROLE_SUPER]);
    $h = http($jar, 'super/login.php')['body'];
    http($jar, 'super/login.php', ['_csrf' => csrf($h), 'username' => "zz_sj_$tag", 'password' => $pw]);

    $r = http($jar, 'admin/subjects.php');
    check('the Subjects page opens cleanly with a card per subject', $r['code'] === 200 && clean($r['body']) && str_contains($r['body'], "ZZ Subj $tag") && str_contains($r['body'], 'class="sj-card'));
    check('its card leads on to the chapters and questions', str_contains($r['body'], 'chapters.php?subject=' . $sid . '&amp;open=chapter') && str_contains($r['body'], 'questions.php?subject_id=' . $sid));
    $missing = array_values(array_filter(Subject::SUGGESTED, static fn($n) => !in_array(mb_strtolower($n), array_map('mb_strtolower', array_column(Db::all('SELECT name FROM subjects'), 'name')), true)));
    if ($missing) {
        check('common subjects not yet added are one press away', str_contains($r['body'], '+ ' . $missing[0] . '</button>'));
    }
    http($jar, 'admin/subjects.php', ['_csrf' => csrf($r['body']), 'action' => 'save', 'id' => '', 'name' => "ZZ Web $tag", 'sort_order' => '', 'is_active' => '1',
        'courses_sent' => '1', 'course_ids' => [$cid]]);
    $web = (int)Db::value('SELECT id FROM subjects WHERE name = ?', ["ZZ Web $tag"]);
    if ($web) {
        $subjects[] = $web;
    }
    check('the window adds a subject with its course ticked', $web > 0 && Course::ofSubject($web) === [$cid]);
    $r = http($jar, 'admin/subjects.php', ['_csrf' => csrf($r['body']), 'action' => 'quick', 'name' => "ZZ Not offered $tag"]);
    check('a one-press add takes only a subject it offers', str_contains($r['body'], 'notice-error') && !Db::value('SELECT 1 FROM subjects WHERE name = ?', ["ZZ Not offered $tag"]));

    $r = http($jar, 'qbank/chapters.php?category=' . urlencode($course) . '&subject=' . $sid);
    check('Chapters: a row of subjects, this one current', $r['code'] === 200 && clean($r['body']) && preg_match('#class="ch-subjects".*?subject=' . $sid . '" aria-current="page"#s', $r['body']) === 1);
    check('Chapters: only this subject\'s chapters listed', str_contains($r['body'], "ZZ Chem chapter $tag") && substr_count($r['body'], 'class="btn btn-sm js-edit"') === 1);
    check('Chapters: the Subjects button and tab are there', str_contains($r['body'], 'admin/subjects.php"'));
    $r = http($jar, 'qbank/chapters.php?category=' . urlencode($course) . '&subject=' . $sid . '&open=chapter');
    check('Add a chapter from a subject starts with that subject chosen', preg_match('#<dialog[^>]*id="pp-chapter"[^>]* open#', $r['body']) === 1
        && preg_match('#<option value="' . $sid . '" selected>#', $r['body']) === 1);

    $r = http($jar, 'qbank/questions.php?subject_id=' . $sid);
    check('Questions: a Subject filter, set to this subject', $r['code'] === 200 && clean($r['body']) && preg_match('#<option value="' . $sid . '" selected>ZZ Subj#', $r['body']) === 1);
    check('Questions: only its questions, each with its subject', str_contains($r['body'], "ZZ subject question $tag") && str_contains($r['body'], 'class="pill ql-subject">ZZ Subj ' . $tag));
    check('Questions: the chapter list is grouped by subject', str_contains($r['body'], '<optgroup label="ZZ Subj ' . $tag . '">'));

    foreach (['qbank/question_edit.php' => 'the question editor', 'qbank/bulk_upload.php' => 'the upload page', 'qbank/verify.php' => 'Check questions',
        'qbank/passage_edit.php' => 'the passage editor', 'qbank/topics.php' => 'Topics'] as $page => $what) {
        $r = http($jar, $page);
        check("$what puts chapters under their subject", $r['code'] === 200 && clean($r['body']) && (str_contains($r['body'], '<optgroup label="ZZ Subj ' . $tag . '">') || str_contains($r['body'], '<optgroup label="ZZ Subj ' . $tag . ' · ')), (string)$r['code']);
    }
    // The editor's Subject box: it narrows the chapters, names a subject with none yet, and a link may start on one.
    $subjects[] = $emptySid = Subject::save(['name' => "ZZ Empty $tag", 'is_active' => 1]);
    $r = http($jar, 'qbank/question_edit.php');
    check('the editor has a Subject box above the chapter', preg_match('#id="f-subject"[^>]*data-for="f-chap"#', $r['body']) === 1
        && strpos($r['body'], 'id="f-subject"') < strpos($r['body'], 'id="f-chap"'));
    check('it counts each subject\'s chapters and names one with none', str_contains($r['body'], 'value="' . $sid . '" data-name="ZZ Subj ' . $tag . '" data-count="1"')
        && str_contains($r['body'], 'ZZ Empty ' . $tag . ' (no chapters yet)'));
    check('the box sends nothing: a question\'s subject is its chapter\'s', preg_match('#<select id="f-subject"[^>]*name=#', $r['body']) === 0);
    $r = http($jar, 'qbank/question_edit.php?subject=' . $sid);
    check('a new question may start on a subject', preg_match('#value="' . $sid . '" data-name="[^"]*" data-count="1" selected#', $r['body']) === 1);
    $r = http($jar, 'qbank/question_edit.php?id=' . $qid);
    check('editing a question shows its chapter\'s subject', preg_match('#value="' . $sid . '" data-name="[^"]*" data-count="1" selected#', $r['body']) === 1);
    $r = http($jar, 'admin/subjects.php');
    check('a subject card with chapters offers to add a question', str_contains($r['body'], 'question_edit.php?subject=' . $sid . '"'));

    // ---- 1.98.0: the other pages that choose or show a chapter --------------------------------------
    $r = http($jar, 'qbank/bulk_upload.php?mode=excel');
    check('bulk upload: a Subject box beside the chapter', $r['code'] === 200 && clean($r['body']) && preg_match('#class="form-group"><label for="f-subject" class="form-label">Subject#', $r['body']) === 1);
    check('bulk upload: the brief for the AI names the subject', str_contains($r['body'], 'Write [NUMBER] [SUBJECT] questions on [CHAPTER]') && str_contains($r['body'], '"ZZ Subj ' . $tag . '"]'));
    $r = http($jar, 'qbank/chapter_levels.php?category=' . urlencode($course) . '&subject=' . $sid);
    check('chapter levels: a row of subjects, one subject\'s chapters', $r['code'] === 200 && clean($r['body']) && str_contains($r['body'], 'class="ch-subjects"')
        && str_contains($r['body'], "ZZ Chem chapter $tag") && preg_match('#subject=' . $sid . '"[^>]*aria-current="page"#', $r['body']) === 1);
    $r = http($jar, 'qbank/chapters.php?category=' . urlencode($course));
    check('the subject row keeps its look from admin.css', str_contains($r['body'], 'class="ch-subjects"') && !str_contains($r['body'], '.ch-subjects {'));

    $attOther = Db::insert('quiz_attempts', ['student_name' => "ZZ other $tag", 'mode' => 'practice', 'pattern_id' => 1, 'status' => 'submitted',
        'started_at' => date('Y-m-d H:i:s'), 'submitted_at' => date('Y-m-d H:i:s'), 'score' => 1, 'max_score' => 4]);
    $attMine = Db::insert('quiz_attempts', ['student_name' => "ZZ chem paper $tag", 'mode' => 'practice', 'pattern_id' => 1, 'chapter_id' => $chId, 'status' => 'submitted',
        'started_at' => date('Y-m-d H:i:s'), 'submitted_at' => date('Y-m-d H:i:s'), 'score' => 4, 'max_score' => 4]);
    $attempts = [$attOther, $attMine];
    Db::insert('attempt_questions', ['attempt_id' => $attMine, 'question_id' => $qid, 'q_order' => 1]);
    Db::insert('attempt_answers', ['attempt_id' => $attMine, 'question_id' => $qid, 'answer_value' => '1', 'result' => 'correct', 'marks_awarded' => 4]);
    $r = http($jar, 'admin/attempts.php?subject_id=' . $sid);
    check('Attempts: a Subject filter keeps the papers with its questions', $r['code'] === 200 && clean($r['body'])
        && str_contains($r['body'], "ZZ chem paper $tag") && !str_contains($r['body'], "ZZ other $tag") && str_contains($r['body'], 'name="subject_id"'));
    $r = http($jar, 'admin/reports_overview.php?subject_id=' . $sid);
    check('Reports: a Subject filter, the page still whole', $r['code'] === 200 && clean($r['body']) && preg_match('#<option value="' . $sid . '" selected>ZZ Subj#', $r['body']) === 1);
    $r = http($jar, 'admin/reports_overview.php');
    check('Reports: chapters named with their subject', clean($r['body']) && str_contains($r['body'], "ZZ Subj $tag · "));

    // The result's breakdown and the progress map carry the subject.
    $rep = Attempt::report(['mode' => 'practice', 'started_at' => date('Y-m-d H:i:s'), 'submitted_at' => date('Y-m-d H:i:s'), 'score' => 0, 'pattern_id' => 0],
        [['id' => 1, 'section_id' => 1, 'section_name' => 'A', 'chapter_name' => 'C1', 'subject_name' => 'Physics', 'marks_correct' => 4],
         ['id' => 2, 'section_id' => 1, 'section_name' => 'A', 'chapter_name' => 'C2', 'subject_name' => 'Chemistry', 'marks_correct' => 4]],
        [1 => ['result' => 'correct', 'marks_awarded' => 4], 2 => ['result' => 'wrong', 'marks_awarded' => -1]]);
    check('a paper\'s report is broken down by subject, weakest first', count($rep['subjects'] ?? []) === 2 && $rep['subjects'][0]['name'] === 'Chemistry' && (int)$rep['subjects'][1]['correct'] === 1);
    $mapRow = array_values(array_filter(StudentStats::chapterMap(0), static fn($c) => (int)$c['id'] === $chId))[0] ?? null;
    check('the progress map knows each chapter\'s subject', $mapRow !== null && $mapRow['subject_name'] === "ZZ Subj $tag");
    Db::run('UPDATE questions SET is_active = 1 WHERE id = ?', [$qid]);
    $rows = GroupTest::chapterRows($course);
    check('group tests list chapters with their subject', (bool)array_filter($rows, static fn($c) => (int)$c['id'] === $chId && $c['subject_name'] === "ZZ Subj $tag"));
    if (Features::on('group_tests')) {
        $r = http($jar, 'admin/group_tests.php');
        check('the staff group test form puts chapters under their subject', clean($r['body']) && str_contains($r['body'], '<p class="gt-subj">ZZ Subj ' . $tag . '</p>'),
            'headings: ' . substr_count($r['body'], 'class="gt-subj"'));
    }
    Db::run('UPDATE questions SET is_active = 0 WHERE id = ?', [$qid]);

    $r = http($jar, 'admin/dashboard.php');
    check('the dashboard counts questions by subject', clean($r['body']) && str_contains($r['body'], '>By subject<') && str_contains($r['body'], 'questions.php?subject_id=' . $sid));
} finally {
    foreach ($attempts as $id) {
        Db::run('DELETE FROM attempt_answers WHERE attempt_id = ?', [$id]);
        Db::run('DELETE FROM attempt_questions WHERE attempt_id = ?', [$id]);
        Db::run('DELETE FROM quiz_attempts WHERE id = ?', [$id]);
    }
    foreach ($questions as $id) {
        Db::run('DELETE FROM question_revisions WHERE question_id = ?', [$id]);
        Db::run('DELETE FROM questions WHERE id = ?', [$id]);
    }
    foreach ($chapters as $id) {
        Db::run('DELETE FROM chapters WHERE id = ?', [$id]);
    }
    foreach (array_reverse($courses) as $id) {
        Db::run('DELETE FROM course_subjects WHERE course_id = ?', [$id]);
        Db::run('DELETE FROM courses WHERE id = ?', [$id]);
    }
    Course::forget();
    foreach ($subjects as $id) {
        Db::run('DELETE FROM course_subjects WHERE subject_id = ?', [$id]);
        Db::run('DELETE FROM subjects WHERE id = ?', [$id]);
    }
    // Subjects "Set these up" made for the test's course, and nothing the site had.
    foreach (Db::all('SELECT id, name FROM subjects') as $s) {
        if (!in_array(mb_strtolower((string)$s['name']), $namesBefore, true) && !Db::value('SELECT 1 FROM chapters WHERE subject_id = ?', [(int)$s['id']])) {
            Db::run('DELETE FROM course_subjects WHERE subject_id = ?', [(int)$s['id']]);
            Db::run('DELETE FROM subjects WHERE id = ?', [(int)$s['id']]);
        }
    }
    if ($su) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$su]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ? OR username_tried = ?', [$su, "zz_sj_$tag"]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_sj_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$su]);
    }
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    @unlink($jar);
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
