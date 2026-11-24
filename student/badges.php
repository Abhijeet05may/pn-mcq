<?php
/**
 * The student's badges (lib/Badges.php, migration 082): every badge on offer,
 * earned with its day, or how far along. Only an account has badges.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';

Student::requireStudent();
Features::guard('badges');
$sid = (int)Student::id();
if ($sid === 0 || !Badges::ready()) {
    flash('Badges are kept on an account. Sign in to see yours.', 'error');
    redirect('student/select.php');
}
Badges::check($sid);
$list = Badges::progress($sid);
$got = count(array_filter($list, static fn($b) => $b['earned_at'] !== null));

student_shell_start('Badges', 'badges');
?>
<main class="s-main">
    <div class="s-head">
        <h1>Badges</h1>
        <p><?= $got ?> of <?= count($list) ?> earned. Each is earned once, by what you do: tests, days in a row, questions answered<?= isset(Badges::offered()['lectures_10']) ? ', lectures watched' : '' ?>.</p>
    </div>
    <div class="bdg-grid">
        <?php foreach ($list as $b): $done = $b['earned_at'] !== null; ?>
            <section class="s-card bdg-card<?= $done ? '' : ' is-locked' ?>">
                <span class="bdg-ico"><?= Badges::icon($b['key']) ?></span>
                <div>
                    <h2><?= e($b['title']) ?></h2>
                    <p class="s-small s-muted"><?= e($b['text']) ?></p>
                    <?php if ($done): ?>
                        <p class="s-small"><b>Earned <?= e(date('j M Y', (int)strtotime((string)$b['earned_at']))) ?></b></p>
                    <?php elseif ($b['now'] !== null): ?>
                        <div class="bdg-track" aria-hidden="true"><span class="bdg-fill" style="width: <?= (int)floor(100 * $b['now'] / $b['goal']) ?>%"></span></div>
                        <p class="s-small s-muted"><?= number_format((int)$b['now']) ?> of <?= number_format((int)$b['goal']) ?></p>
                    <?php else: ?>
                        <p class="s-small s-muted">Not yet</p>
                    <?php endif; ?>
                </div>
            </section>
        <?php endforeach; ?>
    </div>
</main>
<?php student_shell_end(); ?>
