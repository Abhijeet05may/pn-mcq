<?php
/**
 * One group test, at the link that is shared (lib/GroupTest.php).
 *
 * Before the start: what it is, when, who is in it, a countdown, and the
 * link to share. No question is on this page at any time. At the start:
 * the way into the paper (through the instructions page, where the screen
 * is chosen). After the end: the standings.
 *
 * Someone without an account sees the name and the time and is asked to
 * sign in; after signing in they come back here (home.php reads
 * $_SESSION['after_signin']).
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';

$g = GroupTest::byCode((string)($_GET['c'] ?? $_POST['c'] ?? ''));

// An account goes through the usual checks (consent, device); anyone else
// may look at the invitation but not join.
if (isset($_SESSION['student']['id'])) {
    Student::requireStudent();
} elseif (isset($_SESSION['student'])) {
    Student::refresh();
}
// Off in the Control Panel: gone for a visitor holding the link too, not only for an account.
Features::guard('group_tests');
$sid = Student::id();

if (!$g || $g['status'] === 'draft') {
    http_response_code(404);
    student_shell_start('Group test', 'groups');
    echo '<main class="s-main"><div class="s-card s-empty"><h1>This group test was not found</h1>'
        . '<p class="s-muted">Check the link, or ask the person who sent it.</p></div></main>';
    student_shell_end();
    exit;
}

$member = $sid !== null ? GroupTest::member($g, $sid) : null;
$isOwner = $member && $member['role'] === 'owner';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $sid !== null) {
    csrf_check();
    try {
        switch ($_POST['action'] ?? '') {
            case 'join':
                GroupTest::join($g, $sid);
                flash('You are in. Come back at the start time; you will get an email 30 and 15 minutes before.');
                break;
            case 'leave':
                GroupTest::leave($g, $sid);
                flash('You have left this group test.');
                break;
            case 'cancel':
                if (!$isOwner) {
                    throw new RuntimeException('Only the student who made this test can cancel it.');
                }
                GroupTest::cancel($g);
                flash('The group test is cancelled.');
                break;
        }
    } catch (RuntimeException $e) {
        flash(error_text($e), 'error');
    }
    redirect(GroupTest::path($g));
}

if ($sid === null) {
    $_SESSION['after_signin'] = GroupTest::path($g);
}

$state = GroupTest::state($g);
$members = GroupTest::members($g);
$attempt = $member && !empty($member['attempt_id']) ? Attempt::find((int)$member['attempt_id']) : null;
$finished = GroupTest::finished($g);
$showStandings = $finished && $member && get_setting('show_result_to_student') === '1' && Access::allows('leaderboard', null, (string)$g['category']);
$standings = $showStandings ? GroupTest::standings($g) : [];
$joinBlock = $sid !== null && !$member ? GroupTest::joinBlock($g, $sid) : null;
// What stops this member starting, said before the start too (tests a day).
$testsNote = $member && in_array($state, ['waiting', 'live'], true) && !$attempt
    ? Access::startBlock('group', [], (string)$g['category'], 'test', ['id' => $sid]) : null;
$shareUrl = public_url(GroupTest::path($g));
$secondsToStart = strtotime((string)$g['starts_at']) - time();
$secondsToEnd = strtotime((string)$g['ends_at']) - time();
$madeBy = $g['made_by'] === 'staff' ? 'Your institute' : GroupTest::shortName((string)(Db::value('SELECT name FROM students WHERE id = ?', [(int)$g['owner_student_id']]) ?: 'A student'));
$num = static fn($v): string => rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.');

ob_start(); ?>
<link rel="stylesheet" href="<?= e(asset_url('assets/css/student-group.css')) ?>">
<?php
student_shell_start($g['title'], 'groups', ['head' => ob_get_clean()]);
?>
<main class="s-main">
    <div class="s-head">
        <?php if ($sid !== null): ?><a class="s-back" href="<?= e(url('student/groups.php')) ?>">&lsaquo; Group tests</a><?php endif; ?>
        <h1><?= e($g['title']) ?></h1>
        <p>Group test by <?= e($madeBy) ?> · <?= e(Exams::label((string)$g['category'])) ?> · <?= e(GroupTest::chapterLabel($g)) ?></p>
    </div>

    <div class="s-cols">
        <div class="s-grid">
            <section class="gt-hero <?= e($state) ?>">
                <?php if ($state === 'cancelled'): ?>
                    <div class="gt-eyebrow">Cancelled</div>
                    <h2>This group test will not take place</h2>
                <?php elseif ($state === 'waiting'): ?>
                    <div class="gt-eyebrow">Starts <?= e(GroupTest::when((string)$g['starts_at'])) ?></div>
                    <div class="gt-clock" data-count="<?= (int)$secondsToStart ?>" data-reload="1" aria-live="off">
                        <span><b data-d>0</b>days</span><span><b data-h>0</b>hours</span><span><b data-m>0</b>min</span><span><b data-s>0</b>sec</span>
                    </div>
                    <p>The questions open at the start time for everyone, not before. This page opens them by itself.</p>
                <?php elseif ($state === 'live'): ?>
                    <div class="gt-eyebrow">Live now · ends <?= e(date('g:i a', strtotime((string)$g['ends_at']))) ?></div>
                    <h2><?= $attempt && $attempt['status'] !== 'in_progress' ? 'You have handed in' : 'The test is open' ?></h2>
                    <p><span class="gt-left" data-count="<?= (int)$secondsToEnd ?>"></span> left for everyone. Starting late leaves less time.</p>
                <?php else: ?>
                    <div class="gt-eyebrow">Ended <?= e(GroupTest::when((string)$g['ends_at'])) ?></div>
                    <h2><?= $finished ? 'Standings are in' : 'Closing the last papers…' ?></h2>
                <?php endif; ?>

                <div class="gt-facts">
                    <span><b><?= (int)$g['question_count'] ?></b> questions</span>
                    <span><b><?= (int)$g['duration_min'] ?></b> minutes</span>
                    <span><b><?= count($members) ?></b> in it</span>
                    <?php if ($g['level']): ?><span><b><?= e(GroupTest::LEVELS[$g['level']] ?? $g['level']) ?></b> level</span><?php endif; ?>
                </div>

                <div class="gt-actions">
                    <?php if ($sid === null): ?>
                        <p class="gt-note">Sign in to join. You come back here afterwards.</p>
                        <a class="s-btn gt-go" href="<?= e(url('student/login.php')) ?>">Sign in</a>
                        <?php if (Student::signupOpen()): ?><a class="s-btn quiet" href="<?= e(url('student/signup.php')) ?>">Create a free account</a><?php endif; ?>
                    <?php elseif (!$member): ?>
                        <?php if ($joinBlock === null): ?>
                            <form method="post"><?= csrf_field() ?><input type="hidden" name="c" value="<?= e($g['code']) ?>"><input type="hidden" name="action" value="join">
                                <button type="submit" class="s-btn gt-go">Join this test</button></form>
                        <?php else: ?>
                            <p class="gt-note"><?= e($joinBlock) ?></p>
                        <?php endif; ?>
                    <?php elseif ($state === 'live' && !$attempt): ?>
                        <?php if ($testsNote !== null): ?>
                            <p class="gt-note"><?= e($testsNote) ?></p>
                        <?php else: ?>
                            <a class="s-btn gt-go" href="<?= e(url('student/instructions.php?' . http_build_query(['mode' => 'group', 'g' => $g['code']]))) ?>">Start the test</a>
                        <?php endif; ?>
                    <?php elseif ($attempt): ?>
                        <form method="post" action="<?= e(url('student/open_attempt.php')) ?>"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$attempt['id'] ?>">
                            <button type="submit" class="s-btn gt-go"><?= Attempt::acceptsAnswers($attempt) ? 'Go back to my test' : 'My result and solutions' ?></button></form>
                    <?php elseif ($state === 'waiting' && $testsNote !== null): ?>
                        <p class="gt-note"><?= e($testsNote) ?> Joining is fine; starting needs a test left.</p>
                    <?php endif; ?>
                    <?php if ($member && $member['role'] === 'joined' && $state === 'waiting'): ?>
                        <form method="post"><?= csrf_field() ?><input type="hidden" name="c" value="<?= e($g['code']) ?>"><input type="hidden" name="action" value="leave">
                            <button type="submit" class="s-btn quiet sm">Leave</button></form>
                    <?php endif; ?>
                </div>
            </section>

            <?php if ($showStandings): ?>
                <section class="s-card">
                    <h2>Standings</h2>
                    <table class="gt-table">
                        <thead><tr><th>#</th><th>Student</th><th>Score</th><th>Right</th><th>Wrong</th><th>Time</th></tr></thead>
                        <tbody>
                            <?php foreach ($standings as $r): ?>
                                <tr class="<?= (int)$r['student_id'] === $sid ? 'is-me' : '' ?>">
                                    <td><?= $r['rank'] !== null ? (int)$r['rank'] : '–' ?></td>
                                    <td><?= e(GroupTest::shortName((string)$r['name'])) ?><?= (int)$r['student_id'] === $sid ? ' (you)' : '' ?></td>
                                    <?php if ($r['sat']): ?>
                                        <td><b><?= e($num($r['score'])) ?></b> / <?= e($num($r['max_score'])) ?></td>
                                        <td><?= (int)$r['correct_count'] ?></td>
                                        <td><?= (int)$r['wrong_count'] + (int)$r['partial_count'] ?></td>
                                        <td><?= $r['taken'] !== null ? (int)floor($r['taken'] / 60) . 'm ' . ((int)$r['taken'] % 60) . 's' : '–' ?></td>
                                    <?php else: ?>
                                        <td colspan="4" class="s-muted">Did not sit</td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <p class="s-small" style="margin: 10px 0 0;">Ranked by score, then by the time taken.</p>
                </section>
            <?php elseif ($state === 'over' && $member && get_setting('show_result_to_student') !== '1'): ?>
                <div class="s-note">Your institute shows results later. The standings appear here when they do.</div>
            <?php endif; ?>
        </div>

        <aside class="s-side">
            <?php if ($member && in_array($state, ['waiting', 'live'], true) && $g['made_by'] === 'student'): ?>
                <section class="s-card gt-share">
                    <h2>Invite friends</h2>
                    <p class="s-small">Anyone with an account can join through this link<?= $state === 'waiting' ? ' until the test ends' : '' ?>, up to <?= GroupTest::MAX_MEMBERS ?> students.</p>
                    <div class="gt-link"><input class="s-input" id="gt-url" readonly value="<?= e($shareUrl) ?>" aria-label="Link to this test">
                        <button type="button" class="s-btn sm" data-copy="#gt-url">Copy</button></div>
                    <a class="s-btn quiet sm" target="_blank" rel="noopener"
                       href="<?= e('https://wa.me/?text=' . rawurlencode('Join my group test "' . $g['title'] . '" on ' . GroupTest::when((string)$g['starts_at']) . ': ' . $shareUrl)) ?>">Share on WhatsApp</a>
                    <?php if ($isOwner && $state === 'waiting'): ?>
                        <form method="post" onsubmit="return confirm('Cancel this group test for everyone?');"><?= csrf_field() ?>
                            <input type="hidden" name="c" value="<?= e($g['code']) ?>"><input type="hidden" name="action" value="cancel">
                            <button type="submit" class="s-btn quiet sm gt-danger">Cancel the test</button></form>
                    <?php endif; ?>
                </section>
            <?php endif; ?>

            <section class="s-card">
                <h2>Who is in it <span class="s-pill"><?= count($members) ?></span></h2>
                <?php if (!$member && $sid !== null): ?>
                    <p class="s-small">Join to see who else is in it.</p>
                <?php elseif ($sid === null): ?>
                    <p class="s-small">Sign in and join to see who else is in it.</p>
                <?php else: ?>
                    <ul class="gt-people">
                        <?php foreach ($members as $m): ?>
                            <li><span class="gt-av" aria-hidden="true"><?= e(mb_strtoupper(mb_substr((string)$m['name'], 0, 1))) ?></span>
                                <span><?= e(GroupTest::shortName((string)$m['name'])) ?><?= (int)$m['student_id'] === $sid ? ' (you)' : '' ?></span>
                                <?php if ($m['role'] === 'owner'): ?><span class="s-pill">Made it</span><?php endif; ?>
                                <?php if ($state === 'live' && $m['attempt_id']): ?><span class="s-pill live">Started</span><?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>

            <section class="s-card">
                <h2>How it works</h2>
                <ul class="s-small gt-how">
                    <li>The same questions for everyone, each in their own order.</li>
                    <li>The questions open at <?= e(date('g:i a', strtotime((string)$g['starts_at']))) ?>, not before, for anyone.</li>
                    <li>Every paper ends at <?= e(date('g:i a', strtotime((string)$g['ends_at']))) ?>; start on time to get the full <?= (int)$g['duration_min'] ?> minutes.</li>
                    <li>Choose the Modern or Exam Center screen when you start.</li>
                    <li>Standings appear here when the test ends.</li>
                </ul>
            </section>
        </aside>
    </div>
</main>
<script>
    (function () {
        // Counts on the device clock from the server's figure; at zero the page reloads itself.
        document.querySelectorAll('[data-count]').forEach(function (el) {
            var end = Date.now() + parseInt(el.dataset.count, 10) * 1000;
            function pad(n) { return n < 10 ? '0' + n : String(n); }
            function tick() {
                var s = Math.max(0, Math.round((end - Date.now()) / 1000));
                if (el.classList.contains('gt-clock')) {
                    el.querySelector('[data-d]').textContent = Math.floor(s / 86400);
                    el.querySelector('[data-h]').textContent = pad(Math.floor(s % 86400 / 3600));
                    el.querySelector('[data-m]').textContent = pad(Math.floor(s % 3600 / 60));
                    el.querySelector('[data-s]').textContent = pad(s % 60);
                } else {
                    el.textContent = Math.floor(s / 60) + ' min ' + pad(s % 60) + ' s';
                }
                if (s === 0) {
                    if (el.dataset.reload || el.classList.contains('gt-left')) { setTimeout(function () { location.reload(); }, 1500); }
                    return;
                }
                setTimeout(tick, 1000);
            }
            tick();
        });
        document.querySelectorAll('[data-copy]').forEach(function (b) {
            b.addEventListener('click', function () {
                var input = document.querySelector(b.dataset.copy);
                input.select();
                (navigator.clipboard ? navigator.clipboard.writeText(input.value) : Promise.reject())
                    .catch(function () { document.execCommand('copy'); })
                    .finally(function () { b.textContent = 'Copied'; setTimeout(function () { b.textContent = 'Copy'; }, 2000); });
            });
        });
    })();
</script>
<?php student_shell_end(); ?>
