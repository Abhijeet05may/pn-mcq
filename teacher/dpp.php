<?php
/**
 * A teacher's DPPs (migration 097): write one with the AI from what they
 * taught (lib/Dpp.php), or make one from their own questions and the bank
 * (lib/TeacherTest.php, kind 'dpp'); then build and send it on
 * teacher/dpp_paper.php. Drafts the AI is writing wait on teacher/dpp_draft.php.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/popup.php';
require_once __DIR__ . '/../includes/chapter_options.php';

Auth::require(AREA_TEACHER);
Features::guard('dpp');

$tid = (int)Auth::user()['id'];
$errors = [];
$aiErrors = [];
$batches = array_filter(Batch::ofTeacher($tid), static fn($b) => (int)$b['is_active'] === 1);
$form = TeacherTest::blank('dpp');
$ai = ['batch_ids' => [], 'chapter_id' => 0, 'topic_id' => 0, 'level' => 'mix', 'count' => 10, 'types' => ['single', 'numerical'], 'notes' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'ai') {
        $ai = array_merge($ai, array_intersect_key($_POST, $ai));
        $ai['batch_ids'] = array_map('intval', (array)($_POST['batch_ids'] ?? []));
        $ai['types'] = array_map('strval', (array)($_POST['types'] ?? []));
        // pictures[] as a list of single files.
        $pictures = [];
        $up = $_FILES['pictures'] ?? null;
        if (is_array($up) && is_array($up['name'] ?? null)) {
            foreach (array_keys($up['name']) as $k) {
                $pictures[] = ['tmp_name' => $up['tmp_name'][$k] ?? '', 'error' => $up['error'][$k] ?? UPLOAD_ERR_NO_FILE, 'size' => $up['size'][$k] ?? 0];
            }
        }
        try {
            $draftId = Dpp::start($tid, $ai, $pictures);
            redirect('teacher/dpp_draft.php?id=' . $draftId);
        } catch (InvalidArgumentException $e) {
            $aiErrors[] = $e->getMessage();
        }
    } elseif ($action === 'details') {
        $form = array_merge($form, array_intersect_key($_POST, $form), [
            'kind' => 'dpp',
            'multi_partial' => empty($_POST['multi_partial']) ? 0 : 1,
            'shuffle' => empty($_POST['shuffle']) ? 0 : 1,
            'batch_ids' => array_map('intval', (array)($_POST['batch_ids'] ?? [])),
            'student_ids' => array_map('intval', (array)($_POST['student_ids'] ?? [])),
        ]);
        try {
            $id = TeacherTest::save($tid, $form);
            flash('DPP made as a draft. Add its questions, then send it.');
            redirect('teacher/dpp_paper.php?id=' . $id);
        } catch (InvalidArgumentException $e) {
            $errors[] = $e->getMessage();
        }
    } elseif ($action === 'delete_draft') {
        try {
            Dpp::delete($tid, (int)($_POST['draft'] ?? 0));
            flash('Draft deleted.');
        } catch (InvalidArgumentException $e) {
            flash($e->getMessage(), 'error');
        }
        redirect('teacher/dpp.php');
    }
}

$list = TeacherTest::forTeacher($tid, 'dpp');
$drafts = Dpp::forTeacher($tid);
$aiWhy = Dpp::whyNot();
$chapters = TeacherTest::chapters($tid);
$topics = [];
if ($chapters && Question::topicReady()) {
    $topics = Db::all('SELECT t.id, t.name, t.chapter_id FROM topics t WHERE t.chapter_id IN (' . implode(',', array_map('intval', array_column($chapters, 'id'))) . ') ORDER BY t.sort_order, t.name');
}
$leftToday = Dpp::leftToday($tid);
$pdfReady = is_file(APP_ROOT . '/assets/vendor/pdfjs/pdf.min.js');
// Each batch's students, for "Only some students" (migration 067).
$rosters = [];
foreach ($batches as $b) {
    $rosters[(int)$b['id']] = ['name' => (string)$b['name'], 'students' => Batch::members((int)$b['id'])];
}
$stateLabel = ['draft' => 'Draft', 'cancelled' => 'Cancelled', 'upcoming' => 'Opens later', 'open' => 'Open now', 'closed' => 'Closed'];

// "Make one yourself" is a window, open again with what was typed when its save came back refused.
$formOpen = (bool)$errors;
$formErrors = $errors;

$pageTitle = 'DPP';
$area      = AREA_TEACHER;
$navKey    = 'teacher-dpp';
require __DIR__ . '/../includes/header.php';
?>
<?= pp_assets() ?>
<link rel="stylesheet" href="<?= e(url('assets/css/dpp.css')) ?>">

<?php if (!$batches): ?>
    <div class="notice">You have no batch yet. A DPP is set for your batches: ask the office to put you on one.</div>
<?php endif; ?>

<div class="panel" id="write-ai">
    <div class="panel-head">Write a DPP with the AI</div>
    <div class="panel-body">
        <?php if ($aiWhy !== null): ?>
            <p class="cell-sub" style="margin: 0;"><?= e($aiWhy) ?> You can still make a DPP yourself, below.</p>
        <?php elseif ($batches): ?>
            <?php foreach ($aiErrors as $err): ?><div class="notice notice-error"><?= e($err) ?></div><?php endforeach; ?>
            <p class="dpp-lead">Tell the AI what you taught. It writes the questions with answers and solutions, a second AI solves each one to check it, and you read them all before anything goes to students.</p>
            <form method="post" action="dpp.php" enctype="multipart/form-data" id="dpp-ai-form" class="dpp-form"
                  data-pdf="<?= $pdfReady ? e(url('assets/vendor/pdfjs/pdf.min.js')) : '' ?>" data-worker="<?= e(url('assets/vendor/pdfjs/pdf.worker.min.js')) ?>" data-max="<?= Dpp::MAX_PICTURES ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="ai">
                <div class="dpp-step">
                    <span class="dpp-num">1</span>
                    <div class="dpp-step-body">
                        <span class="form-label">For which batches</span>
                        <div class="dpp-checks">
                            <?php foreach ($batches as $b): ?>
                                <label class="check-inline"><input type="checkbox" name="batch_ids[]" value="<?= (int)$b['id'] ?>" <?= in_array((int)$b['id'], $ai['batch_ids'], true) || count($batches) === 1 ? 'checked' : '' ?>> <span><?= e((string)$b['name']) ?></span></label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
                <div class="dpp-step">
                    <span class="dpp-num">2</span>
                    <div class="dpp-step-body">
                        <div class="pp-grid">
                            <div class="form-group">
                                <label class="form-label" for="dpp-chap">Chapter</label>
                                <select id="dpp-chap" name="chapter_id" class="form-control" required>
                                    <option value="">Choose</option>
                                    <?= chapter_options($chapters, (int)$ai['chapter_id'], 'grouped') ?>
                                </select>
                            </div>
                            <?php if ($topics): ?>
                                <div class="form-group">
                                    <label class="form-label" for="dpp-topic">Topic <span class="cell-sub">optional</span></label>
                                    <select id="dpp-topic" name="topic_id" class="form-control">
                                        <option value="0">Any topic of the chapter</option>
                                        <?php foreach ($topics as $tp): ?><option value="<?= (int)$tp['id'] ?>" data-chapter="<?= (int)$tp['chapter_id'] ?>" <?= (int)$ai['topic_id'] === (int)$tp['id'] ? 'selected' : '' ?>><?= e((string)$tp['name']) ?></option><?php endforeach; ?>
                                    </select>
                                </div>
                            <?php endif; ?>
                            <div class="form-group">
                                <label class="form-label" for="dpp-level">Level</label>
                                <select id="dpp-level" name="level" class="form-control">
                                    <?php foreach (Dpp::LEVELS as $k => $label): ?><option value="<?= e($k) ?>" <?= $ai['level'] === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="dpp-count">How many questions</label>
                                <input type="number" id="dpp-count" name="count" class="form-control" min="<?= Dpp::MIN_COUNT ?>" max="<?= min(Dpp::MAX_COUNT, max(Dpp::MIN_COUNT, $leftToday)) ?>" value="<?= (int)$ai['count'] ?>" required>
                            </div>
                        </div>
                        <span class="form-label">Kinds of question</span>
                        <div class="dpp-checks">
                            <?php foreach (Dpp::TYPES as $k => $label): ?>
                                <label class="check-inline"><input type="checkbox" name="types[]" value="<?= e($k) ?>" <?= in_array($k, $ai['types'], true) ? 'checked' : '' ?>> <span><?= e($label) ?></span></label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
                <div class="dpp-step">
                    <span class="dpp-num">3</span>
                    <div class="dpp-step-body">
                        <label class="form-label" for="dpp-notes">What did you teach? <span class="cell-sub">optional, in your own words</span></label>
                        <textarea id="dpp-notes" name="notes" class="form-control" rows="5" maxlength="<?= Dpp::NOTES_MAX ?>" placeholder="Today: friction on a horizontal surface and on an incline, limiting friction, the angle of repose. Questions with blocks pulled by a force at an angle."><?= e((string)$ai['notes']) ?></textarea>
                        <label class="form-label" for="dpp-files" style="margin-top: var(--space-3);">Photos or a PDF of your notes <span class="cell-sub">optional, up to <?= Dpp::MAX_PICTURES ?> pages</span></label>
                        <input type="file" id="dpp-files" name="pictures[]" class="form-control" multiple accept="image/jpeg,image/png<?= $pdfReady ? ',application/pdf' : '' ?>">
                        <p class="cell-sub dpp-files-note" id="dpp-files-note">The pages are read by the AI once and then deleted. Nobody else sees them.</p>
                    </div>
                </div>
                <div class="dpp-go">
                    <button type="submit" class="btn btn-primary" id="dpp-go">Write the questions</button>
                    <span class="cell-sub">The AI can write <?= (int)$leftToday ?> more question<?= $leftToday === 1 ? '' : 's' ?> for you today.</span>
                </div>
            </form>
        <?php endif; ?>
    </div>
</div>

<?php if ($drafts): ?>
    <div class="panel">
        <div class="panel-head">Written by the AI, waiting for you</div>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Chapter</th><th>Questions</th><th>Started</th><th class="actions"></th></tr></thead>
                <tbody>
                <?php foreach ($drafts as $d): ?>
                    <tr>
                        <td class="cell-main"><a href="<?= e(url('teacher/dpp_draft.php?id=' . (int)$d['id'])) ?>"><?= e((string)$d['chapter_name']) ?><?= $d['topic_name'] ? ': ' . e((string)$d['topic_name']) : '' ?></a>
                            <span class="cell-sub" style="display: block;"><?= $d['status'] === 'ready' ? 'Ready for you to read' : 'Still being written' ?></span></td>
                        <td><?= (int)$d['written'] ?> of <?= (int)$d['want_count'] ?></td>
                        <td class="cell-sub"><?= e(fmt_datetime((string)$d['created_at'])) ?></td>
                        <td class="actions">
                            <a class="btn btn-sm btn-primary" href="<?= e(url('teacher/dpp_draft.php?id=' . (int)$d['id'])) ?>">Open</a>
                            <form method="post" action="dpp.php" class="inline-form" onsubmit="return confirm('Delete this draft and its questions?');">
                                <?= csrf_field() ?><input type="hidden" name="action" value="delete_draft"><input type="hidden" name="draft" value="<?= (int)$d['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<div class="panel">
    <div class="panel-head panel-head-split"><span>Your DPPs</span><?php if ($batches): ?><a class="btn btn-sm" href="dpp.php?open=dpp#pp-dpp" data-pp="pp-dpp">+ Make one yourself</a><?php endif; ?></div>
    <?php if (!$list): ?>
        <div class="panel-body"><span class="cell-sub">None yet. Write one with the AI above, or make one yourself from your questions and the bank.</span></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>DPP</th><th>Batches</th><th>Open</th><th>Questions</th><th>Done</th></tr></thead>
                <tbody>
                <?php foreach ($list as $t):
                    $state = TeacherTest::state($t); ?>
                    <tr>
                        <td class="cell-main"><a href="<?= e(url('teacher/dpp_paper.php?id=' . (int)$t['id'])) ?>"><?= e((string)$t['title']) ?></a>
                            <span class="cell-sub" style="display: block;"><?= e($stateLabel[$state] ?? $state) ?> · <?= TeacherTest::untimed($t) ? 'no time limit' : (int)$t['duration_min'] . ' min' ?></span></td>
                        <td><?= e((string)$t['batch_names']) ?></td>
                        <td class="cell-sub"><?= e(fmt_datetime((string)$t['opens_at'])) ?> to<br><?= e(fmt_datetime((string)$t['closes_at'])) ?></td>
                        <td><?= (int)$t['items'] ?></td>
                        <td><?= (int)$t['sat'] ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php if ($batches): ?>
    <?= pp_open('dpp', 'Make a DPP yourself', 'Made as a draft: add questions from your own and the bank, then send it.', $formOpen, 'xwide') ?>
    <?php require __DIR__ . '/../includes/teacher_test_form.php'; ?>
    <?= pp_close() ?>
<?php endif; ?>

<?php if ($pdfReady): ?><script src="<?= e(url('assets/vendor/pdfjs/pdf.min.js')) ?>"></script><?php endif; ?>
<script src="<?= e(url('assets/js/dpp-notes.js')) ?>"></script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
