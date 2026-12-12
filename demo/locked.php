<?php
/**
 * A part of the student side the demo does not open: what it gives, and that
 * it needs an account (StudentDemo::LOCKED, only the parts switched on).
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/demo_shell.php';

if (!StudentDemo::offered()) {
    redirect('index.php');
}
$key = (string)($_GET['f'] ?? '');
$locked = StudentDemo::locked();
if (!isset($locked[$key])) {
    redirect('demo/index.php');
}
$part = $locked[$key];
$join = StudentDemo::joinLink();

demo_shell_start($part['title'], $key);
?>
<main class="s-main narrow">
    <section class="s-card dm-locked">
        <span class="dm-locked-ic"><?= student_icon($key) ?></span>
        <h1><?= e($part['title']) ?></h1>
        <p><?= e($part['text']) ?></p>
        <p class="s-small"><?= demo_lock_icon() ?> <?= $key === 'classes' ? 'For the institute\'s students, who sign in with the account the institute gives them.' : 'This keeps your own work, so it needs an account. Making one is free.' ?></p>
        <div class="dm-actions">
            <?php if ($join && $key !== 'classes'): ?><a class="s-btn" href="<?= e($join[1]) ?>"><?= e($join[0]) ?></a><?php endif; ?>
            <?php if ($key === 'classes' && Student::loginMode() !== Student::LOGIN_OFF): ?><a class="s-btn" href="<?= e(url('signin.php')) ?>">Sign in</a><?php endif; ?>
            <a class="s-btn quiet" href="<?= e(url('demo/test.php')) ?>">Take the demo test</a>
        </div>
    </section>
</main>
<?php demo_shell_end();
