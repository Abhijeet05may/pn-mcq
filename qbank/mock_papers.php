<?php
/**
 * Full mock tests uploaded from a file (lib/MockPaper.php, migration 089):
 * the list of uploaded papers and the form for a new one. Reading the file
 * leaves it waiting in the session for qbank/mock_preview.php, where the
 * questions are checked and the paper is saved as a draft.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/popup.php';

Auth::require(AREA_QBANK);

$courses = MockPaper::courses();
$ready = MockPaper::ready();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $ready) {
    csrf_check();
    $course = (string)($_POST['course'] ?? '');
    try {
        $details = MockPaper::details($_POST, true);
        $marks = MockPaper::marks((array)($_POST['marks'] ?? []), $details['category']);
        $import = MockPaper::read(is_array($_FILES['sheet'] ?? null) ? $_FILES['sheet'] : [], $details['category'], (int)($_POST['subject_id'] ?? 0));
        MockPaper::discard($_SESSION['mock_import']['import'] ?? null);
        $_SESSION['mock_import'] = ['import' => $import, 'details' => $details, 'marks' => $marks, 'mock_id' => 0];
        redirect('qbank/mock_preview.php');
    } catch (InvalidArgumentException | RuntimeException $e) {
        // The reason goes back into the window with what was typed (1.94.0).
        $_SESSION['mock_form'] = array_intersect_key($_POST, array_flip(['course', 'name', 'subject_id', 'duration_min', 'opens_at', 'closes_at', 'max_attempts', 'description', 'marks']))
            + ['_error' => error_text($e)];
        redirect('qbank/mock_papers.php');
    }
}

$form = (array)($_SESSION['mock_form'] ?? []);
unset($_SESSION['mock_form']);
$course0 = in_array($form['course'] ?? '', $courses, true) ? (string)$form['course'] : ($courses[0] ?? '');
$subjectsBy = [];
$marksBy = [];
foreach ($courses as $c) {
    $subjectsBy[$c] = array_map(static fn($s) => ['id' => (int)$s['id'], 'name' => (string)$s['name']], MockPaper::subjects($c));
    $marksBy[$c] = MockPaper::defaultMarks($c);
}
$marks0 = $marksBy[$course0] ?? MockPaper::DEFAULT_MARKS;
$papers = MockPaper::all();
$waiting = !empty($_SESSION['mock_import']['import']);
$num = static fn(float $v): string => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
// The new paper's form is a window (1.94.0), open again with what was typed when the file could not be read.
$formOpen = $form !== [];

$pageTitle = 'Mock tests from a file';
$area      = AREA_QBANK;
$navKey    = 'mock-upload';
require __DIR__ . '/../includes/header.php';
?>
<link rel="stylesheet" href="<?= e(asset_url('assets/css/mock-papers.css')) ?>">
<?= pp_assets() ?>

<?php if (!$ready): ?>
    <div class="panel"><div class="panel-body"><div class="empty-state"><strong>Database update needed</strong>Run migration 089 to upload mock tests.</div></div></div>
<?php else: ?>

<?php if ($waiting): ?>
    <div class="panel"><div class="panel-body mp-actions">
        <span>A file you read is waiting to be checked and saved.</span>
        <a class="btn btn-primary btn-sm" href="<?= e(url('qbank/mock_preview.php')) ?>">Go back to it</a>
    </div></div>
<?php endif; ?>

<?= pp_open('mock', 'New mock test', 'One file of one subject to start with; more subjects are added as more files on the paper\'s page.', $formOpen, 'xwide') ?>
    <form method="post" action="mock_papers.php" enctype="multipart/form-data" id="mp-new">
      <div class="pp-body">
        <?= csrf_field() ?>
        <?php if (!empty($form['_error'])): ?><div class="notice notice-error" style="margin: 0;"><?= e((string)$form['_error']) ?></div><?php endif; ?>
      <div class="pp-cols"><div class="pp-col">
        <div class="pp-grid">
            <div class="form-group">
                <label class="form-label" for="mp-course">Course</label>
                <select id="mp-course" name="course" class="form-control" required>
                    <?php foreach ($courses as $c): ?>
                        <option value="<?= e($c) ?>" <?= $c === $course0 ? 'selected' : '' ?>><?= e($c) ?></option>
                    <?php endforeach; ?>
                </select>
                <span class="hint">Students of this course see the paper under its mock tests.</span>
            </div>
            <div class="form-group">
                <label class="form-label" for="mp-name">Paper name</label>
                <input type="text" id="mp-name" name="name" class="form-control" maxlength="120" required value="<?= e((string)($form['name'] ?? '')) ?>" placeholder="JEE Main Full Syllabus Mock 1">
            </div>
            <div class="form-group">
                <label class="form-label" for="mp-subject">Subject of this file</label>
                <select id="mp-subject" name="subject_id" class="form-control" required>
                    <?php foreach ($subjectsBy[$course0] ?? [] as $s): ?>
                        <option value="<?= $s['id'] ?>" <?= (int)($form['subject_id'] ?? 0) === $s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <span class="hint">More subjects (Chemistry, Maths) can be added as more files on the paper's page.</span>
            </div>
            <div class="form-group">
                <label class="form-label" for="mp-min">Time (minutes)</label>
                <input type="number" id="mp-min" name="duration_min" class="form-control" min="1" max="<?= MockPaper::MAX_MINUTES ?>" required value="<?= e((string)($form['duration_min'] ?? 60)) ?>">
            </div>
            <div class="form-group">
                <label class="form-label" for="mp-opens">Opens <span class="cell-sub">(optional)</span></label>
                <input type="datetime-local" id="mp-opens" name="opens_at" class="form-control" value="<?= e((string)($form['opens_at'] ?? '')) ?>">
            </div>
            <div class="form-group">
                <label class="form-label" for="mp-closes">Closes <span class="cell-sub">(optional)</span></label>
                <input type="datetime-local" id="mp-closes" name="closes_at" class="form-control" value="<?= e((string)($form['closes_at'] ?? '')) ?>">
            </div>
            <div class="form-group">
                <label class="form-label" for="mp-att">Attempts per student</label>
                <input type="number" id="mp-att" name="max_attempts" class="form-control" min="0" max="99" value="<?= e((string)($form['max_attempts'] ?? 1)) ?>">
                <span class="hint">0 means no limit.</span>
            </div>
        </div>
      </div><div class="pp-col">

        <div class="form-group">
            <label class="form-label">Marking</label>
            <table class="mp-marks" id="mp-marks">
                <thead><tr><th>Question type</th><th>Right answer</th><th>Wrong answer</th><th></th></tr></thead>
                <tbody>
                <?php foreach (MockPaper::TYPES as $t => $label):
                    $mk = $form['marks'][$t] ?? null; ?>
                    <tr data-type="<?= e($t) ?>">
                        <td><?= e($label) ?></td>
                        <td><input type="number" step="0.25" name="marks[<?= e($t) ?>][correct]" class="form-control" aria-label="<?= e($label) ?>: marks for a right answer" value="<?= e($num((float)($mk['correct'] ?? $marks0[$t]['correct']))) ?>"></td>
                        <td><input type="number" step="0.25" name="marks[<?= e($t) ?>][wrong]" class="form-control" aria-label="<?= e($label) ?>: marks for a wrong answer" value="<?= e($num((float)($mk['wrong'] ?? $marks0[$t]['wrong']))) ?>"></td>
                        <td><?php if ($t === 'multiple'): ?><label><input type="checkbox" name="marks[multiple][partial]" value="1" <?= ($mk === null ? $marks0['multiple']['partial'] === 'jee_adv_partial' : !empty($mk['partial'])) ? 'checked' : '' ?>> JEE Advanced part marks</label><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <span class="hint">Filled from the course's practice marking. Only the types in your file are used, and each can be changed on the paper's page until someone sits it.</span>
        </div>

        <div class="form-group">
            <label class="form-label" for="mp-file">The file (.xlsx or CSV)</label>
            <input type="file" id="mp-file" name="sheet" class="form-control" accept=".xlsx,.csv,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required>
            <details class="mp-format">
                <summary>The file's format</summary>
                <p>One question a row, the same format as Bulk upload's Excel import. The first row names the columns:</p>
                <p><code>S.No</code>, <code>Type</code> (single, multiple or numerical), <code>Question</code>, <code>Question Image (SVG)</code>,
                    <code>Option (a)</code> to <code>Option (d)</code> with their <code>Image (SVG)</code> columns, <code>Correct Option</code> ((b), or the number for numerical),
                    <code>Solution</code>, <code>Solution Image (SVG)</code>, <code>Difficulty</code> and <code>Topic</code> (each question is filed under its Topic as written; results show how each topic went).</p>
                <p>Questions keep the file's order. They belong to this paper only: they never join the question bank, practice or another paper.</p>
            </details>
        </div>
      </div></div>
      </div>
      <div class="pp-foot"><a class="btn pp-close" href="mock_papers.php">Cancel</a><button type="submit" class="btn btn-primary">Read the file</button></div>
    </form>
<?= pp_close() ?>

<div class="panel">
    <div class="panel-head panel-head-split"><span>Uploaded mock tests</span><a class="btn btn-sm btn-primary" href="mock_papers.php?open=mock#pp-mock" data-pp="pp-mock">+ New mock test</a></div>
    <?php if (!$papers): ?>
        <div class="panel-body"><div class="empty-state"><strong>No mock tests yet</strong>Press New mock test. A paper you upload appears here as a draft until you publish it.</div></div>
    <?php else: ?>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Paper</th><th>Course</th><th>Subjects</th><th class="num">Questions</th><th class="num">Time</th><th>State</th><th class="num">Sat</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($papers as $p):
                $closed = !empty($p['closes_at']) && strtotime((string)$p['closes_at']) <= time();
                $state = !(int)$p['is_active'] ? ['Draft', ''] : ($closed ? ['Closed', ''] : ['Live', 'pill-ok']); ?>
                <tr>
                    <td><?= e((string)$p['name']) ?><div class="cell-sub">by <?= e((string)($p['created_by_name'] ?? 'staff')) ?>, <?= e(fmt_datetime((string)$p['created_at'])) ?></div></td>
                    <td><?= e((string)$p['category']) ?></td>
                    <td><ul class="mp-subj"><?php foreach (Pattern::subjectNames(['id' => $p['pattern_id'], 'category' => $p['category']]) as $sn): ?><li><?= e($sn) ?></li><?php endforeach; ?></ul></td>
                    <td class="num"><?= (int)$p['questions'] ?></td>
                    <td class="num"><?= (int)$p['duration_min'] ?> min</td>
                    <td><span class="pill <?= $state[1] ?>"><?= $state[0] ?></span></td>
                    <td class="num"><?= (int)$p['attempts'] ?></td>
                    <td><a class="btn btn-sm" href="<?= e(url('qbank/mock_paper.php?id=' . (int)$p['id'])) ?>">Open</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
</div>

<script>
(function () {
    'use strict';
    var subjects = <?= json_encode($subjectsBy, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    var marks = <?= json_encode($marksBy, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    var course = document.getElementById('mp-course');
    var subject = document.getElementById('mp-subject');
    var num = function (v) { return String(Math.round(v * 100) / 100); };
    course.addEventListener('change', function () {
        var list = subjects[course.value] || [];
        subject.innerHTML = '';
        list.forEach(function (s) {
            var o = document.createElement('option');
            o.value = s.id;
            o.textContent = s.name;
            subject.appendChild(o);
        });
        var m = marks[course.value];
        if (!m) { return; }
        document.querySelectorAll('#mp-marks tr[data-type]').forEach(function (tr) {
            var t = m[tr.getAttribute('data-type')];
            if (!t) { return; }
            tr.querySelector('input[name$="[correct]"]').value = num(t.correct);
            tr.querySelector('input[name$="[wrong]"]').value = num(t.wrong);
            var p = tr.querySelector('input[type="checkbox"]');
            if (p) { p.checked = t.partial === 'jee_adv_partial'; }
        });
    });
})();
</script>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
