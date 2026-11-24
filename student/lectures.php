<?php
/**
 * Recorded lectures for the student's batches (lib/Lectures.php, migration
 * 057): the list; each opens on student/lecture.php.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';

Student::requireStudent();
Features::guard('videos');
$sid = (int)Student::id();
if ($sid === 0) {
    flash('Lectures are for students of a batch. Sign in to see yours.', 'error');
    redirect('student/select.php');
}
$list = Lectures::forStudent($sid);

ob_start(); ?>
<style>
    .lec-list { display: grid; gap: 10px; }
    .lec { display: flex; justify-content: space-between; gap: 10px; align-items: center; text-decoration: none; color: inherit; }
    .lec b { display: block; }
    .lec-play { width: 40px; height: 40px; border-radius: 50%; background: var(--s-primary-soft); color: var(--s-primary); display: grid; place-items: center; flex-shrink: 0; font-size: 16px; }
    .lec-meter { display: flex; align-items: center; gap: 8px; margin-top: 6px; }
    .lec-track { width: 120px; max-width: 40vw; height: 6px; border-radius: 3px; background: var(--s-sunken); overflow: hidden; }
    .lec-fill { height: 100%; background: var(--s-primary); }
    .lec-done { color: var(--s-ok); font-weight: 600; }
</style>
<?php
student_shell_start('Lectures', 'lectures', ['head' => ob_get_clean()]);
?>
<main class="s-main narrow">
    <div class="s-head">
        <h1>Lectures</h1>
        <p>Recorded lectures for your batches.</p>
    </div>
    <?php if (!$list): ?>
        <section class="s-card"><p class="s-muted">No lectures yet.</p></section>
    <?php else: ?>
        <div class="lec-list">
            <?php foreach ($list as $l): ?>
                <a class="s-card lec" href="<?= e(url('student/lecture.php?id=' . (int)$l['id'])) ?>">
                    <span><b><?= e((string)$l['title']) ?></b>
                        <span class="s-small s-muted"><?= e(implode(' · ', array_filter([(string)$l['chapter_name'], (string)($l['batch_name'] ?? ''), date('j M Y', (int)strtotime((string)$l['created_at']))]))) ?></span>
                        <?php if ($l['my_done']): ?>
                            <span class="lec-meter s-small lec-done">Watched</span>
                        <?php elseif ($l['my_opened'] && Lectures::measured((string)$l['provider'])): ?>
                            <span class="lec-meter s-small s-muted"><span class="lec-track" aria-hidden="true"><span class="lec-fill" style="display: block; width: <?= (int)$l['my_percent'] ?>%"></span></span><?= (int)$l['my_percent'] ?>% watched</span>
                        <?php elseif (!$l['my_opened']): ?>
                            <span class="lec-meter s-small s-muted">Not opened yet</span>
                        <?php endif; ?></span>
                    <span class="lec-play" aria-hidden="true">&#9658;</span>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</main>
<?php student_shell_end(); ?>
