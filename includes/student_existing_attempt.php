<?php
/**
 * Shown by student/start.php when a test is already running in this
 * session. Expects $existingTitle, $existingAnswered, $existingMinutes
 * and $carry (the new test's form fields, re-checked on the way back).
 */
require_once __DIR__ . '/student_shell.php';
student_shell_start('Test in progress');
?>
<main class="s-main narrow">
    <div class="s-head">
        <h1>You already have a test in progress</h1>
        <p>Only one test can run at a time. Go back to it, or hand it in as it stands and start the new one.</p>
    </div>

    <div class="s-note warn">
        <strong><?= e($existingTitle) ?></strong>
        <?php if (!empty($existingUntimed) && ($existingDeadline ?? '') !== ''): ?>
            <?= (int)$existingAnswered ?> answered · no time limit, open until <?= e(fmt_datetime($existingDeadline)) ?>.
        <?php else: ?>
            <?= (int)$existingAnswered ?> answered · about <?= (int)$existingMinutes ?> min left. The clock keeps running.
        <?php endif; ?>
    </div>

    <form method="post" action="start.php" class="s-card" style="display: flex; flex-direction: column; gap: 10px;">
        <?= csrf_field() ?>
        <?php foreach ($carry as $k => $v): ?>
            <?php if ($v !== null && $v !== ''): ?>
                <input type="hidden" name="<?= e($k) ?>" value="<?= e((string)$v) ?>">
            <?php endif; ?>
        <?php endforeach; ?>
        <button type="submit" name="existing" value="resume" class="s-btn block">Go back to that test</button>
        <button type="submit" name="existing" value="end" class="s-btn danger block"
                onclick="return confirm('Submit the running test as it stands? Unanswered questions will be marked as not attempted.');">Submit it and start the new test</button>
        <p class="s-small" style="margin: 0;">Submitting marks the running test now. It cannot be reopened.</p>
    </form>
</main>
<?php student_shell_end(); ?>
