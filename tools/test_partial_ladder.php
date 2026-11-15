<?php
// JEE Advanced part marks set per section (migration 019): Scorer reads the
// section's numbers, the pattern editor saves them, and the test screen's
// payload carries them. Makes its own admin, pattern and attempt.
//     php tools/test_partial_ladder.php
require __DIR__ . '/../config/config.php';
const BASE = 'http://localhost/pn-mcq/';
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok || $d === '' ? '' : "  -- $d") . "\n"; }
final class Browser
{
    private string $jar;
    public int $status = 0;
    public function __construct() { $this->jar = tempnam(sys_get_temp_dir(), 'jar'); }
    public function get(string $p): string { return $this->go($p, null); }
    public function post(string $p, array $f): string { return $this->go($p, $f); }
    private function go(string $p, ?array $f): string
    {
        $c = curl_init(BASE . $p);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar]);
        if ($f !== null) { curl_setopt($c, CURLOPT_POST, true); curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($f)); }
        $raw = (string)curl_exec($c);
        $this->status = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
        curl_close($c);
        return $raw;
    }
    public static function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }
}
function clean(string $h): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught |Something went wrong/i', $h); }
/** Every field of the page's largest POST form, repeated names kept, as a browser sends them. */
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

// ---- marking --------------------------------------------------------------
$q4 = ['question_type' => 'multiple', 'correct_options' => '1,2,3,4'];
$q3 = ['question_type' => 'multiple', 'correct_options' => '1,2,3'];
$q2 = ['question_type' => 'multiple', 'correct_options' => '1,2'];
$old = ['marks_correct' => 4, 'marks_wrong' => -2, 'marks_unattempted' => 0, 'partial_scheme' => 'jee_adv_partial'];
check('a section from before 019: +3 for three of four', Scorer::mark($q4, $old, '1,2,3')['marks'] === 3.0);
check('a section from before 019: +2 and +1', Scorer::mark($q3, $old, '1,3')['marks'] === 2.0 && Scorer::mark($q2, $old, '2')['marks'] === 1.0);
$own = $old + ['partial_marks_3' => '2.50', 'partial_marks_2' => '1.50', 'partial_marks_1' => '0.50'];
check('the section\'s own three of four', Scorer::mark($q4, $own, '1,2,4')['marks'] === 2.5);
check('the section\'s own two', Scorer::mark($q3, $own, '2,3')['marks'] === 1.5 && Scorer::mark($q4, $own, '1,4')['marks'] === 1.5);
check('the section\'s own one', Scorer::mark($q2, $own, '1')['marks'] === 0.5);
check('all right still gets the Correct mark', Scorer::mark($q4, $own, '4,3,2,1')['marks'] === 4.0);
check('a wrong pick still gets the Wrong mark', Scorer::mark($q3, $own, '1,4')['marks'] === -2.0);
$none = array_merge($own, ['partial_scheme' => 'none']);
check('without JEE Advanced the numbers are ignored', Scorer::mark($q4, $none, '1,2,3')['marks'] === 0.0);
check('ladder() falls back to 3 / 2 / 1', Scorer::ladder([]) === ['three_of_four' => 3.0, 'two' => 2.0, 'one' => 1.0]);

// ---- the pattern editor ------------------------------------------------------
$pw = 'Lad#' . bin2hex(random_bytes(3));
$uid = Db::insert('admin_users', ['username' => 'zz_ladder', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ', 'role' => 'admin']);
$pid = Db::insert('exam_patterns', ['name' => 'ZZ ladder', 'code' => 'zz_lad_' . bin2hex(random_bytes(2)), 'mode' => 'practice', 'duration_min' => 30, 'description' => '', 'instructions' => '', 'is_active' => 0]);
$sec = Db::insert('exam_sections', ['pattern_id' => $pid, 'section_no' => 1, 'name' => 'ZZ msq', 'question_type' => 'multiple', 'question_count' => 2,
    'marks_correct' => 4, 'marks_wrong' => -2, 'marks_unattempted' => 0, 'partial_scheme' => 'none', 'sort_order' => 1]);
$attemptId = 0;
try {
    check('a new section starts at 3 / 2 / 1', Db::one('SELECT partial_marks_3 a, partial_marks_2 b, partial_marks_1 c FROM exam_sections WHERE id = ?', [$sec]) == ['a' => '3.00', 'b' => '2.00', 'c' => '1.00']);
    $b = new Browser();
    $h = $b->get('login.php');
    $b->post('login.php', ['_csrf' => Browser::csrf($h), 'username' => 'zz_ladder', 'password' => $pw]);
    $h = $b->get('admin/pattern_edit.php?id=' . $pid);
    check('the editor shows the part marks', str_contains($h, 'JEE Advanced part marks') && str_contains($h, 'name="s_p3[]"') && clean($h));
    check('hidden while the section has no partial scheme', (bool)preg_match('/<div class="ladder-row" data-sidx="0" hidden>/', $h));
    $f = form_query($h);
    $f['s_partial'] = ['jee_adv_partial'];
    $f['s_p3'] = ['3.5'];
    $f['s_p2'] = ['2.25'];
    $f['s_p1'] = ['-1'];
    $b->post('admin/pattern_edit.php?id=' . $pid, $f);
    $row = Db::one('SELECT partial_scheme, partial_marks_3, partial_marks_2, partial_marks_1 FROM exam_sections WHERE pattern_id = ?', [$pid]);
    check('the editor saves the numbers', $row['partial_scheme'] === 'jee_adv_partial' && $row['partial_marks_3'] === '3.50' && $row['partial_marks_2'] === '2.25', json_encode($row));
    check('a negative part mark is saved as 0', $row['partial_marks_1'] === '0.00');
    $h = $b->get('admin/pattern_edit.php?id=' . $pid);
    check('shown again with what was saved', (bool)preg_match('/<div class="ladder-row" data-sidx="0">/', $h) && str_contains($h, 'name="s_p3[]" class="form-control ladder-num" step="0.25" min="0" value="3.5"'));

    // ---- a paper carries the section's numbers ----------------------------------
    $qid = (int)Db::value("SELECT id FROM questions WHERE question_type = 'multiple' AND is_active = 1 LIMIT 1");
    $attemptId = Db::insert('quiz_attempts', ['student_name' => 'ZZ ladder', 'pattern_id' => $pid, 'mode' => 'practice', 'status' => 'in_progress']);
    Db::insert('attempt_questions', ['attempt_id' => $attemptId, 'question_id' => $qid, 'section_id' => (int)Db::value('SELECT id FROM exam_sections WHERE pattern_id = ?', [$pid]), 'q_order' => 1]);
    $rows = Attempt::questions($attemptId);
    check('the served question carries the part marks', isset($rows[0]['partial_marks_3']) && (float)$rows[0]['partial_marks_3'] === 3.5);
    check('no answer key in the served row', !array_key_exists('correct_options', $rows[0]));
    $secs = QuizScreen::sections($rows, []);
    $first = reset($secs);
    check('the Exam Center box gets the section\'s numbers', ($first['rules']['ladder'] ?? null) === ['three_of_four' => 3.5, 'two' => 2.25, 'one' => 0.0], json_encode($first['rules'] ?? null));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    if ($attemptId) {
        Db::run('DELETE FROM attempt_questions WHERE attempt_id = ?', [$attemptId]);
        Db::run('DELETE FROM quiz_attempts WHERE id = ?', [$attemptId]);
    }
    Db::run('DELETE FROM exam_sections WHERE pattern_id = ?', [$pid]);
    Db::run('DELETE FROM exam_patterns WHERE id = ?', [$pid]);
    Db::run('DELETE FROM admin_users WHERE id = ?', [$uid]);
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
