<?php
// Course plans where students see them: every plan card starts with the
// courses it is for (Plans::features), a course page lists only the plans
// for its course, and pricing and llms.txt say which courses. Makes its
// own courses, page and plans and removes them.
//
//     php tools/test_plan_courses_http.php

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
function get(string $p): string
{
    $c = curl_init(BASE . $p);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1]);
    return (string)curl_exec($c);
}

$plans = [];
$courses = [];
try {
    $courses[] = $a = Course::save(['name' => 'ZZ Shown Course A', 'short_name' => 'ZZ SA', 'is_active' => 1, 'sort_order' => 90]);
    $courses[] = $b = Course::save(['name' => 'ZZ Shown Course B', 'short_name' => 'ZZ SB', 'is_active' => 1, 'sort_order' => 91]);
    $plans[] = $pa = Plans::save(0, ['name' => 'ZZ Plan For A', 'price' => '149', 'days' => 28, 'is_active' => 1, 'sort_order' => 90, 'courses_sent' => '1', 'course_ids' => [$a]], 'test');
    $plans[] = $pb = Plans::save(0, ['name' => 'ZZ Plan For B', 'price' => '159', 'days' => 28, 'is_active' => 1, 'sort_order' => 91, 'courses_sent' => '1', 'course_ids' => [$b]], 'test');
    Plans::forget();

    $fa = Plans::features($pa);
    check('a plan card starts with its courses', ($fa[0] ?? '') === 'For ZZ SA', json_encode($fa));
    check('the AI description gets the lines without it', !in_array('For ZZ SA', Plans::features($pa, false), true));

    CoursePage::save($a, ['headline' => 'ZZ Shown course page', 'slug' => 'zz-shown-a', 'summary' => 'Practise ZZ SA.',
        'body' => str_repeat('Practise one chapter at a time. ', 3), 'checked_on' => date('Y-m-d'), 'status' => 'published'], 'test');

    PublicSite::forget();
    $publicPlans = PublicSite::ctx()['plans'];
    if (!$publicPlans) {
        echo "skip public checks: plans are not shown publicly here (student accounts or self sign-up are off)\n";
    } else {
        $page = get('courses/zz-shown-a');
        check('the course page lists the plan for its course', str_contains($page, 'Plans for ZZ SA') && str_contains($page, 'ZZ Plan For A'));
        check('and not a plan for another course', !str_contains($page, 'ZZ Plan For B'));
        $pricing = get('pricing');
        check('pricing shows each plan with its courses', str_contains($pricing, 'For ZZ SA') && str_contains($pricing, 'For ZZ SB'));
        check('llms.txt says which courses', str_contains(get('llms.txt'), 'For ZZ SA'));
    }
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($courses as $id) {
        CoursePage::delete($id);
    }
    foreach ($plans as $id) {
        Db::run('DELETE FROM feature_access WHERE audience = ?', ["plan:$id"]);
        Db::run('DELETE FROM plans WHERE id = ?', [$id]);
    }
    foreach ($courses as $id) {
        Db::run('DELETE FROM courses WHERE id = ?', [$id]);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
