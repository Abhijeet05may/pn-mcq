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

// The tabs: each a status, counted over every doubt, not only those listed.
$tabs = ['all' => ['All', null], 'waiting' => ['Waiting', 'open'], 'answered' => ['Answered', 'answered'], 'clear' => ['Clear', 'closed']];
$show = isset($tabs[$_GET['show'] ?? '']) ? (string)$_GET['show'] : 'all';
$counts = Db::one(
    "SELECT COUNT(*) AS t, COALESCE(SUM(status = 'open'), 0) AS o, COALESCE(SUM(status = 'answered'), 0) AS a, COALESCE(SUM(status = 'closed'), 0) AS c
       FROM doubts WHERE student_id = ?",
    [$studentId]
);
$tabCount = ['all' => (int)$counts['t'], 'waiting' => (int)$counts['o'], 'answered' => (int)$counts['a'], 'clear' => (int)$counts['c']];
$status = $tabs[$show][1];
$mine = Db::all(
    "SELECT d.*, q.question, (SELECT ch.name FROM chapters ch WHERE ch.id = q.chapter_id) AS q_chapter" . Doubts::aboutCols() . "
       FROM doubts d LEFT JOIN questions q ON q.id = d.question_id
      WHERE d.student_id = ?" . ($status !== null ? ' AND d.status = ?' : '') . "
      ORDER BY d.created_at DESC LIMIT 50",
    $status !== null ? [$studentId, $status] : [$studentId]
);

// Doubts left today, from the admin's daily number (null: no limit).
$dayLimit = Access::value('doubts_per_day');
$leftToday = $dayLimit === null ? null
    : max(0, $dayLimit - (int)Db::value('SELECT COUNT(*) FROM doubts WHERE student_id = ? AND created_at >= CURDATE()', [$studentId]));

$clip = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12.5l-8.6 8.6a5.5 5.5 0 0 1-7.8-7.8l9-9a3.7 3.7 0 0 1 5.2 5.2l-9 9a1.8 1.8 0 0 1-2.6-2.6l8.3-8.3"/></svg>';
$fileLinks = static function (array $d, string $which) use ($clip): string {
    $out = [];
    foreach (Doubts::files((string)($which === 'reply' ? ($d['reply_files'] ?? '') : ($d['files'] ?? ''))) as $i => $f) {
        $out[] = '<a class="dt-file" href="' . e(url('student/doubt_file.php?d=' . (int)$d['id'] . '&w=' . $which . '&i=' . $i)) . '" target="_blank" rel="noopener">'
            . $clip . '<span>' . e($f['name']) . '</span></a>';
    }
    return $out ? '<div class="dt-files">' . implode('', $out) . '</div>' : '';
};
$statusWord = static fn(array $d): string => $d['status'] === 'answered' ? 'Answered'
    : ($d['status'] === 'open' ? 'Waiting for teacher' : (!empty($d['resolved_at']) ? 'Clear' : 'Closed'));
$askOpen = $question !== null || $error !== null || $tabCount['all'] === 0;

ob_start(); ?>
<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('assets/css/student-doubts.css')) ?>">
<script defer src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script defer src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>" onload="if(window.renderMathInElement) renderMathInElement(document.body, { delimiters: [{left: '$$', right: '$$', display: true}, {left: '$', right: '$', display: false}, {left: '\\(', right: '\\)', display: false}], throwOnError: false });"></script>
<script defer src="<?= e(asset_url('assets/js/compose.js')) ?>"></script>
<?php
student_shell_start('Doubts', 'doubts', ['head' => ob_get_clean()]);
?>
<main class="s-main dt-main">
    <div class="dt-head">
        <div class="s-head">
            <h1>Doubts</h1>
            <p>Ask about any question from a test you have finished<?= $general ? ', or about anything in a subject' : '' ?>. A teacher replies here.</p>
        </div>
        <?php if ($leftToday !== null && ($question || $general)): ?>
            <div class="dt-left"><b><?= $leftToday ?></b> doubt<?= $leftToday === 1 ? '' : 's' ?> left today</div>
        <?php endif; ?>
    </div>

    <div class="s-split">
    <aside class="s-split-side" aria-label="Ask a doubt">
    <?php if ($question && $earlier): ?>
        <details class="s-card dt-before" open>
            <summary>Before you ask: a teacher has answered this question before</summary>
            <?php foreach ($earlier as $r): ?>
                <div class="dt-msg teacher"><span class="dt-who">Teacher · <?= e(date('j M Y', strtotime((string)$r['replied_at']))) ?></span><div class="dt-text"><?= e($r['reply']) ?></div></div>
            <?php endforeach; ?>
            <p class="s-small" style="margin: 10px 0 0;">Still not clear? Ask your teacher here and they will reply to you.</p>
        </details>
    <?php endif; ?>

    <?php if ($question || $general): ?>
        <details class="s-card dt-askbox" id="ask" data-open-wide <?= $askOpen ? 'open' : '' ?>>
            <summary><?= $question ? 'Ask your teacher about this question' : 'Ask a doubt' ?><span class="dt-plus" aria-hidden="true">+</span></summary>
            <form method="post" action="doubts.php" class="dt-ask" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <?php if ($question): ?>
                    <input type="hidden" name="question_id" value="<?= (int)$question['id'] ?>">
                    <?php if ($attemptId): ?><input type="hidden" name="attempt_id" value="<?= (int)$attemptId ?>"><?php endif; ?>
                    <?php if ($fromAi): ?><input type="hidden" name="from" value="ai"><?php endif; ?>
                    <div class="s-label">Your doubt about</div>
                    <div class="dt-ask-q"><?= rich($question['question']) ?></div>
                    <?php if ($aiSaid !== null): ?>
                        <details class="dt-ai" open>
                            <summary>What the AI explained <small>your teacher will see this too</small></summary>
                            <div class="dt-text"><?= e($aiSaid) ?></div>
                        </details>
                    <?php endif; ?>
                <?php else: ?>
                    <div class="dt-grid2">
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
                    </div>
                <?php endif; ?>
                <?php if ($error): ?><div class="s-note bad"><?= e($error) ?></div><?php endif; ?>
                <div class="s-field">
                    <label for="d-body">What is not clear?</label>
                    <textarea id="d-body" name="body" class="s-input dt-body" maxlength="2000" required
                              placeholder="For example: why is the friction force taken upwards here?"><?= e((string)($_POST['body'] ?? ($aiSaid !== null ? 'I read the AI\'s explanation and still do not understand: ' : ''))) ?></textarea>
                </div>
                <div class="dt-count" data-count-for="d-body" aria-live="polite"></div>
                <?php if ($filesOn): ?>
                    <label class="dt-drop" for="d-files">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 16V4M7 9l5-5 5 5"/><path d="M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/></svg>
                        <b>Add a photo or PDF</b>
                        <span>Optional, up to <?= Doubts::MAX_FILES ?>: your working, or the question from your book</span>
                        <input type="file" id="d-files" name="files[]" multiple accept=".jpg,.jpeg,.png,.webp,.pdf,image/*,application/pdf">
                    </label>
                    <div class="dt-picked" data-picked-for="d-files"></div>
                <?php endif; ?>
                <div class="dt-actions"><button type="submit" class="s-btn">Send doubt</button></div>
            </form>
        </details>
    <?php elseif ($error): ?>
        <div class="s-note bad"><?= e($error) ?></div>
    <?php endif; ?>
        <section class="s-card dt-how<?= $tabCount['all'] > 0 ? ' wide-only' : '' ?>" aria-label="How doubts work">
            <div class="s-label">How it works</div>
            <ol>
                <li>Ask from a question on your result page or in your notebook<?= $general ? ', or about a subject here' : '' ?>.</li>
                <li>Your teacher replies on this page. Where the AI tutor is on, it gives a first answer at once.</li>
                <li>Once you understand, press <b>It is clear now</b>.</li>
            </ol>
        </section>
    </aside>

    <div class="s-split-main">
    <?php if ($tabCount['all'] > 0): ?>
        <nav class="dt-tabs" aria-label="Show doubts">
            <?php foreach ($tabs as $key => [$label]): ?>
                <a href="<?= e(url('student/doubts.php' . ($key === 'all' ? '' : '?show=' . $key))) ?>" class="is-<?= $key === 'waiting' ? 'wait' : e($key) ?>"
                   <?= $show === $key ? 'aria-current="page"' : '' ?>><?= e($label) ?> <span class="dt-n<?= $tabCount[$key] > 0 ? ' has' : '' ?>"><?= $tabCount[$key] ?></span></a>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>

    <?php if (!$mine): ?>
        <div class="s-card dt-empty">
            <?php if ($tabCount['all'] === 0): ?>
                <b>No doubts yet</b>
                Use "Ask a doubt" under a question on a result page or in your notebook<?= $general ? ', or ask above' : '' ?>.
            <?php else: ?>
                <b>Nothing here</b>
                <?= $show === 'waiting' ? 'Every doubt you asked has a reply.' : ($show === 'answered' ? 'No reply is waiting for you to read.' : 'No doubt is marked clear yet.') ?>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="dt-list">
            <?php foreach ($mine as $d): ?>
                <?php
                $about = $d['question_id'] ? ((string)($d['q_chapter'] ?? '') ?: 'Question from a test') : Doubts::about($d);
                $hasTeacher = (string)($d['reply'] ?? '') !== '';
                ?>
                <article class="dt-card is-<?= $d['status'] === 'open' ? 'open' : ($d['status'] === 'answered' ? 'answered' : 'clear') ?>">
                    <header class="dt-top">
                        <span class="dt-about" title="<?= e($about) ?>"><?= e($about) ?></span>
                        <span class="dt-when"><?= e(fmt_datetime($d['created_at'])) ?></span>
                        <span class="s-pill <?= $d['status'] === 'answered' ? 'ok' : ($d['status'] === 'open' ? 'warn' : '') ?>"><?= e($statusWord($d)) ?></span>
                    </header>
                    <?php if ($d['question'] !== null): ?>
                        <details class="dt-q">
                            <summary><span class="dt-clamp"><?= e(RichText::plain($d['question'])) ?></span><span class="dt-more">See the whole question</span></summary>
                            <div class="dt-full"><?= rich($d['question']) ?></div>
                        </details>
                    <?php endif; ?>
                    <div class="dt-msg me">
                        <span class="dt-who">You asked</span>
                        <div class="dt-text"><?= e($d['body']) ?></div>
                        <?= $fileLinks($d, 'ask') ?>
                    </div>
                    <?php if ($hasTeacher): ?>
                        <div class="dt-msg teacher">
                            <span class="dt-who">Teacher<?= !empty($d['replied_at']) ? ' · ' . e(fmt_datetime($d['replied_at'])) : '' ?></span>
                            <div class="dt-text"><?= e($d['reply']) ?></div>
                            <?= $fileLinks($d, 'reply') ?>
                            <?php if (!empty($d['reply_link'])): ?><div class="dt-files"><a class="dt-file" href="<?= e((string)$d['reply_link']) ?>" target="_blank" rel="noopener noreferrer"><span>Watch the explanation</span></a></div><?php endif; ?>
                        </div>
                    <?php elseif ($d['status'] === 'open'): ?>
                        <p class="dt-wait">Your teacher has not replied yet. The reply will appear here.</p>
                    <?php endif; ?>
                    <?php if ($d['ai_reply']): ?>
                        <details class="dt-ai" <?= !$hasTeacher && $d['status'] === 'open' ? 'open' : '' ?>>
                            <summary>AI tutor's answer <small>check with your teacher if unsure</small></summary>
                            <div class="dt-text"><?= e($d['ai_reply']) ?></div>
                        </details>
                    <?php endif; ?>
                    <?php if ($d['status'] === 'answered'): ?>
                        <form method="post" action="doubts.php" class="dt-foot">
                            <?= csrf_field() ?><input type="hidden" name="action" value="resolve"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                            <button type="submit" class="s-btn quiet sm">It is clear now</button>
                        </form>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    </div>
    </div>
</main>
<?php student_shell_end(); ?>
