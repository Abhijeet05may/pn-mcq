<?php
// Chapter rules in the pattern editor (admin/pattern_edit.php) stay with
// their own section when a section is removed or added: each section's
// rules are named by its key on the screen (s_key[]), not by its position
// in the form. Makes its own mock pattern and admin.
//
//     php tools/test_pattern_rules_http.php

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
function http(string $jar, string $p, ?array $post = null): string
{
    $c = curl_init(BASE . $p);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_FOLLOWLOCATION => 1]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    return (string)curl_exec($c);
}
function clean(string $h): bool
{
    return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>/', $h);
}
/** Every field of the page's largest POST form, as a browser sends it (template rows left out). */
function form_query(string $html): array
{
    $doc = new DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $xp = new DOMXPath($doc);
    $best = [];
    foreach ($doc->getElementsByTagName('form') as $form) {
        if (strtolower($form->getAttribute('method')) !== 'post') continue;
        $out = [];
        foreach ($xp->query('.//input|.//select|.//textarea', $form) as $el) {
            $name = $el->getAttribute('name');
            if ($name === '' || $xp->query('ancestor::template', $el)->length) continue;
            $type = strtolower($el->getAttribute('type'));
            if ($el->nodeName === 'select') {
                $val = null;
                foreach ($xp->query('.//option', $el) as $o) { if ($val === null || $o->hasAttribute('selected')) { $val = $o->getAttribute('value'); if ($o->hasAttribute('selected')) break; } }
                $v = (string)$val;
            } elseif ($el->nodeName === 'textarea') {
                $v = $el->textContent;
            } elseif (in_array($type, ['checkbox', 'radio'], true)) {
                if (!$el->hasAttribute('checked')) continue;
                $v = $el->getAttribute('value') ?: 'on';
            } else {
                $v = $el->getAttribute('value');
            }
            $out[] = [$name, $v];
        }
        if (count($out) > count($best)) $best = $out;
    }
    $q = [];
    foreach ($best as [$n, $v]) {
        if (str_ends_with($n, '[]')) { $q[substr($n, 0, -2)][] = $v; } else { $q[$n] = $v; }
    }
    return $q;
}
/** [section name => [[chapter, count], ...]] in order. */
function rulesOf(int $pid): array
{
    $out = [];
    foreach (Db::all('SELECT s.name, r.chapter_id, r.question_count FROM exam_sections s LEFT JOIN pattern_chapter_rules r ON r.section_id = s.id
                       WHERE s.pattern_id = ? ORDER BY s.sort_order, r.sort_order', [$pid]) as $r) {
        $out[$r['name']] ??= [];
        if ($r['chapter_id'] !== null) {
            $out[$r['name']][] = [(int)$r['chapter_id'], (int)$r['question_count']];
        }
    }
    return $out;
}

$chapters = array_map('intval', array_column(Db::all('SELECT id FROM chapters WHERE is_visible = 1 ORDER BY id LIMIT 3'), 'id'));
if (count($chapters) < 3) {
    echo "Needs three visible chapters.\n";
    exit(1);
}
[$c1, $c2, $c3] = $chapters;

$pw = 'Zz#' . bin2hex(random_bytes(4));
Db::insert('admin_users', ['username' => 'zz_rules_admin', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'role' => 'admin']);
$pid = Db::insert('exam_patterns', ['name' => 'ZZ Rules', 'code' => 'zz_rules_' . bin2hex(random_bytes(3)), 'mode' => 'mock',
    'duration_min' => 60, 'description' => '', 'instructions' => '', 'is_active' => 0]);
$no = 0;
foreach (['A' => [$c1, 1], 'B' => [$c2, 2], 'C' => [$c3, 3]] as $name => [$ch, $n]) {
    $no++;
    $sid = Db::insert('exam_sections', ['pattern_id' => $pid, 'section_no' => $no, 'name' => "ZZ $name", 'question_type' => 'single', 'question_count' => $n,
        'marks_correct' => 4, 'marks_wrong' => -1, 'marks_unattempted' => 0, 'partial_scheme' => 'none', 'sort_order' => $no]);
    Db::insert('pattern_chapter_rules', ['section_id' => $sid, 'chapter_id' => $ch, 'difficulty' => null, 'question_count' => $n, 'sort_order' => 1]);
}

try {
    $jar = (string)tempnam(sys_get_temp_dir(), 'c');
    $h = http($jar, 'login.php');
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    http($jar, 'login.php', ['_csrf' => $m[1] ?? '', 'username' => 'zz_rules_admin', 'password' => $pw]);

    $h = http($jar, 'admin/pattern_edit.php?id=' . $pid);
    check('the editor carries a key for each section', substr_count($h, 'name="s_key[]"') >= 3 && clean($h));
    $f = form_query($h);
    check('the form holds three sections with their rules', count($f['s_name'] ?? []) === 3 && isset($f['rule_chapter_0'], $f['rule_chapter_2']));

    // Remove the first section, as its Remove button does: its fields go,
    // the others keep their own names.
    $first = (string)$f['s_key'][0];
    foreach ($f as $k => $v) {
        if (str_starts_with($k, 's_') && is_array($v)) {
            array_splice($f[$k], 0, 1);
        }
    }
    unset($f['rule_chapter_' . $first], $f['rule_difficulty_' . $first], $f['rule_count_' . $first]);
    // And add a new section, keyed as the page keys one, with one rule.
    $f['s_id'][] = '0';
    $f['s_key'][] = '9';
    $f['s_name'][] = 'ZZ D';
    $f['s_type'][] = 'single';
    $f['s_count'][] = '1';
    $f['s_minutes'][] = '';
    $f['s_marks_c'][] = '4';
    $f['s_marks_w'][] = '-1';
    $f['s_marks_u'][] = '0';
    $f['s_partial'][] = 'none';
    $f['s_p3'][] = '3';
    $f['s_p2'][] = '2';
    $f['s_p1'][] = '1';
    $f['s_passage'][] = '0';
    if (isset($f['s_subject'])) {
        $f['s_subject'][] = '0';
    }
    $f['rule_chapter_9'] = [(string)$c1];
    $f['rule_difficulty_9'] = [''];
    $f['rule_count_9'] = ['4'];
    $r = http($jar, 'admin/pattern_edit.php?id=' . $pid, $f);
    check('saved without an error', !str_contains($r, 'notice-error') && clean($r));

    $rules = rulesOf($pid);
    check('the removed section is gone', !isset($rules['ZZ A']), json_encode($rules));
    check('B keeps its own rule', ($rules['ZZ B'] ?? null) === [[$c2, 2]], json_encode($rules));
    check('C keeps its own rule', ($rules['ZZ C'] ?? null) === [[$c3, 3]], json_encode($rules));
    check('the new section gets its rule', ($rules['ZZ D'] ?? null) === [[$c1, 4]], json_encode($rules));
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    Db::run('DELETE r FROM pattern_chapter_rules r JOIN exam_sections s ON s.id = r.section_id WHERE s.pattern_id = ?', [$pid]);
    Db::run('DELETE FROM exam_sections WHERE pattern_id = ?', [$pid]);
    Db::run('DELETE FROM exam_patterns WHERE id = ?', [$pid]);
    Db::run("DELETE FROM admin_users WHERE username = 'zz_rules_admin'");
    Db::run("DELETE FROM login_attempts WHERE username = 'zz_rules_admin'");
}

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
