<?php
// The Word import with pictures and tables, end to end over HTTP: upload
// the fixtures, read the preview, add a picture from the preview, commit,
// and check what reached the bank. Cleans up after itself.
//     php tools/test_import_http.php
require __DIR__ . '/../config/config.php';
const BASE = 'http://localhost/pn-mcq/';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "  -- $detail") . "\n";
}
function http(string $jar, string $path, ?array $post = null, bool $multipart = false): array
{
    $c = curl_init(BASE . $path);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 120]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, true);
        curl_setopt($c, CURLOPT_POSTFIELDS, $multipart ? $post : http_build_query($post));
    }
    $raw = (string)curl_exec($c);
    $hs = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);
    $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
    curl_close($c);
    preg_match('/^Location:\s*(.+)$/mi', substr($raw, 0, $hs), $m);
    return ['code' => $code, 'loc' => trim($m[1] ?? ''), 'body' => substr($raw, $hs)];
}
function csrf(string $html): string { preg_match('/name="_csrf" value="([^"]+)"/', $html, $m); return $m[1] ?? ''; }
function clean(string $html): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught /i', $html); }

$cat = (string)Db::value('SELECT category FROM chapters ORDER BY id LIMIT 1');
$chapterId = Db::insert('chapters', ['name' => 'ZZ import test', 'category' => $cat, 'is_visible' => 0]);
$dppChapterId = Db::insert('chapters', ['name' => 'ZZ dpp import test', 'category' => $cat, 'is_visible' => 0]);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staffId = Db::insert('admin_users', ['username' => 'zz_import', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ', 'role' => 'editor']);
$jar = tempnam(sys_get_temp_dir(), 'j');
$edited = null;

try {
    $h = http($jar, 'login.php')['body'];
    http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => 'zz_import', 'password' => $pw]);
    $h = http($jar, 'qbank/bulk_upload.php')['body'];
    $r = http($jar, 'qbank/bulk_upload.php', [
        '_csrf' => csrf($h), 'chapter_id' => $chapterId, 'difficulty' => 'easy', 'numerical_tolerance' => '0.01',
        'paper' => new CURLFile(__DIR__ . '/fixtures/paper.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'paper.docx'),
        'key' => new CURLFile(__DIR__ . '/fixtures/key.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'key.docx'),
    ], true);
    check('upload goes to the preview', str_contains($r['loc'], 'bulk_preview.php'), $r['loc'] . ' ' . substr(strip_tags($r['body']), 0, 200));

    $p = http($jar, 'qbank/bulk_preview.php');
    $html = $p['body'];
    check('preview opens clean', $p['code'] === 200 && clean($html));
    // q2, q3 (question and solution), q5 and q7.
    check('"With tables" tab counts 4 questions', preg_match('/With tables \((\d+)\)/', $html, $m) && (int)$m[1] === 4, $m[0] ?? '');
    check('"Options unreadable" and "Duplicates" tabs render, both empty for this fixture',
        str_contains($html, 'Options unreadable (0)') && str_contains($html, 'Duplicates (0)'), $html);
    check('"Answer key problems" tab renders, empty when every question has its answer', str_contains($html, 'Answer key problems (0)'));
    check('"Mixed text + images" marks q1 and q8', substr_count($html, '>Mixed text + images</span>') === 2);
    check('editor buttons wired for the import', str_contains($html, 'data-target="import"') && str_contains($html, 'rich-editor.js'));
    check('nested table flagged on its card', str_contains($html, 'table inside a table'));

    // A picture added from the preview goes into this import's staging.
    $png = tempnam(sys_get_temp_dir(), 'p') . '.png';
    file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
    $up = json_decode(http($jar, 'qbank/rich_image.php', ['_csrf' => csrf($html), 'kind' => 'question', 'target' => 'import',
        'file' => new CURLFile($png, 'image/png', 'evil.php.png')], true)['body'], true);
    $token = $_SESSION['bulk_import']['stageToken'] ?? null;
    check('picture uploaded to staging with our own name', ($up['ok'] ?? false) && preg_match('#^uploads/temp/[a-f0-9]{16}/[a-f0-9]{16}\.png$#', $up['path']), json_encode($up));
    $bad = json_decode(http($jar, 'qbank/rich_image.php', ['_csrf' => 'x', 'file' => new CURLFile($png, 'image/png', 'x.png')], true)['body'], true);
    check('upload refuses a wrong CSRF token', ($bad['ok'] ?? true) === false);

    // Commit with an edit: the new picture placed in question 6, and a
    // forged marker pointing outside this import's staging.
    $edits = [5 => ['question' => "Which is a vector quantity?\n[[img:" . $up['path'] . "]]"],
              6 => ['question' => "Read the nested table and answer.\n[[img:uploads/temp/0000000000000000/aaaaaaaaaaaaaaaa.png]]"]];
    $r = http($jar, 'qbank/bulk_commit.php', ['_csrf' => csrf($html), 'edits' => json_encode($edits), 'file_count' => '0', 'form_complete' => '1']);
    check('commit redirects to the question list', str_contains($r['loc'], 'questions.php'), $r['loc']);
    $rows = Db::all('SELECT * FROM questions WHERE chapter_id = ? ORDER BY id', [$chapterId]);
    check('11 questions imported', count($rows) === 11, (string)count($rows));
    $byStart = [];
    foreach ($rows as $row) { $byStart[substr(RichText::plain($row['question']), 0, 12)] = $row; }

    $all = [];
    foreach ($rows as $row) {
        foreach (array_merge(RichText::images($row['question']), RichText::images($row['solution'])) as $mk) { $all[] = $mk['path']; }
    }
    check('every marker now points into uploads/questions or uploads/solutions', $all && !array_filter($all, static fn($x) => !preg_match('#^uploads/(questions|solutions)/#', $x)), implode(', ', $all));
    check('every marker file exists', !array_filter($all, static fn($x) => !is_file(APP_ROOT . '/' . $x)));
    $q1 = $byStart['A car accele'] ?? null;
    check('q1 solution pictures moved to uploads/solutions, order kept', $q1 && preg_match('#First.*\[\[img:uploads/solutions/[^\]]+\]\].*Then the graph.*\[\[img:uploads/solutions/[^\]]+\]\].*So the answer#s', $q1['solution']) === 1, $q1['solution'] ?? '');
    $q6 = $byStart['Which is a v'] ?? null;
    check('picture added in the preview reached the bank', $q6 && preg_match('#\[\[img:uploads/questions/\d{8}_[a-f0-9]{16}\.png\]\]#', $q6['question']) === 1, $q6['question'] ?? '');
    $q7 = $byStart['Read the nes'] ?? null;
    check('forged marker outside this import was dropped and the question hidden', $q7 && !str_contains($q7['question'], '0000000000000000') && (int)$q7['is_active'] === 0, json_encode([$q7['question'] ?? '', $q7['is_active'] ?? '']));
    $q2 = $byStart['Use the data'] ?? null;
    check('table stored clean with its spans', $q2 && str_contains($q2['question'], 'rowspan="2"') && str_contains($q2['question'], 'colspan="3"'));
    check('fingerprint ignores picture names', $q6 && $q6['fingerprint'] === question_fingerprint('Which is a vector quantity?'));
    check('source docx', $q2 && $q2['source'] === 'docx');
    check('staging folder removed', $token === null || !is_dir(UPLOAD_DIR . '/temp/' . $token));

    // The editor shows it all, and the student pages render it.
    $e = http($jar, 'qbank/question_edit.php?id=' . $q1['id'])['body'];
    check('editor opens with the picture tools', clean($e) && str_contains($e, 'rich-editor') && str_contains($e, 'rich_image.php'));
    $up2 = json_decode(http($jar, 'qbank/rich_image.php', ['_csrf' => csrf($e), 'kind' => 'solution', 'file' => new CURLFile($png, 'image/png', 'x.png')], true)['body'], true);
    check('editor upload goes straight to uploads/solutions', ($up2['ok'] ?? false) && str_starts_with($up2['path'], 'uploads/solutions/'), json_encode($up2));
    $edited = $up2['path'] ?? null;
    $r = http($jar, 'qbank/question_edit.php?id=' . $q1['id'], ['_csrf' => csrf($e), 'question_type' => 'single', 'question' => $q1['question'],
        'option1' => $q1['option1'], 'option2' => $q1['option2'], 'option3' => $q1['option3'], 'option4' => $q1['option4'], 'correct_options' => ['2'],
        'solution' => $q1['solution'] . "\n[[img:" . $edited . "|w=50]]", 'chapter_id' => $chapterId, 'category' => $cat, 'difficulty' => 'easy', 'is_active' => '1']);
    check('editor saves a solution with a third picture', $r['code'] === 302 && str_contains((string)Db::value('SELECT solution FROM questions WHERE id = ?', [$q1['id']]), '|w=50]]'), $r['code'] . ' ' . substr(strip_tags($r['body']), 0, 300));
    $r = http($jar, 'qbank/question_edit.php?id=' . $q1['id'], ['_csrf' => csrf($e), 'question_type' => 'single', 'question' => $q1['question'] . "\n[[img:uploads/questions/missing_file.png]]",
        'option1' => $q1['option1'], 'option2' => $q1['option2'], 'option3' => $q1['option3'], 'option4' => $q1['option4'], 'correct_options' => ['2'],
        'solution' => $q1['solution'], 'chapter_id' => $chapterId, 'category' => $cat, 'difficulty' => 'easy', 'is_active' => '1']);
    check('editor refuses a marker to a missing picture', $r['code'] === 200 && str_contains($r['body'], 'Picture missing'), substr(strip_tags($r['body']), 0, 200));
    $list = http($jar, 'qbank/questions.php?chapter_id=' . $chapterId)['body'];
    check('question list shows no raw markers', clean($list) && !str_contains($list, '[[img:') && !str_contains($list, '[[table]]'));

    // ---- a DPP-layout pair: the paper and the key as tables, no Word numbering
    $h = http($jar, 'qbank/bulk_upload.php')['body'];
    $r = http($jar, 'qbank/bulk_upload.php', [
        '_csrf' => csrf($h), 'chapter_id' => $dppChapterId, 'difficulty' => 'easy', 'numerical_tolerance' => '0.01',
        'paper' => new CURLFile(__DIR__ . '/fixtures/dpp_paper.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'dpp_paper.docx'),
        'key' => new CURLFile(__DIR__ . '/fixtures/dpp_key.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'dpp_key.docx'),
    ], true);
    check('dpp: upload goes to the preview', str_contains($r['loc'], 'bulk_preview.php'), $r['loc'] . ' ' . substr(strip_tags($r['body']), 0, 200));
    $dppHtml = http($jar, 'qbank/bulk_preview.php')['body'];
    check('dpp: preview shows all 5, one needing a look (key and solution disagree)', clean($dppHtml)
        && str_contains($dppHtml, 'All (5)') && str_contains($dppHtml, 'Needs a look (1)') && str_contains($dppHtml, 'starts with (d)'),
        preg_match('/All \(\d+\).{0,200}/s', $dppHtml, $mm) ? $mm[0] : substr(strip_tags($dppHtml), 0, 300));
    check('dpp: the table-and-solution disagreement is listed under Answer key problems', str_contains($dppHtml, 'Answer key problems (1)'));
    $r = http($jar, 'qbank/bulk_commit.php', ['_csrf' => csrf($dppHtml), 'edits' => '{}', 'file_count' => '0', 'form_complete' => '1']);
    check('dpp: commit redirects to the question list', str_contains($r['loc'], 'questions.php'), $r['loc']);
    $dppRows = Db::all('SELECT * FROM questions WHERE chapter_id = ? ORDER BY id', [$dppChapterId]);
    check('dpp: 5 questions imported with the keys from the answer-key table', count($dppRows) === 5
        && array_column($dppRows, 'correct_options') === ['2', '3', '1', '3', '3'], json_encode(array_column($dppRows, 'correct_options')));
    $fileOk = static fn(?string $p): bool => $p !== null && $p !== '' && !str_starts_with($p, 'uploads/temp/') && is_file(APP_ROOT . '/' . $p);
    $opt = $dppRows[2] ?? [];
    check('dpp: picture options moved out of staging into the bank', $fileOk($opt['option1_image'] ?? null) && $fileOk($opt['option4_image'] ?? null),
        json_encode([$opt['option1_image'] ?? null, $opt['option4_image'] ?? null]));
    $dppMarks = array_merge(RichText::images($dppRows[1]['question'] ?? ''), RichText::images($dppRows[1]['solution'] ?? ''));
    check('dpp: pictures in the question and the solution moved into the bank', count($dppMarks) === 2
        && !array_filter($dppMarks, static fn($m) => !RichText::pathOk($m['path']) || str_starts_with($m['path'], 'uploads/temp/')), json_encode($dppMarks));

    // ---- a key two answers short: the last two questions find no answer
    $h = http($jar, 'qbank/bulk_upload.php')['body'];
    $r = http($jar, 'qbank/bulk_upload.php', [
        '_csrf' => csrf($h), 'chapter_id' => $dppChapterId, 'difficulty' => 'easy', 'numerical_tolerance' => '0.01',
        'paper' => new CURLFile(__DIR__ . '/fixtures/paper.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'paper.docx'),
        'key' => new CURLFile(__DIR__ . '/fixtures/key_short.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'key_short.docx'),
    ], true);
    $shortHtml = http($jar, 'qbank/bulk_preview.php')['body'];
    check('short key: "Answer key problems (2)" and exactly two cards in that tab', clean($shortHtml)
        && str_contains($shortHtml, 'Answer key problems (2)') && substr_count($shortHtml, 'data-key-problem="1"') === 2
        && substr_count($shortHtml, 'No answer found at this position in the key.') === 2,
        preg_match('/Answer key problems \(\d+\)/', $shortHtml, $mm) ? $mm[0] : substr(strip_tags($shortHtml), 0, 300));
    check('short key: the tab opens on its own from the address', str_contains(http($jar, 'qbank/bulk_preview.php?filter=key_problem')['body'], 'data-filter="key_problem" class="btn js-preview-tab btn-primary"'));
    http($jar, 'qbank/bulk_upload_cancel.php', ['_csrf' => csrf($shortHtml)]);
    check('short key: cancelled, nothing imported', (int)Db::value('SELECT COUNT(*) FROM questions WHERE chapter_id = ?', [$dppChapterId]) === 5);
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ([$chapterId, $dppChapterId] as $chId) {
        foreach (Db::all('SELECT question, solution, image, solution_image,
                                 option1_image, option2_image, option3_image, option4_image, option5_image, option6_image
                          FROM questions WHERE chapter_id = ?', [$chId]) as $row) {
            foreach (array_merge(RichText::images($row['question']), RichText::images($row['solution'])) as $mk) { @unlink(APP_ROOT . '/' . $mk['path']); }
            foreach ([$row['image'], $row['solution_image'], $row['option1_image'], $row['option2_image'],
                      $row['option3_image'], $row['option4_image'], $row['option5_image'], $row['option6_image']] as $f) {
                if ($f) @unlink(APP_ROOT . '/' . $f);
            }
        }
        Db::run('DELETE FROM questions WHERE chapter_id = ?', [$chId]);
        Db::run('DELETE FROM import_batches WHERE chapter_id = ?', [$chId]);
        Db::run('DELETE FROM chapters WHERE id = ?', [$chId]);
    }
    if ($edited) @unlink(APP_ROOT . '/' . $edited);
    Db::run('DELETE FROM admin_users WHERE id = ?', [$staffId]);
    Db::run("DELETE FROM login_attempts WHERE username = 'zz_import'");
    echo "\ncleaned up\n";
}
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
