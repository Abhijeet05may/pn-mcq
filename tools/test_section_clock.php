<?php
// Time for each section (migration 035, lib/SectionClock.php): a pattern
// whose every section has minutes starts section by section; only the
// open section takes answers (and one closed under 30 seconds ago); a
// section whose time is up closes at its deadline and the next opens at
// that moment, even with nobody looking; "next section" works only where
// the pattern allows it, never from the last, and only ever shortens the
// paper; a pattern without times, or a practice paper of another length,
// keeps one clock. Time is moved by rewriting the stored moments.
// Makes its own patterns and papers and removes them.
//
//     php tools/test_section_clock.php

declare(strict_types=1);

require __DIR__ . '/../config/config.php';

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
}
function near(int $a, int $b, int $slack = 3): bool
{
    return abs($a - $b) <= $slack;
}
function shift(int $attemptId, int $sectionId, ?int $start, ?int $deadline, ?int $closed = null): void
{
    $f = static fn(?int $t) => $t === null ? null : date('Y-m-d H:i:s', time() + $t);
    Db::run('UPDATE attempt_sections SET started_at = ?, deadline_at = ?, closed_at = ? WHERE attempt_id = ? AND section_id = ?',
        [$f($start), $f($deadline), $f($closed), $attemptId, $sectionId]);
    SectionClock::forget();
}
function sectionQuestion(int $attemptId, int $sectionId): int
{
    return (int)Db::value('SELECT question_id FROM attempt_questions WHERE attempt_id = ? AND section_id = ? ORDER BY q_order LIMIT 1', [$attemptId, $sectionId]);
}

$exam = 'IIT-JEE Mains';
$patterns = [];
$student = ['name' => 'ZZ Section Clock'];
try {
    $patterns[] = $pid = Db::insert('exam_patterns', ['name' => 'ZZ Timed sections', 'code' => 'zz_timed_' . bin2hex(random_bytes(3)), 'mode' => 'mock',
        'category' => $exam, 'duration_min' => 60, 'is_active' => 1]);
    $s1 = Db::insert('exam_sections', ['pattern_id' => $pid, 'section_no' => 1, 'name' => 'ZZ Part A', 'question_type' => 'single', 'question_count' => 2,
        'time_limit_min' => 5, 'marks_correct' => 4, 'marks_wrong' => -1, 'sort_order' => 1]);
    $s2 = Db::insert('exam_sections', ['pattern_id' => $pid, 'section_no' => 2, 'name' => 'ZZ Part B', 'question_type' => 'single', 'question_count' => 2,
        'time_limit_min' => 3, 'marks_correct' => 4, 'marks_wrong' => -1, 'sort_order' => 2]);

    check('a pattern with minutes on every section is timed', SectionClock::timed($pid) && SectionClock::totalMinutes($pid) === 8);

    $a = Attempt::start($student, 'mock', $pid, null, $exam);
    $att = Attempt::find($a);
    $st = SectionClock::state($a);
    check('the paper has a clock per section, the first open', $st !== null && count($st['rows']) === 2 && (int)$st['current']['section_id'] === $s1);
    check('the paper ends when both sections would', near(Attempt::secondsLeft($att), 480));
    check('the open section has its own minutes', near($st['left'], 300));
    $pl = SectionClock::payload($a);
    check('the screen is told each section\'s state', $pl['current'] === $s1 && $pl['early'] === false
        && array_column($pl['sections'], 'state') === ['open', 'later'] && array_column($pl['sections'], 'seconds') === [300, 180]);

    $q1 = sectionQuestion($a, $s1);
    $q2 = sectionQuestion($a, $s2);
    check('an answer in the open section is saved', Attempt::saveAnswer($a, $q1, '1', false, true, 1));
    check('one in a section not yet open is refused', !Attempt::saveAnswer($a, $q2, '1', false, true, 2));

    // Part A ran out a minute ago, with nobody looking.
    shift($a, $s1, -360, -60);
    $st = SectionClock::state($a);
    $rowA = $st['rows'][$s1];
    $rowB = $st['rows'][$s2];
    check('a section whose time is up closes at its deadline', $rowA['closed_at'] === $rowA['deadline_at']);
    check('and the next opened at that moment, not now', $rowB['started_at'] === $rowA['deadline_at'] && (int)$st['current']['section_id'] === $s2);
    check('so it has a minute less left', near($st['left'], 120));
    check('the closed section no longer takes answers', !Attempt::saveAnswer($a, $q1, '2', false, true, 3));
    check('the open one does', Attempt::saveAnswer($a, $q2, '2', false, true, 4));
    shift($a, $s1, -310, -10, -10);
    check('a section closed seconds ago still takes the last answer', Attempt::saveAnswer($a, $q1, '3', false, true, 5));
    check('"next section" is refused where the pattern does not allow it', SectionClock::next($a) === null);

    // Both sections long over: closed in turn, nothing open.
    shift($a, $s1, -900, -600);
    Db::run('UPDATE attempt_sections SET started_at = NULL, deadline_at = NULL, closed_at = NULL WHERE attempt_id = ? AND section_id = ?', [$a, $s2]);
    SectionClock::forget();
    $st = SectionClock::state($a);
    check('after both run out, both are closed and none is open', $st['current'] === null && $st['left'] === 0
        && $st['rows'][$s2]['started_at'] === $st['rows'][$s1]['closed_at'] && $st['rows'][$s2]['closed_at'] !== null);

    // Ending a section early.
    Db::update('exam_patterns', ['section_early_next' => 1], 'id = ?', [$pid]);
    $b = Attempt::start($student, 'mock', $pid, null, $exam);
    check('where allowed, the screen is told', SectionClock::payload($b)['early'] === true);
    $st = SectionClock::next($b);
    check('"next section" closes the open one and opens the next now', $st !== null && (int)$st['current']['section_id'] === $s2 && near($st['left'], 180)
        && $st['rows'][$s1]['closed_at'] !== null);
    check('the paper ends earlier by the time given up', near(Attempt::secondsLeft(Attempt::find($b)), 180));
    check('there is no next section after the last', SectionClock::next($b) === null);
    check('the section left behind takes no answers after the grace', (function () use ($b, $s1) {
        Db::run('UPDATE attempt_sections SET closed_at = NOW() - INTERVAL 40 SECOND WHERE attempt_id = ? AND section_id = ?', [$b, $s1]);
        SectionClock::forget();
        return !Attempt::saveAnswer($b, sectionQuestion($b, $s1), '1', false, true, 9);
    })());

    // One clock: a section without minutes, or a practice paper of another length.
    $patterns[] = $plain = Db::insert('exam_patterns', ['name' => 'ZZ One clock', 'code' => 'zz_plain_' . bin2hex(random_bytes(3)), 'mode' => 'mock',
        'category' => $exam, 'duration_min' => 30, 'is_active' => 1]);
    Db::insert('exam_sections', ['pattern_id' => $plain, 'section_no' => 1, 'name' => 'ZZ Timed', 'question_type' => 'single', 'question_count' => 2, 'time_limit_min' => 5, 'sort_order' => 1]);
    Db::insert('exam_sections', ['pattern_id' => $plain, 'section_no' => 2, 'name' => 'ZZ Untimed', 'question_type' => 'single', 'question_count' => 2, 'sort_order' => 2]);
    check('a pattern with a section without minutes keeps one clock', !SectionClock::timed($plain));
    $c = Attempt::start($student, 'mock', $plain, null, $exam);
    check('its paper has no section clock, and saves anywhere', SectionClock::state($c) === null && SectionClock::payload($c) === null
        && Attempt::saveAnswer($c, (int)Db::value('SELECT question_id FROM attempt_questions WHERE attempt_id = ? ORDER BY q_order DESC LIMIT 1', [$c]), '1', false, true, 1));
    $d = Attempt::start($student, 'mock', $pid, null, $exam, null, 2);
    check('a paper of another length keeps one clock too', SectionClock::state($d) === null);
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach (Db::all("SELECT id FROM quiz_attempts WHERE student_name = 'ZZ Section Clock'") as $r) {
        foreach (['attempt_answers', 'attempt_questions', 'attempt_sections'] as $t) {
            Db::run("DELETE FROM $t WHERE attempt_id = ?", [(int)$r['id']]);
        }
        Db::run('DELETE FROM quiz_attempts WHERE id = ?', [(int)$r['id']]);
    }
    foreach ($patterns as $p) {
        Db::run('DELETE FROM exam_sections WHERE pattern_id = ?', [$p]);
        Db::run('DELETE FROM exam_patterns WHERE id = ?', [$p]);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
