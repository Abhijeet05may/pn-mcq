<?php
/**
 * The AI teacher's own page (lib/AiTutor.php, migration 088): a student
 * asks any study question, typed or as a photo, and keeps the
 * conversation. Every rule (who may, never during a test, the photo, the
 * daily answers, sending an answer on to a teacher) is in lib/AiTutor.php.
 * Works without JavaScript; assets/js/ai-teacher.js makes the photo
 * smaller, shows the question at once and fetches the answer in place.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';

Student::requireStudent();
Features::guard('ai_teacher');
Features::guard('ai_ask');
$sid = Student::id();
$self = 'student/ai_teacher.php';
$ajax = ($_POST['ajax'] ?? '') === '1';

/** Escaped answer text: line breaks kept, **bold** from the model kept as bold, nothing else. */
function at_text(string $s): string
{
    return (string)preg_replace('/\*\*(.+?)\*\*/su', '<b>$1</b>', nl2br(e($s), false));
}

/** The messages as list items (the page and the fetch share it). */
function at_messages(array $msgs, array $ctx): void
{
    foreach ($msgs as $m):
        if ($m['role'] === 'student'): ?>
            <li class="at-msg me">
                <div class="at-bubble">
                    <?php if ($m['had_photo']): ?><span class="at-photo-tag"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="15" rx="2"/><circle cx="12" cy="12.5" r="3.5"/><path d="M8 5l1.5-2h5L16 5"/></svg>Photo sent</span><?php endif; ?>
                    <?php if (trim((string)$m['body']) !== ''): ?><div class="at-text"><?= at_text((string)$m['body']) ?></div><?php endif; ?>
                    <div class="at-time"><?= e(date('j M, h:i A', strtotime((string)$m['created_at']))) ?></div>
                </div>
            </li>
        <?php else: ?>
            <li class="at-msg ai">
                <span class="at-av" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 3l1.8 4.6L18.5 9l-4.7 1.4L12 15l-1.8-4.6L5.5 9l4.7-1.4z"/><path d="M18 15l.8 2.2L21 18l-2.2.8L18 21l-.8-2.2L15 18l2.2-.8z"/></svg></span>
                <div class="at-bubble">
                    <div class="at-from">AI teacher</div>
                    <div class="at-text"><?= at_text((string)$m['body']) ?></div>
                    <div class="at-time"><?= e(date('j M, h:i A', strtotime((string)$m['created_at']))) ?> · Check with your teacher if unsure</div>
                    <?php if ($m['doubt_id'] !== null): ?>
                        <p class="at-sent"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>Sent to your teacher. <a href="<?= e(url('student/doubts.php')) ?>">See your doubts</a></p>
                    <?php elseif ($ctx['teacher']): ?>
                        <details class="at-ask">
                            <summary>Still not clear? Ask a teacher</summary>
                            <form method="post" action="<?= e(url($ctx['self'])) ?>" class="at-ask-form">
                                <?= csrf_field() ?><input type="hidden" name="action" value="teacher"><input type="hidden" name="m" value="<?= (int)$m['id'] ?>">
                                <input type="hidden" name="t" value="<?= (int)$ctx['chat']['id'] ?>"><input type="hidden" name="chapter_id" value="<?= (int)($ctx['chat']['chapter_id'] ?? 0) ?>">
                                <label>Subject
                                    <select name="subject_id" required>
                                        <?php foreach ($ctx['subjects'] as $s): ?><option value="<?= (int)$s['id'] ?>" <?= (int)$s['id'] === (int)($ctx['chat']['subject_id'] ?? 0) ? 'selected' : '' ?>><?= e((string)$s['name']) ?></option><?php endforeach; ?>
                                    </select></label>
                                <button type="submit" class="s-btn sm">Send to my teacher</button>
                                <p class="at-note">Your question and this answer go to your teacher as a doubt.</p>
                            </form>
                        </details>
                    <?php endif; ?>
                </div>
            </li>
        <?php endif;
    endforeach;
}

$error = null;
$chatId = (int)($_GET['t'] ?? $_POST['t'] ?? 0);
$can = $sid !== null && AiTutor::canUse($sid);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $error = 'The photo is larger than this server takes. Try a smaller one.';
    } else {
        csrf_check();
        $action = (string)($_POST['action'] ?? '');
        try {
            if ($sid === null) {
                throw new InvalidArgumentException(Access::why('The AI teacher is'));
            }
            if ($action === 'ask') {
                $photo = AiTutor::photo($_FILES['photo'] ?? null);
                [$subjectId, $chapterId] = AiTutor::parseTopic($sid, (string)($_POST['topic'] ?? ''));
                $r = AiTutor::ask($sid, $chatId, (string)($_POST['body'] ?? ''), $photo, $subjectId, $chapterId);
                if ($ajax) {
                    header('Content-Type: application/json; charset=utf-8');
                    header('Cache-Control: no-store');
                    if ($chatId === 0) {
                        echo json_encode(['ok' => true, 'redirect' => url($self . '?t=' . $r['chat']) . '#end']);
                        exit;
                    }
                    $chat = AiTutor::chat($sid, $r['chat']);
                    $new = array_values(array_filter(AiTutor::messages($r['chat']), static fn($m) => (int)$m['id'] >= $r['question']));
                    $teacher = AiTutor::teacherBlock($sid) === null;
                    ob_start();
                    at_messages($new, ['self' => $self, 'chat' => $chat, 'teacher' => $teacher, 'subjects' => $teacher ? Doubts::subjectsFor($sid) : []]);
                    echo json_encode(['ok' => true, 'html' => ob_get_clean(), 'left' => Ai::remaining($sid)]);
                    exit;
                }
                redirect($self . '?t=' . $r['chat'] . '#end');
            }
            if ($action === 'delete') {
                AiTutor::delete($sid, $chatId);
                flash('Conversation deleted.');
                redirect($self);
            }
            if ($action === 'teacher') {
                AiTutor::askTeacher($sid, (int)($_POST['m'] ?? 0), (int)($_POST['subject_id'] ?? 0), (int)($_POST['chapter_id'] ?? 0));
                flash('Sent to your teacher. Their answer will be on your Doubts page.');
                redirect($self . '?t=' . $chatId . '#end');
            }
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = error_text($e);
        }
    }
    if ($ajax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => $error ?? 'Please reload the page and try again.']);
        exit;
    }
}

$chats = $sid !== null && AiTutor::ready() ? AiTutor::chats($sid) : [];
$chat = $sid !== null && $chatId ? AiTutor::chat($sid, $chatId) : null;
$messages = $chat ? AiTutor::messages((int)$chat['id']) : [];
$block = $can ? AiTutor::testBlock($sid) : null;
$left = $can ? Ai::remaining($sid) : 0;
$mine = $can ? Access::value('ai_per_day', ['id' => $sid]) : 0;
$perDay = $mine === null ? Ai::dailyLimit() : min((int)$mine, Ai::dailyLimit());
$teacher = $can && AiTutor::teacherBlock($sid) === null;
$ctx = ['self' => $self, 'chat' => $chat, 'teacher' => $teacher, 'subjects' => $teacher ? Doubts::subjectsFor($sid) : []];
$topics = $can && !$chat ? AiTutor::topics($sid) : [];
$showList = isset($_GET['list']);
$long = $chat && count($messages) >= AiTutor::CHAT_MAX;

$katex = '<link rel="stylesheet" href="' . e(url('assets/vendor/katex/katex.min.css')) . '">'
    . '<script defer src="' . e(url('assets/vendor/katex/katex.min.js')) . '"></script>'
    . '<script defer src="' . e(url('assets/vendor/katex/contrib/auto-render.min.js')) . '"></script>'
    . '<link rel="stylesheet" href="' . e(asset_url('assets/css/ai-teacher.css')) . '">'
    . '<script defer src="' . e(asset_url('assets/js/ai-teacher.js')) . '"></script>';
student_shell_start('AI teacher', 'ai-teacher', ['head' => $katex]);
$clip = '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="15" rx="2"/><circle cx="12" cy="12.5" r="3.5"/><path d="M8 5l1.5-2h5L16 5"/></svg>';
?>
<main class="s-main">
    <div class="s-head at-head">
        <div>
            <h1>AI teacher</h1>
            <p>Ask any study question, in your own words or as a photo. It explains step by step.</p>
        </div>
        <?php if ($can): ?><span class="at-left<?= $left <= 3 ? ' low' : '' ?>" data-at-left><b><?= (int)$left ?></b> answer<?= $left === 1 ? '' : 's' ?> left today</span><?php endif; ?>
    </div>

    <?php if (!$can): ?>
        <section class="s-card at-locked">
            <h2>The AI teacher is not open to you</h2>
            <p class="s-muted"><?= e(Access::why('The AI teacher is')) ?></p>
            <?php if (($_SESSION['student']['type'] ?? '') === Student::TYPE_USER && Plans::all(true)): ?><a class="s-btn" href="<?= e(url('student/plans.php')) ?>">See plans</a><?php endif; ?>
        </section>
    <?php else: ?>
    <div class="at-wrap<?= $showList ? ' show-list' : '' ?>">
        <aside class="at-side" aria-label="Your questions">
            <div class="at-side-head">
                <h2>Your questions</h2>
                <a class="s-btn sm" href="<?= e(url($self)) ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>New question</a>
            </div>
            <?php if (!$chats): ?>
                <p class="at-side-empty s-muted">Nothing asked yet. Your questions will be kept here for <?= Privacy::AI_CHAT_MONTHS ?> months.</p>
            <?php else: ?>
                <ul class="at-list">
                    <?php foreach ($chats as $c): $topic = AiTutor::topicLabel($c); ?>
                        <li><a href="<?= e(url($self . '?t=' . (int)$c['id'])) ?>#end" <?= $chat && (int)$chat['id'] === (int)$c['id'] ? 'aria-current="page"' : '' ?>>
                            <span class="at-list-t"><?= e((string)$c['title']) ?></span>
                            <span class="at-list-m"><?= $topic !== '' ? e($topic) . ' · ' : '' ?><?= e(date('j M', strtotime((string)$c['updated_at']))) ?></span>
                        </a></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </aside>

        <section class="at-pane" aria-label="<?= $chat ? 'Conversation' : 'New question' ?>">
            <div class="at-top">
                <a class="at-to-list" href="<?= e(url($self . '?list=1')) ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg>Your questions (<?= count($chats) ?>)</a>
                <?php if ($chat): $topic = AiTutor::topicLabel($chat); ?>
                    <div class="at-top-t"><h2><?= e((string)$chat['title']) ?></h2><?php if ($topic !== ''): ?><p class="s-muted"><?= e($topic) ?></p><?php endif; ?></div>
                    <form method="post" action="<?= e(url($self)) ?>" data-confirm="Delete this conversation? It cannot be brought back.">
                        <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="t" value="<?= (int)$chat['id'] ?>">
                        <button type="submit" class="s-btn quiet sm" title="Delete this conversation">Delete</button>
                    </form>
                <?php else: ?>
                    <div class="at-top-t"><h2>New question</h2><p class="s-muted">Only your question goes to the AI, never your name or number.</p></div>
                <?php endif; ?>
            </div>

            <?php if ($error): ?><p class="at-err" role="alert"><?= e($error) ?></p><?php endif; ?>
            <?php if ($block): ?><p class="at-block" role="status"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="13" r="8"/><path d="M12 9v4l2 2M9 2h6"/></svg><?= e($block) ?></p><?php endif; ?>

            <?php if ($chat): ?>
                <ul class="at-msgs" data-at-msgs aria-live="polite"><?php at_messages($messages, $ctx); ?></ul>
                <span id="end"></span>
            <?php else: ?>
                <div class="at-start">
                    <span class="at-av big" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 3l1.8 4.6L18.5 9l-4.7 1.4L12 15l-1.8-4.6L5.5 9l4.7-1.4z"/><path d="M18 15l.8 2.2L21 18l-2.2.8L18 21l-.8-2.2L15 18l2.2-.8z"/></svg></span>
                    <h2>What do you want to understand?</h2>
                    <p class="s-muted">Type a question, or take a photo of one from your book. Ask again below an answer if something is not clear.</p>
                    <div class="at-ideas" data-at-ideas>
                        <?php foreach (['Explain this in simple words: ', 'Solve step by step: ', 'Why is my answer wrong? I got ', 'Give me 3 practice questions on '] as $idea): ?>
                            <button type="button" class="at-idea" data-idea="<?= e($idea) ?>"><?= e(rtrim($idea, ': ')) ?></button>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($long): ?>
                <p class="at-block">This conversation is long enough. <a href="<?= e(url($self)) ?>">Start a new question</a>.</p>
            <?php elseif (!$block): ?>
                <form method="post" action="<?= e(url($self)) ?>" class="at-compose" enctype="multipart/form-data" data-at-form>
                    <?= csrf_field() ?><input type="hidden" name="action" value="ask"><input type="hidden" name="t" value="<?= $chat ? (int)$chat['id'] : 0 ?>">
                    <?php if (!$chat && $topics): ?>
                        <label class="at-topic"><span>About <span class="s-muted">(optional)</span></span>
                            <select name="topic">
                                <option value="">Any subject</option>
                                <?php foreach ($topics as $s): ?>
                                    <optgroup label="<?= e($s['name']) ?>">
                                        <option value="s:<?= $s['id'] ?>"><?= e($s['name']) ?>, any chapter</option>
                                        <?php foreach ($s['chapters'] as $c): ?><option value="c:<?= $c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach; ?>
                                    </optgroup>
                                <?php endforeach; ?>
                            </select></label>
                    <?php endif; ?>
                    <div class="at-field">
                        <div class="at-preview" data-at-preview hidden></div>
                        <textarea name="body" rows="<?= $chat ? 1 : 3 ?>" maxlength="<?= AiTutor::BODY_MAX ?>" placeholder="<?= $chat ? 'Ask a follow-up question' : 'Type your question here' ?>" aria-label="Your question"></textarea>
                        <div class="at-bar">
                            <label class="at-photo" title="Add a photo of the question"><?= $clip ?><span>Photo</span>
                                <input type="file" name="photo" accept="image/jpeg,image/png,image/webp" aria-label="Add a photo of the question"></label>
                            <span class="at-hint">Ctrl + Enter sends</span>
                            <button type="submit" class="s-btn">Ask <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M22 2 11 13M22 2l-7 20-4-9-9-4z"/></svg></button>
                        </div>
                    </div>
                    <p class="at-note">Each answer uses one of today's <?= (int)$perDay ?>. Answers can be wrong; ask your teacher when unsure.</p>
                </form>
            <?php endif; ?>
        </section>
    </div>
    <?php endif; ?>
</main>
<?php student_shell_end(); ?>
