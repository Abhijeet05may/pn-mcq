<?php
/**
 * Shown by student/start.php when a test is already running in this
 * session. Expects $existingTitle, $existingAnswered, $existingMinutes
 * and $carry (the new test's form fields, re-checked on the way back).
 */
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Test in progress - <?= e(brand_name()) ?></title>
    <?= favicon_tag() ?>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/tokens.css')) ?>">
    <style>
        body {
            font-family: var(--font-ui);
            background: var(--s-page);
            color: var(--s-ink);
            margin: 0;
            padding: var(--space-6) var(--space-4);
        }
        .box {
            max-width: 520px;
            margin: 0 auto;
            background: var(--s-card);
            border: 1px solid var(--s-line-soft);
            border-radius: var(--s-radius-lg);
            box-shadow: var(--shadow-md);
            padding: var(--space-6);
        }
        h1 { font-size: 20px; margin: 0 0 var(--space-3); }
        p  { color: var(--s-ink-dim); line-height: 1.5; margin: 0 0 var(--space-4); }
        .running {
            background: var(--s-sunken);
            border-left: 3px solid var(--s-warn);
            border-radius: var(--s-radius);
            padding: var(--space-3) var(--space-4);
            margin-bottom: var(--space-5);
        }
        .running strong { display: block; margin-bottom: 4px; }
        .running span   { font-size: 14px; color: var(--s-ink-dim); }
        .actions { display: flex; flex-direction: column; gap: var(--space-3); }
        button {
            min-height: var(--s-tap-min);
            border-radius: var(--s-radius);
            font: inherit;
            font-weight: 600;
            cursor: pointer;
            width: 100%;
        }
        .primary { background: var(--s-primary); color: var(--s-on-primary); border: none; }
        .primary:hover { background: var(--s-primary-hover); }
        .secondary { background: var(--s-card); color: var(--s-danger); border: 1px solid var(--s-line); }
        .note { font-size: 13px; color: var(--s-ink-faint); margin: var(--space-2) 0 0; }
    </style>
</head>
<body>
    <div class="box">
        <h1>You already have a test in progress</h1>
        <div class="running">
            <strong><?= e($existingTitle) ?></strong>
            <span><?= (int)$existingAnswered ?> answered · about <?= (int)$existingMinutes ?> min left</span>
        </div>
        <p>Only one test can run at a time. Go back to it, or hand it in as it stands and start the new one.</p>

        <form method="post" action="start.php" class="actions">
            <?= csrf_field() ?>
            <?php foreach ($carry as $k => $v): ?>
                <?php if ($v !== null && $v !== ''): ?>
                    <input type="hidden" name="<?= e($k) ?>" value="<?= e((string)$v) ?>">
                <?php endif; ?>
            <?php endforeach; ?>
            <button type="submit" name="existing" value="resume" class="primary">Go back to that test</button>
            <button type="submit" name="existing" value="end" class="secondary"
                    onclick="return confirm('Submit the running test as it stands? Unanswered questions will be marked as not attempted.');">Submit it and start the new test</button>
            <p class="note">Submitting marks the running test now. It cannot be reopened.</p>
        </form>
    </div>
</body>
</html>
