<?php
/**
 * A student's doubts about questions they have sat, and the replies.
 *
 * Asked from a result page or the notebook, answered by staff in
 * admin/doubts.php. Only a question from one of the student's own
 * finished papers can be asked about, so this cannot be used to read
 * the answer to a question still to come in a test.
 *
 * Since 1.39.0 (migration 067, lib/Doubts.php): up to three photos or PDFs
 * go with a doubt, the reply may carry pictures and a video link, a
 * student of a batch may ask about a subject without a test question
 * (decision F43), and a student marks a doubt clear.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';

Student::requireStudent();
Features::guard('doubts');
$studentId = Student::id();
if ($studentId === null) {
    redirect('student/select.php');
}

$questionId = (int)($_GET['question_id'] ?? $_POST['question_id'] ?? 0);
$attemptId  = (int)($_GET['attempt_id'] ?? $_POST['attempt_id'] ?? 0) ?: null;
$error = null;

if ($questionId && !Notebook::hasMet($studentId, $questionId)) {
    $questionId = 0;
}
if ($attemptId && (int)Db::value('SELECT student_id FROM quiz_attempts WHERE id = ?', [$attemptId]) !== $studentId) {
    $attemptId = null;
}
$general = !$questionId && Doubts::mayAskGeneral($studentId);
$filesOn = Doubts::filesReady();

// Asked after the AI's explanation: the teacher sees what the student read,
// taken from the AI's own cache, never from the form.
$fromAi = ($_GET['from'] ?? $_POST['from'] ?? '') === 'ai' && $questionId && $attemptId;
$aiSaid = null;
if ($fromAi) {
    $given = Db::value('SELECT answer_value FROM attempt_answers WHERE attempt_id = ? AND question_id = ?', [$attemptId, $questionId]);
    $aiSaid = Ai::explainCached($studentId, $questionId, $given === false ? null : $given);
}

// Before asking: what teachers already answered about this question. Only
// the reply, never who asked or what they wrote.
$earlier = $questionId ? Db::all(
    "SELECT reply, replied_at FROM doubts
      WHERE question_id = ? AND status = 'answered' AND reply IS NOT NULL AND reply <> '' AND student_id <> ?
      ORDER BY replied_at DESC LIMIT 3",
    [$questionId, $studentId]
) : [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    $error = 'The files are larger than this server takes (' . Notes::size(Homework::maxBytes()) . ' each). Nothing was sent.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['action'] ?? '') === 'resolve') {
        try {
            Doubts::resolve($studentId, (int)($_POST['id'] ?? 0));
            flash('Marked clear. Glad it helped.');
        } catch (InvalidArgumentException $e) {
            flash($e->getMessage(), 'error');
        }
        redirect('student/doubts.php');
    }
    if (!$questionId && !$general) {
        $error = 'That question cannot be asked about from here.';
    } elseif (($doubtLimit = Access::value('doubts_per_day')) === 0) {
        $error = Access::why('Doubts to a teacher are');
    } elseif ($doubtLimit !== null
        && (int)Db::value("SELECT COUNT(*) FROM doubts WHERE student_id = ? AND created_at >= CURDATE()", [$studentId]) >= $doubtLimit) {
        // The number a day is the admin's, per account type or plan (lib/Access.php).
        $error = 'You have asked ' . $doubtLimit . ' doubt' . ($doubtLimit === 1 ? '' : 's') . ' today, which is your daily limit. Ask again tomorrow.';
    } else {
        try {
            $body = trim((string)($_POST['body'] ?? ''));
            $id = Doubts::ask($studentId, [
                'body' => $body, 'question_id' => $questionId, 'attempt_id' => $attemptId, 'ai_reply' => $aiSaid,
                'subject_id' => (int)($_POST['subject_id'] ?? 0), 'chapter_id' => (int)($_POST['chapter_id'] ?? 0),
            ], $filesOn ? Homework::uploads($_FILES['files'] ?? null) : []);
            // A first answer from the AI while the teacher gets to it, when
            // the AI helpers are on, unless the AI has already explained it.
            // A failure here only means no AI reply.
            if ($questionId && $aiSaid === null && Ai::forStudent($studentId)) {
                try {
                    $reply = Ai::doubtReply($studentId, $questionId, $body);
                    if ($reply !== null) {
                        Db::update('doubts', ['ai_reply' => $reply], 'id = ?', [$id]);
                    }
                } catch (Throwable $e) {
                    error_log('AI doubt reply failed: ' . $e->getMessage());
                }
            }
            flash('Your doubt has been sent. The reply will appear below.');
            redirect('student/doubts.php');
        } catch (InvalidArgumentException $e) {
            $error = $e->getMessage();
        } catch (RuntimeException $e) {
            $error = error_text($e);
        }
    }
}

$question = $questionId ? Db::one('SELECT id, question, image FROM questions WHERE id = ?', [$questionId]) : null;
$subjects = $general ? Doubts::subjectsFor($studentId) : [];
$chapters = $general ? Doubts::chaptersFor($studentId) : [];
$mine = Db::all(
    "SELECT d.*, q.question" . Doubts::aboutCols() . " FROM doubts d LEFT JOIN questions q ON q.id = d.question_id
      WHERE d.student_id = ? ORDER BY d.created_at DESC LIMIT 50",
    [$studentId]
);
$fileLinks = static function (array $d, string $which): string {
    $out = [];
    foreach (Doubts::files((string)($which === 'reply' ? ($d['reply_files'] ?? '') : ($d['files'] ?? ''))) as $i => $f) {
        $out[] = '<a class="s-small" href="' . e(url('student/doubt_file.php?d=' . (int)$d['id'] . '&w=' . $which . '&i=' . $i)) . '" target="_blank" rel="noopener">' . e($f['name']) . '</a>';
    }
    return $out ? '<div class="d-files">' . implode(' ', $out) . '</div>' : '';
};

ob_start(); ?>
<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script defer src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script defer src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>" onload="if(window.renderMathInElement) renderMathInElement(document.body, { delimiters: [{left: '$$', right: '$$', display: true}, {left: '$', right: '$', display: false}, {left: '\\(', right: '\\)', display: false}], throwOnError: false });"></script>
<style>
    .d-item { display: flex; flex-direction: column; gap: 8px; }
    .d-q { font-size: 14px; color: var(--s-ink-dim); display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
    .d-reply { border-radius: var(--s-radius); padding: 10px 12px; font-size: 14px; white-space: pre-wrap; }
    .d-reply.teacher { background: var(--s-ok-soft); }
    .d-reply.ai { background: var(--s-primary-soft); }
    .d-reply b { display: block; font-size: 12px; text-transform: uppercase; letter-spacing: 0.03em; margin-bottom: 4px; }
    textarea.s-input { min-height: 110px; padding: 10px 12px; resize: vertical; }
    .d-before { display: flex; flex-direction: column; gap: 10px; border-color: var(--s-ok); }
    details.d-reply summary { cursor: pointer; }
    .d-files { display: flex; gap: 10px; flex-wrap: wrap; white-space: normal; }
</style>
<?php
student_shell_start('Doubts', 'doubts', ['head' => ob_get_clean()]);
?>
<main class="s-main narrow">
    <div class="s-head">
        <h1>Doubts</h1>
        <p>Ask about any question from a test you have finished<?= $general ? ', or about anything in a subject' : '' ?>. A teacher replies here.</p>
    </div>

    <?php if ($question && $earlier): ?>
        <section class="s-card d-before" aria-label="Answered before">
            <div class="s-label">Before you ask</div>
            <p class="s-small" style="margin: 0;">A teacher has already answered doubts about this question. One of these may answer yours.</p>
            <?php foreach ($earlier as $r): ?>
                <div class="d-reply teacher"><b>Teacher · <?= e(date('j M Y', strtotime((string)$r['replied_at']))) ?></b><?= e($r['reply']) ?></div>
            <?php endforeach; ?>
            <p class="s-small" style="margin: 0;">Still not clear? Ask below and your teacher will reply to you.</p>
        </section>
    <?php endif; ?>

    <?php if ($question || $general): ?>
        <form method="post" action="doubts.php" class="s-card" style="display: flex; flex-direction: column; gap: 12px;" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <?php if ($question): ?>
                <input type="hidden" name="question_id" value="<?= (int)$question['id'] ?>">
                <?php if ($attemptId): ?><input type="hidden" name="attempt_id" value="<?= (int)$attemptId ?>"><?php endif; ?>
                <?php if ($fromAi): ?><input type="hidden" name="from" value="ai"><?php endif; ?>
                <div class="s-label">Your doubt about</div>
                <div style="overflow-wrap: anywhere;"><?= rich($question['question']) ?></div>
                <?php if ($aiSaid !== null): ?>
                    <details class="d-reply ai" open>
                        <summary><b style="display: inline;">What the AI explained</b> · your teacher will see this too</summary>
                        <div style="margin-top: 6px;"><?= e($aiSaid) ?></div>
                    </details>
                <?php endif; ?>
            <?php else: ?>
                <div class="s-label">Ask a doubt</div>
                <div class="s-field">
                    <label for="d-subject">Subject</label>
                    <select id="d-subject" name="subject_id" class="s-input" required>
                        <?php if (count($subjects) > 1): ?><option value="">Choose</option><?php endif; ?>
                        <?php foreach ($subjects as $sj): ?><option value="<?= (int)$sj['id'] ?>" <?= (int)($_POST['subject_id'] ?? 0) === (int)$sj['id'] ? 'selected' : '' ?>><?= e((string)$sj['name']) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <?php if ($chapters): ?>
                    <div class="s-field">
                        <label for="d-chapter">Chapter <span class="s-muted">optional</span></label>
                        <select id="d-chapter" name="chapter_id" class="s-input">
                            <option value="0">—</option>
                            <?php foreach ($chapters as $ch): ?><option value="<?= (int)$ch['id'] ?>" <?= (int)($_POST['chapter_id'] ?? 0) === (int)$ch['id'] ? 'selected' : '' ?>><?= e((string)$ch['name']) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($error): ?><div class="s-note bad"><?= e($error) ?></div><?php endif; ?>
            <div class="s-field">
                <label for="d-body">What is not clear?</label>
                <textarea id="d-body" name="body" class="s-input" maxlength="2000" required
                          placeholder="For example: why is the friction force taken upwards here?"><?= e((string)($_POST['body'] ?? ($aiSaid !== null ? 'I read the AI\'s explanation and still do not understand: ' : ''))) ?></textarea>
            </div>
            <?php if ($filesOn): ?>
                <div class="s-field">
                    <label for="d-files">Photo or PDF <span class="s-muted">optional, up to <?= Doubts::MAX_FILES ?>: your working, or the question from your book</span></label>
                    <input type="file" id="d-files" name="files[]" class="s-input" multiple accept=".jpg,.jpeg,.png,.webp,.pdf,image/*,application/pdf">
                </div>
            <?php endif; ?>
            <button type="submit" class="s-btn">Send doubt</button>
        </form>
    <?php elseif ($error): ?>
        <div class="s-note bad"><?= e($error) ?></div>
    <?php endif; ?>

    <section class="s-card">
        <h2>My doubts</h2>
        <?php if (!$mine): ?>
            <p class="s-muted">None yet. Use "Ask a doubt" under a question on a result page or in your notebook<?= $general ? ', or ask above' : '' ?>.</p>
        <?php else: ?>
            <ul class="s-list">
                <?php foreach ($mine as $d): ?>
                    <li class="d-item" style="align-items: stretch;">
                        <div style="display: flex; justify-content: space-between; gap: 8px;">
                            <span class="s-small"><?= e(fmt_datetime($d['created_at'])) ?></span>
                            <span class="s-pill <?= $d['status'] === 'answered' ? 'ok' : ($d['status'] === 'open' ? 'warn' : '') ?>">
                                <?= $d['status'] === 'answered' ? 'Answered' : ($d['status'] === 'open' ? 'Waiting for teacher' : (!empty($d['resolved_at']) ? 'Clear' : 'Closed')) ?>
                            </span>
                        </div>
                        <?php if ($d['question'] !== null): ?>
                            <div class="d-q"><?= rich($d['question']) ?></div>
                        <?php else: ?>
                            <div class="s-small s-muted"><?= e(Doubts::about($d)) ?></div>
                        <?php endif; ?>
                        <div style="white-space: pre-wrap;"><?= e($d['body']) ?></div>
                        <?= $fileLinks($d, 'ask') ?>
                        <?php if ($d['reply']): ?>
                            <div class="d-reply teacher"><b>Teacher</b><?= e($d['reply']) ?>
                                <?= $fileLinks($d, 'reply') ?>
                                <?php if (!empty($d['reply_link'])): ?><div class="d-files"><a class="s-small" href="<?= e((string)$d['reply_link']) ?>" target="_blank" rel="noopener noreferrer">Watch the explanation</a></div><?php endif; ?>
                            </div>
                        <?php endif; ?>
                        <?php if ($d['ai_reply']): ?>
                            <div class="d-reply ai"><b>AI tutor · check with your teacher if unsure</b><?= e($d['ai_reply']) ?></div>
                        <?php endif; ?>
                        <?php if ($d['status'] === 'answered'): ?>
                            <form method="post" action="doubts.php">
                                <?= csrf_field() ?><input type="hidden" name="action" value="resolve"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                                <button type="submit" class="s-btn quiet sm">It is clear now</button>
                            </form>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
</main>
<?php student_shell_end(); ?>
