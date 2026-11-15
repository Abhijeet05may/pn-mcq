<?php
// Site profile (lib/SiteProfile.php): the setup wizard's presets on a
// freshly installed database. Government exams on top of the JEE/NEET
// seed (the empty "Physics" renamed, unused courses removed, each new
// course with its own practice pattern found by Pattern), applied twice
// with nothing new the second time, then a school on top of that (a
// course in use switched off, never deleted), typed-in courses, and the
// form's refusals.
//
// Builds its own database pn_profile_test from the migrations and drops
// it after; pn_quiz is never touched.
//
//     php tools/test_site_profile.php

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
function refused(array $in, string $needle): bool
{
    try {
        SiteProfile::plan($in);
        return false;
    } catch (InvalidArgumentException $e) {
        return str_contains($e->getMessage(), $needle);
    }
}

$test = 'pn_profile_test';
$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_STRINGIFY_FETCHES => false];
$server = new PDO('mysql:host=' . DB_HOST . ';charset=utf8mb4', DB_USER, DB_PASS, $opts);
$server->exec("DROP DATABASE IF EXISTS `$test`");
$server->exec("CREATE DATABASE `$test` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

try {
    $pdo = new PDO('mysql:host=' . DB_HOST . ";dbname=$test;charset=utf8mb4", DB_USER, DB_PASS, $opts);
    Migrator::run($pdo, Migrator::files());
    $pdo->exec("SET time_zone = '+05:30'");
    (new ReflectionProperty(Db::class, 'pdo'))->setValue(null, $pdo);
    settings_cache(true);
    Course::forget();

    check('a fresh copy is a JEE/NEET copy, not yet set up', SiteProfile::type() === 'jee_neet' && !SiteProfile::isSetUp());
    check('a copy older than the installer is never asked to set up', !SiteProfile::needsSetup());
    check('and keeps the original public pages', SiteProfile::publicContent() === 'original');
    set_setting('installed_at', date('Y-m-d H:i:s'));
    check('a copy made by the installer is asked', SiteProfile::needsSetup());
    check('and gets the generic public pages', SiteProfile::publicContent() === 'generic');
    set_setting('public_content', 'original');
    check('unless the setting says otherwise', SiteProfile::publicContent() === 'original');
    check('JEE/NEET starts from the one subject the copy has', SiteProfile::defaults('jee_neet')['subjects'] === ['Physics']);
    check('the line about the site is built from what it holds', SiteProfile::about() === 'Physics for NEET, JEE Mains, JEE Advanced and BITSAT', SiteProfile::about());

    // Government exams.
    $govt = ['type' => 'govt', 'subjects' => SiteProfile::TYPES['govt']['subjects'], 'courses' => SiteProfile::TYPES['govt']['courses'],
        'institute_name' => 'Exam Point Academy', 'brand_short' => '', 'city' => 'Patna', 'about' => 'SSC and banking coaching in Patna'];
    $plan = SiteProfile::plan($govt);
    $text = implode("\n", $plan['lines']);
    check('the plan renames the empty Physics', str_contains($text, 'Rename the subject "Physics" to "Quantitative Aptitude"'));
    check('the plan removes the four unused exams', substr_count($text, '(nothing uses it)') === 4);
    check('the plan names the marking of each new course', str_contains($text, 'Add the course "SSC CGL", with its own practice marking (+2, -0.5)'));
    check('the plan deals with the seeded patterns', str_contains($text, 'section "Physics" to "Questions"') && str_contains($text, 'Switch off the sample mock paper'));
    check('planning changes nothing', Course::names() === ['NEET', 'IIT-JEE Mains', 'IIT-JEE Advanced', 'BITSAT']);

    SiteProfile::apply($govt);
    $subjects = array_column(Db::all('SELECT name FROM subjects WHERE is_active = 1 ORDER BY id'), 'name');
    check('subjects are the preset\'s, the first kept as id 1', $subjects === ['Quantitative Aptitude', 'Reasoning', 'English', 'General Awareness'], implode(', ', $subjects));
    check('courses are the preset\'s, in order', Course::names() === ['SSC CGL', 'SSC CHSL', 'IBPS PO', 'RRB NTPC'], implode(', ', Course::names()));
    $cgl = Course::find('SSC CGL');
    check('a preset course carries its badge, colour and group', $cgl && $cgl['badge'] === 'CGL' && $cgl['colour'] === 'blue' && $cgl['group_label'] === 'SSC');
    $po = Course::find('IBPS PO');
    check('a course teaches only its own subjects', $po && array_column(Course::subjects((int)$po['id']), 'name') === ['Quantitative Aptitude', 'Reasoning', 'English']);
    $p = Pattern::resolvePracticePattern('SSC CGL');
    $s = $p ? Pattern::sections((int)$p['id']) : [];
    check('the course finds its own practice pattern', $p && $p['category'] === 'SSC CGL' && $p['name'] === 'SSC CGL practice');
    check('at the exam\'s marking and pace', $s && (float)$s[0]['marks_correct'] === 2.0 && (float)$s[0]['marks_wrong'] === -0.5 && (int)$s[0]['question_count'] === 25 && (int)$p['duration_min'] === 15);
    $rrb = Pattern::resolvePracticePattern('RRB NTPC');
    check('RRB NTPC marks a third off', $rrb && (float)Pattern::sections((int)$rrb['id'])[0]['marks_wrong'] === -0.33);
    check('the general practice section is no longer called Physics', Db::value("SELECT s.name FROM exam_sections s JOIN exam_patterns p ON p.id = s.pattern_id WHERE p.code = 'practice_25'") === 'Questions');
    check('the JEE Advanced sample mock is switched off', (int)Db::value("SELECT is_active FROM exam_patterns WHERE code = 'jee_adv_p2'") === 0);
    check('the institute is saved', brand_name() === 'Exam Point Academy' && get_setting('brand_short') === 'EA' && SiteProfile::city() === 'Patna' && SiteProfile::type() === 'govt');
    check('the saved line is used', SiteProfile::about() === 'SSC and banking coaching in Patna');
    check('it no longer asks', SiteProfile::isSetUp() && !SiteProfile::needsSetup());
    check('the banks no longer name removed exams', !str_contains((string)get_setting('exam_banks'), 'NEET'), (string)get_setting('exam_banks'));

    $again = SiteProfile::plan($govt);
    check('running it again plans nothing new', count($again['steps']) === 0 && count($again['lines']) === 1, implode(' | ', $again['lines']));
    SiteProfile::apply($govt);
    check('and makes no second pattern', (int)Db::value("SELECT COUNT(*) FROM exam_patterns WHERE category = 'SSC CGL'") === 1);
    check('the same type starts from what the copy has', SiteProfile::defaults('govt')['courses'] === Course::names(true));

    // A school on top: SSC CGL now has a chapter, so it stays, switched off.
    $qa = (int)Db::value("SELECT id FROM subjects WHERE name = 'Quantitative Aptitude'");
    Db::insert('chapters', ['name' => 'Percentages', 'category' => 'SSC CGL', 'subject_id' => $qa]);
    $school = ['type' => 'school', 'subjects' => ['mathematics', 'Science'], 'subjects_extra' => "Hindi\n", 'courses' => ['Class 9', 'class 10'],
        'courses_extra' => "Olympiad, ssc cgl", 'institute_name' => 'Exam Point Academy', 'brand_short' => 'EPA', 'city' => '', 'about' => ''];
    $text = implode("\n", SiteProfile::plan($school)['lines']);
    check('the first subject, holding a chapter, is neither renamed nor switched off', str_contains($text, 'Switch off the subject "Quantitative Aptitude" (its 1 chapters are kept)') === false
        && str_contains($text, 'Rename the subject') === false, $text);
    SiteProfile::apply($school);
    check('the first subject stays on, since it cannot be switched off', (int)Db::value('SELECT is_active FROM subjects WHERE id = 1') === 1);
    check('new subjects are added as typed, case kept from the first spelling', Db::value("SELECT name FROM subjects WHERE name = 'mathematics'") !== null && Db::value("SELECT id FROM subjects WHERE name = 'Hindi'") !== null);
    check('a course in use is kept for its chapter', Course::find('SSC CGL') !== null && (int)Course::find('SSC CGL')['is_active'] === 1);
    check('unused ones are removed', Course::find('IBPS PO') === null && Course::find('RRB NTPC') === null);
    check('with their unused practice patterns', (int)Db::value("SELECT COUNT(*) FROM exam_patterns WHERE category IN ('IBPS PO', 'RRB NTPC')") === 0);
    check('a typed course is added with the type\'s marking', ($ol = Pattern::resolvePracticePattern('Olympiad')) && $ol['category'] === 'Olympiad'
        && (float)Pattern::sections((int)$ol['id'])[0]['marks_correct'] === 1.0);
    $c10 = Course::find('Class 10');
    check('a ticked preset course keeps the preset\'s spelling', $c10 !== null && $c10['badge'] === 'C10' && $c10['group_label'] === 'Secondary');
    $c10subs = array_column(Course::subjects((int)$c10['id']), 'name');
    check('its subjects are the ticked ones it teaches', $c10subs === ['mathematics', 'Science'], implode(', ', $c10subs));
    check('an empty line about the site falls back to the built one', SiteProfile::about() === SiteProfile::describe());

    $school['courses'] = ['Class 9'];
    $school['courses_extra'] = '';
    SiteProfile::apply($school);
    check('unticking a course in use switches it off', (int)Course::find('SSC CGL')['is_active'] === 0 && !in_array('SSC CGL', Course::names(true), true));
    check('ticking it again switches it on', (function () use ($school) {
        $school['courses'][] = 'SSC CGL';
        SiteProfile::apply($school);
        return (int)Course::find('SSC CGL')['is_active'] === 1;
    })());

    // The form's refusals.
    $base = $school;
    check('an unknown type is refused', refused(['type' => 'x'] + $base, 'Choose what kind'));
    check('no subject is refused', refused(['subjects' => [], 'subjects_extra' => ''] + $base, 'at least one subject'));
    check('no course is refused', refused(['courses' => [], 'courses_extra' => ''] + $base, 'at least one course'));
    check('no institute name is refused', refused(['institute_name' => '  '] + $base, 'institute\'s name'));
    check('markup in a course name is refused', refused(['courses_extra' => 'A <b>'] + $base, 'without <'));
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $server->exec("DROP DATABASE IF EXISTS `$test`");
}

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
