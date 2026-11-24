<?php
/**
 * The conversations page shared by admin/, teacher/, student/ and parent/
 * chat.php (lib/Chat.php, migration 071). chat_handle() takes the page's
 * posts and the 30-second poll (it may redirect or answer JSON and stop),
 * then chat_render() draws the list, the open conversation and the form,
 * styled with the staff tokens, or the --s- ones inside body.s-themed.
 * Every check is in lib/Chat.php; nothing here decides who may see what.
 */

/**
 * @param array  $v    the viewer (Chat::staffViewer() and friends)
 * @param string $self the page's real path, e.g. 'teacher/chat.php'
 * @return array{threads:list<array>,thread:?array,messages:list<array>,contacts:list<array>,error:?string,tab:string,q:string,new:bool,why:?string}
 */
function chat_handle(array $v, string $self): array
{
    $isAdmin = $v['kind'] === 'staff' && in_array($v['role'], [ROLE_ADMIN, ROLE_SUPER], true);
    $tab = $isAdmin && in_array($_GET['tab'] ?? '', ['office', 'all'], true) ? (string)$_GET['tab'] : 'mine';
    $q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 60);
    $error = null;
    $tid = (int)($_GET['t'] ?? $_POST['t'] ?? 0);

    // The poll: new messages after an id, as HTML to append.
    if (isset($_GET['poll'])) {
        $t = $tid ? Chat::thread($v, $tid) : null;
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        if (!$t) {
            echo json_encode(['html' => '', 'last' => (int)($_GET['after'] ?? 0), 'unread' => Chat::unreadCount($v)]);
            exit;
        }
        $msgs = Chat::messages($v, $t, (int)($_GET['after'] ?? 0));
        if ($msgs && $t['member']) {
            Chat::markRead($v, (int)$t['id']);
        }
        ob_start();
        chat_messages_html($msgs, $self);
        echo json_encode(['html' => ob_get_clean(), 'last' => $msgs ? (int)end($msgs)['id'] : (int)($_GET['after'] ?? 0), 'unread' => Chat::unreadCount($v)]);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            $error = 'The files are larger than this server takes. Nothing was sent.';
        } else {
            csrf_check();
            $action = (string)($_POST['action'] ?? '');
            $files = Homework::uploads($_FILES['files'] ?? null);
            try {
                if ($action === 'start') {
                    $tid = Chat::start($v, (string)($_POST['to'] ?? ''), (string)($_POST['subject'] ?? ''), (string)($_POST['body'] ?? ''), $files);
                    redirect($self . '?t=' . $tid . ($tab !== 'mine' ? '&tab=' . $tab : '') . '#end');
                }
                if ($action === 'send') {
                    Chat::send($v, $tid, (string)($_POST['body'] ?? ''), $files);
                    redirect($self . '?t=' . $tid . ($tab !== 'mine' ? '&tab=' . $tab : '') . '#end');
                }
                if ($action === 'close' || $action === 'reopen') {
                    Chat::setOpen($v, $tid, $action === 'reopen');
                    flash($action === 'close' ? 'Conversation closed. Nobody can write in it until it is opened again.' : 'Conversation opened again.');
                    redirect($self . '?t=' . $tid . ($tab !== 'mine' ? '&tab=' . $tab : ''));
                }
            } catch (InvalidArgumentException | RuntimeException $e) {
                $error = error_text($e);
            }
        }
    }

    $thread = $tid ? Chat::thread($v, $tid) : null;
    $messages = [];
    if ($thread) {
        $messages = Chat::messages($v, $thread);
        if ($thread['member']) {
            Chat::markRead($v, (int)$thread['id']);
        } elseif ($thread['student_id'] !== null && $v['kind'] === 'staff') {
            // An admin reading another's conversation about a student (F32) is noted for the super admin.
            StudentRecord::viewed(['id' => $v['id']], (int)$thread['student_id'], 'admin/chat.php');
        }
    }
    $new = isset($_GET['new']) || ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'start');
    return [
        'threads' => Chat::threads($v, $tab),
        'thread' => $thread,
        'messages' => $messages,
        'contacts' => $new ? Chat::contacts($v, $q) : [],
        'error' => $error,
        'tab' => $tab,
        'q' => $q,
        'new' => $new,
        'why' => $thread ? Chat::whyNotSend($v, $thread) : null,
    ];
}

/** The messages as list items (the page and the poll share it). */
function chat_messages_html(array $msgs, string $self): void
{
    $fileBase = preg_replace('~chat\.php$~', 'chat_file.php', $self);
    foreach ($msgs as $m): ?>
        <li class="c-msg<?= $m['mine'] ? ' mine' : '' ?>" data-id="<?= (int)$m['id'] ?>">
            <div class="c-meta"><b><?= e($m['mine'] ? 'You' : (string)$m['who']) ?></b> · <?= e(fmt_datetime((string)$m['created_at'])) ?></div>
            <div class="c-body"><?= e((string)$m['body']) ?></div>
            <?php if ($m['files']): ?>
                <div class="c-files"><?php foreach ($m['files'] as $i => $f): ?><a href="<?= e(url($fileBase . '?m=' . (int)$m['id'] . '&i=' . $i)) ?>" target="_blank" rel="noopener"><?= e((string)$f['name']) ?></a><?php endforeach; ?></div>
            <?php endif; ?>
        </li>
    <?php endforeach;
}

function chat_render(array $v, array $s, string $self): void
{
    $isAdmin = $v['kind'] === 'staff' && in_array($v['role'], [ROLE_ADMIN, ROLE_SUPER], true);
    $tabQ = $s['tab'] !== 'mine' ? '&tab=' . $s['tab'] : '';
    $t = $s['thread'];
    ?>
    <style>
        /* The --s- tokens are defined on every page and turn dark only inside body.s-themed (student, parent and
           teacher-user pages), so the staff side must not fall back to them: it takes its own, which follow its theme. */
        .c-wrap { --c-line: var(--border); --c-card: var(--surface-raised); --c-sunken: var(--surface-sunken);
                  --c-ink: var(--text-primary); --c-dim: var(--text-muted); --c-accent: var(--accent);
                  --c-accent-soft: var(--accent-soft); --c-on: var(--text-on-accent); --c-bad: var(--state-danger); --c-radius: var(--radius, 8px);
                  display: grid; gap: 14px; grid-template-columns: minmax(0, 1fr); color: var(--c-ink); }
        .s-themed .c-wrap { --c-line: var(--s-line); --c-card: var(--s-card); --c-sunken: var(--s-sunken);
                  --c-ink: var(--s-ink); --c-dim: var(--s-ink-dim); --c-accent: var(--s-primary);
                  --c-accent-soft: var(--s-primary-soft); --c-on: var(--s-on-primary); --c-bad: var(--s-danger); --c-radius: var(--s-radius, 8px); }
        @media (min-width: 900px) { .c-wrap { grid-template-columns: minmax(240px, 1fr) minmax(0, 2fr); align-items: start; } }
        .c-box { background: var(--c-card); border: 1px solid var(--c-line); border-radius: var(--c-radius); padding: 12px; min-width: 0; }
        .c-head { display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap; margin-bottom: 8px; }
        .c-head h2 { margin: 0; font-size: 17px; }
        .c-tabs { display: flex; gap: 6px; flex-wrap: wrap; margin-bottom: 8px; }
        .c-btn { display: inline-block; font: inherit; font-size: 14px; padding: 6px 12px; border-radius: var(--c-radius); border: 1px solid var(--c-line); background: var(--c-card); color: var(--c-ink); text-decoration: none; cursor: pointer; }
        .c-btn.go { background: var(--c-accent); border-color: var(--c-accent); color: var(--c-on); }
        .c-btn[aria-current="page"] { background: var(--c-accent-soft); border-color: var(--c-accent); }
        .c-list { list-style: none; margin: 0; padding: 0; display: grid; gap: 4px; }
        .c-list a { display: grid; gap: 2px; padding: 8px 10px; border-radius: var(--c-radius); color: var(--c-ink); text-decoration: none; border: 1px solid transparent; }
        .c-list a:hover, .c-list a[aria-current="page"] { background: var(--c-sunken); border-color: var(--c-line); }
        .c-list .c-who { font-weight: 600; display: flex; justify-content: space-between; gap: 6px; }
        .c-list .c-snip { font-size: 13px; color: var(--c-dim); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .c-badge { background: var(--c-accent); color: var(--c-on); border-radius: 999px; font-size: 12px; padding: 0 7px; font-weight: 600; }
        .c-pill { font-size: 12px; color: var(--c-dim); border: 1px solid var(--c-line); border-radius: 999px; padding: 0 7px; }
        .c-msgs { list-style: none; margin: 0 0 12px; padding: 0; display: grid; gap: 8px; max-height: 60vh; overflow-y: auto; }
        .c-msg { background: var(--c-sunken); border-radius: var(--c-radius); padding: 8px 10px; max-width: 85%; justify-self: start; }
        .c-msg.mine { background: var(--c-accent-soft); justify-self: end; }
        .c-meta { font-size: 12px; color: var(--c-dim); margin-bottom: 2px; }
        .c-body { white-space: pre-wrap; overflow-wrap: anywhere; }
        .c-files { display: flex; gap: 10px; flex-wrap: wrap; font-size: 13px; margin-top: 4px; }
        .c-form { display: grid; gap: 8px; }
        .c-form label { font-size: 13px; color: var(--c-dim); display: grid; gap: 4px; }
        .c-form textarea, .c-form input[type=text], .c-form input[type=search], .c-form select { font: inherit; padding: 8px 10px; border-radius: var(--c-radius); border: 1px solid var(--c-line); background: var(--c-card); color: var(--c-ink); width: 100%; box-sizing: border-box; }
        .c-form textarea { min-height: 90px; resize: vertical; }
        .c-note { font-size: 13px; color: var(--c-dim); margin: 0; }
        .c-err { border: 1px solid var(--c-bad, currentColor); border-radius: var(--c-radius); padding: 8px 10px; }
    </style>
    <div class="c-wrap">
        <section class="c-box" aria-label="Conversations">
            <div class="c-head"><h2>Conversations</h2><a class="c-btn go" href="<?= e(url($self . '?new=1' . $tabQ)) ?>">New message</a></div>
            <?php if ($isAdmin): ?>
                <nav class="c-tabs" aria-label="Which conversations">
                    <?php foreach (['mine' => 'Mine', 'office' => 'To the office', 'all' => 'All about students'] as $k => $l): ?>
                        <a class="c-btn" href="<?= e(url($self . ($k !== 'mine' ? '?tab=' . $k : ''))) ?>" <?= $s['tab'] === $k ? 'aria-current="page"' : '' ?>><?= e($l) ?></a>
                    <?php endforeach; ?>
                </nav>
            <?php endif; ?>
            <?php if (!$s['threads']): ?>
                <p class="c-note">No conversations yet. Press New message to write to someone.</p>
            <?php else: ?>
                <ul class="c-list">
                    <?php foreach ($s['threads'] as $th): ?>
                        <li><a href="<?= e(url($self . '?t=' . (int)$th['id'] . $tabQ)) ?>#end" <?= $t && (int)$t['id'] === (int)$th['id'] ? 'aria-current="page"' : '' ?>>
                            <span class="c-who"><span><?= e((string)$th['other']) ?></span><?php if ((int)$th['unread'] > 0): ?><span class="c-badge"><?= (int)$th['unread'] ?></span><?php endif; ?></span>
                            <?php if ($th['subject']): ?><span class="c-snip"><?= e((string)$th['subject']) ?></span><?php endif; ?>
                            <span class="c-snip"><?= e(mb_strimwidth((string)$th['last_body'], 0, 90, '…')) ?></span>
                            <?php if ($th['status'] === 'closed'): ?><span class="c-pill">closed</span><?php endif; ?>
                        </a></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <section class="c-box" aria-label="<?= $s['new'] ? 'New message' : 'Conversation' ?>">
            <?php if ($s['error']): ?><p class="c-err" role="alert"><?= e($s['error']) ?></p><?php endif; ?>
            <?php if ($s['new']): ?>
                <h2 style="margin: 0 0 8px; font-size: 17px;">New message</h2>
                <?php if ($isAdmin): ?>
                    <form method="get" action="<?= e(url($self)) ?>" class="c-form" style="margin-bottom: 10px;">
                        <input type="hidden" name="new" value="1"><?php if ($s['tab'] !== 'mine'): ?><input type="hidden" name="tab" value="<?= e($s['tab']) ?>"><?php endif; ?>
                        <label for="c-q">Find a student (name or roll number), to write to them or their parents
                            <input type="search" id="c-q" name="q" value="<?= e($s['q']) ?>" placeholder="Aarav or JEE27-014"></label>
                        <div><button type="submit" class="c-btn">Find</button></div>
                    </form>
                <?php endif; ?>
                <?php if (!$s['contacts']): ?>
                    <p class="c-note"><?= $isAdmin ? 'Find a student above, or there is no teacher to write to yet.' : 'There is nobody to write to yet: you need to be in a batch with a teacher.' ?></p>
                <?php else: ?>
                    <form method="post" action="<?= e(url($self . ($s['tab'] !== 'mine' ? '?tab=' . $s['tab'] : ''))) ?>" class="c-form" enctype="multipart/form-data">
                        <?= csrf_field() ?><input type="hidden" name="action" value="start">
                        <label for="c-to">To
                            <select id="c-to" name="to" required>
                                <?php foreach ($s['contacts'] as $c): ?><option value="<?= e($c['key']) ?>" <?= ($_POST['to'] ?? '') === $c['key'] ? 'selected' : '' ?>><?= e($c['label']) ?></option><?php endforeach; ?>
                            </select></label>
                        <label for="c-subject"><span>About (optional)</span>
                            <input type="text" id="c-subject" name="subject" maxlength="120" value="<?= e((string)($_POST['subject'] ?? '')) ?>" placeholder="Missed class on Monday"></label>
                        <label for="c-body">Message
                            <textarea id="c-body" name="body" maxlength="<?= Chat::BODY_MAX ?>" required><?= e((string)($_POST['body'] ?? '')) ?></textarea></label>
                        <label for="c-files"><span>Photo or PDF (optional, up to <?= Chat::MAX_FILES ?>)</span>
                            <input type="file" id="c-files" name="files[]" multiple accept=".jpg,.jpeg,.png,.webp,.pdf"></label>
                        <div><button type="submit" class="c-btn go">Send</button></div>
                        <p class="c-note">Nobody here sees your mobile number or email.<?= $v['kind'] !== 'staff' ? ' The institute\'s office can read conversations.' : '' ?></p>
                    </form>
                <?php endif; ?>
            <?php elseif ($t): ?>
                <div class="c-head">
                    <div><h2><?= e(Chat::otherLabel($v, $t)) ?></h2>
                        <?php if ($t['subject']): ?><span class="c-note"><?= e((string)$t['subject']) ?></span><?php endif; ?></div>
                    <?php if ($isAdmin): ?>
                        <form method="post" action="<?= e(url($self . ($s['tab'] !== 'mine' ? '?tab=' . $s['tab'] : ''))) ?>">
                            <?= csrf_field() ?><input type="hidden" name="t" value="<?= (int)$t['id'] ?>">
                            <button type="submit" name="action" value="<?= $t['status'] === 'closed' ? 'reopen' : 'close' ?>" class="c-btn"><?= $t['status'] === 'closed' ? 'Open again' : 'Close conversation' ?></button>
                        </form>
                    <?php endif; ?>
                </div>
                <?php if (!$t['member']): ?><p class="c-note" style="margin-bottom: 8px;">You are reading this as the office; writing here adds you to it.</p><?php endif; ?>
                <ul class="c-msgs" data-chat-thread="<?= (int)$t['id'] ?>" data-last="<?= $s['messages'] ? (int)end($s['messages'])['id'] : 0 ?>" aria-live="polite">
                    <?php chat_messages_html($s['messages'], $self); ?>
                </ul>
                <span id="end"></span>
                <?php if ($s['why']): ?>
                    <p class="c-note"><?= e($s['why']) ?></p>
                <?php else: ?>
                    <form method="post" action="<?= e(url($self . ($s['tab'] !== 'mine' ? '?tab=' . $s['tab'] : ''))) ?>" class="c-form" enctype="multipart/form-data">
                        <?= csrf_field() ?><input type="hidden" name="action" value="send"><input type="hidden" name="t" value="<?= (int)$t['id'] ?>">
                        <label for="c-reply">Reply
                            <textarea id="c-reply" name="body" maxlength="<?= Chat::BODY_MAX ?>" required></textarea></label>
                        <label for="c-rfiles"><span>Photo or PDF (optional, up to <?= Chat::MAX_FILES ?>)</span>
                            <input type="file" id="c-rfiles" name="files[]" multiple accept=".jpg,.jpeg,.png,.webp,.pdf"></label>
                        <div><button type="submit" class="c-btn go">Send</button></div>
                    </form>
                <?php endif; ?>
            <?php else: ?>
                <p class="c-note">Choose a conversation, or press New message.</p>
            <?php endif; ?>
        </section>
    </div>
    <script src="<?= e(asset_url('assets/js/chat.js')) ?>" defer></script>
    <?php
}
