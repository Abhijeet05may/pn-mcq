<?php
// The import preview's duplicate check: a sign, a decimal or a symbol makes
// another question; spacing, dollar signs and prose punctuation do not
// (nor the ways the bank's own repeats differ: a last dash, a lost bracket).
//     php tools/test_duplicate_match.php
require __DIR__ . '/../config/config.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "  -- $detail") . "\n";
}

$different = [
    'plus or minus' => ['If |A + B| = 5, find the angle.', 'If |A - B| = 5, find the angle.'],
    'true minus sign' => ['v = −6î − 6ĵ − 7k̂', 'v = 6î − 6ĵ + 7k̂'],
    'a sign moved' => ['The point is (-1, 2) m.', 'The point is (1, -2) m.'],
    'decimal point' => ['A mass of 2.5 kg falls.', 'A mass of 25 kg falls.'],
    'leading decimal' => ['The coefficient is .5 here.', 'The coefficient is 5 here.'],
    'fraction' => ['The value of $\frac{1}{2}$ is', 'The value of $12$ is'],
    'another command' => ['Find $\sin\theta$ now.', 'Find $\cos\theta$ now.'],
    'less or greater' => ['Given x < 3, find x.', 'Given x > 3, find x.'],
    'power of ten' => ['A side of 1.2 × 10^{2} m.', 'A side of 1.2 × 10^{-2} m.'],
    'ratio' => ['Masses are 1:2 here.', 'Masses are 12 here.'],
    'coordinates' => ['The point (1,2) lies here.', 'The point (12) lies here.'],
    'brackets' => ['Differentiate sin(x)+1.', 'Differentiate sin(x+1).'],
    'per cent' => ['An error of 5% is seen.', 'An error of 5 is seen.'],
];
foreach ($different as $name => [$a, $b]) {
    check("$name: the fingerprint cannot tell them apart", question_fingerprint(normalize_latex($a)) === question_fingerprint(normalize_latex($b)));
    check("$name: two questions", !QuestionMatch::sameQuestion($a, $b), QuestionMatch::signature($a));
}

$same = [
    'typed twice' => ['If |A + B| = 5, find the angle.', 'If |A + B| = 5, find the angle.'],
    'spacing and case' => ['If |A+B| = 5, find the angle.', 'if |a + b|=5,  find the angle.'],
    'dollars' => ['Take $g = 9.8$ now.', 'Take g = 9.8 now.'],
    'other delimiters' => ['Take \(g = 9.8\) now.', 'Take $g=9.8$ now.'],
    'prose punctuation' => ['The speed, in m/s, is:', 'The speed in m/s is'],
    'a raised figure lost' => ['Find $x^{2}$ here.', 'Find x2 here.'],
    'a dash at the end' => ['The dimensions of calorie are', 'The dimensions of calorie are -'],
    'brackets round a word' => ['A circuit of resistance (R) is', 'A circuit of resistance R is'],
    'an equals sign' => ['[Speed of light = 3 × 10^8 m/s]', '[Speed of light 3 × 10^8 m/s]'],
    'a fraction with subscripts' => ['The ratio $\frac{C_{p}}{C_{v}}$ is', 'The ratio C${}_{p}$/C${}_{v}$ is'],
    'thousands' => ['A force of 1,000 N acts.', 'A force of 1000 N acts.'],
    'hyphenated word' => ['Find the self-inductance.', 'Find the self inductance'],
    'a blank' => ['The force is ______.', 'The force is'],
    'formatting commands' => ['Find $\vec{A}\,+\,\vec{B}$', 'Find $A + B$'],
    'left and right' => ['Find $\left(x+1\right)$', 'Find $(x+1)$'],
    'minus as Word types it' => ['Find x − 1.', 'Find x - 1.'],
    'two ways of one fraction' => ['Find $\frac{1}{2}$ of it', 'Find 1/2 of it'],
    'spaces in a point' => ['At (1, 2) it stops.', 'At (1,2) it stops.'],
    'picture names' => ["Find x.\n[[img:uploads/questions/a1.png]]", "Find x.\n[[img:uploads/temp/0123456789abcdef/b2.png]]"],
];
foreach ($same as $name => [$a, $b]) {
    check("$name: one question", QuestionMatch::sameQuestion($a, $b), QuestionMatch::signature($a) . ' / ' . QuestionMatch::signature($b));
}

// Publishing matches live rows by the fingerprint, so it must stay as it was.
check('the fingerprint itself is unchanged', question_fingerprint('A + B = 2.5, then?') === sha1('a b 25 then'));

// ---- alike: the index ---------------------------------------------------------

$g = static fn(string $t): array => QuestionMatch::grams(QuestionMatch::skeletonText($t));
$base = 'A block of mass 2 kg slides down a rough incline of angle 30 degrees. Find the friction force acting on the block.';
$reworded = 'A block of mass 2 kg slides down a rough incline of angle 30 degrees. Find the friction force acting on it now.';
$other = 'An electron moves in a uniform magnetic field along a circle. Find the radius of its path.';
$index = QuestionMatch::index(['base' => $g($base), 'other' => $g($other), 'short' => $g('Define work.')]);
$found = QuestionMatch::nearest($index, $g($reworded), 60);
check('a reworded copy is found, with the score similarity() gives', isset($found['base']) && $found['base'] === QuestionMatch::similarity($g($base), $g($reworded)), json_encode($found));
check('an unrelated question is not', !isset($found['other']));
check('a text too short to compare finds nothing', QuestionMatch::nearest($index, $g('Define work.'), 1) === []);
check('the limit and the order hold', array_keys(QuestionMatch::nearest($index, $g($base), 1, 1)) === ['base']);

// ---- alike: the bank, the Duplicates page and the editor ------------------------

const BASE = 'http://localhost/pn-mcq/';
function http(string $jar, string $path, ?array $post = null): array
{
    $c = curl_init(BASE . $path);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 60]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, true);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $raw = (string)curl_exec($c);
    $hs = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);
    curl_close($c);
    preg_match('/^Location:\s*(.+)$/mi', substr($raw, 0, $hs), $m);
    return ['loc' => trim($m[1] ?? ''), 'body' => substr($raw, $hs)];
}
function csrf(string $html): string { preg_match('/name="_csrf" value="([^"]+)"/', $html, $m); return $m[1] ?? ''; }
function clean(string $html): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught /i', $html); }

$chapterId = $staffId = 0;
$jar = tempnam(sys_get_temp_dir(), 'dm');
try {
    $cat = (string)Db::value('SELECT category FROM chapters ORDER BY id LIMIT 1');
    $chapterId = Db::insert('chapters', ['name' => 'ZZ alike test', 'category' => $cat, 'is_visible' => 0]);
    $add = static function (string $text, array $more = []) use ($chapterId, $cat): int {
        return Db::insert('questions', $more + ['chapter_id' => $chapterId, 'category' => $cat, 'question_type' => 'single', 'question' => $text,
            'option1' => 'one', 'option2' => 'two', 'option3' => 'three', 'option4' => 'four', 'correct_options' => '1', 'difficulty' => 'medium',
            'fingerprint' => question_fingerprint(normalize_latex($text)), 'skeleton_fingerprint' => QuestionMatch::skeletonFingerprint($text), 'is_active' => 1]);
    };
    $q1 = $add($base);
    $q2 = $add(str_replace('Find', ' Find', strtoupper($base[0]) . substr($base, 1)) . ' ');
    $q3 = $add(str_replace(['2 kg', '30 degrees'], ['5 kg', '45 degrees'], $base));
    $q4 = $add('If |A + B| = 5 and |A| = |B| = 4, find the angle between A and B.');
    $q5 = $add('If |A - B| = 5 and |A| = |B| = 4, find the angle between A and B.');
    $q6 = $add($reworded);
    $copy = $add('If |A + B| = 5 and |A| = |B| = 4, find the angle between A and B.', ['source' => 'teacher', 'is_active' => 0]);
    $passage = $add(str_replace('2 kg', '9 kg', $base), ['passage_id' => null]);
    // A passage's question leans on its passage: never "alike" by its words alone.
    $pid = Db::insert('passages', ['title' => 'ZZ alike passage', 'content' => 'A passage.', 'chapter_id' => $chapterId, 'category' => $cat]);
    Db::update('questions', ['passage_id' => $pid, 'question_type' => 'passage'], 'id = ?', [$passage]);

    $dups = Question::duplicateGroups($chapterId);
    check('one group of the same question twice', count($dups) === 1 && array_column($dups[0]['rows'], 'id') === [$q1, $q2], json_encode($dups));
    $problems = Question::problemIds();
    check('"Has problem" counts the true copies only', in_array($q1, $problems, true) && in_array($q2, $problems, true)
        && !array_intersect([$q3, $q4, $q5, $copy], $problems));

    $near = Question::nearGroups($chapterId);
    $kinds = [];
    foreach ($near as $grp) $kinds[$grp['kind']][] = array_column($grp['rows'], 'id');
    check('a different sign is alike, not a copy', ($kinds['sign'] ?? []) === [[$q4, $q5]], json_encode($kinds));
    check('the same words with other numbers', ($kinds['numbers'] ?? []) === [[$q1, $q2, $q3]], json_encode($kinds['numbers'] ?? []));
    check('a reworded copy, with a chapter chosen', in_array([$q1, $q6], $kinds['similar'] ?? [], true), json_encode($kinds['similar'] ?? []));
    check('no "similar" pair inside a numbers group', !in_array([$q1, $q3], $kinds['similar'] ?? [], true));
    check('the passage question and the class test copy are never listed', !array_intersect([$passage, $copy], array_merge(...array_merge(...array_values($kinds)))));
    check('without a chapter, no reworded pairs (too costly)', !array_filter(Question::nearGroups(), static fn($x) => $x['kind'] === 'similar'));

    $r = Question::repeats(['typed' => strtolower($base), 'sign' => 'If |A − B| = 5 and |A| = |B| = 4, find the angle between A and B.'], $chapterId);
    check('repeats: the same question', $r['typed']['same'] === [$q1, $q2], json_encode($r['typed']));
    check('repeats: alike, with the reason', ($r['typed']['near'][$q3] ?? '') === 'numbers' && is_numeric($r['typed']['near'][$q6] ?? ''), json_encode($r['typed']['near']));
    check('repeats: a sign is near, the copy of a class test is nothing', $r['sign']['same'] === [$q5] && ($r['sign']['near'][$q4] ?? '') === 'sign' && !isset($r['sign']['near'][$copy]), json_encode($r['sign']));
    check('repeats: the question itself is left out', Question::repeats([$base], $chapterId, [$q1])[0]['same'] === [$q2]);
    check('repeats: a passage question is not alike', !isset($r['typed']['near'][$passage]));
    check('the reasons read as words', Question::nearWhy('numbers') === 'the same words with other numbers' && Question::nearWhy('72') === '72% the same words');

    // Over HTTP, as an editor.
    $pw = 'Zz#' . bin2hex(random_bytes(4));
    $staffId = Db::insert('admin_users', ['username' => 'zz_alike', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ alike', 'role' => 'editor']);
    $h = http($jar, 'login.php')['body'];
    http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => 'zz_alike', 'password' => $pw]);

    $same = http($jar, "qbank/duplicate_question.php?chapter=$chapterId")['body'];
    check('Duplicates page: the copies, with both tabs', clean($same) && str_contains($same, "#$q1</td>") && str_contains($same, "#$q2</td>") && str_contains($same, 'aria-current="page">The same question twice'));
    check('Duplicates page: alike ones are not on the first tab', !str_contains($same, "#$q4</td>") && !str_contains($same, "#$q3</td>"));
    $alike = http($jar, "qbank/duplicate_question.php?view=near&chapter=$chapterId")['body'];
    check('Alike tab: each kind, named', clean($alike) && str_contains($alike, 'The same words with other numbers') && str_contains($alike, 'a sign, decimal or symbol differs') && str_contains($alike, '% the same words'));
    check('Alike tab: no bulk delete', !str_contains($alike, 'name="ids[]"') && !str_contains($alike, 'Move ticked'));
    $search = http($jar, "qbank/duplicate_question.php?view=near&chapter=$chapterId&search=$q5")['body'];
    check('a search for one id shows its group', str_contains($search, "#$q4</td>") && !str_contains($search, "#$q3</td>"));
    check('class test copies are never listed', !str_contains($alike . $same, "#$copy</td>"));

    http($jar, "qbank/duplicate_question.php?chapter=$chapterId", ['_csrf' => csrf($same), 'action' => 'delete', 'id' => $copy]);
    check('a class test copy cannot be deleted from here', (bool)Db::value('SELECT 1 FROM questions WHERE id = ?', [$copy]));
    http($jar, "qbank/duplicate_question.php?chapter=$chapterId", ['_csrf' => 'wrong', 'action' => 'delete', 'id' => $q2]);
    check('delete needs the token', (bool)Db::value('SELECT 1 FROM questions WHERE id = ?', [$q2]));
    $moved = http($jar, "qbank/duplicate_question.php?chapter=$chapterId", ['_csrf' => csrf($same), 'action' => 'delete_multiple', 'ids' => [$q2]])['body'];
    check('a copy goes to the recycle bin', !Db::value('SELECT 1 FROM questions WHERE id = ?', [$q2]) && (bool)Db::value('SELECT 1 FROM questions_trash WHERE id = ?', [$q2]) && str_contains($moved, 'Moved 1 question to the recycle bin'));
    check('and the group is gone', !Question::duplicateGroups($chapterId));

    $edit = http($jar, "qbank/question_edit.php?id=$q3")['body'];
    check('the editor names what the question is like', clean($edit) && str_contains($edit, 'Also in this chapter') && str_contains($edit, "#$q1</a> (the same words with other numbers)"));
    $form = ['question_type' => 'single', 'chapter_id' => $chapterId, 'category' => $cat, 'option1' => 'one', 'option2' => 'two', 'option3' => 'three', 'option4' => 'four',
        'correct_options' => '1', 'difficulty' => 'medium', 'is_active' => '1', 'solution' => 'Worked.'];
    $new = http($jar, 'qbank/question_edit.php', ['_csrf' => csrf($edit), 'question' => 'If |A + B| = 5 and |A| = |B| = 4, find the angle between A and B.'] + $form);
    check('the same question again stops the save', $new['loc'] === '' && str_contains($new['body'], 'This looks like a duplicate') && str_contains($new['body'], "#$q4</a>"));
    $saved = http($jar, 'qbank/question_edit.php', ['_csrf' => csrf($edit), 'question' => str_replace('2 kg', '7 kg', $base)] + $form);
    $list = $saved['loc'] !== '' ? http($jar, ltrim(substr($saved['loc'], strpos($saved['loc'], '/pn-mcq/') + 8), '/'))['body'] : '';
    $newId = (int)Db::value('SELECT MAX(id) FROM questions WHERE chapter_id = ?', [$chapterId]);
    check('one only alike is saved, with a note naming it', $saved['loc'] !== '' && $newId > $passage && str_contains($list, 'It is like #') && str_contains($list, 'the same words with other numbers'), substr(strip_tags($saved['body']), 0, 200));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    if ($chapterId) {
        $ids = array_map('intval', array_merge(array_column(Db::all('SELECT id FROM questions WHERE chapter_id = ?', [$chapterId]), 'id'),
            array_column(Db::all('SELECT id FROM questions_trash WHERE chapter_id = ?', [$chapterId]), 'id')));
        foreach ($ids as $id) Db::run('DELETE FROM question_revisions WHERE question_id = ?', [$id]);
        Db::run('DELETE FROM questions WHERE chapter_id = ?', [$chapterId]);
        Db::run('DELETE FROM questions_trash WHERE chapter_id = ?', [$chapterId]);
        Db::run('DELETE FROM passages WHERE chapter_id = ?', [$chapterId]);
        Db::run('DELETE FROM chapters WHERE id = ?', [$chapterId]);
    }
    if ($staffId) {
        Db::run('DELETE FROM admin_users WHERE id = ?', [$staffId]);
        Db::run("DELETE FROM login_attempts WHERE username = 'zz_alike'");
    }
    @unlink($jar);
}

echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
