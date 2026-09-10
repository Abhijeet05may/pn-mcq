<?php

/**
 * Exam patterns and their marking rules.
 *
 * The reason this screen exists: when JEE changes its scheme, the fix
 * should be a number typed in here, not a code change and a deploy.
 *
 * Editing a pattern never re-marks a submitted attempt. Old attempts
 * keep the marks they were given, and the section they were given them
 * under has to survive too, or the record of *why* a mark was awarded
 * disappears with it.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

$id = (int)($_GET['id'] ?? 0);

const PARTIAL_SCHEMES = ['none', 'jee_adv_partial'];

// How many active questions each type actually has, per category. A
// section asking for 25 numerical questions when eleven exist deals
// eleven, silently, and the first anyone knows is a short paper.
$available = [];
foreach (
    Db::all(
        'SELECT c.category, q.question_type, COUNT(*) AS n
       FROM questions q
       JOIN chapters c ON c.id = q.chapter_id
      WHERE q.is_active = 1 AND c.is_visible = 1
      GROUP BY c.category, q.question_type'
    ) as $row
) {
    $available[$row['question_type']][$row['category']] = (int)$row['n'];
}

$pattern = [
    'id'           => 0,
    'name'         => '',
    'code'         => '',
    'mode'         => 'practice',
    'duration_min' => 60,
    'description'  => '',
    'instructions' => '',
    'is_active'    => 1,
];
$sections     = [];
$attemptCount = 0;
$lockedIds    = [];
$errors       = [];

if ($id > 0) {
    $row = Db::one('SELECT * FROM exam_patterns WHERE id = ?', [$id]);
    if (!$row) {
        flash('That pattern no longer exists.', 'error');
        redirect('admin/patterns.php');
    }
    $pattern  = $row;
    $sections = Db::all(
        'SELECT * FROM exam_sections WHERE pattern_id = ? ORDER BY sort_order, section_no',
        [$id]
    );
    $attemptCount = (int)Db::value(
        'SELECT COUNT(*) FROM quiz_attempts WHERE pattern_id = ?',
        [$id]
    );
    $lockedIds = array_map('intval', array_column(Db::all(
        'SELECT DISTINCT s.id
           FROM exam_sections s
           JOIN attempt_questions aq ON aq.section_id = s.id
          WHERE s.pattern_id = ?',
        [$id]
    ), 'id'));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    $pData = [
        'name'         => trim($_POST['name'] ?? ''),
        'code'         => trim($_POST['code'] ?? ''),
        'mode'         => ($_POST['mode'] ?? '') === 'mock' ? 'mock' : 'practice',
        'duration_min' => max(1, (int)($_POST['duration_min'] ?? 60)),
        'description'  => trim($_POST['description'] ?? ''),
        'instructions' => trim($_POST['instructions'] ?? ''),
        'is_active'    => !empty($_POST['is_active']) ? 1 : 0,
    ];

    $sNames = (array)($_POST['s_name'] ?? []);

    if ($pData['name'] === '' || $pData['code'] === '') {
        $errors[] = 'A pattern needs a name and a code.';
    }
    if (!array_filter($sNames, static fn($n): bool => trim((string)$n) !== '')) {
        $errors[] = 'A pattern needs at least one section.';
    }

    if ($errors === []) {
        try {
            Db::begin();

            if ($id > 0) {
                Db::update('exam_patterns', $pData, 'id = ?', [$id]);
            } else {
                $id = Db::insert('exam_patterns', $pData);
            }

            $sIds     = (array)($_POST['s_id'] ?? []);
            $sTypes   = (array)($_POST['s_type'] ?? []);
            $sCounts  = (array)($_POST['s_count'] ?? []);
            $sMarksC  = (array)($_POST['s_marks_c'] ?? []);
            $sMarksW  = (array)($_POST['s_marks_w'] ?? []);
            $sMarksU  = (array)($_POST['s_marks_u'] ?? []);
            $sPartial = (array)($_POST['s_partial'] ?? []);
            $sPassage = (array)($_POST['s_passage'] ?? []);

            $keepIds = [];
            $secNo   = 1;

            foreach ($sNames as $i => $sName) {
                if (trim((string)$sName) === '') {
                    continue;
                }

                // Both enum columns come straight from a select, and a
                // select is only a suggestion. An unlisted value would
                // reach MySQL and come back as a raw driver error rather
                // than anything anyone can act on.
                $type    = isset(QUESTION_TYPES[$sTypes[$i] ?? '']) ? $sTypes[$i] : 'single';
                $partial = in_array($sPartial[$i] ?? '', PARTIAL_SCHEMES, true)
                    ? $sPartial[$i] : 'none';

                $sData = [
                    'pattern_id'            => $id,
                    'section_no'            => $secNo,
                    'name'                  => trim((string)$sName),
                    'question_type'         => $type,
                    'question_count'        => max(1, (int)($sCounts[$i] ?? 1)),
                    'marks_correct'         => (float)($sMarksC[$i] ?? 0),
                    'marks_wrong'           => (float)($sMarksW[$i] ?? 0),
                    'marks_unattempted'     => (float)($sMarksU[$i] ?? 0),
                    'partial_scheme'        => $partial,
                    'questions_per_passage' => max(0, (int)($sPassage[$i] ?? 0)),
                    'sort_order'            => $secNo,
                ];
                $secNo++;

                $sid = (int)($sIds[$i] ?? 0);
                if ($sid > 0) {
                    Db::update('exam_sections', $sData, 'id = ? AND pattern_id = ?', [$sid, $id]);
                    $keepIds[] = $sid;
                } else {
                    $keepIds[] = Db::insert('exam_sections', $sData);
                }
            }

            // Sections dropped from the form.
            $doomed = Db::all(
                $keepIds === []
                    ? 'SELECT id, name FROM exam_sections WHERE pattern_id = ?'
                    : 'SELECT id, name FROM exam_sections WHERE pattern_id = ? AND id NOT IN ('
                    . implode(',', array_fill(0, count($keepIds), '?')) . ')',
                array_merge([$id], $keepIds)
            );

            // attempt_questions.section_id is ON DELETE SET NULL, so
            // deleting one of these would quietly strip the section name
            // and the marking rule off every paper it ever appeared in.
            // The marks themselves survive — they are stored per answer
            // — but the record of which rule produced them does not, and
            // that record is the entire point of the review screen.
            $blocked = [];
            foreach ($doomed as $d) {
                $used = (int)Db::value(
                    'SELECT COUNT(*) FROM attempt_questions WHERE section_id = ?',
                    [$d['id']]
                );
                if ($used > 0) {
                    $blocked[] = $d['name'];
                } else {
                    Db::run('DELETE FROM exam_sections WHERE id = ?', [$d['id']]);
                }
            }

            if ($blocked !== []) {
                Db::rollback();
                $errors[] = 'These sections have been used in a paper and cannot be '
                    . 'removed: ' . implode(', ', $blocked) . '. Changing their '
                    . 'marks is fine, and affects future papers only — but '
                    . 'deleting one would erase the marking rule from every '
                    . 'attempt that used it. Nothing was saved.';
            } else {
                Db::commit();
                flash('Pattern saved.', 'success');
                redirect('admin/patterns.php');
            }
        } catch (Throwable $e) {
            Db::rollback();
            error_log('Pattern save failed: ' . $e->getMessage());
            $errors[] = 'Saving failed: ' . $e->getMessage();
        }
    }

    // Show back what was typed rather than throwing it away.
    $pattern = array_merge($pattern, $pData, ['id' => $id]);
    if ($id > 0) {
        $sections = Db::all(
            'SELECT * FROM exam_sections WHERE pattern_id = ? ORDER BY sort_order, section_no',
            [$id]
        );
    }
}

$pageTitle = $id > 0 ? 'Edit pattern' : 'New pattern';
$area      = AREA_ADMIN;
$navKey    = 'patterns';
require __DIR__ . '/../includes/header.php';
?>

<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<?php if ($attemptCount > 0): ?>
    <div class="notice notice-warn">
        This pattern has been used in <?= $attemptCount ?> attempt<?= $attemptCount === 1 ? '' : 's' ?>.
        Changing a section's marks affects future papers only — attempts already
        submitted keep the marks they were given and are never re-marked. A
        section that has appeared in a paper can be edited but not removed.
    </div>
<?php endif; ?>

<form method="post" action="">
    <?= csrf_field() ?>

    <div class="panel">
        <div class="panel-head">Pattern</div>
        <div class="panel-body">
            <div class="field-row">
                <div class="form-group grow-2">
                    <label class="form-label" for="p-name">Name</label>
                    <input type="text" id="p-name" name="name" class="form-control"
                        value="<?= e($pattern['name']) ?>" required>
                </div>
                <div class="form-group">
                    <label class="form-label" for="p-code">Code</label>
                    <input type="text" id="p-code" name="code" class="form-control"
                        value="<?= e($pattern['code']) ?>" required>
                </div>
            </div>

            <div class="field-row">
                <div class="form-group">
                    <label class="form-label" for="p-mode">Mode</label>
                    <select id="p-mode" name="mode" class="form-control">
                        <option value="practice" <?= $pattern['mode'] === 'practice' ? 'selected' : '' ?>>Practice</option>
                        <option value="mock" <?= $pattern['mode'] === 'mock'     ? 'selected' : '' ?>>Mock</option>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="p-dur">Duration (minutes)</label>
                    <input type="number" id="p-dur" name="duration_min" class="form-control"
                        value="<?= (int)$pattern['duration_min'] ?>" min="1" required>
                </div>
                <div class="form-group">
                    <label class="form-label" for="p-active">Shown to students</label>
                    <select id="p-active" name="is_active" class="form-control">
                        <option value="1" <?= $pattern['is_active'] ? 'selected' : '' ?>>Yes</option>
                        <option value="0" <?= $pattern['is_active'] ? '' : 'selected' ?>>No</option>
                    </select>
                </div>
            </div>

            <div class="form-group">
                <label class="form-label" for="p-desc">Description</label>
                <input type="text" id="p-desc" name="description" class="form-control"
                    value="<?= e($pattern['description']) ?>">
                <p class="hint">For staff. Students never see this.</p>
            </div>

            <div class="form-group">
                <label class="form-label" for="p-inst">Instructions</label>
                <textarea id="p-inst" name="instructions" class="form-control" rows="4"><?= e($pattern['instructions']) ?></textarea>
                <p class="hint">Shown on the page before the clock starts.</p>
            </div>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head panel-head-split">
            <span>Sections</span>
            <button type="button" class="btn btn-sm" id="add-section">Add section</button>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Type</th>
                        <th>Count</th>
                        <th>Correct</th>
                        <th>Wrong</th>
                        <th>Blank</th>
                        <th>Partial</th>
                        <th>Q/passage</th>
                        <th class="actions"></th>
                    </tr>
                </thead>
                <tbody id="sections-body">
                    <?php
                    if ($sections === []) {
                        $sections = [[
                            'id' => 0,
                            'name' => '',
                            'question_type' => 'single',
                            'question_count' => 10,
                            'marks_correct' => 4,
                            'marks_wrong' => -1,
                            'marks_unattempted' => 0,
                            'partial_scheme' => 'none',
                            'questions_per_passage' => 0,
                        ]];
                    }

                    foreach ($sections as $s):
                        $sid    = (int)$s['id'];
                        $locked = in_array($sid, $lockedIds, true);
                        $counts = $available[$s['question_type']] ?? [];
                    ?>
                        <tr>
                            <td>
                                <input type="hidden" name="s_id[]" value="<?= $sid ?>">
                                <input type="text" name="s_name[]" class="form-control"
                                    value="<?= e($s['name']) ?>" required>
                                <?php if ($locked): ?>
                                    <p class="hint">Used in a paper — editable, not removable.</p>
                                <?php endif; ?>
                            </td>
                            <td>
                                <select name="s_type[]" class="form-control">
                                    <?php foreach (QUESTION_TYPES as $k => $label): ?>
                                        <option value="<?= e($k) ?>" <?= $s['question_type'] === $k ? 'selected' : '' ?>>
                                            <?= e($label) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td>
                                <input type="number" name="s_count[]" class="form-control"
                                    value="<?= (int)$s['question_count'] ?>" min="1" required>
                                <p class="hint">
                                    <?php if ($counts === []): ?>
                                        None available
                                    <?php else:
                                        $bits = [];
                                        foreach ($counts as $cat => $n) {
                                            $bits[] = $cat . ' ' . $n;
                                        }
                                        echo 'Available: ' . e(implode(' · ', $bits));
                                    endif; ?>
                                </p>
                            </td>
                            <td><input type="number" name="s_marks_c[]" class="form-control" step="0.01" value="<?= (float)$s['marks_correct'] ?>" required></td>
                            <td><input type="number" name="s_marks_w[]" class="form-control" step="0.01" value="<?= (float)$s['marks_wrong'] ?>" required></td>
                            <td><input type="number" name="s_marks_u[]" class="form-control" step="0.01" value="<?= (float)$s['marks_unattempted'] ?>" required></td>
                            <td>
                                <select name="s_partial[]" class="form-control">
                                    <option value="none" <?= $s['partial_scheme'] === 'none' ? 'selected' : '' ?>>None</option>
                                    <option value="jee_adv_partial" <?= $s['partial_scheme'] === 'jee_adv_partial' ? 'selected' : '' ?>>JEE Advanced</option>
                                </select>
                            </td>
                            <td><input type="number" name="s_passage[]" class="form-control" min="0" value="<?= (int)$s['questions_per_passage'] ?>"></td>
                            <td class="actions">
                                <?php if ($locked): ?>
                                    <span class="hint">Locked</span>
                                <?php else: ?>
                                    <button type="button" class="btn btn-sm btn-danger js-remove-section">Remove</button>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="row">
        <button type="submit" class="btn btn-primary">Save pattern</button>
        <a href="<?= e(url('admin/patterns.php')) ?>" class="btn">Cancel</a>
    </div>
</form>

<template id="section-template">
    <tr>
        <td>
            <input type="hidden" name="s_id[]" value="0">
            <input type="text" name="s_name[]" class="form-control" required>
        </td>
        <td>
            <select name="s_type[]" class="form-control">
                <?php foreach (QUESTION_TYPES as $k => $label): ?>
                    <option value="<?= e($k) ?>"><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </td>
        <td><input type="number" name="s_count[]" class="form-control" value="10" min="1" required></td>
        <td><input type="number" name="s_marks_c[]" class="form-control" step="0.01" value="4" required></td>
        <td><input type="number" name="s_marks_w[]" class="form-control" step="0.01" value="-1" required></td>
        <td><input type="number" name="s_marks_u[]" class="form-control" step="0.01" value="0" required></td>
        <td>
            <select name="s_partial[]" class="form-control">
                <option value="none">None</option>
                <option value="jee_adv_partial">JEE Advanced</option>
            </select>
        </td>
        <td><input type="number" name="s_passage[]" class="form-control" min="0" value="0"></td>
        <td class="actions">
            <button type="button" class="btn btn-sm btn-danger js-remove-section">Remove</button>
        </td>
    </tr>
</template>

<script>
    document.getElementById('add-section').addEventListener('click', function() {
        var tpl = document.getElementById('section-template');
        document.getElementById('sections-body').appendChild(tpl.content.cloneNode(true));
    });

    document.getElementById('sections-body').addEventListener('click', function(ev) {
        var btn = ev.target.closest('.js-remove-section');
        if (!btn) return;
        if (document.querySelectorAll('#sections-body tr').length === 1) {
            alert('A pattern needs at least one section.');
            return;
        }
        btn.closest('tr').remove();
    });
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>