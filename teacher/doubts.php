<?php
/**
 * Doubts from the teacher's own students (lib/Teacher.php): their batches,
 * and the subject they teach there. The student is named by name and roll
 * number only (F8). A reply goes through Doubts::answer(), which keeps who
 * answered for the admin; the student sees "Teacher".
 *
 * Since 1.39.0: a doubt may have no test question (a subject the student
 * named), and the student's photos or PDFs; a reply may carry its own and
 * a video link (lib/Doubts.php, migration 067). The teacher's own count and
 * time to answer show at the top.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);
Features::guard('doubts');

$me = Auth::user();
$tid = (int)$me['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $id = (int)($_POST['id'] ?? 0);
    $back = in_array($_POST['status_filter'] ?? '', ['open', 'answered', 'closed', 'all'], true) ? (string)$_POST['status_filter'] : 'open';
    if (!Teacher::seesDoubt($tid, $id)) {
        flash('That doubt is not from your students.', 'error');
        redirect('teacher/doubts.php');
    }
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'reply') {
            $mailed = Doubts::answer($id, (string)($_POST['reply'] ?? ''), $me, Homework::uploads($_FILES['files'] ?? null),
                isset($_POST['reply_link']) ? (string)$_POST['reply_link'] : null);
            flash('Reply sent. The student sees it on their Doubts page' . ($mailed ? ' and gets an email' : '') . '.');
        } elseif ($action === 'close') {
            Db::update('doubts', ['status' => 'closed'], 'id = ?', [$id]);
            flash('Doubt closed.');
        } elseif ($action === 'reopen') {
            Db::update('doubts', ['status' => 'open'], 'id = ?', [$id]);
        }
    } catch (InvalidArgumentException $e) {
        flash($e->getMessage(), 'error');
    } catch (RuntimeException $e) {
        flash(error_text($e), 'error');
    }
    redirect('teacher/doubts.php?status=' . $back);
}

$status = in_array($_GET['status'] ?? 'open', ['open', 'answered', 'closed', 'all'], true) ? (string)($_GET['status'] ?? 'open') : 'open';
$doubts = Teacher::doubts($tid, $status);
$counts = Teacher::doubtCounts($tid);
$mine = Doubts::mine($tid);

$pageTitle = 'Doubts';
$area      = AREA_TEACHER;
$navKey    = 'teacher-doubts';
require __DIR__ . '/../includes/header.php';
?>

<div class="panel">
    <div class="panel-body" style="display: flex; gap: 8px; flex-wrap: wrap;">
        <?php foreach (['open' => 'Waiting', 'answered' => 'Answered', 'closed' => 'Closed', 'all' => 'All'] as $k => $l): ?>
            <a class="btn btn-sm <?= $status === $k ? 'btn-primary' : '' ?>" href="?status=<?= $k ?>"><?= e($l) ?><?= $k !== 'all' ? ' (' . (int)($counts[$k] ?? 0) . ')' : '' ?></a>
        <?php endforeach; ?>
        <span class="cell-sub" style="margin-left: auto; align-self: center;">Your last 30 days: <?= $mine['answered'] ?> answered<?= $mine['answered'] ? ', on average ' . e(Doubts::hours($mine['avg_hours'])) . ' after asking' : '' ?>.</span>
    </div>
</div>

<?php if (!$doubts): ?>
    <div class="panel"><div class="panel-body"><div class="empty-state"><strong>No doubts here</strong>Your students ask from a result page or their notebook.</div></div></div>
<?php endif; ?>

<?php foreach ($doubts as $d): ?>
    <div class="panel">
        <div class="panel-head panel-head-split">
            <span><?= e((string)$d['student_name']) ?> <span class="cell-sub">Roll <?= e((string)$d['roll_no']) ?></span></span>
            <span class="cell-sub"><?= e(fmt_datetime($d['created_at'])) ?></span>
        </div>
        <div class="panel-body">
            <?php if ($d['question'] !== null): ?>
                <p class="hint" style="margin-top: 0;"><?= e((string)($d['chapter_name'] ?? '')) ?> · Question #<?= (int)$d['question_id'] ?>
                    <?php if (!empty($d['attempt_id']) && StaffAccess::allows('teach.attempts')): ?> · <a href="<?= e(url('teacher/attempt.php?id=' . (int)$d['attempt_id'])) ?>">Their paper</a><?php endif; ?>
                </p>
                <div class="tex" style="margin-bottom: var(--space-3);"><?= rich((string)$d['question'], true) ?></div>
            <?php else: ?>
                <p class="hint" style="margin-top: 0;"><?= e(Doubts::about($d)) ?> · not about a test question</p>
            <?php endif; ?>
            <div class="notice notice-info" style="white-space: pre-wrap;"><strong>Doubt:</strong> <?= e((string)$d['body']) ?></div>            <?php $links = [];
            foreach (['ask' => 'The student\'s file', 'reply' => 'Reply file'] as $w => $label) {
                foreach (Doubts::files((string)($w === 'reply' ? ($d['reply_files'] ?? '') : ($d['files'] ?? ''))) as $i => $f) {
                    $links[] = '<a href="' . e(url('teacher/doubt_file.php?d=' . (int)$d['id'] . '&w=' . $w . '&i=' . $i)) . '" target="_blank" rel="noopener">' . e($label . ': ' . $f['name']) . '</a>';
                }
            }
            if (!empty($d['reply_link'])) {
                $links[] = '<a href="' . e((string)$d['reply_link']) . '" target="_blank" rel="noopener noreferrer">Video link</a>';
            } ?>
            <?php if ($links): ?><p class="hint" style="display: flex; gap: 12px; flex-wrap: wrap;"><?= implode('', $links) ?></p><?php endif; ?>

            <?php if ($d['ai_reply']): ?>
                <details style="margin: var(--space-3) 0;">
                    <summary class="hint" style="cursor: pointer;">The AI's first reply, which the student has seen</summary>
                    <div class="tex" style="white-space: pre-wrap; margin-top: var(--space-2);"><?= e((string)$d['ai_reply']) ?></div>
                </details>
            <?php endif; ?>
            <?php if ($d['reply']): ?>
                <div class="notice notice-success" style="white-space: pre-wrap;"><strong>Reply:</strong> <?= e((string)$d['reply']) ?></div>
            <?php endif; ?>

            <form method="post" action="doubts.php" style="margin-top: var(--space-3);" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                <input type="hidden" name="status_filter" value="<?= e($status) ?>">
                <?php if ($d['status'] !== 'closed'): ?>
                    <div class="form-group">
                        <label class="form-label" for="r-<?= (int)$d['id'] ?>"><?= $d['reply'] ? 'Change the reply' : 'Reply' ?></label>
                        <textarea id="r-<?= (int)$d['id'] ?>" name="reply" class="form-control" rows="3" maxlength="4000"><?= e((string)$d['reply']) ?></textarea>
                    </div>
                    <?php if (Doubts::filesReady()): ?>
                        <div class="field-row">
                            <div class="form-group">
                                <label class="form-label" for="rf-<?= (int)$d['id'] ?>">Photo or PDF <span class="cell-sub">optional, up to <?= Doubts::MAX_FILES ?>; new ones replace the reply's</span></label>
                                <input type="file" id="rf-<?= (int)$d['id'] ?>" name="files[]" class="form-control" multiple accept=".jpg,.jpeg,.png,.webp,.pdf">
                            </div>
                            <div class="form-group grow-2">
                                <label class="form-label" for="rl-<?= (int)$d['id'] ?>">Video link <span class="cell-sub">optional: an unlisted YouTube video or any https page</span></label>
                                <input type="url" id="rl-<?= (int)$d['id'] ?>" name="reply_link" class="form-control" maxlength="500" placeholder="https://" value="<?= e((string)($d['reply_link'] ?? '')) ?>">
                            </div>
                        </div>
                    <?php endif; ?>
                    <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                        <button type="submit" name="action" value="reply" class="btn btn-primary btn-sm">Send reply</button>
                        <button type="submit" name="action" value="close" class="btn btn-sm">Close without reply</button>
                    </div>
                <?php else: ?>
                    <button type="submit" name="action" value="reopen" class="btn btn-sm">Reopen</button>
                <?php endif; ?>
            </form>
        </div>
    </div>
<?php endforeach; ?>

<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
<script>
    document.querySelectorAll('.tex').forEach(function (el) {
        try { renderMathInElement(el, { delimiters: [{ left: '$', right: '$', display: false }], throwOnError: false }); } catch (e) {}
    });
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
