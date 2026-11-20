<?php
// Batch result sheet (lib/BatchSheet.php, admin/batch_sheet.php): ranks
// with ties, first or best sitting, section marks, who did not sit, the
// CSV, and no phone numbers. Makes its own batch, students, paper and
// sittings, and removes them.
//
//     php tools/test_batch_sheet.php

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
    return ['code' => (int)curl_getinfo($c, CURLINFO_HTTP_CODE), 'head' => substr($raw, 0, $hs), 'body' => substr($raw, $hs)];
}
function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }

$batchId = Db::insert('batches', ['name' => 'ZZ Sheet Batch']);
$patternId = Db::insert('exam_patterns', ['name' => 'ZZ Sheet Mock', 'mode' => 'mock', 'is_active' => 0]);
$secA = Db::insert('exam_sections', ['pattern_id' => $patternId, 'section_no' => 1, 'name' => 'ZZ Part A']);
$secB = Db::insert('exam_sections', ['pattern_id' => $patternId, 'section_no' => 2, 'name' => 'ZZ Part B']);
$qid = (int)Db::value('SELECT id FROM questions ORDER BY id LIMIT 1');
$qid2 = (int)Db::value('SELECT id FROM questions WHERE id > ? ORDER BY id LIMIT 1', [$qid]);
// The batch written as Student::save() writes it, so it is a membership too (migration 042).
$stu = static function (string $roll, string $name, string $phone) use (&$batchId): int { $id = Db::insert('students', ['roll_no' => $roll, 'name' => $name, 'phone' => $phone,
    'password_hash' => 'x', 'batch_id' => $batchId]); Batch::syncMain($id); return $id; };
$asha  = $stu('ZZ01', 'ZZ Asha', '9811100001');
$bina  = $stu('ZZ02', '=HYPERLINK("x")', '9811100002');
$chetan = $stu('ZZ03', 'ZZ Chetan', '9811100003');
$dev   = $stu('ZZ04', 'ZZ Dev', '9811100004');
$attempts = [];
$sit = static function (int $sid, string $name, float $score, string $start, float $a, float $b) use ($patternId, $secA, $secB, $qid, $qid2, &$attempts): void {
    $id = Db::insert('quiz_attempts', ['student_id' => $sid, 'student_name' => $name, 'mode' => 'mock', 'pattern_id' => $patternId,
        'status' => 'submitted', 'started_at' => $start, 'submitted_at' => date('Y-m-d H:i:s', strtotime($start) + 3600),
        'score' => $score, 'max_score' => 40, 'correct_count' => 5, 'wrong_count' => 2, 'attempted_count' => 7, 'total_questions' => 10]);
    $attempts[] = $id;
    Db::insert('attempt_questions', ['attempt_id' => $id, 'question_id' => $qid, 'section_id' => $secA, 'q_order' => 1]);
    Db::insert('attempt_questions', ['attempt_id' => $id, 'question_id' => $qid2, 'section_id' => $secB, 'q_order' => 2]);
    Db::insert('attempt_answers', ['attempt_id' => $id, 'question_id' => $qid, 'answer_value' => '1', 'marks_awarded' => $a, 'result' => 'correct']);
    Db::insert('attempt_answers', ['attempt_id' => $id, 'question_id' => $qid2, 'answer_value' => '2', 'marks_awarded' => $b, 'result' => 'correct']);
};
$sit($asha, 'ZZ Asha', 28, '2026-11-01 10:00:00', 20, 8);
$sit($bina, '=HYPERLINK("x")', 28, '2026-11-01 10:05:00', 16, 12);
$sit($chetan, 'ZZ Chetan', 12, '2026-11-01 10:10:00', 8, 4);
$sit($chetan, 'ZZ Chetan', 36, '2026-11-02 10:10:00', 20, 16);   // a retake

$pw = 'Zz#' . bin2hex(random_bytes(4));
$adminId = Db::insert('admin_users', ['username' => 'zz_sheet_admin', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ', 'role' => 'admin']);
$jar = tempnam(sys_get_temp_dir(), 'j');

try {
    $s = BatchSheet::build($patternId, $batchId, BatchSheet::FIRST);
    $order = array_map(static fn($r) => [$r['rank'], $r['roll_no']], $s['rows']);
    check('first sitting: equal scores share rank 1, the retake does not count', $order === [[1, 'ZZ02'], [1, 'ZZ01'], [3, 'ZZ03']], json_encode($order));
    check('section marks come from the sitting', ($s['rows'][1]['sections'][$secA] ?? null) === 20.0 && ($s['rows'][1]['sections'][$secB] ?? null) === 8.0, json_encode($s['rows'][1]['sections'] ?? null));
    check('who did not sit is listed', array_column($s['absent'], 'roll_no') === ['ZZ04'], json_encode($s['absent']));
    check('summary: 3 of 4 sat, highest 70%', $s['summary']['sat'] === 3 && $s['summary']['of'] === 4 && (float)$s['summary']['top_pct'] === 70.0, json_encode($s['summary']));

    $best = BatchSheet::build($patternId, $batchId, BatchSheet::BEST);
    check('best sitting: the retake puts Chetan first', ($best['rows'][0]['roll_no'] ?? '') === 'ZZ03' && (float)$best['rows'][0]['score'] === 36.0);

    $h = http($jar, 'login.php')['body'];
    http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => 'zz_sheet_admin', 'password' => $pw]);
    $r = http($jar, 'admin/batch_sheet.php?test=' . $patternId . '&batch=' . $batchId);
    $html = $r['body'];
    check('sheet page opens clean', $r['code'] === 200 && !preg_match('/<b>(Warning|Notice|Fatal error)<\/b>/', $html), (string)$r['code']);
    check('sheet shows the paper, sections and the absent student', str_contains($html, 'ZZ Sheet Mock') && str_contains($html, 'ZZ Part B') && str_contains($html, 'ZZ04 ZZ Dev'));
    check('a name is escaped on the page', str_contains($html, '=HYPERLINK(&quot;x&quot;)'));
    check('no phone number on the sheet', !str_contains($html, '9811100001'));
    $csv = http($jar, 'admin/batch_sheet.php?test=' . $patternId . '&batch=' . $batchId . '&export=csv');
    check('CSV downloads with the sections as columns', str_contains($csv['head'], 'text/csv') && str_contains($csv['body'], 'ZZ Part A') && str_contains($csv['body'], 'Absent,ZZ04'));
    check('a name that looks like a formula is defused in the CSV', str_contains($csv['body'], "'=HYPERLINK"));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    if ($attempts) {
        $in = implode(',', array_fill(0, count($attempts), '?'));
        Db::run("DELETE FROM attempt_answers WHERE attempt_id IN ($in)", $attempts);
        Db::run("DELETE FROM attempt_questions WHERE attempt_id IN ($in)", $attempts);
        Db::run("DELETE FROM quiz_attempts WHERE id IN ($in)", $attempts);
    }
    Db::run('DELETE FROM students WHERE batch_id = ?', [$batchId]);
    Db::run('DELETE FROM exam_sections WHERE pattern_id = ?', [$patternId]);
    Db::run('DELETE FROM exam_patterns WHERE id = ?', [$patternId]);
    Db::run('DELETE FROM batches WHERE id = ?', [$batchId]);
    Db::run('DELETE FROM admin_users WHERE id = ?', [$adminId]);
    Db::run("DELETE FROM login_attempts WHERE username = 'zz_sheet_admin'");
    @unlink($jar);
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
