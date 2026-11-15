<?php
// The public pages with the generic words (SiteProfile::publicContent(),
// includes/home_content_generic.php): every page opens cleanly; the exam
// pattern and study guide pages answer 404 and leave the menu, sitemap and
// llms.txt; the sample question and calculator are gone; nothing written
// for the original institute (its subject, exams, city, share picture) is
// left; and the original words come back when the setting is cleared.
// Sets public_content and puts it back.
//
//     php tools/test_public_generic.php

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
function get(string $p): array
{
    $c = curl_init(BASE . $p);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1]);
    $body = (string)curl_exec($c);
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => $body];
}
function clean(string $h): bool
{
    return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>/', $h);
}

// Words only the original institute's pages use; the course and subject
// names from the database ("JEE Mains", "Physics") may still appear.
const ORIGINAL = ['/JEE Main[^s]/', '/physics/', '/Delhi/', '/og-default\.png/', '/NEET \(UG\)/', '/Free study guide/', '/data-try/', '/data-calc/'];

$before = Db::value("SELECT setting_value FROM app_settings WHERE setting_key = 'public_content'");
try {
    set_setting('public_content', 'generic');
    $pages = ['', 'features', 'why-us', 'how-it-works', 'chapters', 'faq', 'about', 'contact', 'blog/', 'llms.txt', 'blog/feed.php'];
    if (PublicSite::has('group-tests')) $pages[] = 'group-tests';
    if (PublicSite::has('pricing')) $pages[] = 'pricing';
    foreach ($pages as $p) {
        $r = get($p);
        $left = array_filter(ORIGINAL, static fn($re) => preg_match($re, $r['body']) === 1);
        check('/' . $p . ' opens cleanly with none of the original words', $r['code'] === 200 && clean($r['body']) && !$left,
            $r['code'] . ' ' . implode(', ', $left));
    }
    foreach (['exams', 'guide'] as $p) {
        check('/' . $p . ' answers 404', get($p)['code'] === 404);
    }
    $home = get('')['body'];
    check('the menu leaves out Exams', !str_contains($home, 'href="/pn-mcq/exams"'));
    check('no exam tabs or sample question on the homepage', !str_contains($home, 'id="exams"') && !str_contains($home, 'id="try"'));
    check('the numbers band counts courses', str_contains($home, '>courses<') || str_contains($home, '>course<'));
    $sitemap = get('sitemap.xml')['body'];
    check('the sitemap leaves out the two pages', !str_contains($sitemap, '/exams<') && !str_contains($sitemap, '/guide<') && str_contains($sitemap, '/features<'));
    $llms = get('llms.txt')['body'];
    check('llms.txt has no exam or guide section', !str_contains($llms, 'Exams covered') && !str_contains($llms, 'How to prepare for physics'));
    check('without a logo there is no share picture', !str_contains($home, 'og:image') || (string)get_setting('brand_logo') !== '');

    Db::run("DELETE FROM app_settings WHERE setting_key = 'public_content'");
    settings_cache(true);
    if ((string)get_setting('installed_at') === '') {
        $orig = get('');
        check('cleared on a copy older than the installer: the original words again', str_contains($orig['body'], 'og-default.png') && str_contains($orig['body'], 'id="exams"'));
        check('and the exam page opens', get('exams')['code'] === 200);
    }
} finally {
    if ($before === null || $before === false) {
        Db::run("DELETE FROM app_settings WHERE setting_key = 'public_content'");
    } else {
        set_setting('public_content', (string)$before);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
