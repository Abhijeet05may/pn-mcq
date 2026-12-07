<?php
/**
 * A student's account fields (roll number, name, contact, branch, batches,
 * type, sign-in, password), in two columns. One copy, drawn inside the Add /
 * Edit window on admin/students.php and on the full admin/student_edit.php
 * page (1.92.0). It draws fields only: the caller prints the <form>, the
 * token, the id and the buttons. Saving is admin/student_edit.php's.
 *
 * $form    what to show (the account, or what was typed and came back)
 * $student the account as stored, or null for a new one
 * $choice  the password choice: keep (an account only), generate or type
 * $px      the start of the fields' ids, so two forms on one page do not share them
 */
function student_account_fields(array $form, ?array $student, string $choice, string $px = 's'): void
{
    $id = (int)($student['id'] ?? 0);
    $batches = Student::batchOptions();
    // Switched-off batches are offered only to a student already in one.
    $activeBatches = Batch::options(true);
    $ticked = array_map('intval', (array)($form['batch_ids'] ?? []));
    $shownBatches = array_filter($batches, static fn($bname, $bid) => isset($activeBatches[$bid]) || in_array($bid, $ticked, true), ARRAY_FILTER_USE_BOTH);
    $type = Student::type($form + ['signup_source' => $student['signup_source'] ?? 'staff']);
    ?>
    <div class="sa-cols">
      <div class="sa-col">
        <div class="sa-grid">
            <div class="form-group">
                <label class="form-label" for="<?= $px ?>-roll">Roll number</label>
                <input type="text" id="<?= $px ?>-roll" name="roll_no" class="form-control" maxlength="30" required value="<?= e((string)$form['roll_no']) ?>" placeholder="JEE27-014">
            </div>
            <div class="form-group">
                <label class="form-label" for="<?= $px ?>-name">Name</label>
                <input type="text" id="<?= $px ?>-name" name="name" class="form-control" maxlength="120" required value="<?= e((string)$form['name']) ?>">
            </div>
            <div class="form-group">
                <label class="form-label" for="<?= $px ?>-phone">Phone</label>
                <input type="text" id="<?= $px ?>-phone" name="phone" class="form-control" maxlength="30" value="<?= e((string)($form['phone'] ?? '')) ?>">
            </div>
            <div class="form-group">
                <label class="form-label" for="<?= $px ?>-email">Email</label>
                <input type="email" id="<?= $px ?>-email" name="email" class="form-control" maxlength="160" value="<?= e((string)($form['email'] ?? '')) ?>">
            </div>
            <?php if (Branch::on()):
                $brOptions = Branch::options();
                $brNow = (int)($form['branch_id'] ?? 0) ?: (Branch::limited() ? (int)array_key_first($brOptions) : 0); ?>
                <div class="form-group">
                    <label class="form-label" for="<?= $px ?>-branch">Branch</label>
                    <select id="<?= $px ?>-branch" name="branch_id" class="form-control">
                        <?php if (!Branch::limited()): ?><option value="">No branch</option><?php endif; ?>
                        <?php foreach ($brOptions as $brId => $brName): ?><option value="<?= (int)$brId ?>" <?= $brNow === $brId ? 'selected' : '' ?>><?= e($brName) ?></option><?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>
            <div class="form-group sa-wide">
                <label class="form-label" for="<?= $px ?>-type">Type</label>
                <select id="<?= $px ?>-type" name="account_type" class="form-control">
                    <option value="student" <?= $type === Student::TYPE_STUDENT ? 'selected' : '' ?>>Institute student — no limits, no plan needed</option>
                    <option value="user" <?= $type === Student::TYPE_USER ? 'selected' : '' ?>>User — free limits or a paid plan</option>
                </select>
            </div>
        </div>
        <?php if ($student && ($student['signup_source'] ?? 'staff') !== 'staff'): ?>
            <p class="hint">Made their own account (<?= e($student['signup_source'] === 'google' ? 'Google' : 'sign-up') ?>). Make them an institute student when they join a course; their tests and notebook stay as they are.</p>
        <?php endif; ?>
        <label class="check-inline sa-active">
            <input type="checkbox" name="is_active" value="1" <?= !empty($form['is_active']) ? 'checked' : '' ?>>
            <span>Account active: they can sign in</span>
        </label>
      </div>

      <div class="sa-col">
        <fieldset class="se-batches">
            <legend class="form-label">Batches <span class="cell-sub">tick every batch they are in</span></legend>
            <?php if (!$shownBatches): ?>
                <span class="cell-sub">No batches yet. <a href="<?= e(url('admin/batches.php')) ?>">Add one</a>.</span>
            <?php endif; ?>
            <div class="se-batch-list">
                <?php foreach ($shownBatches as $bid => $bname): ?>
                    <label><input type="checkbox" name="batch_ids[]" value="<?= (int)$bid ?>" <?= in_array($bid, $ticked, true) ? 'checked' : '' ?>><span><?= e($bname) ?><?= isset($activeBatches[$bid]) ? '' : ' (off)' ?><?= $student && (int)$bid === (int)($student['batch_id'] ?? 0) ? ' · main' : '' ?></span></label>
                <?php endforeach; ?>
            </div>
        </fieldset>

        <fieldset class="se-batches sa-pass">
            <legend class="form-label">Password</legend>
            <?php if ($id > 0): ?>
                <label class="check-inline"><input type="radio" name="password_choice" value="keep" <?= $choice === 'keep' ? 'checked' : '' ?>> <span>Keep the current password</span></label>
            <?php endif; ?>
            <label class="check-inline"><input type="radio" name="password_choice" value="generate" <?= $choice === 'generate' ? 'checked' : '' ?>> <span><?= $id > 0 ? 'Make a new password for me' : 'Make a password for me' ?></span></label>
            <label class="check-inline"><input type="radio" name="password_choice" value="type" <?= $choice === 'type' ? 'checked' : '' ?>> <span>I will type one</span></label>
            <div class="form-group">
                <label class="form-label" for="<?= $px ?>-pass">Password <span class="cell-sub">at least six characters</span></label>
                <input type="text" id="<?= $px ?>-pass" name="password" class="form-control" autocomplete="new-password"
                       onfocus="this.form.querySelector('input[name=password_choice][value=type]').checked = true;">
            </div>
            <p class="hint">A student who forgets their password cannot see it again here. Make a new one and give them that.</p>
        </fieldset>
      </div>
    </div>
    <?php
}

/**
 * The Add / Edit window's form for admin/students.php: the fields above, the
 * reasons it came back, and the buttons. It posts to admin/student_edit.php
 * with from_list, which sends the person back to the list ($back, the list's
 * own query) when it is saved, and back to this window when it is not.
 */
function student_account_window(array $form, ?array $student, string $choice, array $errors, string $back): void
{
    $id = (int)($student['id'] ?? 0);
    $close = url('admin/students.php') . $back;
    ?>
    <form method="post" action="<?= e(url('admin/student_edit.php') . ($id ? '?id=' . $id : '')) ?>" class="sa-form">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= $id ?>">
        <input type="hidden" name="from_list" value="1">
        <input type="hidden" name="back" value="<?= e($back) ?>">
        <div class="pp-head">
            <div>
                <h2 id="pp-stu-title"><?= $id ? 'Edit ' . e((string)$student['name']) : 'Add a student' ?></h2>
                <p><?= $id ? 'Roll number ' . e((string)$student['roll_no']) . '. Details, documents, parents, plan and access are on the full page.' : 'An institute student. Their details, documents and parents are added after, on their page.' ?></p>
            </div>
            <a class="pp-x pp-close" href="<?= e($close) ?>" aria-label="Close">&times;</a>
        </div>
        <div class="pp-body">
            <?php foreach ($errors as $err): ?>
                <div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div>
            <?php endforeach; ?>
            <?php student_account_fields($form, $student, $choice, $id ? 'se' : 'sa'); ?>
        </div>
        <div class="pp-foot">
            <?php if ($id): ?><a class="grow sa-more" href="<?= e(url('admin/student_edit.php?id=' . $id)) ?>">More: details, documents, parents, plan, access →</a><?php else: ?><span class="grow"></span><?php endif; ?>
            <a class="btn pp-close" href="<?= e($close) ?>">Cancel</a>
            <button type="submit" class="btn btn-primary"><?= $id ? 'Save changes' : 'Add student' ?></button>
        </div>
    </form>
    <?php
}
