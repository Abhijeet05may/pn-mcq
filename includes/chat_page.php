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
    $asked = (string)($_GET['tab'] ?? '');
    $tab = $isAdmin && in_array($asked, ['office', 'all'], true) ? $asked : 'mine';
    $q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 60);
    $error = null;
    $tid = (int)($_GET['t'] ?? $_POST['t'] ?? 0);
    // Opened plainly with nothing unread of their own but students waiting for the office: open on the office's tab (2.10.6).
    if ($isAdmin && $asked === '' && $tid === 0 && $_SERVER['REQUEST_METHOD'] === 'GET' && empty($_GET['new'])
        && Chat::unreadCount($v) === 0 && Chat::officeWaiting($v)) {
        $tab = 'office';
    }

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
        // The day of the last message shown, so a new day still gets its line above it.
        $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['day'] ?? '')) ? (string)$_GET['day'] : '';
        ob_start();
        chat_messages_html($msgs, $self, $day);
        echo json_encode(['html' => ob_get_clean(), 'last' => $msgs ? (int)end($msgs)['id'] : (int)($_GET['after'] ?? 0),
            'day' => $msgs ? substr((string)end($msgs)['created_at'], 0, 10) : $day, 'unread' => Chat::unreadCount($v)]);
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

/** Two letters for a person's round mark, from their label ("Neha Rao (teacher)" → "NR"). */
function chat_initials(string $label): string
{
    $label = trim((string)preg_replace('/\(.*?\)/u', '', $label));
    $words = preg_split('/[\s,]+/u', $label, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $out = '';
    foreach (array_slice($words, 0, 2) as $w) {
        $out .= mb_strtoupper(mb_substr($w, 0, 1));
    }
    return $out !== '' ? $out : '?';
}

/** The round mark beside a conversation: a building for the office, else two letters. */
function chat_avatar(string $label): string
{
    if (str_starts_with($label, 'The office')) {
        return '<svg viewBox="0 0 24 24"><path d="M3 21h18M5 21V7l7-4 7 4v14M9 21v-5h6v5M9 10h.01M15 10h.01"/></svg>';
    }
    return e(chat_initials($label));
}

/** When a conversation last moved: the time today, the day this year, else the date. */
function chat_when(?string $at): string
{
    $ts = $at ? strtotime($at) : false;
    if (!$ts) {
        return '';
    }
    if (date('Y-m-d', $ts) === date('Y-m-d')) {
        return date('h:i A', $ts);
    }
    if (date('Y-m-d', $ts) === date('Y-m-d', strtotime('-1 day'))) {
        return 'Yesterday';
    }
    return date(date('Y', $ts) === date('Y') ? 'j M' : 'j M Y', $ts);
}

/** The line between days: Today, Yesterday, or the date. */
function chat_day_label(string $day): string
{
    if ($day === date('Y-m-d')) {
        return 'Today';
    }
    if ($day === date('Y-m-d', strtotime('-1 day'))) {
        return 'Yesterday';
    }
    $ts = strtotime($day);
    return $ts ? date('l, j F Y', $ts) : $day;
}

/**
 * The messages as list items (the page and the poll share it), with a line
 * above the first message of each day. $prevDay is the day of the message
 * shown just before these ('' for none).
 */
function chat_messages_html(array $msgs, string $self, string $prevDay = ''): void
{
    $fileBase = preg_replace('~chat\.php$~', 'chat_file.php', $self);
    foreach ($msgs as $m):
        $day = substr((string)$m['created_at'], 0, 10);
        if ($day !== $prevDay): $prevDay = $day; ?>
            <li class="c-day" role="separator"><span><?= e(chat_day_label($day)) ?></span></li>
        <?php endif; ?>
        <li class="c-msg<?= $m['mine'] ? ' mine' : '' ?>" data-id="<?= (int)$m['id'] ?>">
            <div class="c-bubble">
                <?php if (!$m['mine']): ?><div class="c-from"><?= e((string)$m['who']) ?></div><?php endif; ?>
                <?php if (trim((string)$m['body']) !== ''): ?><div class="c-body"><?= e((string)$m['body']) ?></div><?php endif; ?>
                <?php if ($m['files']): ?>
                    <div class="c-files"><?php foreach ($m['files'] as $i => $f):
                        $pdf = (bool)preg_match('/\.pdf$/i', (string)$f['name']); ?>
                        <a class="c-file" href="<?= e(url($fileBase . '?m=' . (int)$m['id'] . '&i=' . $i)) ?>" target="_blank" rel="noopener">
                            <?php if ($pdf): ?><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5M9 13h6M9 17h4"/></svg>
                            <?php else: ?><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="2"/><path d="m21 17-5-5-9 8"/></svg><?php endif; ?>
                            <span><?= e((string)$f['name']) ?></span>
                        </a>
                    <?php endforeach; ?></div>
                <?php endif; ?>
                <div class="c-time"><?= $m['mine'] ? 'You · ' : '' ?><time datetime="<?= e(str_replace(' ', 'T', (string)$m['created_at'])) ?>" title="<?= e(fmt_datetime((string)$m['created_at'])) ?>"><?= e(date('h:i A', strtotime((string)$m['created_at']))) ?></time></div>
            </div>
        </li>
    <?php endforeach;
}

function chat_render(array $v, array $s, string $self): void
{
    $isAdmin = $v['kind'] === 'staff' && in_array($v['role'], [ROLE_ADMIN, ROLE_SUPER], true);
    $tabQ = $s['tab'] !== 'mine' ? '&tab=' . $s['tab'] : '';
    // An admin's Mine names itself, so it is not turned into the office's tab (chat_handle()).
    $listUrl = url($self . ($s['tab'] !== 'mine' || $isAdmin ? '?tab=' . $s['tab'] : ''));
    $t = $s['thread'];
    $open = $t || $s['new'];
    $back = '<a class="c-back" href="' . e($listUrl) . '"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg>All conversations</a>';
    $clip = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m21 11-8.6 8.6a5 5 0 0 1-7-7L14 4a3.4 3.4 0 0 1 4.8 4.8L10.2 17.4a1.7 1.7 0 0 1-2.4-2.4L15.5 7.3"/></svg>';
    $plane = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M22 2 11 13M22 2l-7 20-4-9-9-4z"/></svg>';
    ?>
    <style>
        /* The --s- tokens are defined on every page and turn dark only inside body.s-themed (student, parent and
           teacher-user pages), so the staff side must not fall back to them: it takes its own, which follow its theme. */
        .c-wrap { --c-line: var(--border); --c-card: var(--surface-raised); --c-sunken: var(--surface-sunken);
                  --c-ink: var(--text-primary); --c-dim: var(--text-muted); --c-accent: var(--accent);
                  --c-accent-soft: var(--accent-soft); --c-on: var(--text-on-accent); --c-bad: var(--state-danger); --c-radius: var(--radius, 8px);
                  display: grid; gap: 16px; grid-template-columns: minmax(0, 1fr); color: var(--c-ink); }
        .s-themed .c-wrap { --c-line: var(--s-line); --c-card: var(--s-card); --c-sunken: var(--s-sunken);
                  --c-ink: var(--s-ink); --c-dim: var(--s-ink-dim); --c-accent: var(--s-primary);
                  --c-accent-soft: var(--s-primary-soft); --c-on: var(--s-on-primary); --c-bad: var(--s-danger); --c-radius: var(--s-radius, 8px); }
        .c-wrap svg { width: 18px; height: 18px; fill: none; stroke: currentColor; stroke-width: 2; stroke-linecap: round; stroke-linejoin: round; flex: none; }
        .c-box { background: var(--c-card); border: 1px solid var(--c-line); border-radius: 14px; min-width: 0; overflow: hidden; }
        .c-note { font-size: 13px; color: var(--c-dim); margin: 0; }
        .c-err { margin: 12px 16px 0; border: 1px solid var(--c-bad); color: var(--c-bad); border-radius: var(--c-radius); padding: 8px 12px; font-size: 14px; }
        .c-btn { display: inline-flex; align-items: center; gap: 6px; font: inherit; font-size: 14px; font-weight: 600; padding: 8px 14px; border-radius: 10px;
                 border: 1px solid var(--c-line); background: var(--c-card); color: var(--c-ink); text-decoration: none; cursor: pointer; }
        .c-btn:hover { background: var(--c-sunken); }
        .c-btn.go { background: var(--c-accent); border-color: var(--c-accent); color: var(--c-on); }
        .c-btn.go:hover { filter: brightness(1.08); }
        .c-btn:disabled { opacity: .6; cursor: default; }
        .c-av { display: inline-grid; place-items: center; width: 42px; height: 42px; border-radius: 50%; flex: none;
                background: var(--c-accent-soft); color: var(--c-accent); font-weight: 700; font-size: 15px; letter-spacing: .02em; }

        /* ---- the list of conversations ---- */
        .c-side-head { display: flex; justify-content: space-between; align-items: center; gap: 10px; padding: 16px 16px 12px; border-bottom: 1px solid var(--c-line); }
        .c-side-head h2 { margin: 0; font-size: 18px; display: flex; align-items: center; gap: 8px; }
        .c-count { font-size: 12px; font-weight: 700; color: var(--c-dim); background: var(--c-sunken); border-radius: 999px; padding: 1px 8px; }
        .c-tabs { display: flex; gap: 4px; padding: 10px 12px 0; flex-wrap: wrap; }
        .c-tabs a { font-size: 13px; font-weight: 600; padding: 6px 10px; border-radius: 999px; color: var(--c-dim); text-decoration: none; border: 1px solid transparent; }
        .c-tabs a:hover { color: var(--c-ink); }
        .c-tabs a[aria-current="page"] { background: var(--c-accent-soft); color: var(--c-accent); }
        .c-list { list-style: none; margin: 0; padding: 8px; display: grid; gap: 2px; align-content: start; }
        .c-list a { display: flex; gap: 12px; align-items: flex-start; padding: 10px; border-radius: 12px; color: var(--c-ink); text-decoration: none; position: relative; }
        .c-list a:hover { background: var(--c-sunken); }
        .c-list a[aria-current="page"] { background: var(--c-accent-soft); }
        .c-list a[aria-current="page"]::before { content: ''; position: absolute; left: 0; top: 12px; bottom: 12px; width: 3px; border-radius: 3px; background: var(--c-accent); }
        .c-item { flex: 1; min-width: 0; display: grid; gap: 2px; }
        .c-row { display: flex; justify-content: space-between; align-items: baseline; gap: 8px; min-width: 0; }
        .c-who { font-weight: 700; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .c-at { font-size: 12px; color: var(--c-dim); flex: none; }
        .c-subj { font-size: 13px; font-weight: 600; color: var(--c-ink); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .c-snip { font-size: 13px; color: var(--c-dim); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .c-list a.unread .c-snip { color: var(--c-ink); font-weight: 600; }
        .c-badge { background: var(--c-accent); color: var(--c-on); border-radius: 999px; font-size: 12px; min-width: 20px; padding: 1px 6px; font-weight: 700; text-align: center; flex: none; }
        .c-pill { justify-self: start; font-size: 11.5px; font-weight: 600; color: var(--c-dim); border: 1px solid var(--c-line); border-radius: 999px; padding: 0 8px; }
        .c-side-empty { padding: 28px 18px; text-align: center; }

        /* ---- the open conversation ---- */
        .c-pane { display: flex; flex-direction: column; }
        .c-top { display: flex; align-items: center; gap: 12px; padding: 12px 16px; border-bottom: 1px solid var(--c-line); flex-wrap: wrap; }
        .c-top-name { flex: 1; min-width: 0; }
        .c-top-name h2 { margin: 0; font-size: 17px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .c-top-name .c-note { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .c-top-name .c-note.c-wrapline { white-space: normal; }
        .c-back { display: none; align-items: center; gap: 4px; font-size: 14px; font-weight: 600; color: var(--c-accent); text-decoration: none; width: 100%; }
        .c-info { margin: 0; padding: 8px 16px; font-size: 13px; color: var(--c-dim); background: var(--c-sunken); border-bottom: 1px solid var(--c-line); }
        .c-msgs { list-style: none; margin: 0; padding: 16px; display: flex; flex-direction: column; gap: 6px; overflow-y: auto; background: var(--c-sunken); flex: 1; min-height: 240px; max-height: 60vh; }
        .c-day { align-self: center; margin: 8px 0; }
        .c-day span { font-size: 12px; font-weight: 600; color: var(--c-dim); background: var(--c-card); border: 1px solid var(--c-line); border-radius: 999px; padding: 3px 12px; }
        .c-msg { display: flex; }
        .c-msg.mine { justify-content: flex-end; }
        .c-bubble { max-width: min(78%, 560px); padding: 8px 12px 6px; border-radius: 16px 16px 16px 4px; background: var(--c-card); border: 1px solid var(--c-line); }
        .c-msg.mine .c-bubble { border-radius: 16px 16px 4px 16px; background: var(--c-accent-soft); border-color: transparent; }
        .c-from { font-size: 12.5px; font-weight: 700; color: var(--c-accent); margin-bottom: 2px; }
        .c-body { white-space: pre-wrap; overflow-wrap: anywhere; line-height: 1.45; }
        .c-time { font-size: 11.5px; color: var(--c-dim); text-align: right; margin-top: 4px; }
        .c-files { display: flex; gap: 6px; flex-wrap: wrap; margin-top: 6px; }
        .c-file { display: inline-flex; align-items: center; gap: 6px; max-width: 100%; font-size: 13px; font-weight: 600; padding: 6px 10px; border-radius: 10px;
                  background: var(--c-card); border: 1px solid var(--c-line); color: var(--c-ink); text-decoration: none; }
        .c-file:hover { border-color: var(--c-accent); color: var(--c-accent); }
        .c-file span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .c-file svg { width: 16px; height: 16px; color: var(--c-accent); }
        .c-stop { margin: 0; padding: 14px 16px; font-size: 14px; color: var(--c-dim); border-top: 1px solid var(--c-line); text-align: center; }

        /* ---- writing ---- */
        .c-compose { padding: 12px 16px 14px; border-top: 1px solid var(--c-line); display: grid; gap: 6px; }
        .c-field { border: 1px solid var(--c-line); border-radius: 14px; background: var(--c-card); }
        .c-field:focus-within { border-color: var(--c-accent); box-shadow: 0 0 0 3px var(--c-accent-soft); }
        .c-field textarea { display: block; width: 100%; box-sizing: border-box; border: 0; background: transparent; color: var(--c-ink); font: inherit;
                            padding: 12px 14px 4px; min-height: 48px; max-height: 200px; resize: none; outline: none; line-height: 1.45; }
        .c-bar { display: flex; align-items: center; gap: 8px; padding: 6px 8px 8px 10px; }
        .c-wrap .c-attach { position: relative; display: inline-flex; align-items: center; gap: 6px; font-size: 13px; font-weight: 600; color: var(--c-dim);
                    padding: 6px 10px; border-radius: 10px; cursor: pointer; }
        .c-wrap .c-attach:hover, .c-wrap .c-attach:focus-within { background: var(--c-sunken); color: var(--c-ink); }
        .c-attach input { position: absolute; inset: 0; opacity: 0; width: 100%; cursor: pointer; }
        .c-picked { flex: 1; min-width: 0; font-size: 12.5px; color: var(--c-ink); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .c-bar .c-btn.go { margin-left: auto; border-radius: 12px; }
        .c-hint { font-size: 12px; color: var(--c-dim); margin: 0 4px; }

        /* ---- a new message ---- */
        .c-new { padding: 16px; display: grid; gap: 14px; }
        .c-new label { font-size: 13px; font-weight: 600; color: var(--c-dim); display: grid; gap: 6px; }
        .c-new input[type=text], .c-new input[type=search], .c-new select { font: inherit; padding: 10px 12px; border-radius: 10px; border: 1px solid var(--c-line);
                  background: var(--c-card); color: var(--c-ink); width: 100%; box-sizing: border-box; }
        .c-new input:focus, .c-new select:focus { outline: none; border-color: var(--c-accent); box-shadow: 0 0 0 3px var(--c-accent-soft); }
        .c-new .c-compose { padding: 0; border: 0; }
        .c-find { display: flex; gap: 8px; align-items: end; }
        .c-find label { flex: 1; }

        /* ---- nothing chosen ---- */
        .c-empty { flex: 1; display: grid; place-items: center; align-content: center; gap: 10px; padding: 48px 20px; text-align: center; min-height: 300px; }
        .c-empty .c-av { width: 64px; height: 64px; }
        .c-empty .c-av svg { width: 30px; height: 30px; }
        .c-empty h2 { margin: 0; font-size: 18px; }

        @media (min-width: 900px) {
            .c-wrap { grid-template-columns: minmax(280px, 360px) minmax(0, 1fr); align-items: stretch; }
            .c-side, .c-pane { height: calc(100vh - 200px); min-height: 520px; }
            .c-side { display: flex; flex-direction: column; }
            .c-side .c-list, .c-side .c-side-empty { overflow-y: auto; flex: 1; }
            .c-msgs { max-height: none; }
            .c-new { overflow-y: auto; }
        }
        /* A phone shows one part at a time: the list, or the conversation with a way back to it. */
        @media (max-width: 899px) {
            .c-wrap.is-open .c-side { display: none; }
            .c-wrap:not(.is-open) .c-pane { display: none; }
            .c-back { display: inline-flex; }
            .c-bubble { max-width: 88%; }
        }
    </style>
    <div class="c-wrap<?= $open ? ' is-open' : '' ?>">
        <aside class="c-box c-side" aria-label="Conversations">
            <div class="c-side-head">
                <h2>Chats<?php if ($s['threads']): ?> <span class="c-count"><?= count($s['threads']) ?></span><?php endif; ?></h2>
                <a class="c-btn go" href="<?= e(url($self . '?new=1' . $tabQ)) ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>New message</a>
            </div>
            <?php if ($isAdmin): ?>
                <nav class="c-tabs" aria-label="Which conversations">
                    <?php foreach (['mine' => 'Mine', 'office' => 'To the office', 'all' => 'All about students'] as $k => $l): ?>
                        <a href="<?= e(url($self . '?tab=' . $k)) ?>" <?= $s['tab'] === $k ? 'aria-current="page"' : '' ?>><?= e($l) ?></a>
                    <?php endforeach; ?>
                </nav>
            <?php endif; ?>
            <?php if (!$s['threads']): ?>
                <div class="c-side-empty"><p class="c-note">No conversations yet. Press New message to write to someone.</p></div>
            <?php else: ?>
                <ul class="c-list">
                    <?php foreach ($s['threads'] as $th):
                        $unread = (int)$th['unread']; ?>
                        <li><a href="<?= e(url($self . '?t=' . (int)$th['id'] . $tabQ)) ?>#end" class="<?= $unread > 0 ? 'unread' : '' ?>" <?= $t && (int)$t['id'] === (int)$th['id'] ? 'aria-current="page"' : '' ?>>
                            <span class="c-av" aria-hidden="true"><?= chat_avatar((string)$th['other']) ?></span>
                            <span class="c-item">
                                <span class="c-row"><span class="c-who"><?= e((string)$th['other']) ?></span><span class="c-at"><?= e(chat_when($th['last_message_at'] ?? $th['created_at'] ?? null)) ?></span></span>
                                <?php if ($th['subject']): ?><span class="c-subj"><?= e((string)$th['subject']) ?></span><?php endif; ?>
                                <span class="c-row"><span class="c-snip"><?= e(mb_strimwidth((string)$th['last_body'], 0, 90, '…')) ?></span><?php if ($unread > 0): ?><span class="c-badge" aria-label="<?= $unread ?> unread"><?= $unread ?></span><?php endif; ?></span>
                                <?php if ($th['status'] === 'closed'): ?><span class="c-pill">Closed</span><?php endif; ?>
                            </span>
                        </a></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </aside>

        <section class="c-box c-pane" aria-label="<?= $s['new'] ? 'New message' : 'Conversation' ?>">
            <?php if ($s['new']): ?>
                <div class="c-top"><?= $back ?><div class="c-top-name"><h2>New message</h2><p class="c-note c-wrapline">Nobody here sees your mobile number or email.<?= $v['kind'] !== 'staff' ? ' The institute\'s office can read conversations.' : '' ?></p></div></div>
                <?php if ($s['error']): ?><p class="c-err" role="alert"><?= e($s['error']) ?></p><?php endif; ?>
                <div class="c-new">
                    <?php if ($isAdmin): ?>
                        <form method="get" action="<?= e(url($self)) ?>" class="c-find">
                            <input type="hidden" name="new" value="1"><?php if ($s['tab'] !== 'mine'): ?><input type="hidden" name="tab" value="<?= e($s['tab']) ?>"><?php endif; ?>
                            <label for="c-q">Find a student (name or roll number), to write to them or their parents
                                <input type="search" id="c-q" name="q" value="<?= e($s['q']) ?>" placeholder="Aarav or JEE27-014"></label>
                            <button type="submit" class="c-btn">Find</button>
                        </form>
                    <?php endif; ?>
                    <?php if (!$s['contacts']): ?>
                        <p class="c-note"><?= $isAdmin ? 'Find a student above, or there is no teacher to write to yet.' : 'There is nobody to write to yet: you need to be in a batch with a teacher.' ?></p>
                    <?php else: ?>
                        <form method="post" action="<?= e($listUrl) ?>" class="c-new" style="padding: 0;" enctype="multipart/form-data" data-chat-form>
                            <?= csrf_field() ?><input type="hidden" name="action" value="start">
                            <label for="c-to">To
                                <select id="c-to" name="to" required>
                                    <?php foreach ($s['contacts'] as $c): ?><option value="<?= e($c['key']) ?>" <?= ($_POST['to'] ?? '') === $c['key'] ? 'selected' : '' ?>><?= e($c['label']) ?></option><?php endforeach; ?>
                                </select></label>
                            <label for="c-subject"><span>About (optional)</span>
                                <input type="text" id="c-subject" name="subject" maxlength="120" value="<?= e((string)($_POST['subject'] ?? '')) ?>" placeholder="Missed class on Monday"></label>
                            <div class="c-compose">
                                <label for="c-body">Message</label>
                                <div class="c-field">
                                    <textarea id="c-body" name="body" rows="3" maxlength="<?= Chat::BODY_MAX ?>" required placeholder="Write your message"><?= e((string)($_POST['body'] ?? '')) ?></textarea>
                                    <div class="c-bar">
                                        <label class="c-attach" title="Attach a photo or PDF"><?= $clip ?><span>Photo or PDF</span><input type="file" name="files[]" multiple accept=".jpg,.jpeg,.png,.webp,.pdf" aria-label="Attach a photo or PDF (up to <?= Chat::MAX_FILES ?>)"></label>
                                        <span class="c-picked" aria-live="polite"></span>
                                        <button type="submit" class="c-btn go">Send <?= $plane ?></button>
                                    </div>
                                </div>
                                <p class="c-hint">Up to <?= Chat::MAX_FILES ?> photos or PDFs. Ctrl + Enter sends.</p>
                            </div>
                        </form>
                    <?php endif; ?>
                </div>
            <?php elseif ($t):
                $other = Chat::otherLabel($v, $t); ?>
                <div class="c-top">
                    <?= $back ?>
                    <span class="c-av" aria-hidden="true"><?= chat_avatar($other) ?></span>
                    <div class="c-top-name"><h2><?= e($other) ?></h2>
                        <p class="c-note"><?= $t['subject'] ? e((string)$t['subject']) : 'Conversation' ?><?= $t['status'] === 'closed' ? ' · Closed' : '' ?></p></div>
                    <?php if ($isAdmin): ?>
                        <form method="post" action="<?= e($listUrl) ?>">
                            <?= csrf_field() ?><input type="hidden" name="t" value="<?= (int)$t['id'] ?>">
                            <button type="submit" name="action" value="<?= $t['status'] === 'closed' ? 'reopen' : 'close' ?>" class="c-btn"><?= $t['status'] === 'closed' ? 'Open again' : 'Close conversation' ?></button>
                        </form>
                    <?php endif; ?>
                </div>
                <?php if (!$t['member']): ?><p class="c-info">You are reading this as the office; writing here adds you to it.</p><?php endif; ?>
                <?php if ($s['error']): ?><p class="c-err" role="alert"><?= e($s['error']) ?></p><?php endif; ?>
                <?php $lastMsg = $s['messages'] ? end($s['messages']) : null; ?>
                <ul class="c-msgs" data-chat-thread="<?= (int)$t['id'] ?>" data-last="<?= $lastMsg ? (int)$lastMsg['id'] : 0 ?>" data-day="<?= $lastMsg ? e(substr((string)$lastMsg['created_at'], 0, 10)) : '' ?>" aria-live="polite">
                    <?php chat_messages_html($s['messages'], $self); ?>
                </ul>
                <span id="end"></span>
                <?php if ($s['why']): ?>
                    <p class="c-stop"><?= e($s['why']) ?></p>
                <?php else: ?>
                    <form method="post" action="<?= e($listUrl) ?>" class="c-compose" enctype="multipart/form-data" data-chat-form>
                        <?= csrf_field() ?><input type="hidden" name="action" value="send"><input type="hidden" name="t" value="<?= (int)$t['id'] ?>">
                        <div class="c-field">
                            <textarea id="c-reply" name="body" rows="1" maxlength="<?= Chat::BODY_MAX ?>" required placeholder="Write a reply" aria-label="Reply"></textarea>
                            <div class="c-bar">
                                <label class="c-attach" title="Attach a photo or PDF"><?= $clip ?><span>Photo or PDF</span><input type="file" name="files[]" multiple accept=".jpg,.jpeg,.png,.webp,.pdf" aria-label="Attach a photo or PDF (up to <?= Chat::MAX_FILES ?>)"></label>
                                <span class="c-picked" aria-live="polite"></span>
                                <button type="submit" class="c-btn go">Send <?= $plane ?></button>
                            </div>
                        </div>
                        <p class="c-hint">Up to <?= Chat::MAX_FILES ?> photos or PDFs. Ctrl + Enter sends.</p>
                    </form>
                <?php endif; ?>
            <?php else: ?>
                <?php if ($s['error']): ?><p class="c-err" role="alert"><?= e($s['error']) ?></p><?php endif; ?>
                <div class="c-empty">
                    <span class="c-av" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg></span>
                    <h2>Your conversations</h2>
                    <p class="c-note">Choose a conversation on the left, or start a new one.</p>
                    <a class="c-btn go" href="<?= e(url($self . '?new=1' . $tabQ)) ?>">New message</a>
                </div>
            <?php endif; ?>
        </section>
    </div>
    <script src="<?= e(asset_url('assets/js/chat.js')) ?>" defer></script>
    <?php
}
