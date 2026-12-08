<?php
// The AI generator and AI review, redesigned (1.102.0). The generator: a band
// (today, waiting, runs not finished), the run in hand with the form folded
// behind "Start another run", the form in three steps (type cards, level
// buttons, "More choices" folded) beside a one-sentence summary, and the runs
// list. AI review: tabs with counts, a verdict line on each card, the key and
// the reviewer's other pick marked on the options, a "Look at" box.
// Field names and endpoints are unchanged. Makes its own chapter, runs, drafts
// and editor; writes no AI call; removes all of it afterwards.
//     php tools/test_ai_pages.php
require __DIR__ . '/../config/config.php';
const BASE = 'http://localhost/pn-mcq/';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "  -- $detail") . "\n";
}
function http(string $jar, string $path, ?array $post = null): array
{
    $c = curl_init(BASE . $path);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 120]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, true);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $raw = (string)curl_exec($c);
    $hs = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);
    $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
    curl_close($c);
    preg_match('/^Location:\s*(.+)$/mi', substr($raw, 0, $hs), $m);
    return ['code' => $code, 'loc' => trim($m[1] ?? ''), 'body' => substr($raw, $hs)];
}
function csrf(string $html): string { preg_match('/name="_csrf" value="([^"]+)"/', $html, $m); return $m[1] ?? ''; }
function clean(string $html): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught |Something went wrong/i', $html); }
/** One review card's markup, by draft id. */
function card(string $html, int $id): string
{
    $at = strpos($html, '<article class="panel ar-card" id="g-' . $id . '"');
    return $at === false ? '' : substr($html, $at, (int)strpos($html, '</article>', $at) - $at);
}
function ids_unique(string $html): array
{
    preg_match_all('/\bid="([^"]+)"/', $html, $m);
    return array_keys(array_filter(array_count_values($m[1]), static fn(int $k): bool => $k > 1));
}

// --- the stylesheet and the pages keep to the tokens ---------------------
$css = (string)file_get_contents(APP_ROOT . '/assets/css/admin.css');
$from = strpos($css, 'AI question generator (qbank/ai_generate.php), 1.102.0');
$to = strpos($css, '/* Timetable (admin/timetable.php)');
$aiCss = $from !== false && $to !== false && $to > $from ? substr($css, $from, $to - $from) : '';
check('the AI pages have their own styles', $aiCss !== '' && str_contains($aiCss, '.ag-band') && str_contains($aiCss, '.gen-card')
    && str_contains($aiCss, '.runs-saved') && str_contains($aiCss, '.ar-verdict') && str_contains($aiCss, '.ar-look'));
check('the styles use tokens, no colour written in', $aiCss !== '' && !preg_match('/#[0-9a-f]{3,8}\b|rgba?\(|hsla?\(/i', $aiCss));
$files = ['qbank/ai_generate.php', 'qbank/ai_review.php', 'includes/ai_gen_form.php', 'includes/ai_runs_table.php'];
$inline = [];
foreach ($files as $file) {
    $src = (string)file_get_contents(APP_ROOT . '/' . $file);
    if (str_contains($src, '<style') || preg_match('/style="(?!width: <\?=)[^"]*"/', $src)) $inline[] = $file;
}
check('no style block or inline style but a bar\'s width', $inline === [], implode(', ', $inline));
$hg = json_encode(Help::forPage('qbank/ai_generate.php'));
$hr = json_encode(Help::forPage('qbank/ai_review.php'));
check('the generator\'s help names the band, the cards and "Start another run"', str_contains($hg, 'daily limit') && str_contains($hg, 'six cards')
    && str_contains($hg, 'More choices') && str_contains($hg, 'Start another run') && str_contains($hg, 'Resume'));
check('the review\'s help names the verdict, "Look at" and "Write more with AI"', str_contains($hr, 'verdict') && str_contains($hr, 'Look at')
    && str_contains($hr, 'Write more with AI') && str_contains($hr, 'Approve ticked'));

$keep = [];
foreach (['aigen_enabled', 'aigen_daily_limit'] as $k) $keep[$k] = get_setting($k);
$cat = (string)Db::value('SELECT category FROM chapters ORDER BY id LIMIT 1');
$chapterId = Db::insert('chapters', ['name' => 'ZZ AI pages test', 'category' => $cat, 'is_visible' => 0]);
$tag = bin2hex(random_bytes(3));
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staffId = Db::insert('admin_users', ['username' => "zz_aip_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ', 'role' => 'editor']);
$jar = tempnam(sys_get_temp_dir(), 'j');

try {
    set_setting('aigen_enabled', '1');
    set_setting('aigen_daily_limit', '500');
    $runDone = Db::insert('ai_generation_runs', ['chapter_id' => $chapterId, 'chapter_ids' => (string)$chapterId, 'question_type' => 'single', 'difficulty' => 'medium',
        'requested_count' => 4, 'saved_count' => 3, 'duplicate_count' => 1, 'failed_count' => 1, 'gen_provider' => 'gemini', 'review_provider' => 'claude',
        'status' => 'done', 'finished_at' => date('Y-m-d H:i:s')]);
    $runOpen = Db::insert('ai_generation_runs', ['chapter_id' => $chapterId, 'chapter_ids' => (string)$chapterId, 'question_type' => 'mix', 'difficulty' => 'hard',
        'requested_count' => 5, 'saved_count' => 3, 'gen_provider' => 'gemini', 'review_provider' => 'claude', 'status' => 'running']);
    $base = ['chapter_id' => $chapterId, 'category' => $cat, 'question_type' => 'single', 'difficulty' => 'medium',
        'option1' => 'One', 'option2' => 'Two', 'option3' => 'Three', 'option4' => 'Four', 'solution' => 'Worked out step by step.'];
    $d = [];
    foreach ([
        'pass'  => ['run_id' => $runDone, 'question' => 'ZZ draft that passed.', 'correct_options' => '2', 'review_answer' => '2', 'review_agrees' => 1, 'review_status' => 'pass', 'status' => 'draft'],
        'fixed' => ['run_id' => $runDone, 'question' => 'ZZ draft the reviewer tidied.', 'correct_options' => '1', 'review_answer' => '1', 'review_agrees' => 1, 'review_status' => 'fixed', 'status' => 'draft',
                    'review_fixes' => json_encode(['question' => ['4 m/s', '$4\,\text{m/s}$']])],
        'num'   => ['run_id' => $runDone, 'question_type' => 'numerical', 'question' => 'ZZ numerical draft.', 'option1' => null, 'option2' => null, 'option3' => null, 'option4' => null,
                    'correct_options' => null, 'numerical_answer' => 4, 'numerical_tolerance' => 0.1, 'review_answer' => '4', 'review_agrees' => 1, 'review_status' => 'pass', 'status' => 'draft'],
        'dis'   => ['run_id' => $runOpen, 'question' => 'ZZ draft the AIs disagree on.', 'correct_options' => '3', 'review_answer' => '2', 'review_agrees' => 0, 'review_status' => 'problem',
                    'status' => 'needs_attention', 'review_suggested_difficulty' => 'easy',
                    'review_issues' => json_encode([['type' => 'answer', 'detail' => 'The speed is option (b), not (c).']])],
        'err'   => ['run_id' => $runOpen, 'question' => 'ZZ draft the reviewer never answered.', 'correct_options' => '1', 'review_status' => 'error', 'status' => 'needs_attention'],
        'wait'  => ['run_id' => $runOpen, 'question' => 'ZZ draft not checked yet.', 'correct_options' => '4', 'review_status' => 'pending', 'status' => 'draft'],
    ] as $k => $row) {
        $d[$k] = Db::insert('ai_gen_questions', array_merge($base, $row));
    }

    $h = http($jar, 'login.php')['body'];
    http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_aip_$tag", 'password' => $pw]);

    // ---- the generator, no run in hand --------------------------------------
    $g = http($jar, 'qbank/ai_generate.php');
    $html = $g['body'];
    check('the generator opens clean', $g['code'] === 200 && clean($html), (string)$g['code']);
    check('the band: today, waiting for review, runs not finished', str_contains($html, '<section class="ag-band"') && str_contains($html, 'Written today')
        && str_contains($html, ' of 500</span>') && (bool)preg_match('#<a class="ag-band-item ag-band-link is-due" href="ai_review.php">#', $html)
        && str_contains($html, 'href="ai_generate.php?rs=running#runs"') && str_contains($html, 'Runs not finished'));
    check('the band names who writes and who checks', str_contains($html, 'class="ag-band-models"') && str_contains($html, 'Written by <b>') && str_contains($html, 'checked by <b>'));
    check('no run card and no fold without a run', !str_contains($html, 'id="run-panel"') && !str_contains($html, 'id="new-run"'));
    check('the form keeps its id, action and token', (bool)preg_match('#<form method="post" id="gen-form" class="gen-layout">#', $html)
        && str_contains($html, 'name="action" value="start"') && csrf($html) !== '');
    check('the test chapter is offered, with nothing in the bank yet', (bool)preg_match('#<input type="checkbox" name="chapter_ids\[\]" value="' . $chapterId . '"\s*>\s*<span class="gen-ch-name">ZZ AI pages test</span>\s*<span class="gen-levels is-empty">Nothing in the bank yet</span>#', $html));
    check('topics wait until a chapter is ticked', str_contains($html, '<div class="form-group" id="g-tp-wrap" hidden>') && str_contains($html, 'id="g-topics"'));
    preg_match_all('#<input type="radio" name="difficulty" value="([a-z]+)"#', $html, $lv);
    check('level is four buttons', $lv[1] === ['easy', 'medium', 'hard', 'mix'], implode(',', $lv[1]));
    preg_match_all('#<input type="radio" name="question_type" value="([a-z]+)" data-sum="[^"]+"#', $html, $ty);
    check('type is six cards', $ty[1] === ['single', 'multiple', 'numerical', 'passage', 'table', 'mix'], implode(',', $ty[1]));
    check('one correct option is picked to begin with', (bool)preg_match('#name="question_type" value="single" data-sum="[^"]+" checked#', $html));
    preg_match_all('#<input type="radio" name="figures" value="([a-z_]+)"#', $html, $fg);
    check('figures are cards under "More choices", folded', $fg[1] === array_keys(AiGenerator::FIGURE_CHOICES)
        && (bool)preg_match('#<details class="panel gen-step gen-more"\s*>#', $html) && str_contains($html, '<span>More choices</span>'), implode(',', $fg[1]));
    check('the count and the extra instruction keep their names', str_contains($html, 'id="g-count" name="count"') && str_contains($html, 'id="g-extra" name="extra"'));
    check('the summary sentence and Generate', str_contains($html, '<p class="gen-sum-line" id="s-line" aria-live="polite">') && str_contains($html, 'id="gen-submit"')
        && str_contains($html, '>Generate questions</button>'));
    check('today and the models are not said twice on this page', !str_contains($html, 'id="gen-today"') && !str_contains($html, 'class="gen-models"'));
    check('the runs list with the month\'s cost', str_contains($html, '<section class="panel" id="runs">') && str_contains($html, 'spent in the last 30 days'));
    check('no id is used twice on the generator', ids_unique($html) === [], implode(', ', ids_unique($html)));

    // The runs list.
    $rowDone = preg_match('#<td class="runs-id">\s*<span class="cell-main">\#' . $runDone . '</span>.*?</tr>#s', $html, $rm) ? $rm[0] : '';
    check('a done run: "3 of 4 saved", chips for the skipped and failed, Done', $rowDone !== '' && str_contains($rowDone, '<span class="runs-saved"><b>3</b> of 4 saved</span>')
        && str_contains($rowDone, '1 duplicate skipped') && str_contains($rowDone, '<span class="runs-chip is-warn">1 failed</span>')
        && str_contains($rowDone, '<span class="pill pill-ok">Done</span>') && str_contains($rowDone, 'ai_review.php?run=' . $runDone . '">Review</a>'), substr($rowDone, 0, 200));
    $rowOpen = preg_match('#<td class="runs-id">\s*<span class="cell-main">\#' . $runOpen . '</span>.*?</tr>#s', $html, $rm) ? $rm[0] : '';
    check('a running run says "Not finished" and offers Resume', $rowOpen !== '' && str_contains($rowOpen, 'Not finished') && str_contains($rowOpen, 'Resume'), substr($rowOpen, 0, 200));
    check('the runs tabs say "Not finished"', (bool)preg_match('#<a class="runs-tab[^"]*" href="[^"]*rs=running[^"]*"[^>]*>Not finished <b>\d+</b></a>#', $html));

    // ---- the generator with a done run --------------------------------------
    $html = http($jar, 'qbank/ai_generate.php?run=' . $runDone)['body'];
    check('a done run: its card, "Done", 3 of 4 saved', clean($html) && str_contains($html, '<section class="panel ag-run" id="run-panel">')
        && (bool)preg_match('#<span class="ag-status is-done" id="run-status">Done</span>#', $html)
        && str_contains($html, '<b id="run-saved">3</b> of <span id="run-asked">4</span> saved'));
    check('the review button is the main one once done', str_contains($html, '<a class="btn btn-primary" id="run-review" href="ai_review.php?run=' . $runDone . '">'));
    check('the form folds behind "Start another run"', (bool)preg_match('#<details class="ag-new" id="new-run">\s*<summary class="btn">Start another run</summary>.*id="gen-form"#s', $html)
        && str_contains($html, 'id="run-cancel" hidden'));
    check('no id is used twice with a run', ids_unique($html) === [], implode(', ', ids_unique($html)));

    // A running run, read over HTTP only (no script, so nothing is stepped).
    $html = http($jar, 'qbank/ai_generate.php?run=' . $runOpen)['body'];
    check('a running run: "Writing", Stop this run, review not yet the main button', (bool)preg_match('#<span class="ag-status is-running" id="run-status">Writing</span>#', $html)
        && (bool)preg_match('#<button type="button" class="btn" id="run-cancel">Stop this run</button>#', $html)
        && str_contains($html, '<a class="btn" id="run-review" href="ai_review.php?run=' . $runOpen . '">'));

    // ---- AI review ---------------------------------------------------------
    $r = http($jar, 'qbank/ai_review.php?run=' . $runDone);
    $html = $r['body'];
    check('a run with nothing to look at opens on Drafts', $r['code'] === 200 && clean($html)
        && (bool)preg_match('#<a class="ar-tab is-on" href="[^"]*tab=drafts[^"]*"\s*aria-current="page">Drafts <b>3</b></a>#', $html));
    check('six tabs, an empty one muted', substr_count($html, '<a class="ar-tab') === 6 && (bool)preg_match('#<a class="ar-tab is-zero" href="[^"]*tab=attention#', $html));
    check('"Write more with AI" goes to the generator', str_contains($html, '<a class="btn btn-primary" href="ai_generate.php">Write more with AI</a>'));
    check('the page says it shows one run', str_contains($html, '<p class="ar-scope">Only run #' . $runDone . '\'s questions are shown.') && str_contains($html, '>Show every run</a>'));
    check('the filters keep their names', str_contains($html, 'id="ar-filter-form"') && str_contains($html, 'name="chapter_id"') && str_contains($html, 'name="difficulty"')
        && str_contains($html, 'name="question_type"') && str_contains($html, 'name="review_status"') && str_contains($html, 'id="f-run" name="run"'));
    check('the bulk bar counts what can be ticked', str_contains($html, '<form method="post" action="ai_review_action.php" id="bulk-form" class="ar-bulk"')
        && str_contains($html, '3 of 3 on this page can be ticked') && str_contains($html, 'id="bulk-go" disabled>Approve ticked</button>'));
    $c = card($html, $d['pass']);
    check('a passed draft: green verdict, a tick for the bar', str_contains($c, '<div class="ar-verdict is-ok">') && str_contains($c, '<strong>Both AIs got the same answer</strong>')
        && str_contains($c, 'name="ids[]" value="' . $d['pass'] . '" form="bulk-form"'));
    check('its options are lettered, the key green with both tags', substr_count($c, '<li class="ar-opt') === 4
        && (bool)preg_match('#<li class="ar-opt is-key">\s*<span class="ar-letter">b</span>.*?<span class="tag tag-ok">Key</span>\s*<span class="tag">Reviewer</span>#s', $c));
    check('the solution is folded', str_contains($c, '<details class="ar-more">') && str_contains($c, 'Solution, as the AI wrote it'));
    check('Approve, Edit and Reject, by POST with the token', str_contains($c, '<footer class="ar-actions">') && str_contains($c, 'name="action" value="approve"')
        && str_contains($c, 'href="ai_draft_edit.php?id=' . $d['pass'] . '&amp;return=') && str_contains($c, 'name="action" value="reject"')
        && substr_count($c, 'name="_csrf"') === 2);
    $c = card($html, $d['fixed']);
    check('a tidied draft says so and lists the fixes', str_contains($c, 'The reviewer also tidied its formatting.') && str_contains($c, 'Formatting the reviewer fixed (1)'));
    $c = card($html, $d['num']);
    check('a numerical draft shows the answer and the reviewer\'s', str_contains($c, '<span class="ar-num-item is-key"><span class="ar-k">Answer</span> <b>4</b> <span class="ar-tol">± 0.1</span>')
        && str_contains($c, 'Reviewer\'s answer</span> <b>4</b>'));

    $html = http($jar, 'qbank/ai_review.php?tab=attention&run=' . $runOpen)['body'];
    check('attention opens clean, the bar says none can be ticked', clean($html) && str_contains($html, '0 of 2 on this page can be ticked') && !str_contains($html, 'name="ids[]"'));
    $c = card($html, $d['dis']);
    check('a disagreement: red verdict with both answers in words', str_contains($c, '<div class="ar-verdict is-bad">') && str_contains($c, '<strong>The two AIs disagree</strong>')
        && str_contains($c, 'The writer says (c), the reviewer says (b).'));
    check('the key green, the reviewer\'s other pick red', (bool)preg_match('#<li class="ar-opt is-key">\s*<span class="ar-letter">c</span>#', $c)
        && (bool)preg_match('#<li class="ar-opt is-other">\s*<span class="ar-letter">b</span>.*?<span class="tag tag-danger">Reviewer</span>#s', $c));
    check('it says why it cannot be ticked', str_contains($c, '<p class="ar-blockers">This one cannot be ticked: the reviewer got a different answer.</p>'));
    check('"Look at" lists the problem and the level', str_contains($c, '<strong class="ar-look-head">Look at</strong>') && str_contains($c, 'The speed is option (b), not (c).')
        && str_contains($c, 'The reviewer thinks this is easy, not medium.'));
    $c = card($html, $d['err']);
    check('no answer from the reviewer: amber, and Check again', str_contains($c, '<div class="ar-verdict is-warn">') && str_contains($c, 'The reviewer did not answer')
        && str_contains($c, 'name="action" value="rereview"'));
    $html = http($jar, 'qbank/ai_review.php?tab=drafts&run=' . $runOpen)['body'];
    $c = card($html, $d['wait']);
    check('not checked yet: grey, and it cannot be ticked', str_contains($c, '<div class="ar-verdict is-wait">') && str_contains($c, 'Not checked yet')
        && str_contains($c, 'the reviewer has not checked it yet'));
    check('no id is used twice on the review', ids_unique($html) === [], implode(', ', ids_unique($html)));
    check('no student data on the review', !preg_match('/phone|roll_no|student_name/i', $html));

    $html = http($jar, 'qbank/ai_review.php?tab=runs')['body'];
    check('the Runs tab draws the same list', clean($html) && str_contains($html, '<div class="panel-head">Runs</div>') && str_contains($html, 'class="runs-saved"'));
    $html = http($jar, 'qbank/ai_review.php?tab=audit')['body'];
    check('the Audit tab explains today\'s check', clean($html) && str_contains($html, '<section class="panel ar-audit">') && str_contains($html, 'Today\'s check.'));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    Db::run('DELETE FROM ai_gen_questions WHERE chapter_id = ?', [$chapterId]);
    Db::run('DELETE FROM ai_generation_runs WHERE chapter_id = ?', [$chapterId]);
    Db::run('DELETE FROM chapters WHERE id = ?', [$chapterId]);
    Db::run('DELETE FROM staff_logins WHERE admin_user_id = ? OR username_tried = ?', [$staffId, "zz_aip_$tag"]);
    Db::run('DELETE FROM admin_users WHERE id = ?', [$staffId]);
    Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_aip_$tag"]);
    foreach ($keep as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    settings_cache(true);
    @unlink($jar);
    echo "\ncleaned up\n";
}
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
