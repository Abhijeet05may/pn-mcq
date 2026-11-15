<?php
// Course pages (lib/CoursePage.php, migration 033): a draft saves with
// little in it; publishing needs a summary, text and the date the facts
// were checked; facts and FAQ pairs are tidied and capped; the address is
// unique and not reserved; the official link must be http(s); a page is
// found by its address only while published and its course active; the
// starter draft says only what the site knows; deleting the course
// deletes its page. Makes its own course and removes it.
//
//     php tools/test_course_pages.php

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
    } catch (RuntimeException $e) {
        return str_contains($e->getMessage(), $needle);
    }
}

$ids = [];
try {
    $ids[] = $id = Course::save(['name' => 'ZZ Page Course', 'short_name' => 'ZZ Page', 'colour' => 'rose', 'is_active' => 1, 'subject_ids' => [Subject::DEFAULT_ID]]);
    $ids[] = $other = Course::save(['name' => 'ZZ Other Course', 'is_active' => 1]);

    CoursePage::save($id, ['headline' => 'ZZ Page online tests', 'body' => '', 'status' => 'draft'], 'tester');
    $p = CoursePage::find($id);
    check('a draft saves with little in it', $p && $p['status'] === 'draft' && $p['slug'] === 'zz-page');
    check('a draft is not found by its address', CoursePage::bySlug('zz-page') === null && CoursePage::bySlug('zz-page', true) !== null);
    check('nor listed', !in_array($id, array_map('intval', array_column(CoursePage::published(), 'course_id')), true));

    $base = ['headline' => 'ZZ Page online tests', 'slug' => 'zz-page', 'summary' => 'Practise ZZ Page online.',
        'body' => str_repeat('Practise one chapter at a time. ', 3), 'status' => 'published', 'checked_on' => date('Y-m-d')];
    check('publishing without a check date is refused', refused(fn() => CoursePage::save($id, ['checked_on' => ''] + $base, 't'), 'date you checked'));
    check('publishing without a summary is refused', refused(fn() => CoursePage::save($id, ['summary' => ''] + $base, 't'), 'needs a summary'));
    check('publishing without text is refused', refused(fn() => CoursePage::save($id, ['body' => 'Short.'] + $base, 't'), 'page text'));
    check('a check date to come is refused', refused(fn() => CoursePage::save($id, ['checked_on' => date('Y-m-d', strtotime('+2 days'))] + $base, 't'), 'still to come'));
    check('a bad date is refused', refused(fn() => CoursePage::save($id, ['checked_on' => '2026-02-30'] + $base, 't'), 'not a date'));
    check('a non-web official link is refused', refused(fn() => CoursePage::save($id, ['official_url' => 'javascript:alert(1)'] + $base, 't'), 'https://'));
    check('a reserved address is refused', refused(fn() => CoursePage::save($id, ['slug' => 'index'] + $base, 't'), 'different web address'));
    check('a fact without a value is refused', refused(fn() => CoursePage::save($id, ['facts_label' => ['Time'], 'facts_value' => ['']] + $base, 't'), 'label and a value'));
    check('too many facts are refused', refused(fn() => CoursePage::save($id, ['facts_label' => array_fill(0, 9, 'L'), 'facts_value' => array_fill(0, 9, 'V')] + $base, 't'), 'Keep to 8 facts'));

    CoursePage::save($id, $base + ['facts_label' => ['  Questions ', '', 'Time'], 'facts_value' => ['100', '', '60  minutes'],
        'faq_q' => ['Is it online?'], 'faq_a' => ["Yes.\r\nOn a computer."], 'official_url' => 'https://example.org/exam'], 'tester');
    $p = CoursePage::bySlug('zz-page');
    check('a published page is found by its address', $p !== null && $p['course_name'] === 'ZZ Page Course' && $p['colour'] === 'rose');
    check('facts are tidied and empty rows dropped', $p && $p['facts'] === [['Questions', '100'], ['Time', '60 minutes']], json_encode($p['facts'] ?? null));
    check('the FAQ keeps its line breaks', $p && $p['faq'] === [['Is it online?', "Yes.\nOn a computer."]]);
    check('it is listed', in_array($id, array_map('intval', array_column(CoursePage::published(), 'course_id')), true));
    check('its link', $p && CoursePage::href($p) === url('courses/zz-page'));

    check('another course cannot take the address', refused(fn() => CoursePage::save($other, ['slug' => 'zz-page'] + $base, 't'), 'already uses'));

    Course::save(['name' => 'ZZ Page Course Renamed', 'short_name' => 'ZZ Page', 'colour' => 'rose', 'is_active' => 1, 'subject_ids' => [Subject::DEFAULT_ID]], $id);
    check('renaming the course keeps its page', ($r = CoursePage::bySlug('zz-page')) && $r['course_name'] === 'ZZ Page Course Renamed');
    Course::save(['name' => 'ZZ Page Course Renamed', 'short_name' => 'ZZ Page', 'colour' => 'rose', 'is_active' => 0], $id);
    check('switching the course off takes the page off the site', CoursePage::bySlug('zz-page') === null && CoursePage::bySlug('zz-page', true) === null);

    $s = CoursePage::starter($other);
    check('the starter draft names the course and is a draft', $s['headline'] === 'ZZ Other Course online tests: chapter practice and mock papers' && $s['status'] === 'draft' && $s['checked_on'] === '');
    check('its facts are what the site knows', in_array('Practice marking here', array_column($s['facts'], 0), true));
    check('the starter cannot be published unchanged', refused(fn() => CoursePage::save($other, ['facts_label' => array_column($s['facts'], 0), 'facts_value' => array_column($s['facts'], 1),
        'status' => 'published', 'checked_on' => date('Y-m-d')] + $s, 't'), 'starting draft'));
    $st = CoursePage::stats('IIT-JEE Mains');
    check('stats count chapters and questions', $st['chapters'] >= 0 && $st['questions'] >= $st['chapters']);

    Course::delete($id);
    $ids = array_values(array_diff($ids, [$id]));
    check('deleting the course deletes its page', CoursePage::find($id) === null);
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($ids as $i) {
        CoursePage::delete($i);
        Db::run('DELETE FROM course_subjects WHERE course_id = ?', [$i]);
        Db::run('DELETE FROM courses WHERE id = ?', [$i]);
    }
    Course::forget();
}

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
