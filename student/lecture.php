<?php
/**
 * One recorded lecture (lib/Lectures.php): the host's player, its address
 * made for this view (a Bunny link that runs out, a VdoCipher one-time code
 * with the name drawn on the video), and the student's name and roll number
 * laid faintly over it, as on the notes reader. Only a student who may watch
 * it (Lectures::canWatch()).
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

ob_start(); ?>
<style>
    .lec-frame { position: relative; width: 100%; aspect-ratio: 16 / 9; background: var(--s-sunken); border-radius: var(--s-radius); overflow: hidden; }
    .lec-frame iframe { position: absolute; inset: 0; width: 100%; height: 100%; border: 0; }
    .lec-mark { position: absolute; inset: 0; pointer-events: none; display: grid; place-items: center; }
    .lec-mark span { color: var(--s-note-mark); font-size: clamp(12px, 2.4vw, 20px); transform: rotate(-18deg); white-space: nowrap; user-select: none; }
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
        <div class="lec-frame">
            <iframe src="<?= e($src) ?>" title="<?= e((string)$l['title']) ?>" allow="encrypted-media; fullscreen; picture-in-picture" allowfullscreen referrerpolicy="strict-origin-when-cross-origin"></iframe>
            <div class="lec-mark" aria-hidden="true"><span><?= e($mark) ?></span></div>
        </div>
    <?php endif; ?>
</main>
<?php student_shell_end(); ?>
