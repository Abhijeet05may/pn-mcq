<?php
// Which options students chose (lib/OptionStats.php) and the Reports page
// that shows it: a question whose key most students disagree with is
// listed; one where the key wins is not; numbers and order are right.
// Makes its own chapter, questions, attempts and admin, and removes them.
//
//     php tools/test_option_stats.php

declare(strict_types=1);

require __DIR__ . '/../config/config.php';

const BASE = 'http://localhost/pn-mcq/';
$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' — ' . substr($detail, 0, 300)) . "\n";
}
function http(string $jar, string $path, ?array $post = null): array
{
    $c = curl_init(BASE . $path);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => true]);
    if ($post !== null) { curl_setopt($c, CURLOPT_POST, true); curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post)); }
    $raw = (string)curl_exec($c);
    $hs = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);
    return ['code' => (int)curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => substr($raw, $hs)];
}
function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }

$cat = (string)Db::value('SELECT category FROM chapters ORDER BY id LIMIT 1');
$chapterId = Db::insert('chapters', ['name' => 'ZZ option stats', 'category' => $cat, 'is_visible' => 0]);
$mk = static fn(string $text, string $type, string $key) => Question::save([
    'question_type' => $type, 'question' => $text, 'category' => $cat, 'chapter_id' => $chapterId,
    'option1' => 'one', 'option2' => 'two', 'option3' => 'three', 'option4' => 'four',
    'correct_options' => $type === 'numerical' ? '' : $key, 'numerical_answer' => $type === 'numerical' ? $key : null,
    'difficulty' => 'easy', 'is_active' => 0,
]);
$qWrongKey = $mk('ZZ OS: key says (b), most choose (c).', 'single', '2');
$qFine     = $mk('ZZ OS: key says (a), most choose (a).', 'single', '1');
$qMulti    = $mk('ZZ OS: one or more correct.', 'multiple', '1,3');

$pw = 'Zz#' . bin2hex(random_bytes(4));
$adminId = Db::insert('admin_users', ['username' => 'zz_os_admin', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ', 'role' => 'admin']);

// Six papers. Answers per question, one per paper.
$answers = [
    $qWrongKey => ['3', '3', '3', '3', '2', '1'],
    $qFine     => ['1', '1', '1', '2', '3', ''],
    $qMulti    => ['3,1', '1,3', '1', '1,3', '2', '1, 3'],
];
$attempts = [];
for ($i = 0; $i < 6; $i++) {
    $aid = Db::insert('quiz_attempts', ['student_name' => 'ZZ OS student ' . $i, 'status' => 'submitted',
        'submitted_at' => date('Y-m-d H:i:s'), 'mode' => 'practice', 'chapter_id' => $chapterId]);
    $attempts[] = $aid;
    foreach ($answers as $qid => $list) {
        Db::insert('attempt_answers', ['attempt_id' => $aid, 'question_id' => $qid, 'answer_value' => $list[$i] === '' ? null : $list[$i],
            'result' => $list[$i] === '' ? 'unattempted' : 'wrong']);
    }
}
$jar = tempnam(sys_get_temp_dir(), 'j');

try {
    $where = "a.status <> 'in_progress' AND a.chapter_id = ?";
    $params = [$chapterId];

    $c = OptionStats::forQuestions([$qWrongKey, $qFine, $qMulti], $where, $params);
    $counts = $c[$qWrongKey]['counts'] ?? [];
    $sorted = $counts;
    ksort($sorted);
    check('choices counted per option, most chosen first', $sorted == [1 => 1, 2 => 1, 3 => 4] && array_key_first($counts) === 3 && $c[$qWrongKey]['answered'] === 6, json_encode($c[$qWrongKey] ?? null));
    check('a blank answer is not counted as a choice', ($c[$qFine]['answered'] ?? 0) === 5);
    check('"3,1", "1,3" and "1, 3" are the same choice', ($c[$qMulti]['counts']['1,3'] ?? 0) === 4, json_encode($c[$qMulti] ?? null));

    $s = OptionStats::suspectKeys($where, $params);
    $ids = array_map('intval', array_column($s, 'id'));
    check('the question most students answer against the key is listed', in_array($qWrongKey, $ids, true), json_encode($ids));
    check('a question where the key wins is not', !in_array($qFine, $ids, true));
    check('a multiple-correct question is left to the teacher', !in_array($qMulti, $ids, true));
    $row = $s[array_search($qWrongKey, $ids, true)] ?? [];
    check('its numbers: 6 answered, 1 chose the key, 4 chose (c)', ($row['answered'] ?? 0) === 6 && ($row['key_count'] ?? 0) === 1 && ($row['top'] ?? '') === '3' && ($row['top_count'] ?? 0) === 4, json_encode($row));

    $h = http($jar, 'login.php')['body'];
    http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => 'zz_os_admin', 'password' => $pw]);
    $r = http($jar, 'admin/reports.php?mode=practice&chapter_id=' . $chapterId);
    $html = $r['body'];
    check('reports page opens clean', $r['code'] === 200 && !preg_match('/<b>(Warning|Notice|Fatal error)<\/b>/', $html), (string)$r['code']);
    check('the "Answer key worth checking" panel lists it', str_contains($html, 'Answer key worth checking') && str_contains($html, '#' . $qWrongKey) && str_contains($html, '(c) 67%'));
    check('the hardest list shows the choices with the key ticked', str_contains($html, 'class="option-spread"') && str_contains($html, '(b) 17% ✓'));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    $in = implode(',', array_fill(0, count($attempts), '?'));
    if ($attempts) {
        Db::run("DELETE FROM attempt_answers WHERE attempt_id IN ($in)", $attempts);
        Db::run("DELETE FROM quiz_attempts WHERE id IN ($in)", $attempts);
    }
    Db::run('DELETE FROM questions WHERE chapter_id = ?', [$chapterId]);
    Db::run('DELETE FROM chapters WHERE id = ?', [$chapterId]);
    Db::run('DELETE FROM admin_users WHERE id = ?', [$adminId]);
    Db::run("DELETE FROM login_attempts WHERE username = 'zz_os_admin'");
    @unlink($jar);
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
