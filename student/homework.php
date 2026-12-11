<?php
/**
 * Homework from the student's batches (lib/Homework.php, Phase 2.2): what
 * is due, handing it in (photos or a PDF, or a written answer: decision
 * F19), and the teacher's marks and word once checked. Handing in again
 * replaces the earlier work until a teacher has checked it.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';

Student::requireStudent();
Features::guard('homework');
$sid = (int)Student::id();
if ($sid === 0) {
    flash('Homework is for students of a batch. Sign in to see yours.', 'error');
    redirect('student/select.php');
}

$error = null;
$openId = (int)($_GET['id'] ?? $_POST['homework_id'] ?? 0);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $error = 'Your files are larger than this server takes. Send fewer pages at once, or a smaller PDF.';
    } else {
        csrf_check();
        try {
            Homework::submit($sid, $openId, (string)($_POST['body'] ?? ''), Homework::uploads($_FILES['files'] ?? null));
            // Said inside the card itself: the page opens scrolled to it, past any message at the top.
            redirect('student/homework.php?id=' . $openId . '&done=1#hw' . $openId);
        } catch (InvalidArgumentException $e) {
            $error = $e->getMessage();
        } catch (RuntimeException $e) {
            $error = error_text($e);
        }
    }
}

$all = Homework::forStudent($sid);
$due = array_values(array_filter($all, static fn($h) => $h['can_submit'] && ($h['status'] === null || $h['status'] === 'redo')));
$rest = array_values(array_filter($all, static fn($h) => !in_array($h, $due, true)));

$fileUrl = static fn(string $q): string => url('student/homework_file.php?' . $q);
$done = !empty($_GET['done']) && $openId > 0;
// With only one piece of work to do, its form is shown straight away.
if ($openId === 0 && count($due) === 1) {
    $openId = (int)$due[0]['id'];
}

/** One piece of work as a card, with the form when it may be handed in. */
$card = static function (array $h) use ($openId, $error, $fileUrl, $done): void {
    $over = strtotime((string)$h['due_at']) < time();
    $status = $h['status'];
    $pill = match (true) {
        $status === 'checked'   => ['ok', 'Checked'],
        $status === 'redo'      => ['bad', 'Do again'],
        $status === 'submitted' => ['live', 'Handed in'],
        !$h['can_submit']       => ['', 'Not handed in'],
        $over                   => ['warn', 'Late'],
        default                 => ['warn', 'Due'],
    };
    $open = (int)$h['id'] === $openId; ?>
    <details class="s-card hw" id="hw<?= (int)$h['id'] ?>" <?= $open ? 'open' : '' ?>>
        <summary>
            <span class="hw-top">
                <b><?= e((string)$h['title']) ?></b>
                <span class="s-pill <?= $pill[0] ?>"><?= e($pill[1]) ?></span>
            </span>
            <span class="s-small"><?= e(implode(' · ', array_filter([(string)($h['subject_name'] ?? ''), 'Due ' . fmt_datetime((string)$h['due_at']),
                $status === 'checked' && $h['marks'] !== null && $h['max_marks'] !== null ? Homework::num((float)$h['marks']) . ' / ' . Homework::num((float)$h['max_marks']) : '']))) ?></span>
            <?php // A closed card says what opening it is for; a first-time student would not guess the form is inside. ?>
            <span class="hw-go <?= $h['can_submit'] && ($status === null || $status === 'redo') ? 's-btn sm' : 's-small' ?>"><?= e(match (true) {
                $h['can_submit'] && $status === 'redo' => 'Hand in again ›',
                $h['can_submit'] && $status === null   => 'Hand in ›',
                $h['sub_id'] !== null                  => 'See what you handed in ›',
                default                                => 'See the details ›',
            }) ?></span>
        </summary>
        <div class="hw-body">
            <?php if ($open && $done && !$error && $h['sub_id']): ?>
                <div class="s-note ok">Handed in. Your teacher will check it, and the marks show here.</div>
            <?php endif; ?>
            <?php if ($h['instructions']): ?><p style="white-space: pre-wrap; margin: 0;"><?= e((string)$h['instructions']) ?></p><?php endif; ?>
            <?php if ($h['file_name']): ?><a class="s-btn quiet" href="<?= e($fileUrl('h=' . (int)$h['id'])) ?>" target="_blank" rel="noopener">Open the sheet</a><?php endif; ?>

            <?php if ($h['feedback'] && in_array($status, ['checked', 'redo'], true)): ?>
                <div class="hw-reply <?= $status ?>"><b>From your teacher</b><?= e((string)$h['feedback']) ?></div>
            <?php endif; ?>

            <?php if ($h['sub_id']): ?>
                <div>
                    <div class="s-label">What you handed in · <?= e(fmt_datetime((string)$h['submitted_at'])) ?><?= (int)$h['is_late'] ? ' · late' : '' ?></div>
                    <?php if ($h['body']): ?><p style="white-space: pre-wrap; margin: 4px 0;"><?= e((string)$h['body']) ?></p><?php endif; ?>
                    <?php foreach ($h['files'] as $i => $f): ?>
                        <a class="s-small" style="display: block;" href="<?= e($fileUrl('s=' . (int)$h['sub_id'] . '&i=' . $i)) ?>" target="_blank" rel="noopener"><?= e($f['name']) ?></a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if ($h['can_submit']): ?>
                <form method="post" action="homework.php" enctype="multipart/form-data" class="hw-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="homework_id" value="<?= (int)$h['id'] ?>">
                    <?php if ($open && $error): ?><div class="s-note bad"><?= e($error) ?></div><?php endif; ?>
                    <?php if ($over): ?><div class="s-note warn">The due time has passed. It is still taken, marked late.</div><?php endif; ?>
                    <div class="s-field">
                        <label for="hw-files-<?= (int)$h['id'] ?>">Photos or a PDF of your work <span class="s-small">up to <?= Homework::MAX_FILES ?> files, <?= e(Notes::size(Homework::maxBytes())) ?> each<?= $h['files'] ? '; new files replace the ones above' : '' ?></span></label>
                        <input type="file" id="hw-files-<?= (int)$h['id'] ?>" name="files[]" class="s-input" multiple accept="image/jpeg,image/png,image/webp,application/pdf">
                    </div>
                    <div class="s-field">
                        <label for="hw-body-<?= (int)$h['id'] ?>">Or write your answer <span class="s-small">optional</span></label>
                        <textarea id="hw-body-<?= (int)$h['id'] ?>" name="body" class="s-input" maxlength="5000"><?= e((string)($open && $error ? ($_POST['body'] ?? '') : ($h['body'] ?? ''))) ?></textarea>
                    </div>
                    <button type="submit" class="s-btn"><?= $h['sub_id'] ? 'Hand in again' : 'Hand in' ?></button>
                </form>
            <?php elseif ($status !== 'checked' && !$h['sub_id']): ?>
                <p class="s-muted"><?= e((string)Homework::canSubmit($h)) ?></p>
            <?php endif; ?>
        </div>
    </details>
<?php };

ob_start(); ?>
<style>
    .hw summary { list-style: none; cursor: pointer; display: flex; flex-direction: column; gap: 4px; }
    .hw summary::-webkit-details-marker { display: none; }
    .hw-go { align-self: flex-start; margin-top: 4px; }
    .hw-go.s-small { color: var(--s-primary); font-weight: 600; }
    .hw[open] .hw-go { display: none; }
    .hw-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 10px; }
    .hw-body { display: flex; flex-direction: column; gap: 12px; margin-top: 12px; padding-top: 12px; border-top: 1px solid var(--s-line); }
    .hw-body > .s-btn { align-self: flex-start; }
    .hw-form { display: flex; flex-direction: column; gap: 12px; }
    .hw-form .s-btn { align-self: flex-start; }
    .hw-form input[type=file] { padding: 8px; height: auto; }
    textarea.s-input { min-height: 90px; padding: 10px 12px; resize: vertical; }
    .hw-reply { border-radius: var(--s-radius); padding: 10px 12px; font-size: 14px; white-space: pre-wrap; }
    .hw-reply.checked { background: var(--s-ok-soft); }
    .hw-reply.redo { background: var(--s-danger-soft); }
    .hw-reply b { display: block; font-size: 12px; text-transform: uppercase; letter-spacing: 0.03em; margin-bottom: 4px; }
    .hw-list { display: flex; flex-direction: column; gap: 10px; }
</style>
<?php
student_shell_start('Homework', 'homework', ['head' => ob_get_clean()]);
?>
<main class="s-main narrow">
    <div class="s-head">
        <h1>Homework</h1>
        <p>Work your teachers set for your batches. Hand it in here as photos or a PDF, or write the answer.</p>
    </div>

    <?php if (!$all): ?>
        <section class="s-card"><p class="s-muted">No homework yet. When a teacher sets some for your batch, it shows here.</p></section>
    <?php endif; ?>

    <?php if ($due): ?>
        <h2 class="s-label" style="margin: 8px 0 0;">To do · <?= count($due) ?></h2>
        <div class="hw-list"><?php foreach ($due as $h) { $card($h); } ?></div>
    <?php endif; ?>

    <?php if ($rest): ?>
        <h2 class="s-label" style="margin: 8px 0 0;">Handed in and earlier</h2>
        <div class="hw-list"><?php foreach ($rest as $h) { $card($h); } ?></div>
    <?php endif; ?>
</main>
<?php student_shell_end(); ?>
