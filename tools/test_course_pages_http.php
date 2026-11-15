<?php
// Course pages over HTTP: an editor cannot open the staff pages, an admin
// can; a course with no page opens with the starter draft; a draft is 404
// to visitors and a noindex preview to staff; publishing without the
// check date is refused on the page; a published page shows its words
// escaped, its facts, FAQ and schema, and appears on courses/, in the
// menu, the sitemap and llms.txt; a switched-off course takes it away;
// deleting it from the list removes it. Makes its own course and staff.
//
//     php tools/test_course_pages_http.php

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
function http(?string $jar, string $p, ?array $post = null): array
{
    $c = curl_init(BASE . $p);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_HEADER => 1]);
    if ($jar !== null) {
        curl_setopt_array($c, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    }
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $r = (string)curl_exec($c);
    $hs = curl_getinfo($c, CURLINFO_HEADER_SIZE);
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}
function clean(string $h): bool
{
    return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>/', $h);
}
function signin(string $user, string $pw): string
{
    $jar = (string)tempnam(sys_get_temp_dir(), 'c');
    $h = http($jar, 'login.php')['body'];
    http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => $user, 'password' => $pw]);
    return $jar;
}

$pw = 'Zz#' . bin2hex(random_bytes(4));
Db::insert('admin_users', ['username' => 'zz_cp_admin', 'display_name' => 'ZZ Admin', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'role' => 'admin']);
Db::insert('admin_users', ['username' => 'zz_cp_editor', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'role' => 'editor']);
$cid = Course::save(['name' => 'ZZ Http Course', 'short_name' => 'ZZ Http', 'colour' => 'indigo', 'is_active' => 1, 'subject_ids' => [Subject::DEFAULT_ID]]);
$othersLive = count(CoursePage::published());

try {
    $ed = signin('zz_cp_editor', $pw);
    $r = http($ed, 'admin/course_pages.php');
    check('an editor cannot open course pages', $r['code'] !== 200 || !str_contains($r['body'], 'Write the page'));

    $ad = signin('zz_cp_admin', $pw);
    $r = http($ad, 'admin/course_pages.php');
    check('an admin opens the list, with the new course', $r['code'] === 200 && str_contains($r['body'], 'ZZ Http Course') && clean($r['body']));
    check('the menu has Course pages', str_contains($r['body'], 'admin/course_pages.php'));
    $r = http($ad, 'admin/course_page_edit.php?course=' . $cid);
    check('a course with no page opens with the starter draft', $r['code'] === 200 && str_contains($r['body'], 'A starting draft') && str_contains($r['body'], 'ZZ Http online tests') && clean($r['body']));
    $t = csrf($r['body']);

    $form = ['_csrf' => $t, 'course' => $cid, 'headline' => 'ZZ Http <script>alert(1)</script> tests', 'slug' => 'zz-http-course',
        'summary' => 'Practise ZZ Http online & well.', 'body' => "Para with <b>tags</b> kept as text.\n\n## How it works\n\nPractise one chapter at a time, then a mock paper.",
        'facts_label' => ['Questions', 'Time'], 'facts_value' => ['100', '60 minutes'], 'faq_q' => ['Is it online?'], 'faq_a' => ['Yes, it is computer-based.'],
        'official_url' => 'https://example.org/notice', 'checked_on' => '', 'status' => 'draft'];
    $r = http($ad, 'admin/course_page_edit.php?course=' . $cid, $form);
    check('a draft saves', $r['code'] === 302 && (CoursePage::find($cid)['status'] ?? '') === 'draft');
    check('a draft is 404 to a visitor', http(null, 'courses/zz-http-course')['code'] === 404);
    $pv = http($ad, 'courses/zz-http-course?preview=1');
    check('staff can preview it, marked noindex', $pv['code'] === 200 && str_contains($pv['body'], 'Preview of a draft') && str_contains($pv['body'], 'noindex'));
    if ($othersLive === 0) {
        check('with nothing published, courses/ is 404', http(null, 'courses/')['code'] === 404);
        check('and the menu has no Courses', !str_contains(http(null, '')['body'], 'href="/pn-mcq/courses/"'));
    }

    $r = http($ad, 'admin/course_page_edit.php?course=' . $cid, ['status' => 'published'] + $form);
    check('publishing without the check date is refused on the page', $r['code'] === 200 && str_contains($r['body'], 'date you checked') && clean($r['body']));
    $r = http($ad, 'admin/course_page_edit.php?course=' . $cid, ['status' => 'published', 'checked_on' => date('Y-m-d')] + $form);
    check('with the date it publishes', $r['code'] === 302 && (CoursePage::find($cid)['status'] ?? '') === 'published');

    $p = http(null, 'courses/zz-http-course');
    $b = $p['body'];
    check('the page opens for a visitor', $p['code'] === 200 && clean($b));
    check('its heading is escaped', str_contains($b, 'ZZ Http &lt;script&gt;alert(1)&lt;/script&gt; tests') && !str_contains($b, '<script>alert(1)'));
    check('tags in the text stay text', str_contains($b, '&lt;b&gt;tags&lt;/b&gt;'));
    check('facts, the check date and the official link are shown', str_contains($b, '60 minutes') && str_contains($b, 'Facts checked on') && str_contains($b, 'https://example.org/notice'));
    check('schema: Course and FAQPage', str_contains($b, '"@type":"Course"') && str_contains($b, '"@type":"FAQPage"'));
    check('the practise button names the course', str_contains($b, 'student/select.php?mode=practice&amp;exam=ZZ%20Http%20Course'));
    $list = http(null, 'courses/');
    check('courses/ lists it', $list['code'] === 200 && str_contains($list['body'], 'courses/zz-http-course') && clean($list['body']));
    check('the menu has Courses', str_contains(http(null, '')['body'], 'href="/pn-mcq/courses/"'));
    check('the sitemap has it', str_contains(http(null, 'sitemap.xml')['body'], 'courses/zz-http-course'));
    check('llms.txt has it', str_contains(http(null, 'llms.txt')['body'], 'courses/zz-http-course'));
    check('an unknown course page is 404', http(null, 'courses/zz-no-such-page')['code'] === 404);
    $pcBefore = Db::value("SELECT setting_value FROM app_settings WHERE setting_key = 'public_content'");
    set_setting('public_content', 'generic');
    $gh = http(null, '')['body'];
    check('a generic homepage shows the course cards where the exams were', str_contains($gh, 'id="courses"') && str_contains($gh, 'courses/zz-http-course') && clean($gh));
    if ($pcBefore === null || $pcBefore === false) {
        Db::run("DELETE FROM app_settings WHERE setting_key = 'public_content'");
    } else {
        set_setting('public_content', (string)$pcBefore);
    }

    Db::update('courses', ['is_active' => 0], 'id = ?', [$cid]);
    check('a switched-off course takes its page away', http(null, 'courses/zz-http-course')['code'] === 404);
    Db::update('courses', ['is_active' => 1], 'id = ?', [$cid]);

    $t = csrf(http($ad, 'admin/course_pages.php')['body']);
    $r = http($ad, 'admin/course_pages.php', ['_csrf' => $t, 'action' => 'delete', 'course_id' => $cid]);
    check('deleting from the list removes the page', $r['code'] === 302 && CoursePage::find($cid) === null && http(null, 'courses/zz-http-course')['code'] === 404);
    check('and keeps the course', Course::byId($cid) !== null || Db::value('SELECT id FROM courses WHERE id = ?', [$cid]) !== null);
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    CoursePage::delete($cid);
    Db::run('DELETE FROM course_subjects WHERE course_id = ?', [$cid]);
    Db::run('DELETE FROM courses WHERE id = ?', [$cid]);
    Db::run("DELETE FROM admin_users WHERE username IN ('zz_cp_admin', 'zz_cp_editor')");
    Db::run("DELETE FROM login_attempts WHERE username IN ('zz_cp_admin', 'zz_cp_editor')");
}

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
