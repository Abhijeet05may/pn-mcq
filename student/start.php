<?php
require_once __DIR__ . '/../config/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('student/info.php');
}

csrf_check();

Student::requireStudent();

$mode = $_POST['mode'] ?? 'practice';
// "chapters" is a comma list; chapter_id is an older single-chapter form.
$chapterIds = Attempt::chapterList($_POST['chapters'] ?? $_POST['chapter_id'] ?? []);
$patternId = !empty($_POST['pattern_id']) ? (int)$_POST['pattern_id'] : null;
$category = trim($_POST['category'] ?? '');
$level = isset($_POST['level']) ? trim($_POST['level']) : null;
$count = in_array((int)($_POST['count'] ?? 0), Attempt::PRACTICE_COUNTS, true) ? (int)$_POST['count'] : null;

// A group test (lib/GroupTest.php) is decided by its own rules: a member,
// between its start and its end, once.
if ($mode === 'group') {
    $group = GroupTest::byCode((string)($_POST['g'] ?? ''));
    if (!$group) {
        redirect('student/groups.php');
    }
    $uiMode = in_array($_POST['ui_mode'] ?? '', ExamUi::MODES, true) ? $_POST['ui_mode'] : null;
    if ($uiMode !== null && !empty($_POST['remember_ui']) && Student::id() !== null) {
        ExamUi::setPreferred((int)Student::id(), $uiMode);
    }
    $gPattern = Pattern::find((int)$group['pattern_id']) ?? [];
    if ($uiMode === ExamUi::EXAM_CENTER && empty($_POST['ec_ready']) && in_array(ExamUi::EXAM_CENTER, ExamUi::allowed($gPattern), true)) {
        redirect('student/instructions.php?' . http_build_query(['mode' => 'group', 'g' => $group['code'], 'ui' => ExamUi::EXAM_CENTER]));
    }
    if ($uiMode === ExamUi::EXAM_CENTER && !Access::allows('exam_center', null, (string)$group['category'])) {
        $uiMode = ExamUi::MODERN;
    }
    // Another paper still running in this browser is closed only if its time is up;
    // otherwise the student goes back to it from the group page.
    if (!empty($_SESSION['attempt_id'])) {
        $existing = Attempt::find((int)$_SESSION['attempt_id']);
        if ($existing && $existing['status'] === 'in_progress' && !Attempt::acceptsAnswers($existing)) {
            Attempt::submit((int)$existing['id'], true);
        }
    }
    try {
        $_SESSION['attempt_id'] = GroupTest::start($group, $_SESSION['student'], $uiMode);
        redirect('student/quiz.php');
    } catch (RuntimeException $e) {
        flash(error_text($e), 'error');
        redirect(GroupTest::path($group));
    } catch (Throwable $e) {
        error_log('Could not start group test ' . $group['id'] . ': ' . $e->getMessage());
        flash('The test could not be started. Please try again in a moment.', 'error');
        redirect(GroupTest::path($group));
    }
}

// A class test or a DPP (lib/TeacherTest.php) is decided by its own rules: a
// student of its batches, inside its window, once.
if ($mode === 'teacher') {
    $ttest = TeacherTest::find((int)($_POST['t'] ?? 0));
    if (!$ttest || !Features::on(TeacherTest::feature($ttest))) {
        redirect($ttest ? TeacherTest::listPage($ttest) : 'student/tests.php');
    }
    $tList = TeacherTest::listPage($ttest);
    $uiMode = in_array($_POST['ui_mode'] ?? '', ExamUi::MODES, true) ? $_POST['ui_mode'] : null;
    if ($uiMode !== null && !empty($_POST['remember_ui']) && Student::id() !== null) {
        ExamUi::setPreferred((int)Student::id(), $uiMode);
    }
    $tPattern = Pattern::find((int)$ttest['pattern_id']) ?? [];
    if ($uiMode === ExamUi::EXAM_CENTER && empty($_POST['ec_ready']) && in_array(ExamUi::EXAM_CENTER, ExamUi::allowed($tPattern), true)) {
        redirect('student/instructions.php?' . http_build_query(['mode' => 'teacher', 't' => (int)$ttest['id'], 'ui' => ExamUi::EXAM_CENTER]));
    }
    if ($uiMode === ExamUi::EXAM_CENTER && !Access::allows('exam_center', null, (string)($tPattern['category'] ?? ''))) {
        $uiMode = ExamUi::MODERN;
    }
    if (!empty($_SESSION['attempt_id'])) {
        $existing = Attempt::find((int)$_SESSION['attempt_id']);
        if ($existing && $existing['status'] === 'in_progress' && !Attempt::acceptsAnswers($existing)) {
            Attempt::submit((int)$existing['id'], true);
        }
    }
    try {
        $_SESSION['attempt_id'] = TeacherTest::start($ttest, $_SESSION['student'], $uiMode);
        redirect('student/quiz.php');
    } catch (RuntimeException $e) {
        flash(error_text($e), 'error');
        redirect($tList);
    } catch (Throwable $e) {
        error_log('Could not start class test ' . $ttest['id'] . ': ' . $e->getMessage());
        flash('The test could not be started. Please try again in a moment.', 'error');
        redirect($tList);
    }
}

// Everything below arrives from a form, and a form is only a
// suggestion. What the student may start is decided here, from the
// database, not from which hidden fields the page happened to carry.
if (!in_array($mode, ['practice', 'mock'], true)) {
    redirect('student/select.php');
}

if ($mode === 'practice') {
    if (!in_array($level, ['easy', 'medium', 'hard', 'mixed'], true)) {
        redirect('student/select.php');
    }
    $chapter = $chapterIds ? Db::one('SELECT category FROM chapters WHERE id = ? AND is_visible = 1', [$chapterIds[0]]) : null;
    if (!$chapter) {
        redirect('student/select.php');
    }
    // The posted exam stands only when it offers the first chapter
    // (ExamBank); else the chapter's own exam. Any other chapter must be a
    // visible one that exam offers, or it is dropped.
    $category = Course::exists($category, true) && ExamBank::offers($category, (string)$chapter['category'])
        ? $category : (string)$chapter['category'];
    $in = implode(',', array_fill(0, count($chapterIds), '?'));
    $params = $chapterIds;
    $ok = array_map('intval', array_column(Db::all("SELECT id FROM chapters WHERE id IN ($in) AND " . ExamBank::sqlIn($category, 'category', $params) . ' AND is_visible = 1',
        $params), 'id'));
    $chapterIds = array_values(array_filter($chapterIds, static fn(int $id): bool => in_array($id, $ok, true)));
} else {
    $mockPattern = $patternId ? Pattern::find($patternId) : null;
    if (!$mockPattern || empty($mockPattern['is_active']) || $mockPattern['mode'] !== 'mock') {
        redirect('student/select.php');
    }
    // A paper tied to one exam type draws from that type's bank only.
    if (!empty($mockPattern['category']) && $mockPattern['category'] !== $category) {
        redirect('student/select.php');
    }
    $params = [];
    if (!Db::value('SELECT 1 FROM chapters WHERE ' . ExamBank::sqlIn($category, 'category', $params) . ' AND is_visible = 1 LIMIT 1', $params)) {
        redirect('student/select.php');
    }
    // A mock takes its mix from the pattern. A level smuggled into the
    // request would switch off the pattern's chapter rules.
    $level      = null;
    $chapterIds = [];
    $count      = null;
}

// The test screen asked for. ExamUi::choose() still decides, within what
// the pattern allows, when the attempt is written.
$uiMode = in_array($_POST['ui_mode'] ?? '', ExamUi::MODES, true) ? $_POST['ui_mode'] : null;
if ($uiMode !== null && !empty($_POST['remember_ui']) && Student::id() !== null) {
    ExamUi::setPreferred((int)Student::id(), $uiMode);
}
// Exam Center has its own two instruction pages, with the declaration,
// before the paper starts. They post back here with ec_ready.
$uiPattern = $mode === 'practice'
    ? (Pattern::resolvePracticePattern($category) ?? Pattern::byCode(Pattern::PRACTICE_CODE))
    : $mockPattern;
if ($uiMode === ExamUi::EXAM_CENTER && empty($_POST['ec_ready'])
    && in_array(ExamUi::EXAM_CENTER, ExamUi::allowed($uiPattern ?? []), true)) {
    $query = $mode === 'practice'
        ? ['mode' => $mode, 'chapters' => implode(',', $chapterIds), 'level' => $level, 'count' => $count, 'category' => $category]
        : ['mode' => $mode, 'pattern_id' => $patternId, 'category' => $category];
    redirect('student/instructions.php?' . http_build_query(array_filter($query, static fn($v): bool => $v !== null && $v !== '') + ['ui' => ExamUi::EXAM_CENTER]));
}

// A test already running in this session. Silently resuming it, as this
// used to, sent a student who had chosen a new chapter straight back
// into the old paper with no way out. They now choose; a refresh of
// the test screen never comes through here, so it still resumes.
if (!empty($_SESSION['attempt_id'])) {
    $existing = Attempt::find((int)$_SESSION['attempt_id']);
    if ($existing && $existing['status'] === 'in_progress') {
        $choice = $_POST['existing'] ?? '';
        if (!Attempt::acceptsAnswers($existing)) {
            // Its time and the grace window are both over: close it as
            // the clock would have, and carry on with the new one.
            Attempt::submit((int)$existing['id'], true);
        } elseif ($choice === 'resume') {
            redirect('student/quiz.php');
        } elseif ($choice === 'end') {
            Attempt::submit((int)$existing['id'], Attempt::timeIsUp($existing));
        } else {
            $existingTitle = Attempt::title($existing);
            $existingAnswered = (int)Db::value(
                'SELECT COUNT(*) FROM attempt_answers
                  WHERE attempt_id = ? AND answer_value IS NOT NULL AND answer_value <> \'\'',
                [(int)$existing['id']]
            );
            $existingMinutes = (int)ceil(Attempt::secondsLeft($existing) / 60);
            // A DPP has no clock: its deadline is the day it closes (2.10.6).
            $existingUntimed = ($existing['mode'] ?? '') === 'teacher' && !empty($existing['teacher_test_id'])
                && TeacherTest::untimed(TeacherTest::find((int)$existing['teacher_test_id']) ?? []);
            $existingDeadline = (string)($existing['deadline_at'] ?? '');
            $carry = [
                'mode'       => $mode,
                'chapters'   => implode(',', $chapterIds),
                'pattern_id' => $patternId,
                'category'   => $category,
                'level'      => $level,
                'count'      => $count,
                'ui_mode'    => $uiMode,
                'ec_ready'   => $_POST['ec_ready'] ?? null,
            ];
            require __DIR__ . '/../includes/student_existing_attempt.php';
            exit;
        }
    }
}

// Generate new attempt
try {
    if ($mode === 'practice') {
        $pattern = Pattern::resolvePracticePattern($category) ?? Pattern::byCode(Pattern::PRACTICE_CODE);
        if (!$pattern) {
            throw new RuntimeException("Practice pattern not found.");
        }
        $patternId = (int)$pattern['id'];
    } else {
        if (!$patternId) {
            throw new RuntimeException("Pattern ID missing.");
        }
    }

    // The instructions page already withholds the button. This is for
    // the request that did not come from that page.
    $closed = Pattern::closedReason(Pattern::find($patternId) ?? [], $_SESSION['student']['phone'] ?? null, Student::id());
    if ($closed !== null) {
        throw new RuntimeException($closed);
    }

    // Checked again here, not only on the welcome form: a block made
    // while a guest is already on the site must stop their next test.
    if (Student::id() === null && Guest::isBlocked($_SESSION['student']['phone'] ?? null, $_SESSION['student']['email'] ?? null)) {
        throw new RuntimeException(Guest::BLOCKED_MESSAGE);
    }

    // What this person's account or plan allows (lib/Access.php): tests
    // left, mock papers, several chapters, the first chapter only.
    $block = Access::startBlock($mode, $chapterIds, $category);
    if ($block !== null) {
        throw new RuntimeException($block);
    }
    if ($mode === 'practice') {
        $patternTotal = array_sum(array_map(static fn(array $s): int => (int)$s['question_count'], Pattern::sections($patternId)));
        $count = Access::clampCount($count, $patternTotal, null, $category);
    }
    if ($uiMode === ExamUi::EXAM_CENTER && !Access::allows('exam_center', null, $category)) {
        $uiMode = ExamUi::MODERN;
    }

    $attemptId = Attempt::start(
        $_SESSION['student'],
        $mode,
        $patternId,
        $chapterIds,
        $category,
        $level,
        $count,
        $uiMode
    );

    $_SESSION['attempt_id'] = $attemptId;
    redirect('student/quiz.php');

} catch (RuntimeException $e) {
    // Our own messages, written to be read: "no questions available
    // for this selection yet".
    exit(e(error_text($e)) . ' <a href="' . e(url('student/select.php')) . '">Choose a different test</a>');
} catch (Throwable $e) {
    // Anything else is a fault, and its text can hold SQL or a file
    // path. The log gets the detail; the student gets a sentence.
    error_log('Could not start attempt: ' . $e->getMessage());
    exit('The test could not be started. Please try again in a moment. '
        . '<a href="' . e(url('student/select.php')) . '">Go back</a>');
}
