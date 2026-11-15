<?php
// Courses (lib/Course.php, migration 032): the seeded exams in order;
// adding one with its subjects; names checked; renaming moves every
// category column and the shared-bank setting in one go; a course in
// use cannot be deleted, an unused one can; an inactive course is left
// out of the student list. Makes its own rows and removes them.
//
//     php tools/test_courses.php

declare(strict_types=1);

require __DIR__ . '/../config/config.php';

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
}
function refused(callable $fn, string $needle): bool
{
    try {
        $fn();
        return false;
    } catch (InvalidArgumentException $e) {
        return str_contains($e->getMessage(), $needle);
    }
}

$banksBefore = get_setting('exam_banks');
$ids = [];
$chapterId = 0;
$patternId = 0;

try {
    $names = Course::names();
    check('the four exams are seeded, in their old order', array_slice($names, 0, 4) === ['NEET', 'IIT-JEE Mains', 'IIT-JEE Advanced', 'BITSAT'], implode(', ', $names));
    check('labels, badges and colours as before', Course::label('IIT-JEE Mains') === 'JEE Mains' && Course::badge('IIT-JEE Advanced') === 'JA' && Course::colour('BITSAT') === 'orange');
    check('an unknown name still gets a label and badge', Course::label('Nowhere') === 'Nowhere' && Course::colour('Nowhere') === 'grey' && Course::badge('SSC CGL') === 'SC');

    $physics = (int)Db::value("SELECT id FROM subjects ORDER BY id LIMIT 1");
    $id = Course::save(['name' => '  ZZ  Class 10 ', 'short_name' => '', 'badge' => '', 'colour' => 'indigo', 'group_label' => 'School',
        'sort_order' => 50, 'is_active' => 1, 'subject_ids' => [$physics, 999999]]);
    $ids[] = $id;
    $c = Course::byId($id);
    check('a course is added, spaces tidied', $c && $c['name'] === 'ZZ Class 10' && $c['short_name'] === 'ZZ Class 10' && $c['colour'] === 'indigo' && $c['group_label'] === 'School');
    check('its badge is made from the name', $c && $c['badge'] === 'Z1', (string)($c['badge'] ?? ''));
    $subs = Course::subjects($id);
    check('its subjects are kept, unknown ones dropped', count($subs) === 1 && (int)$subs[0]['id'] === $physics);
    check('it is in the lists', Course::exists('ZZ Class 10') && Course::exists('ZZ Class 10', true));

    check('a name already used is refused, whatever its case', refused(fn() => Course::save(['name' => 'zz class 10', 'is_active' => 1]), 'already a course'));
    check('an empty name is refused', refused(fn() => Course::save(['name' => '   ', 'is_active' => 1]), 'name of up to 60'));
    check('markup in a name is refused', refused(fn() => Course::save(['name' => 'A <b>', 'is_active' => 1]), 'cannot contain'));
    check('an unknown colour becomes grey', Course::byId($ids[] = Course::save(['name' => 'ZZ Grey', 'colour' => 'neon', 'is_active' => 1]))['colour'] === 'grey');

    // In use: a chapter, a paper pattern and an old attempt carry the name.
    $chapterId = Db::insert('chapters', ['name' => 'ZZ Course chapter', 'category' => 'ZZ Class 10', 'subject_id' => $physics]);
    $patternId = Db::insert('exam_patterns', ['name' => 'ZZ Course paper', 'code' => 'zz_course_' . bin2hex(random_bytes(3)), 'mode' => 'mock', 'duration_min' => 60, 'category' => 'ZZ Class 10']);
    $studentId = Db::insert('students', ['roll_no' => 'ZZC' . random_int(10000, 99999), 'name' => 'ZZ Course Student', 'password_hash' => 'x', 'course' => 'ZZ Class 10']);
    $attemptId = Db::insert('quiz_attempts', ['student_name' => 'ZZ Course', 'status' => 'submitted', 'category' => 'ZZ Class 10', 'started_at' => date('Y-m-d H:i:s')]);
    set_setting('exam_banks', json_encode(['ZZ Class 10' => ['IIT-JEE Mains'], 'NEET' => ['ZZ Class 10']]));
    $use = Course::usage('ZZ Class 10');
    check('usage counts each table', $use['chapters'] === 1 && $use['exam_patterns'] === 1 && $use['quiz_attempts'] === 1);
    check('a course in use cannot be deleted', refused(fn() => Course::delete($id), 'cannot be deleted') && Course::byId($id) !== null);

    Course::save(['name' => 'ZZ Class Ten', 'short_name' => 'Class 10', 'badge' => 'c10', 'colour' => 'indigo', 'is_active' => 1, 'subject_ids' => [$physics]], $id);
    check('renaming moves the chapter', Db::value('SELECT category FROM chapters WHERE id = ?', [$chapterId]) === 'ZZ Class Ten');
    check('renaming moves the exam a student prepares for', Db::value('SELECT course FROM students WHERE id = ?', [$studentId]) === 'ZZ Class Ten');
    check('renaming moves the paper and the old attempt', Db::value('SELECT category FROM exam_patterns WHERE id = ?', [$patternId]) === 'ZZ Class Ten'
        && Db::value('SELECT category FROM quiz_attempts WHERE id = ?', [$attemptId]) === 'ZZ Class Ten');
    settings_cache(true);
    $map = ExamBank::map();
    check('renaming moves the shared-bank setting both ways', ($map['ZZ Class Ten'] ?? null) === ['IIT-JEE Mains'] && in_array('ZZ Class Ten', $map['NEET'] ?? [], true) && !isset($map['ZZ Class 10']), json_encode($map));
    check('badge typed is kept, upper case', Course::byId($id)['badge'] === 'C10');
    check('nothing is left under the old name', array_sum(Course::usage('ZZ Class 10')) === 0);

    Course::save(['name' => 'ZZ Class Ten', 'is_active' => 0, 'subject_ids' => []], $id);
    check('switched off: gone from the student list, kept for staff', !Course::exists('ZZ Class Ten', true) && Course::exists('ZZ Class Ten'));
    check('picker marks it off', Course::pickerLabel(Course::byId($id)) === 'ZZ Class Ten (off)');
    check('its subjects can be emptied', Course::subjects($id) === []);

    Db::run('DELETE FROM quiz_attempts WHERE id = ?', [$attemptId]);
    Db::run('DELETE FROM exam_patterns WHERE id = ?', [$patternId]);
    Db::run('DELETE FROM chapters WHERE id = ?', [$chapterId]);
    $chapterId = $patternId = 0;
    Course::delete($id);
    check('unused, it can be deleted', Course::byId($id) === null && !Db::value('SELECT 1 FROM course_subjects WHERE course_id = ?', [$id]));
    settings_cache(true);
    check('deleting drops it from the shared-bank setting', !str_contains((string)get_setting('exam_banks'), 'ZZ Class'));
} finally {
    if ($chapterId) {
        Db::run('DELETE FROM chapters WHERE id = ?', [$chapterId]);
    }
    if ($patternId) {
        Db::run('DELETE FROM exam_patterns WHERE id = ?', [$patternId]);
    }
    Db::run("DELETE FROM quiz_attempts WHERE student_name = 'ZZ Course'");
    Db::run("DELETE FROM students WHERE name = 'ZZ Course Student'");
    Db::run("DELETE FROM courses WHERE name LIKE 'ZZ %'");
    if ($banksBefore === null) {
        Db::run("DELETE FROM app_settings WHERE setting_key = 'exam_banks'");
    } else {
        set_setting('exam_banks', $banksBefore);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
