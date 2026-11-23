<?php
/**
 * The class test's details form (lib/TeacherTest.php), shared by
 * teacher/tests.php (a new test) and teacher/test.php (changing one).
 *
 * Expects $form (TeacherTest::blank() keys), $batches (the teacher's) and
 * optionally $editing (the test). A sent test shows only what may still
 * change: title, instructions and times.
 */
$editing = $editing ?? null;
$detailsOnly = $editing && $editing['status'] !== 'draft';
?>
<form method="post" action="<?= $editing ? 'test.php?id=' . (int)$editing['id'] : 'tests.php' ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="details">
    <div class="field-row">
        <div class="form-group grow-2">
            <label class="form-label" for="t-title">Title</label>
            <input type="text" id="t-title" name="title" class="form-control" maxlength="160" required placeholder="Unit test: Laws of motion" value="<?= e((string)$form['title']) ?>">
        </div>
        <div class="form-group">
            <label class="form-label" for="t-min">Minutes for the paper</label>
            <input type="number" id="t-min" name="duration_min" class="form-control" min="5" max="600" required value="<?= (int)$form['duration_min'] ?>">
        </div>
    </div>
    <div class="field-row">
        <div class="form-group">
            <label class="form-label" for="t-opens">Opens</label>
            <input type="datetime-local" id="t-opens" name="opens" class="form-control" required value="<?= e((string)$form['opens']) ?>">
        </div>
        <div class="form-group">
            <label class="form-label" for="t-closes">Closes</label>
            <input type="datetime-local" id="t-closes" name="closes" class="form-control" required value="<?= e((string)$form['closes']) ?>">
        </div>
    </div>
    <p class="cell-sub" style="margin-top: 0;">For a sitting at one time, make the window as long as the paper. A student who starts late gets the paper's time or until the close, whichever is less.</p>
    <?php if (!$detailsOnly): ?>
        <div class="form-group">
            <span class="form-label">Batches</span>
            <div style="display: flex; gap: 14px; flex-wrap: wrap;">
                <?php foreach ($batches as $b): ?>
                    <label class="check-inline"><input type="checkbox" name="batch_ids[]" value="<?= (int)$b['id'] ?>" <?= in_array((int)$b['id'], array_map('intval', (array)$form['batch_ids']), true) ? 'checked' : '' ?>> <span><?= e((string)$b['name']) ?></span></label>
                <?php endforeach; ?>
            </div>
            <?php if (!empty($rosters) && TeacherTest::assignReady()):
                require_once __DIR__ . '/pick_students.php';
                pick_students($rosters, (array)($form['student_ids'] ?? []), 'Leave all unticked for everyone in the ticked batches. Ticked students must be in a ticked batch.');
            endif; ?>
        </div>
        <div class="form-group">
            <span class="form-label">Marking <span class="cell-sub">for a correct answer, and for a wrong one (0 or minus); a blank scores 0</span></span>
            <div class="tt-marks">
                <?php foreach (['single' => ['marks_single_c', 'marks_single_w'], 'multiple' => ['marks_multi_c', 'marks_multi_w'], 'numerical' => ['marks_num_c', 'marks_num_w']] as $type => [$c, $w]): ?>
                    <div class="tt-mark">
                        <b><?= e(TeacherTest::TYPES[$type]) ?></b>
                        <label><span class="cell-sub">Right</span><input type="number" name="<?= $c ?>" class="form-control" step="0.25" min="0.25" max="100" value="<?= e((string)$form[$c]) ?>" required></label>
                        <label><span class="cell-sub">Wrong</span><input type="number" name="<?= $w ?>" class="form-control" step="0.25" min="-100" max="0" value="<?= e((string)$form[$w]) ?>" required></label>
                    </div>
                <?php endforeach; ?>
            </div>
            <label class="check-inline" style="margin-top: 8px;"><input type="checkbox" name="multi_partial" value="1" <?= !empty($form['multi_partial']) ? 'checked' : '' ?>> <span>One or more correct: part marks (3, 2 or 1) when some right options and no wrong one are picked</span></label>
            <label class="check-inline"><input type="checkbox" name="shuffle" value="1" <?= !empty($form['shuffle']) ? 'checked' : '' ?>> <span>Each student gets the questions of each kind in their own order</span></label>
            <?php if (KeyChallenge::ready()): ?>
            <div class="form-group" style="margin-top: var(--space-3); max-width: 320px;">
                <label class="form-label" for="t-chal">Keys open to challenge (hours after you publish)</label>
                <input type="number" id="t-chal" name="challenge_hours" class="form-control" min="0" max="<?= KeyChallenge::MAX_HOURS ?>" value="<?= (int)($form['challenge_hours'] ?? 0) ?>">
                <span class="hint">0 = none. Until then the results say Provisional.</span>
            </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <div class="form-group">
        <label class="form-label" for="t-ins">Instructions <span class="cell-sub">optional, shown before the test starts</span></label>
        <textarea id="t-ins" name="instructions" class="form-control" rows="3" maxlength="5000"><?= e((string)$form['instructions']) ?></textarea>
    </div>
    <div style="display: flex; gap: 8px;">
        <button type="submit" class="btn btn-primary"><?= $editing ? 'Save changes' : 'Make the test' ?></button>
    </div>
</form>
<style>
    .tt-marks { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 10px; }
    .tt-mark { display: grid; grid-template-columns: 1fr 1fr; gap: 6px 10px; padding: 10px; background: var(--surface-sunken); border: 1px solid var(--border); border-radius: var(--radius); }
    .tt-mark b { grid-column: 1 / -1; font-weight: 600; }
    .tt-mark label { display: grid; gap: 2px; }
</style>
