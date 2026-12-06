<?php
/**
 * Tickets as a student or a parent sees them (lib/Ticket.php), shared by
 * student/tickets.php and parent/tickets.php: their tickets, a new one, and
 * one ticket with its messages. The office's messages are signed "The
 * office". Styled by assets/css/tickets-person.css (--s- tokens).
 */
declare(strict_types=1);

/**
 * Handle the page's POST (raise, reply, resolve) and redirect; returns the
 * error to show when something was refused.
 */
function ticket_person_post(array $v, string $page): ?string
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return null;
    }
    csrf_check();
    try {
        $files = Homework::uploads($_FILES['files'] ?? null);
        switch ((string)($_POST['action'] ?? '')) {
            case 'raise':
                $id = Ticket::raise($v, (int)($_POST['child'] ?? 0), (string)($_POST['category'] ?? ''), (string)($_POST['subject'] ?? ''), (string)($_POST['body'] ?? ''), $files);
                flash('Your ticket is with the office. You are emailed when they answer.');
                redirect($page . '?id=' . $id);
            case 'reply':
                $id = (int)($_POST['id'] ?? 0);
                Ticket::reply($v, $id, (string)($_POST['body'] ?? ''), $files);
                flash('Sent.');
                redirect($page . '?id=' . $id);
            case 'resolve':
                $id = (int)($_POST['id'] ?? 0);
                Ticket::resolve($v, $id);
                flash('Marked resolved. If it comes back, answer the ticket and it opens again.');
                redirect($page . '?id=' . $id);
        }
    } catch (InvalidArgumentException $e) {
        return $e->getMessage();
    }
    return null;
}


/** The page's styles and the small script, once per page. */
function ticket_person_assets(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true; ?>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/tickets-person.css')) ?>">
    <script defer src="<?= e(asset_url('assets/js/compose.js')) ?>"></script>
    <?php
}

/** A paperclip, for file chips. */
function ticket_person_clip(): string
{
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12.5l-8.6 8.6a5.5 5.5 0 0 1-7.8-7.8l9-9a3.7 3.7 0 0 1 5.2 5.2l-9 9a1.8 1.8 0 0 1-2.6-2.6l8.3-8.3"/></svg>';
}

/** The box for photos or a PDF, with the names picked below it. */
function ticket_person_drop(string $id, string $hint): void
{ ?>
    <label class="tk-drop" for="<?= e($id) ?>">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 16V4M7 9l5-5 5 5"/><path d="M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/></svg>
        <b>Add photos or a PDF</b>
        <span><?= e($hint) ?></span>
        <input type="file" id="<?= e($id) ?>" name="files[]" multiple accept="image/jpeg,image/png,image/webp,application/pdf">
    </label>
    <div class="tk-picked" data-picked-for="<?= e($id) ?>" data-chip="tk-file"></div>
    <?php
}

/** The list and the form for a new ticket. $children: a parent's, to choose from. */
function ticket_person_list(array $v, string $page, ?array $children, ?string $error): void
{
    ticket_person_assets();
    $all = Ticket::list($v);
    $tabs = ['all' => 'All', 'open' => 'Open', 'answered' => 'Answered', 'resolved' => 'Resolved'];
    $show = isset($tabs[$_GET['show'] ?? '']) ? (string)$_GET['show'] : 'all';
    $count = ['all' => count($all)];
    foreach (array_keys(Ticket::STATUS) as $st) {
        $count[$st] = count(array_filter($all, static fn(array $t): bool => $t['status'] === $st));
    }
    $list = $show === 'all' ? $all : array_values(array_filter($all, static fn(array $t): bool => $t['status'] === $show));
    $pill = ['open' => 'warn', 'answered' => 'ok', 'resolved' => ''];
    ?>
    <div class="s-split">
    <aside class="s-split-side" aria-label="Raise a ticket">
    <?php if ($error): ?><div class="s-note bad"><?= e($error) ?></div><?php endif; ?>
    <details class="s-card tk-new" data-open-wide <?= $error || !$all ? 'open' : '' ?>>
        <summary><span>Raise a ticket<small>The office answers here, and you are emailed.</small></span><span class="tk-plus" aria-hidden="true">+</span></summary>
        <form method="post" action="<?= e(url($page)) ?>" enctype="multipart/form-data" class="tk-form">
            <?= csrf_field() ?><input type="hidden" name="action" value="raise">
            <?php if ($children !== null): ?>
                <div class="s-field"><label for="tk-child">About</label>
                    <select id="tk-child" name="child" class="s-input" required>
                        <?php foreach ($children as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)($_POST['child'] ?? 0) === (int)$c['id'] ? 'selected' : '' ?>><?= e((string)$c['name']) ?></option><?php endforeach; ?>
                    </select></div>
            <?php endif; ?>
            <fieldset class="tk-cats">
                <legend>What it is about</legend>
                <?php foreach (Ticket::CATEGORIES as $k => $label): ?>
                    <label class="tk-cat"><input type="radio" name="category" value="<?= e($k) ?>" required <?= ($_POST['category'] ?? '') === $k ? 'checked' : '' ?>><span><?= e($label) ?></span></label>
                <?php endforeach; ?>
            </fieldset>
            <div class="s-field"><label for="tk-subject">Subject</label>
                <input type="text" id="tk-subject" name="subject" class="s-input" maxlength="150" required placeholder="For example: fee receipt not received" value="<?= e((string)($_POST['subject'] ?? '')) ?>"></div>
            <div class="s-field"><label for="tk-body">What happened, or what you need</label>
                <textarea id="tk-body" name="body" class="s-input tk-text" maxlength="<?= Ticket::BODY_MAX ?>" required><?= e((string)($_POST['body'] ?? '')) ?></textarea></div>
            <div class="tk-count" data-count-for="tk-body" aria-live="polite"></div>
            <?php ticket_person_drop('tk-files', 'Optional, up to ' . Ticket::MAX_FILES . ': a screenshot, a receipt or a photo'); ?>
            <div class="tk-actions"><button type="submit" class="s-btn">Send to the office</button></div>
        </form>
    </details>
    </aside>

    <div class="s-split-main">
    <?php if (!$all): ?>
        <div class="s-card tk-empty"><b>No tickets yet</b>When something needs the office, raise a ticket and follow it here.</div>
    <?php endif; ?>
    <?php if ($all): ?>
        <nav class="tk-tabs" aria-label="Show tickets">
            <?php foreach ($tabs as $key => $label): ?>
                <a href="<?= e(url($page . ($key === 'all' ? '' : '?show=' . $key))) ?>" class="is-<?= e($key) ?>" <?= $show === $key ? 'aria-current="page"' : '' ?>>
                    <?= e($label) ?> <span class="tk-n<?= $count[$key] > 0 ? ' has' : '' ?>"><?= $count[$key] ?></span></a>
            <?php endforeach; ?>
        </nav>
        <?php if (!$list): ?>
            <div class="s-card tk-empty"><b>Nothing here</b><?= $show === 'open' ? 'No ticket is waiting for the office.' : ($show === 'answered' ? 'No answer is waiting for you to read.' : 'No ticket is resolved yet.') ?></div>
        <?php else: ?>
            <div class="tk-list">
                <?php foreach ($list as $t):
                    $fromOffice = ($t['last_by'] ?? '') === 'staff'; ?>
                    <a class="tk-card is-<?= e((string)$t['status']) ?>" href="<?= e(url($page . '?id=' . (int)$t['id'])) ?>">
                        <div class="tk-top">
                            <span class="tk-chip"><?= e(Ticket::CATEGORIES[$t['category']] ?? '') ?></span>
                            <?php if ($children !== null && count($children) > 1): ?><span class="tk-meta"><?= e((string)$t['student_name']) ?></span><?php endif; ?>
                            <?php if ($fromOffice && $t['status'] === 'answered'): ?><span class="tk-new-reply">The office replied</span><?php endif; ?>
                            <span class="s-pill <?= $pill[$t['status']] ?? '' ?>"><?= e(Ticket::STATUS[$t['status']] ?? '') ?></span>
                        </div>
                        <h3><?= e((string)$t['subject']) ?></h3>
                        <?php if ((string)($t['last_body'] ?? '') !== ''): ?>
                            <div class="tk-last"><b><?= $fromOffice ? 'The office' : 'You' ?>:</b> <?= e((string)$t['last_body']) ?></div>
                        <?php endif; ?>
                        <div class="tk-meta">#<?= (int)$t['id'] ?> · raised <?= e(fmt_datetime((string)$t['created_at'])) ?><?= !empty($t['last_at']) && $t['last_at'] !== $t['created_at'] ? ' · last message ' . e(fmt_datetime((string)$t['last_at'])) : '' ?></div>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
    </div>
    </div>
    <?php
}

/** One ticket: its messages, an answer, and "my problem is solved". */
function ticket_person_one(array $v, array $t, string $page, string $filePage, ?string $error): void
{
    ticket_person_assets();
    $answered = !empty($t['first_reply_at']) || $t['status'] === 'answered';
    $resolved = $t['status'] === 'resolved';
    $pill = ['open' => 'warn', 'answered' => 'ok', 'resolved' => ''];
    $mineKind = $v['kind'] === 'parent' ? 'parent' : 'student';
    ?>
    <a class="tk-back" href="<?= e(url($page)) ?>">← Your tickets</a>
    <?php if ($error): ?><div class="s-note bad"><?= e($error) ?></div><?php endif; ?>
    <div class="s-split">
    <aside class="s-split-side stick" aria-label="This ticket">
    <section class="s-card tk-head">
        <div class="tk-top">
            <span class="tk-chip"><?= e(Ticket::CATEGORIES[$t['category']] ?? '') ?></span>
            <span class="tk-meta">#<?= (int)$t['id'] ?><?= $v['kind'] === 'parent' ? ' · about ' . e((string)$t['student_name']) : '' ?></span>
            <span class="s-pill <?= $pill[$t['status']] ?? '' ?>"><?= e(Ticket::STATUS[$t['status']] ?? '') ?></span>
        </div>
        <h2><?= e((string)$t['subject']) ?></h2>
        <ol class="tk-steps" aria-label="Where this ticket is">
            <li class="done"><i></i>Sent</li>
            <li class="<?= $answered ? 'done' : 'now' ?>"><i></i><?= $answered ? 'Answered' : 'With the office' ?></li>
            <li class="<?= $resolved ? 'done' : ($t['status'] === 'answered' ? 'now' : '') ?>"><i></i>Resolved</li>
        </ol>
        <dl class="tk-facts">
            <div><dt>Raised</dt><dd><?= e(fmt_datetime((string)$t['created_at'])) ?></dd></div>
            <?php if (!empty($t['first_reply_at'])): ?><div><dt>First answer</dt><dd><?= e(fmt_datetime((string)$t['first_reply_at'])) ?></dd></div><?php endif; ?>
            <?php if ($resolved && !empty($t['resolved_at'])): ?><div><dt>Resolved</dt><dd><?= e(fmt_datetime((string)$t['resolved_at'])) ?></dd></div><?php endif; ?>
        </dl>
        <?php if (!$resolved): ?>
            <form method="post" action="<?= e(url($page . '?id=' . (int)$t['id'])) ?>" class="tk-solved">
                <?= csrf_field() ?><input type="hidden" name="action" value="resolve"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                <button type="submit" class="s-btn quiet sm">My problem is solved</button>
            </form>
        <?php endif; ?>
    </section>
    </aside>

    <div class="s-split-main">
    <section class="s-card">
        <div class="tk-thread">
            <?php foreach (Ticket::messages($v, $t) as $m):
                $mine = $m['author_kind'] === $mineKind; ?>
                <div class="tk-msg <?= $mine ? 'mine' : 'office' ?>">
                    <span class="tk-who"><b><?= e($m['who']) ?></b> · <?= e(fmt_datetime((string)$m['created_at'])) ?></span>
                    <div class="tk-bubble"><?= e((string)$m['body']) ?></div>
                    <?php if ($m['files']): ?>
                        <div class="tk-files">
                            <?php foreach ($m['files'] as $i => $f): ?>
                                <a class="tk-file" href="<?= e(url($filePage . '?m=' . (int)$m['id'] . '&i=' . $i)) ?>" target="_blank" rel="noopener"><?= ticket_person_clip() ?><span><?= e($f['name']) ?></span></a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
    <section class="s-card">
        <form method="post" action="<?= e(url($page . '?id=' . (int)$t['id'])) ?>" enctype="multipart/form-data" class="tk-form" style="margin-top: 0;">
            <?= csrf_field() ?><input type="hidden" name="action" value="reply"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
            <div class="s-field"><label for="tk-reply"><?= $resolved ? 'Not solved after all? Write and it opens again' : 'Add a message' ?></label>
                <textarea id="tk-reply" name="body" class="s-input tk-text" style="min-height: 90px;" maxlength="<?= Ticket::BODY_MAX ?>" required></textarea></div>
            <div class="tk-count" data-count-for="tk-reply" aria-live="polite"></div>
            <?php ticket_person_drop('tk-rfiles', 'Optional, up to ' . Ticket::MAX_FILES); ?>
            <div class="tk-actions"><button type="submit" class="s-btn">Send</button></div>
        </form>
    </section>
    </div>
    </div>
    <?php
}
