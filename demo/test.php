<?php
/**
 * The demo test (lib/StudentDemo.php): what it is and which screen, then the
 * students' own test screen in demo mode, then the hand-in.
 *
 * The engine sends no saves in demo mode and keeps nothing on the device; the
 * screen's payload comes from QuizScreen::sections(), which carries no key
 * (rule 1). The hand-in is marked here from the stored key (rule 2) and the
 * result kept in this session only.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/demo_shell.php';

if (!StudentDemo::offered()) {
    redirect('index.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    // The hand-in from the test screen.
    if (isset($_POST['items'])) {
        if (!StudentDemo::handIn((array)json_decode((string)$_POST['items'], true))) {
            flash('That demo test has already been handed in.', 'info');
            redirect('demo/index.php');
        }
        redirect('demo/result.php');
    }
    $why = StudentDemo::start((string)($_POST['ui'] ?? ''));
    if ($why !== null) {
        flash($why, 'error');
    }
    redirect('demo/test.php');
}

$paper = StudentDemo::paper();

// A paper whose time ran out while the visitor was away is handed in as it stands: nothing was kept from the screen.
if ($paper && StudentDemo::secondsLeft($paper) === 0 && time() - (int)$paper['started'] - (int)$paper['seconds'] > 60) {
    StudentDemo::handIn([]);
    flash('The demo test\'s time ran out while you were away.', 'info');
    redirect('demo/result.php');
}

if ($paper) {
    $questions = StudentDemo::questions($paper['ids']);
    $sections = QuizScreen::sections($questions, Attempt::passages($questions));
    $quizData = [
        'attemptId'   => 0,
        'secondsLeft' => StudentDemo::secondsLeft($paper),
        'tabSwitches' => 0,
        'answers'     => [],
        'demo'        => true,
    ];
    $candidateName = 'Demo student';
    $submitAction = 'test.php';
    $screenTitle = 'Demo test';
    $demoNotice = 'Demo test: nothing is saved. <a href="' . e(url('demo/index.php')) . '">Leave the test</a>';
    if ($paper['ui'] === ExamUi::EXAM_CENTER) {
        $canSwitch = false;
        $durationMin = max(1, (int)ceil((int)$paper['seconds'] / 60));
        require __DIR__ . '/../includes/quiz_screen_ec.php';
        exit;
    }
    require __DIR__ . '/../includes/quiz_screen.php';
    exit;
}

// ---- before the test: what it is, and which screen ----------------------------
$chapter = StudentDemo::chapter();
$count   = count(StudentDemo::ids());
$types   = array_unique(array_column(StudentDemo::questions(StudentDemo::ids()), 'question_type'));
$typeName = ['single' => 'One correct option', 'multiple' => 'More than one correct option', 'numerical' => 'A number as the answer'];
$ec = Features::on('exam_center');

demo_shell_start('Demo test', 'test');
?>
<main class="s-main narrow">
    <div class="s-head">
        <h1>Demo test</h1>
        <p><?= $chapter ? e((string)$chapter['name']) . ' · ' : '' ?><?= $count ?> questions · <?= StudentDemo::minutes() ?> minutes</p>
    </div>

    <section class="s-card">
        <h2>Marking</h2>
        <ul class="s-list">
            <?php foreach (array_keys(StudentDemo::MARKING) as $t): if (!in_array($t, $types, true)) continue; ?>
                <li><div><div class="s-row-title"><?= e($typeName[$t]) ?></div><div class="s-row-sub"><?= e(Scorer::describe(StudentDemo::MARKING[$t])) ?></div></div></li>
            <?php endforeach; ?>
        </ul>
    </section>

    <section class="s-card">
        <h2>Choose the test screen</h2>
        <div class="dm-screens">
            <form method="post" action="test.php" class="dm-screen">
                <?= csrf_field() ?>
                <input type="hidden" name="ui" value="<?= e(ExamUi::MODERN) ?>">
                <b>Modern</b>
                <span class="s-small">For a phone or a computer.</span>
                <button type="submit" class="s-btn">Start on Modern</button>
            </form>
            <?php if ($ec): ?>
                <form method="post" action="test.php" class="dm-screen dm-ec-only">
                    <?= csrf_field() ?>
                    <input type="hidden" name="ui" value="<?= e(ExamUi::EXAM_CENTER) ?>">
                    <b>Exam Center</b>
                    <span class="s-small">Computer only. The layout of the real computer-based exam.</span>
                    <button type="submit" class="s-btn quiet">Start on Exam Center</button>
                </form>
            <?php endif; ?>
        </div>
        <?php if ($ec): ?><p class="s-small dm-phone-only" style="margin: 10px 0 0;">On a computer you can also try the Exam Center screen.</p><?php endif; ?>
    </section>

    <div class="s-note">
        <strong>Nothing is saved</strong>
        Your answers stay on this screen until you hand in, and the result is kept only until you close the browser. The clock starts when you press Start.
    </div>
</main>
<?php demo_shell_end();
