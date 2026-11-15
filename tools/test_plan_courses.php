<?php
// Plans for chosen courses (migration 034, Plans::courses/covers): a plan
// with no courses is for every course, as every older plan is; ticking
// courses limits it; the card line says which; a form that did not show
// the boxes changes nothing; deleting a plan or a course removes its rows.
// Makes its own plans and courses and removes them.
//
//     php tools/test_plan_courses.php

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

$plans = [];
$courses = [];
try {
    $courses[] = $a = Course::save(['name' => 'ZZ Plan Course A', 'short_name' => 'ZZ A', 'is_active' => 1]);
    $courses[] = $b = Course::save(['name' => 'ZZ Plan Course B', 'short_name' => 'ZZ B', 'is_active' => 1]);
    $courses[] = $cc = Course::save(['name' => 'ZZ Plan Course C', 'short_name' => 'ZZ C', 'is_active' => 1]);

    $old = (int)Db::value('SELECT id FROM plans ORDER BY id LIMIT 1');
    if ($old) {
        check('a plan made before 034 is for every course', Plans::courses($old) === [] && Plans::covers($old, 'ZZ Plan Course A') && Plans::coverageLine($old) === 'Every course');
    }

    $plans[] = $p = Plans::save(0, ['name' => 'ZZ Course plan', 'price' => '199', 'days' => 28, 'is_active' => 1,
        'courses_sent' => '1', 'course_ids' => [$a, $b, 999999]], 'test');
    Plans::forget();
    check('ticked courses are kept, unknown ones dropped', Plans::courses($p) === ['ZZ Plan Course A', 'ZZ Plan Course B'], json_encode(Plans::courses($p)));
    check('it covers its courses', Plans::covers($p, 'ZZ Plan Course A') && Plans::covers($p, 'ZZ Plan Course B'));
    check('and not another', !Plans::covers($p, 'ZZ Plan Course C'));
    check('a check with no course is always covered', Plans::covers($p, ''));
    check('the card line names them by short name', Plans::coverageLine($p) === 'For ZZ A and ZZ B');

    Plans::save($p, ['name' => 'ZZ Course plan', 'price' => '199', 'days' => 28, 'is_active' => 1], 'test');
    Plans::forget();
    check('a form without the boxes leaves the courses alone', Plans::courses($p) === ['ZZ Plan Course A', 'ZZ Plan Course B']);
    Plans::save($p, ['name' => 'ZZ Course plan', 'price' => '199', 'days' => 28, 'is_active' => 1, 'courses_sent' => '1'], 'test');
    Plans::forget();
    check('none ticked: every course again', Plans::courses($p) === [] && Plans::covers($p, 'ZZ Plan Course C'));

    Plans::setCourses($p, [$cc]);
    Course::save(['name' => 'ZZ Plan Course C2', 'short_name' => 'ZZ C', 'is_active' => 1], $cc);
    Plans::forget();
    check('renaming a course keeps the plan on it', Plans::courses($p) === ['ZZ Plan Course C2'] && Plans::covers($p, 'ZZ Plan Course C2'));
    Course::delete($cc);
    $courses = array_values(array_diff($courses, [$cc]));
    Plans::forget();
    check('deleting the course drops it from the plan', Plans::courses($p) === []);

    Plans::setCourses($p, [$a]);
    Plans::delete($p);
    $plans = array_values(array_diff($plans, [$p]));
    check('deleting a plan deletes its rows', (int)Db::value('SELECT COUNT(*) FROM plan_courses WHERE plan_id = ?', [$p]) === 0);
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($plans as $id) {
        Db::run('DELETE FROM feature_access WHERE audience = ?', ["plan:$id"]);
        Db::run('DELETE FROM plans WHERE id = ?', [$id]);
    }
    foreach ($courses as $id) {
        Db::run('DELETE FROM courses WHERE id = ?', [$id]);
    }
    Course::forget();
}

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
