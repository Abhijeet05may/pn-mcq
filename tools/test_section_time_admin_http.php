<?php
// Minutes for each section in the pattern editor (admin/pattern_edit.php):
// minutes on some sections but not all are refused and nothing changes;
// minutes on every section are saved, the duration becomes their total
// and the pattern is timed; "end a section early" is saved; emptying them
// all goes back to one clock. Makes its own pattern and admin.
//
//     php tools/test_section_time_admin_http.php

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
function minutesOf(int $pid): array
{
    return array_map(static fn($v) => $v === null ? null : (int)$v, array_column(Db::all('SELECT time_limit_min FROM exam_sections WHERE pattern_id = ? ORDER BY sort_order', [$pid]), 'time_limit_min'));
}

$pw = 'Zz#' . bin2hex(random_bytes(4));
Db::insert('admin_users', ['username' => 'zz_st_admin', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'role' => 'admin']);
$pid = Db::insert('exam_patterns', ['name' => 'ZZ Section minutes', 'code' => 'zz_secmin_' . bin2hex(random_bytes(3)), 'mode' => 'practice',
    'duration_min' => 60, 'description' => '', 'instructions' => '', 'is_active' => 0]);
foreach ([1, 2] as $n) {
    Db::insert('exam_sections', ['pattern_id' => $pid, 'section_no' => $n, 'name' => "ZZ Part $n", 'question_type' => 'single', 'question_count' => 5,
        'marks_correct' => 1, 'marks_wrong' => 0, 'marks_unattempted' => 0, 'partial_scheme' => 'none', 'sort_order' => $n]);
}
try {
    $jar = (string)tempnam(sys_get_temp_dir(), 'c');
    $h = http($jar, 'login.php');
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    http($jar, 'login.php', ['_csrf' => $m[1] ?? '', 'username' => 'zz_st_admin', 'password' => $pw]);

    $h = http($jar, 'admin/pattern_edit.php?id=' . $pid);
    check('the editor has a Minutes box per section and the early option', substr_count($h, 'name="s_minutes[]"') >= 2 && str_contains($h, 'name="section_early_next"') && clean($h));

    $f = form_query($h);
    $f['s_minutes'] = ['20', ''];
    $r = http($jar, 'admin/pattern_edit.php?id=' . $pid, $f);
    check('minutes on one section but not the other are refused', str_contains($r, 'Give every section its minutes') && minutesOf($pid) === [null, null] && clean($r));

    $f['s_minutes'] = ['20', '15'];
    $f['section_early_next'] = '1';
    http($jar, 'admin/pattern_edit.php?id=' . $pid, $f);
    check('minutes on every section are saved', minutesOf($pid) === [20, 15]);
    check('the duration becomes their total', (int)Db::value('SELECT duration_min FROM exam_patterns WHERE id = ?', [$pid]) === 35);
    check('the pattern is timed by section, ending early allowed', SectionClock::timed($pid) && (int)Db::value('SELECT section_early_next FROM exam_patterns WHERE id = ?', [$pid]) === 1);
    $h = http($jar, 'admin/pattern_edit.php?id=' . $pid);
    check('shown again with what was saved', str_contains($h, 'name="s_minutes[]" class="form-control" min="0" max="600" value="20"') && str_contains($h, 'name="section_early_next" value="1" checked'));

    $f = form_query($h);
    $f['s_minutes'] = ['', ''];
    unset($f['section_early_next']);
    http($jar, 'admin/pattern_edit.php?id=' . $pid, $f);
    check('emptying them all goes back to one clock', minutesOf($pid) === [null, null] && !SectionClock::timed($pid));
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    Db::run('DELETE FROM exam_sections WHERE pattern_id = ?', [$pid]);
    Db::run('DELETE FROM exam_patterns WHERE id = ?', [$pid]);
    Db::run("DELETE FROM admin_users WHERE username = 'zz_st_admin'");
    Db::run("DELETE FROM login_attempts WHERE username = 'zz_st_admin'");
}

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
