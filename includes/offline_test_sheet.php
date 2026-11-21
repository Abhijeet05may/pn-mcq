<?php
/**
 * One offline test: its marks sheet (lib/OfflineTest.php, migration 058),
 * shared by teacher/offline_test.php and admin/offline_test.php. The page
 * has signed the person in and set:
 *   $sheetPage  its own path ('teacher/offline_test.php')
 *   $listPage   the list ('teacher/offline_tests.php')
 *   $area, $navKey for the header.
 * Names and roll numbers only, never a phone or email (decision F8).
 */
$me = Auth::user();
$id = (int)($_GET['id'] ?? 0);
$test = OfflineTest::forStaff($me, $id);
if (!$test) {
    flash('That test is not one you can open.', 'error');
    redirect($listPage);
}
$self = $sheetPage . '?id=' . $id;
$errors = [];
$csvErrors = [];

if (isset($_GET['csv'])) {
    $name = preg_replace('/[^a-z0-9]+/i', '-', (string)$test['title']);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . trim($name, '-') . '-marks.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Roll number', 'Name', 'Marks (out of ' . OfflineTest::num((float)$test['max_marks']) . ')', 'Remark']);
    // A cell starting with = + - @ would run as a formula in a spreadsheet.
    $safe = static fn(string $v): string => preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v;
    foreach (OfflineTest::roster($test) as $r) {
        fputcsv($out, [$safe((string)$r['roll_no']), $safe((string)$r['name']),
            $r['absent'] ? 'AB' : ($r['marks'] !== null ? OfflineTest::num((float)$r['marks']) : ''), $safe((string)$r['remark'])]);
    }
    fclose($out);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'marks') {
            $rows = [];
            foreach ((array)($_POST['shown'] ?? []) as $sid) {
                $sid = (int)$sid;
                $rows[$sid] = ['marks' => (string)($_POST['marks'][$sid] ?? ''), 'absent' => !empty($_POST['absent'][$sid]), 'remark' => (string)($_POST['remark'][$sid] ?? '')];
            }
            $n = OfflineTest::saveMarks($me, $test, $rows);
            flash('Marks saved: ' . $n . ' student' . ($n === 1 ? '' : 's') . ' have marks or "absent".' . ($test['results_at'] === null ? ' Students see them once you publish.' : ' Students see the change now.'));
            redirect($self);
        }
        if ($action === 'csv') {
            $text = (string)($_POST['csv_text'] ?? '');
            $file = $_FILES['csv_file'] ?? null;
            if ($file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file((string)$file['tmp_name'])) {
                if ((int)$file['size'] > 512 * 1024) {
                    throw new InvalidArgumentException('That file is too large for a marks list.');
                }
                $text = (string)file_get_contents((string)$file['tmp_name']);
            }
            $res = OfflineTest::importCsv($me, $test, $text);
            if ($res['errors']) {
                $csvErrors = $res['errors'];
            } else {
                flash('Marks taken from the list: ' . $res['saved'] . ' student' . ($res['saved'] === 1 ? '' : 's') . '.');
                redirect($self);
            }
        }
        if ($action === 'publish') {
            $n = OfflineTest::publish($me, $id);
            flash('Results published. ' . $n . ' student' . ($n === 1 ? '' : 's') . ' and their parents see their marks now.');
            redirect($self);
        }
        if ($action === 'details') {
            OfflineTest::update($me, $id, $_POST);
            flash('Test changed.');
            redirect($self);
        }
        if ($action === 'delete') {
            OfflineTest::delete($me, $id);
            flash('Test deleted, with its marks.');
            redirect($listPage);
        }
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    } catch (RuntimeException $e) {
        $errors[] = error_text($e);
    }
    $test = OfflineTest::find($id) ?? $test;
}

$roster = OfflineTest::roster($test);
$stats = OfflineTest::stats($id);
$canEdit = OfflineTest::mayEdit($me, $test);
$posted = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'marks';
$max = (float)$test['max_marks'];

$pageTitle = (string)$test['title'];
require __DIR__ . '/header.php';
?>
<p><a href="<?= e(url($listPage)) ?>">← Offline tests</a></p>
<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<div class="panel">
    <div class="panel-head" style="display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap;">
        <span><?= e((string)$test['title']) ?></span>
        <?= $test['results_at'] !== null ? '<span class="pill pill-ok">Published</span>' : '<span class="pill pill-warn">Not published</span>' ?>
    </div>
    <div class="panel-body">
        <p class="cell-sub" style="margin-top: 0;">
            <?= e(implode(' · ', array_filter([(string)$test['batch_name'], (string)($test['subject_name'] ?? ''), 'Held on ' . date('j M Y', (int)strtotime((string)$test['held_on'])),
                'Out of ' . OfflineTest::num($max), 'Added by ' . (string)($test['teacher_name'] ?? 'staff'),
                $test['results_at'] !== null ? 'Published ' . fmt_datetime((string)$test['results_at']) . ' by ' . (string)($test['published_by'] ?? 'staff') : '']))) ?>
        </p>
        <?php if ($test['note']): ?><p style="white-space: pre-wrap;"><?= e((string)$test['note']) ?></p><?php endif; ?>
        <div class="stat-row" style="display: flex; gap: 24px; flex-wrap: wrap;">
            <div><b><?= $stats['entered'] ?></b> / <?= count($roster) ?> <span class="cell-sub">typed</span></div>
            <div><b><?= $stats['absent'] ?></b> <span class="cell-sub">absent</span></div>
            <div><b><?= $stats['average'] !== null ? e(OfflineTest::num($stats['average'])) : '—' ?></b> <span class="cell-sub">average</span></div>
            <div><b><?= $stats['top'] !== null ? e(OfflineTest::num($stats['top'])) : '—' ?></b> <span class="cell-sub">highest</span></div>
            <div><b><?= $stats['bottom'] !== null ? e(OfflineTest::num($stats['bottom'])) : '—' ?></b> <span class="cell-sub">lowest</span></div>
        </div>
        <?php if ($test['results_at'] === null): ?>
            <form method="post" action="<?= e(basename($sheetPage)) ?>?id=<?= $id ?>" style="margin-top: 14px;"
                  onsubmit="return confirm('Publish the results? Each student and their parents see their marks, rank and remark.');">
                <?= csrf_field() ?><input type="hidden" name="action" value="publish">
                <button type="submit" class="btn btn-primary" <?= $stats['entered'] === 0 ? 'disabled' : '' ?>>Publish results</button>
                <span class="cell-sub"><?= $stats['entered'] === 0 ? 'Type some marks first.' : 'Students and parents see nothing until then.' ?></span>
            </form>
        <?php endif; ?>
    </div>
</div>

<div class="panel" id="marks">
    <div class="panel-head" style="display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap;">
        <span>Marks</span>
        <a class="btn btn-sm" href="<?= e(url($self . '&csv=1')) ?>">Download CSV</a>
    </div>
    <?php if (!$roster): ?>
        <div class="panel-body"><span class="cell-sub">The batch has no students yet.</span></div>
    <?php else: ?>
        <form method="post" action="<?= e(basename($sheetPage)) ?>?id=<?= $id ?>">
            <?= csrf_field() ?><input type="hidden" name="action" value="marks">
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Student</th><th>Marks <span class="cell-sub">out of <?= e(OfflineTest::num($max)) ?></span></th><th>Absent</th><th>Remark <span class="cell-sub">the student sees it</span></th></tr></thead>
                    <tbody>
                    <?php foreach ($roster as $r):
                        $sid = (int)$r['student_id'];
                        $mv = $posted ? (string)($_POST['marks'][$sid] ?? '') : ($r['marks'] !== null ? OfflineTest::num((float)$r['marks']) : '');
                        $ab = $posted ? !empty($_POST['absent'][$sid]) : (int)$r['absent'] === 1;
                        $rm = $posted ? (string)($_POST['remark'][$sid] ?? '') : (string)$r['remark']; ?>
                        <tr>
                            <td class="cell-main">
                                <input type="hidden" name="shown[]" value="<?= $sid ?>">
                                <?= e((string)$r['name']) ?>
                                <span class="cell-sub" style="display: block;"><?= e((string)$r['roll_no']) ?><?= (int)$r['left_batch'] ? ' · left the batch' : '' ?><?= $r['entered_by'] ? ' · typed by ' . e((string)$r['entered_by']) : '' ?></span>
                            </td>
                            <td><input type="number" name="marks[<?= $sid ?>]" class="form-control" style="max-width: 110px;" min="0" max="<?= e(OfflineTest::num($max)) ?>" step="0.25" inputmode="decimal" value="<?= e($mv) ?>" aria-label="Marks for <?= e((string)$r['name']) ?>"></td>
                            <td><input type="checkbox" name="absent[<?= $sid ?>]" value="1" <?= $ab ? 'checked' : '' ?> aria-label="<?= e((string)$r['name']) ?> was absent"></td>
                            <td><input type="text" name="remark[<?= $sid ?>]" class="form-control" maxlength="500" value="<?= e($rm) ?>" aria-label="Remark for <?= e((string)$r['name']) ?>"></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="panel-body" style="padding-top: 0;">
                <button type="submit" class="btn btn-primary">Save marks</button>
                <span class="cell-sub">A row left empty is not saved. Leave the marks empty and tick Absent for a student who did not sit it.</span>
            </div>
        </form>
    <?php endif; ?>
</div>

<div class="panel" id="csv">
    <div class="panel-head">Take marks from a list</div>
    <div class="panel-body">
        <?php foreach ($csvErrors as $err): ?>
            <div class="notice notice-error"><?= e($err) ?></div>
        <?php endforeach; ?>
        <?php if ($csvErrors): ?><p class="cell-sub">Nothing was saved. Correct the lines above and try again.</p><?php endif; ?>
        <p class="cell-sub" style="margin-top: 0;">One student a line: roll number, marks (AB for absent), and a remark if you like. Copied from a spreadsheet works too. Students not in the list keep what they have.</p>
        <form method="post" action="<?= e(basename($sheetPage)) ?>?id=<?= $id ?>" enctype="multipart/form-data">
            <?= csrf_field() ?><input type="hidden" name="action" value="csv">
            <div class="form-group">
                <label class="form-label" for="o-csv">Paste the list</label>
                <textarea id="o-csv" name="csv_text" class="form-control" rows="5" placeholder="Roll number,Marks,Remark&#10;S1024,42,Good&#10;S1025,AB"><?= e((string)($_POST['csv_text'] ?? '')) ?></textarea>
            </div>
            <div class="form-group">
                <label class="form-label" for="o-csvf">or choose a CSV file</label>
                <input type="file" id="o-csvf" name="csv_file" class="form-control" accept=".csv,.txt,text/csv">
            </div>
            <button type="submit" class="btn">Take marks from the list</button>
        </form>
    </div>
</div>

<?php if ($canEdit): ?>
    <div class="panel">
        <div class="panel-head">Change the test</div>
        <div class="panel-body">
            <form method="post" action="<?= e(basename($sheetPage)) ?>?id=<?= $id ?>">
                <?= csrf_field() ?><input type="hidden" name="action" value="details">
                <input type="hidden" name="subject_id" value="<?= (int)$test['subject_id'] ?>">
                <div class="field-row">
                    <div class="form-group grow-2">
                        <label class="form-label" for="d-title">Title</label>
                        <input type="text" id="d-title" name="title" class="form-control" maxlength="160" required value="<?= e((string)$test['title']) ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="d-day">Held on</label>
                        <input type="date" id="d-day" name="held_on" class="form-control" required max="<?= e(date('Y-m-d')) ?>" value="<?= e((string)$test['held_on']) ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="d-max">Out of</label>
                        <input type="number" id="d-max" name="max_marks" class="form-control" min="1" max="10000" step="0.5" required value="<?= e(OfflineTest::num($max)) ?>">
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label" for="d-note">Syllabus or a note</label>
                    <input type="text" id="d-note" name="note" class="form-control" maxlength="2000" value="<?= e((string)$test['note']) ?>">
                </div>
                <button type="submit" class="btn">Save changes</button>
            </form>
            <form method="post" action="<?= e(basename($sheetPage)) ?>?id=<?= $id ?>" style="margin-top: 12px;" onsubmit="return confirm('Delete this test and every mark typed for it?');">
                <?= csrf_field() ?><input type="hidden" name="action" value="delete">
                <button type="submit" class="btn btn-danger">Delete the test</button>
            </form>
        </div>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/footer.php'; ?>
