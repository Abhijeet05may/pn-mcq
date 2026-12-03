<?php
/**
 * Feedback surveys for a parent (lib/Survey.php, migration 086; decision
 * F71): the open ones for their children's batches, and one to answer.
 * Anonymous: the answers are kept apart from who gave them.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/parent_shell.php';
require_once __DIR__ . '/../includes/survey_person.php';

$parent = Guardian::requireParent();
Features::guard('surveys');
$children = Guardian::children((int)$parent['id']);
if (!$children || !Survey::ready()) {
    redirect('parent/index.php');
}
$list = Survey::forParent($parent);
$error = null;
$id = (int)($_GET['id'] ?? 0);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        Survey::answer('p', (int)$parent['id'], $id, $_POST, $parent);
        flash('Thank you. Your answers are in, with no name on them.');
        redirect('parent/surveys.php');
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
    redirect('parent/surveys.php');
}

parent_open('Surveys', $parent, $children, (int)$children[0]['id'], 'surveys');
?>
<h1 style="margin: 0;">Surveys</h1>
<p class="s-muted" style="margin: 0;">The institute asks what you think. Nobody sees who said what.</p>
<?php if ($survey): survey_person_form($survey, Survey::questions((int)$survey['id']), 'parent/surveys.php', $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : [], $error); else: survey_person_list($list, 'parent/surveys.php'); endif; ?>
<?php parent_close(); ?>
