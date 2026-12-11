<?php
/**
 * "Only some students": a folded list of each batch's students with a box
 * each, for homework and class tests (migration 067). Nothing ticked means
 * the whole batch. Name and roll number only (decision F8). Markup only:
 * the page passes each batch's roster; lib/Homework.php and
 * lib/TeacherTest.php check the ticks on the server.
 *
 * @param array<int, array{name:string, students:list<array>}> $rosters batch id => name and members
 * @param list<int> $chosen
 */
function pick_students(array $rosters, array $chosen, string $note = 'Leave all unticked for everyone in the batch.'): void
{
    $chosen = array_map('intval', $chosen);
    ?>
    <details class="pick-students" <?= $chosen ? 'open' : '' ?>>
        <summary class="cell-sub" style="cursor: pointer;">Only some students<?= $chosen ? ' (' . count($chosen) . ' chosen)' : '' ?></summary>
        <p class="cell-sub" style="margin: 6px 0;"><?= e($note) ?></p>
        <?php foreach ($rosters as $batchId => $r): ?>
            <fieldset data-pick-batch="<?= (int)$batchId ?>" style="border: 1px solid var(--border); border-radius: var(--radius); padding: 6px 10px; margin: 0 0 8px;">
                <legend class="cell-sub"><?= e((string)$r['name']) ?></legend>
                <?php if (!$r['students']): ?>
                    <span class="cell-sub">No students yet.</span>
                <?php endif; ?>
                <div style="display: flex; gap: 4px 14px; flex-wrap: wrap; max-height: 180px; overflow: auto;">
                    <?php foreach ($r['students'] as $s): ?>
                        <label class="check-inline"><input type="checkbox" name="student_ids[]" value="<?= (int)$s['id'] ?>" <?= in_array((int)$s['id'], $chosen, true) ? 'checked' : '' ?>>
                            <span><?= e((string)$s['name']) ?> <span class="cell-sub"><?= e((string)$s['roll_no']) ?></span></span></label>
                    <?php endforeach; ?>
                </div>
            </fieldset>
        <?php endforeach; ?>
    </details>
    <script>
        // Only the batches chosen in the same form show their students (2.10.5);
        // a hidden batch's ticks are taken off, so they are never sent. With no
        // batch chosen yet, every batch shows. Without script all show, and the
        // server still refuses a student outside the batch.
        (function () {
            var box = document.currentScript.previousElementSibling;
            var form = box && box.closest('form');
            if (!form) return;
            function sync() {
                var on = {};
                form.querySelectorAll('[name="batch_id"], [name="batch_ids[]"]').forEach(function (c) {
                    if (c.disabled || (c.type === 'checkbox' && !c.checked)) return;
                    if (c.value && c.value !== '0') on[c.value] = true;
                });
                var any = Object.keys(on).length > 0;
                box.querySelectorAll('[data-pick-batch]').forEach(function (fs) {
                    var show = !any || on[fs.getAttribute('data-pick-batch')];
                    fs.hidden = !show;
                    if (!show) fs.querySelectorAll('input[type=checkbox]').forEach(function (i) { i.checked = false; });
                });
            }
            form.addEventListener('change', function (ev) {
                if (ev.target.matches('[name="batch_id"], [name="batch_ids[]"]')) sync();
            });
            sync();
        })();
    </script>
    <?php
}
