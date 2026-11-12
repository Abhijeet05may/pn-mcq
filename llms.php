<?php

/**
 * llms.txt, served from here (see .htaccess): the homepage's own words
 * as plain Markdown, for AI assistants that read a site before quoting
 * it. Built from includes/home_content.php, so it can never say
 * something the homepage does not.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/config.php';

$brand = brand_name();
$questions = 0;
$chapters = 0;
try {
    $row = Db::one(
        "SELECT COUNT(DISTINCT c.id) AS chapters, COUNT(q.id) AS questions
           FROM chapters c JOIN questions q ON q.chapter_id = c.id AND q.is_active = 1
          WHERE c.is_visible = 1"
    );
    $questions = (int)($row['questions'] ?? 0);
    $chapters = (int)($row['chapters'] ?? 0);
} catch (Throwable $e) {
    error_log('llms.txt counts: ' . $e->getMessage());
}

$phone = trim((string)get_setting('contact_phone'));
$email = trim((string)get_setting('contact_email'));
$build = require __DIR__ . '/includes/home_content.php';
$c = $build([
    'brand'         => $brand,
    'loginMode'     => Student::loginMode(),
    'guestVerify'   => Student::guestMustVerify(),
    'showResult'    => get_setting('show_result_to_student') === '1',
    'showSolutions' => get_setting('show_solutions_after') === '1',
    'ai'            => Ai::enabled(),
    'leaderboard'   => StudentStats::leaderboardOn(),
    'phone'         => $phone,
    'email'         => $email,
    'whatsapp'      => preg_replace('/\D+/', '', (string)get_setting('contact_whatsapp')),
]);
$fill = static fn(string $s): string => strtr($s, [
    '{brand}' => $brand, '{questions}' => number_format($questions),
    '{chapters}' => (string)$chapters, '{mocks}' => '',
]);

header('Content-Type: text/plain; charset=utf-8');

$home = public_url('');
$out = [];
$out[] = '# ' . $brand;
$out[] = '';
$out[] = '> ' . $fill($c['summary']['text']);
$out[] = '';
$out[] = 'Homepage: ' . $home;
$out[] = 'Last updated: ' . $c['updated'];
$out[] = '';
$out[] = '## ' . $fill($c['steps']['title']);
$out[] = '';
foreach ($c['steps']['items'] as $i => [$title, $text]) {
    $out[] = ($i + 1) . '. ' . $fill($title) . ': ' . $fill($text);
}
$out[] = '';
$out[] = '## ' . $fill($c['features']['title']);
$out[] = '';
foreach ($c['features']['items'] as [, $title, $text]) {
    $out[] = '- ' . $fill($title) . ': ' . $fill($text);
}
$out[] = '';
$out[] = '## ' . $fill($c['exams']['title']);
$out[] = '';
foreach ($c['exams']['items'] as $ex) {
    $chips = implode(', ', array_map(static fn($ch) => $ch[0] . ' ' . $ch[1], $ex['chips']));
    $out[] = '- ' . $ex['name'] . ' (' . $fill($ex['tag']) . '; ' . $chips . '): ' . $fill($ex['summary']);
}
$out[] = '- More: ' . $home . '#exams';
$out[] = '';
foreach ($c['sections'] as $id => $s) {
    $out[] = '## ' . $fill($s['title']);
    $out[] = '';
    $out[] = $fill($s['lead']);
    $out[] = '';
    $out[] = '- More: ' . $home . '#' . $id;
    $out[] = '';
}
$out[] = '## ' . $fill($c['guide']['title']);
$out[] = '';
$out[] = $fill($c['guide']['lead']);
$out[] = '';
foreach ($c['guide']['items'] as $i => [$title]) {
    $out[] = ($i + 1) . '. ' . $fill($title);
}
$out[] = '- More: ' . $home . '#guide';
$out[] = '';
$out[] = '## Frequently asked questions';
$out[] = '';
foreach ($c['faq'] as [$q, $a]) {
    $out[] = '### ' . $fill($q);
    $out[] = '';
    $out[] = $fill($a);
    $out[] = '';
}
$out[] = '## About';
$out[] = '';
$out[] = $fill($c['about']['text']);
if ($phone !== '') {
    $out[] = '- Phone: ' . $phone;
}
if ($email !== '') {
    $out[] = '- Email: ' . $email;
}

echo implode("\n", $out) . "\n";
