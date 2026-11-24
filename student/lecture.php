<?php
/**
 * One recorded lecture (lib/Lectures.php): the host's player, its address
 * made for this view (a Bunny link that runs out, a VdoCipher one-time code
 * with the name drawn on the video), and the student's name and roll number
 * laid faintly over it, as on the notes reader. Only a student who may watch
 * it (Lectures::canWatch()).
 *
 * How much was played is kept from the player's own messages
 * (assets/js/lecture-progress.js, migration 081), with "Continue from" where
 * the student stopped. Opening it is recorded on every host.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';

Student::requireStudent();
Features::guard('videos');
$sid = (int)Student::id();
$l = Lectures::find((int)($_GET['id'] ?? 0));
if (!$l || !Lectures::canWatch($l, $sid)) {
    http_response_code(404);
    flash('That lecture is not open to you.', 'error');
    redirect('student/lectures.php');
}
$me = $_SESSION['student'] ?? [];
$mark = trim((string)($me['name'] ?? '') . ' · ' . (Student::showsRoll($me) ? (string)($me['roll_no'] ?? '') : substr((string)($me['phone'] ?? ''), -4)));
$error = null;
try {
    $src = Lectures::embed($l, $mark);
} catch (RuntimeException $e) {
    $src = null;
    $error = error_text($e);
}
$view = $src !== null ? Lectures::opened($l, $sid) : null;
$measured = Lectures::measured((string)$l['provider']) && $view !== null;
$percent = (int)($view['percent'] ?? 0);
$done = !empty($view['completed_at']);
$resume = (int)($view['position_sec'] ?? 0);
$dur = (int)($view['duration_sec'] ?? $l['duration_sec'] ?? 0);
$offerResume = $measured && $resume >= 15 && ($dur === 0 || $resume < $dur - 15);

ob_start(); ?>
<style>
    .lec-frame { position: relative; width: 100%; aspect-ratio: 16 / 9; background: var(--s-sunken); border-radius: var(--s-radius); overflow: hidden; }
    .lec-frame iframe { position: absolute; inset: 0; width: 100%; height: 100%; border: 0; }
    .lec-mark { position: absolute; inset: 0; pointer-events: none; display: grid; place-items: center; }
    .lec-mark span { color: var(--s-note-mark); font-size: clamp(12px, 2.4vw, 20px); transform: rotate(-18deg); white-space: nowrap; user-select: none; }
    .lec-progress { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; margin: 0 0 12px; }
    .lec-track { flex: 1 1 160px; height: 8px; border-radius: 4px; background: var(--s-sunken); overflow: hidden; }
    .lec-fill { height: 100%; background: var(--s-primary); border-radius: 4px; }
    .lec-progress .s-small { min-width: 90px; }
</style>
<?php
student_shell_start((string)$l['title'], 'lectures', ['head' => ob_get_clean()]);
?>
<main class="s-main">
    <div class="s-head">
        <a class="s-back" href="<?= e(url('student/lectures.php')) ?>">&lsaquo; All lectures</a>
        <h1><?= e((string)$l['title']) ?></h1>
        <?php if ($l['chapter_name']): ?><p><?= e((string)$l['chapter_name']) ?></p><?php endif; ?>
    </div>
    <?php if ($error): ?>
        <section class="s-card"><p class="s-muted"><?= e($error) ?></p></section>
    <?php else: ?>
        <?php if ($measured): ?>
            <div class="lec-progress">
                <div class="lec-track" role="presentation"><div class="lec-fill" data-lecture-bar style="width: <?= $percent ?>%"></div></div>
                <span class="s-small s-muted" data-lecture-label><?= $done ? 'Watched' : $percent . '% watched' ?></span>
                <?php if ($offerResume): ?>
                    <button type="button" class="s-btn quiet sm" data-lecture-resume="<?= $resume ?>" hidden>Continue from <?= e(Lectures::clock($resume)) ?></button>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <div class="lec-frame" data-lecture-progress data-provider="<?= e((string)$l['provider']) ?>" data-lecture="<?= (int)$l['id'] ?>"
             data-save="<?= e(url('student/lecture_progress.php')) ?>" data-token="<?= e(csrf_token()) ?>">
            <iframe src="<?= e($src) ?>" title="<?= e((string)$l['title']) ?>" allow="autoplay; encrypted-media; fullscreen; picture-in-picture" allowfullscreen referrerpolicy="strict-origin-when-cross-origin"></iframe>
            <div class="lec-mark" aria-hidden="true"><span><?= e($mark) ?></span></div>
        </div>
        <?php if ($measured): ?>
            <p class="s-small s-muted">A lecture counts as watched once you have played <?= Lectures::DONE_AT ?>% of it. Skipping ahead does not count.</p>
        <?php endif; ?>
    <?php endif; ?>
</main>
<?php if ($measured): ?>
<script defer src="<?= e(asset_url('assets/js/lecture-progress.js')) ?>"></script>
<?php endif; ?>
<?php student_shell_end(); ?>
