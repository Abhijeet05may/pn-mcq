<?php
/**
 * Feedback surveys for the student (lib/Survey.php, migration 086; decision
 * F71): the open ones for their batches, and one to answer. Anonymous: the
 * answers are kept apart from who gave them.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';
require_once __DIR__ . '/../includes/survey_person.php';

Student::requireStudent();
Features::guard('surveys');
$sid = (int)Student::id();
if ($sid === 0 || !Survey::ready()) {
    flash('Surveys are for students with an account.', 'error');
    redirect('student/select.php');
}
$list = Survey::forStudent($sid);
$error = null;
$id = (int)($_GET['id'] ?? 0);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        Survey::answer('s', $sid, $id, $_POST);
        flash('Thank you. Your answers are in, with no name on them.');
        redirect('student/surveys.php');
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    }
}
$survey = null;
foreach ($list as $s) {
    if ((int)$s['id'] === $id && !(int)$s['answered']) {
        $survey = $s;
    }
}
if ($id && !$survey) {
    redirect('student/surveys.php');
}

student_shell_start('Surveys', 'surveys');
?>
<main class="s-main narrow">
    <div class="s-head">
        <h1>Surveys</h1>
        <p>The institute asks what you think. Nobody sees who said what.</p>
    </div>
    <?php if ($survey): survey_person_form($survey, Survey::questions((int)$survey['id']), 'student/surveys.php', $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : [], $error); else: survey_person_list($list, 'student/surveys.php'); endif; ?>
</main>
<?php student_shell_end(); ?>
