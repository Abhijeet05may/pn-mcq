<?php
/**
 * DPP: daily practice problems, in tabs (only the ones this student has):
 * - From your teacher: DPPs a teacher set online for the student's batches
 *   (lib/TeacherTest.php, kind 'dpp', migration 097), done through
 *   instructions.php like any test, the result at once.
 * - My DPPs and Make new: the student's own DPPs written by the AI (2.8.0,
 *   lib/OwnDpp.php); making one goes on at student/dpp_make.php.
 * - Files: the study library's DPP files (student/notes.php, Notes::PAGES),
 *   which keeps its own addresses.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';
require_once __DIR__ . '/../includes/dpp_tabs.php';

Student::requireStudent();
$sid = (int)Student::id();
$online = $sid > 0 && Features::on('dpp') && TeacherTest::ready() && TeacherTest::kindReady() && Batch::idsOf($sid);
$ownOn = $sid > 0 && OwnDpp::offered($sid);
$filesOn = Notes::enabled() && (Notes::pageCounts()['dpp'] ?? 0) > 0;
$have = ['teacher' => $online, 'mine' => $ownOn, 'new' => $ownOn, 'files' => $filesOn];
$tab = (string)($_GET['tab'] ?? '');
if (isset($_GET['class']) || isset($_GET['subject']) || isset($_GET['chapter']) || isset($_GET['q'])) {
    $tab = 'files';
}
if (empty($have[$tab])) {
    $tab = $online ? 'teacher' : ($ownOn ? 'mine' : 'files');
}
$openCount = $online ? TeacherTest::openCount($sid, 'dpp') : 0;

if ($tab === 'files') {
    // The files, as before; with the tabs when there is more than the files.
    $dppTabs = dpp_tabs('files', $have, $openCount) ?: null;
    $notesPage = 'dpp';
    require __DIR__ . '/notes.php';
    return;
}

$showResults = get_setting('show_result_to_student') === '1';

// ---- From your teacher ----------------------------------------------------------------
$all = $now = $later = $done = [];
if ($tab === 'teacher') {
    $all = TeacherTest::forStudent($sid, 'dpp');
    foreach ($all as $t) {
        $state = TeacherTest::state($t);
        if ($t['attempt_id'] !== null && $t['attempt_status'] !== 'in_progress') {
            $done[] = $t;
        } elseif ($state === 'open' || $t['attempt_id'] !== null) {
            $now[] = $t;
        } elseif ($state === 'upcoming') {
            $later[] = $t;
        } else {
            $done[] = $t;
        }
    }
}

// ---- My DPPs and Make new -----------------------------------------------------------------
$mine = $tab === 'mine' ? OwnDpp::forStudent($sid) : [];
$draft = $ownOn ? OwnDpp::draft($sid) : null;
$left = $ownOn ? OwnDpp::leftToday($sid) : 0;
$course = '';
$courses = [];
$chapters = [];
$topics = [];
$kinds = [];
if ($tab === 'new') {
    $courses = Exams::offered();
    $course = in_array($_GET['course'] ?? '', $courses, true) ? (string)$_GET['course'] : OwnDpp::course($sid);
    $chapters = OwnDpp::chapters($course);
    $kinds = OwnDpp::kinds($course);
    if ($chapters && Question::topicReady()) {
        $topics = Db::all('SELECT id, name, chapter_id FROM topics WHERE chapter_id IN (' . implode(',', array_map('intval', array_column($chapters, 'id'))) . ') ORDER BY sort_order, name');
    }
}
$bySubject = [];
foreach ($chapters as $c) {
    $bySubject[(string)($c['subject_name'] ?? '')][] = $c;
}

/** One teacher's DPP as a card, with what the student may do. */
$card = static function (array $t) use ($showResults): void {
    $state = TeacherTest::state($t);
    $sat = $t['attempt_id'] !== null && $t['attempt_status'] !== 'in_progress';
    $untimed = TeacherTest::untimed($t);
    $pill = match (true) {
        $sat && !$t['result_hidden'] && $showResults => ['ok', 'Done'],
        $sat => ['live', 'Handed in'],
        $t['attempt_id'] !== null => ['warn', 'In progress'],
        $state === 'open' => ['warn', 'To do'],
        $state === 'upcoming' => ['', 'Opens later'],
        default => ['bad', 'Missed'],
    }; ?>
    <section class="s-card ct">
        <div class="ct-top">
            <b><?= e((string)$t['title']) ?></b>
            <span class="s-pill <?= $pill[0] ?>"><?= e($pill[1]) ?></span>
        </div>
        <p class="s-small s-muted" style="margin: 0;">
            <?= (int)$t['items'] ?> questions · <?= $untimed ? 'no time limit' : (int)$t['duration_min'] . ' minutes' ?><?= $t['teacher_name'] ? ' · ' . e((string)$t['teacher_name']) : '' ?><br>
            <?= $state === 'upcoming' ? 'Opens ' . e(fmt_datetime((string)$t['opens_at'])) . ' · ' : '' ?>Hand in by <?= e(fmt_datetime((string)$t['closes_at'])) ?>
        </p>
        <?php if ($sat): ?>
            <?php if (!$t['result_hidden'] && $showResults): ?>
                <div class="ct-row">
                    <span class="ct-score"><?= e(TeacherTest::num((float)$t['score'])) ?> <small>/ <?= e(TeacherTest::num((float)$t['max_score'])) ?></small></span>
                    <form method="post" action="<?= e(url('student/open_attempt.php')) ?>">
                        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$t['attempt_id'] ?>">
                        <button type="submit" class="s-btn">See answers and solutions</button>
                    </form>
                </div>
            <?php endif; ?>
        <?php elseif ($t['attempt_id'] !== null): ?>
            <form method="post" action="<?= e(url('student/open_attempt.php')) ?>">
                <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$t['attempt_id'] ?>">
                <button type="submit" class="s-btn">Carry on</button>
            </form>
        <?php elseif ($state === 'open'): ?>
            <a class="s-btn" href="<?= e(url('student/instructions.php?mode=teacher&t=' . (int)$t['id'])) ?>">Start the DPP</a>
        <?php endif; ?>
    </section>
<?php };

/** One of the student's own DPPs as a card. */
$ownCard = static function (array $a) use ($showResults): void {
    $closed = $a['status'] !== 'in_progress';
    $shown = $closed && $showResults && empty($a['result_hidden']);
    $running = !$closed && strtotime((string)$a['deadline_at']) > time(); ?>
    <section class="s-card ct">
        <div class="ct-top">
            <b>My DPP: <?= e((string)($a['chapter_name'] ?? 'practice')) ?></b>
            <span class="s-pill <?= $closed ? 'ok' : ($running ? 'warn' : '') ?>"><?= $closed ? 'Done' : ($running ? 'In progress' : 'Time up') ?></span>
        </div>
        <p class="s-small s-muted" style="margin: 0;"><?= (int)$a['total_questions'] ?> questions · made <?= e(fmt_datetime((string)$a['started_at'])) ?></p>
        <?php if ($shown): ?>
            <div class="ct-row">
                <span class="ct-score"><?= e(TeacherTest::num((float)$a['score'])) ?> <small>/ <?= e(TeacherTest::num((float)$a['max_score'])) ?></small></span>
                <form method="post" action="<?= e(url('student/open_attempt.php')) ?>">
                    <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
                    <button type="submit" class="s-btn">See answers and solutions</button>
                </form>
            </div>
        <?php elseif (!$closed): ?>
            <form method="post" action="<?= e(url('student/open_attempt.php')) ?>">
                <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
                <button type="submit" class="s-btn"><?= $running ? 'Carry on' : 'See where it ended' ?></button>
            </form>
        <?php endif; ?>
    </section>
<?php };

ob_start(); ?>
<style>
    .ct { display: flex; flex-direction: column; gap: 10px; }
    .ct-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 10px; }
    .ct .s-btn { align-self: flex-start; }
    .ct-row { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; }
    .ct-score { font-size: 24px; font-weight: 800; color: var(--s-primary); font-variant-numeric: tabular-nums; }
    .ct-score small { font-size: 14px; color: var(--s-ink-dim); font-weight: 600; }
    .ct-list { display: flex; flex-direction: column; gap: 10px; }
    .od-form { display: grid; gap: 14px; }
    .od-form label.s-label { display: block; margin-bottom: 6px; }
    .od-form select, .od-form .s-input { width: 100%; }
    .od-picks { display: flex; flex-wrap: wrap; gap: 8px; }
    .od-picks label { display: inline-flex; align-items: center; gap: 6px; padding: 8px 12px; border: 1px solid var(--s-line); border-radius: 999px; cursor: pointer; font-size: 14px; }
    .od-picks input { accent-color: var(--s-primary); }
    .od-note { margin: 0; font-size: 13px; color: var(--s-ink-dim); }
    /* From 900px the page takes the full width (2.9.2, owner's request): cards side by side, the form in two columns. */
    @media (min-width: 900px) {
        .dpp-page > .s-tabs { align-self: flex-start; max-width: 100%; }
        .dpp-page .ct-list { display: grid; grid-template-columns: repeat(auto-fill, minmax(360px, 1fr)); gap: 12px; }
        .dpp-page .od-form { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 18px 24px; }
        .dpp-page .od-form > .od-note, .dpp-page .od-form > div:last-of-type { grid-column: 1 / -1; }
    }
</style>
<?php
student_shell_start('DPP', 'dpp', ['head' => ob_get_clean()]);
?>
<main class="s-main dpp-page">
    <div class="s-head">
        <h1>DPP</h1>
        <p><?= match ($tab) {
            'teacher' => 'Daily practice problems from your teachers. Do each one before it closes; you see your marks and the solutions as soon as you hand it in.',
            'mine' => 'DPPs the AI made for you. Each question was solved again by a second AI, and only the ones both agreed on were kept.',
            default => 'Choose a chapter and the AI writes a DPP for you to do now. A second AI solves every question, and only the ones both agree on are kept.',
        } ?></p>
    </div>
    <?= dpp_tabs($tab, $have, $openCount) ?>

    <?php if ($tab === 'teacher'): ?>
        <?php if (!$all): ?>
            <section class="s-card"><p class="s-muted">No DPP yet. When a teacher sets one for your batch, it shows here.</p></section>
        <?php endif; ?>
        <?php if ($now): ?>
            <h2 class="s-label" style="margin: 8px 0 0;">To do · <?= count($now) ?></h2>
            <div class="ct-list"><?php foreach ($now as $t) { $card($t); } ?></div>
        <?php endif; ?>
        <?php if ($later): ?>
            <h2 class="s-label" style="margin: 8px 0 0;">Coming up</h2>
            <div class="ct-list"><?php foreach ($later as $t) { $card($t); } ?></div>
        <?php endif; ?>
        <?php if ($done): ?>
            <h2 class="s-label" style="margin: 8px 0 0;">Done and earlier</h2>
            <div class="ct-list"><?php foreach ($done as $t) { $card($t); } ?></div>
        <?php endif; ?>

    <?php elseif ($tab === 'mine'): ?>
        <?php if ($draft): ?>
            <section class="s-card"><p style="margin: 0;">A DPP is being made for you. <a href="<?= e(url('student/dpp_make.php')) ?>">See how far it has got</a></p></section>
        <?php endif; ?>
        <?php if (!$mine): ?>
            <section class="s-card">
                <p class="s-muted" style="margin-top: 0;">You have not made a DPP yet.</p>
                <a class="s-btn" href="<?= e(url('student/dpp.php?tab=new')) ?>">Make a DPP</a>
            </section>
        <?php else: ?>
            <div class="ct-list"><?php foreach ($mine as $a) { $ownCard($a); } ?></div>
        <?php endif; ?>

    <?php else: ?>
        <?php if ($draft): ?>
            <section class="s-card"><p style="margin: 0;">A DPP is being made for you. <a href="<?= e(url('student/dpp_make.php')) ?>">See how far it has got</a></p></section>
        <?php elseif ($left === 0): ?>
            <section class="s-card"><p class="s-muted" style="margin: 0;">You have made all your DPPs for today. Make the next one tomorrow.</p></section>
        <?php elseif (!$chapters || !$kinds): ?>
            <section class="s-card"><p class="s-muted" style="margin: 0;">There are no chapters to make a DPP from yet.</p></section>
        <?php else: ?>
            <?php if (count($courses) > 1): ?>
                <form method="get" action="<?= e(url('student/dpp.php')) ?>" class="s-card" style="display: flex; gap: 10px; align-items: end; flex-wrap: wrap;">
                    <input type="hidden" name="tab" value="new">
                    <div style="flex: 1; min-width: 200px;">
                        <label class="s-label" for="od-course">Course</label>
                        <select id="od-course" name="course" class="s-input" onchange="this.form.submit()">
                            <?php foreach ($courses as $cn): ?><option value="<?= e($cn) ?>" <?= $cn === $course ? 'selected' : '' ?>><?= e(Course::label($cn)) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <noscript><button type="submit" class="s-btn quiet">Show its chapters</button></noscript>
                </form>
            <?php endif; ?>
            <form method="post" action="<?= e(url('student/dpp_make.php')) ?>" class="s-card od-form" id="od-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="start">
                <input type="hidden" name="course" value="<?= e($course) ?>">
                <div>
                    <label class="s-label" for="od-chap">Chapter</label>
                    <select id="od-chap" name="chapter_id" class="s-input" required>
                        <option value="">Choose a chapter</option>
                        <?php foreach ($bySubject as $sName => $list): ?>
                            <?php if (count($bySubject) > 1): ?><optgroup label="<?= e($sName !== '' ? $sName : 'Other') ?>"><?php endif; ?>
                            <?php foreach ($list as $c): ?><option value="<?= (int)$c['id'] ?>"><?= e((string)$c['name']) ?></option><?php endforeach; ?>
                            <?php if (count($bySubject) > 1): ?></optgroup><?php endif; ?>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php if ($topics): ?>
                    <div>
                        <label class="s-label" for="od-topic">Topic <span class="s-muted">optional</span></label>
                        <select id="od-topic" name="topic_id" class="s-input">
                            <option value="0">Any topic of the chapter</option>
                            <?php foreach ($topics as $tp): ?><option value="<?= (int)$tp['id'] ?>" data-chapter="<?= (int)$tp['chapter_id'] ?>"><?= e((string)$tp['name']) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
                <div>
                    <span class="s-label">Level</span>
                    <div class="od-picks">
                        <?php foreach (Dpp::LEVELS as $k => $label): ?>
                            <label><input type="radio" name="level" value="<?= e($k) ?>" <?= $k === 'mix' ? 'checked' : '' ?>> <?= e($label) ?></label>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div>
                    <span class="s-label">How many questions</span>
                    <div class="od-picks">
                        <?php foreach (OwnDpp::COUNTS as $n): ?>
                            <label><input type="radio" name="count" value="<?= $n ?>" <?= $n === 10 ? 'checked' : '' ?>> <?= $n ?></label>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div>
                    <span class="s-label">Kinds of question</span>
                    <div class="od-picks">
                        <?php foreach ($kinds as $k): ?>
                            <label><input type="checkbox" name="types[]" value="<?= e($k) ?>" <?= $k !== 'multiple' ? 'checked' : '' ?>> <?= e(Dpp::TYPES[$k]) ?></label>
                        <?php endforeach; ?>
                    </div>
                </div>
                <p class="od-note">The AI writes it in about a minute; keep the page open. A teacher has not checked these questions: if one looks wrong, ask a doubt.<?= $left !== null ? ' You can make ' . (int)$left . ' more today.' : '' ?></p>
                <div><button type="submit" class="s-btn">Make my DPP</button></div>
            </form>
            <?php if ($topics): ?>
                <script>
                // Only the chosen chapter's topics.
                (function () {
                    var chap = document.getElementById('od-chap'), topic = document.getElementById('od-topic');
                    function sync() {
                        Array.prototype.forEach.call(topic.options, function (o) {
                            var ch = o.getAttribute('data-chapter');
                            if (!ch) return;
                            var show = ch === chap.value;
                            o.hidden = !show; o.disabled = !show;
                            if (!show && o.selected) topic.value = '0';
                        });
                    }
                    chap.addEventListener('change', sync);
                    sync();
                })();
                </script>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
</main>
<?php student_shell_end(); ?>
