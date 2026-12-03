<?php
/**
 * Tickets as a student or a parent sees them (lib/Ticket.php), shared by
 * student/tickets.php and parent/tickets.php: their tickets, a new one, and
 * one ticket with its messages. The office's messages are signed "The
 * office". Styled with the --s- tokens of the student pages.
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

/** The list and the form for a new ticket. $children: a parent's, to choose from. */
function ticket_person_list(array $v, string $page, ?array $children, ?string $error): void
{
    $list = Ticket::list($v);
    $pill = ['open' => 'warn', 'answered' => 'ok', 'resolved' => ''];
    ?>
    <style>
        .tk-row { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; text-decoration: none; color: inherit; }
        a.tk-row:hover h3 { text-decoration: underline; }
        .tk-row h3 { margin: 0 0 2px; font-size: 16px; }
        .tk-form .s-field { margin-bottom: 12px; }
    </style>
    <?php if ($error): ?><div class="s-note bad"><?= e($error) ?></div><?php endif; ?>
    <details class="s-card" <?= $error || !$list ? 'open' : '' ?>>
        <summary style="cursor: pointer; font-weight: 600;">Raise a ticket</summary>
        <form method="post" action="<?= e(url($page)) ?>" enctype="multipart/form-data" class="tk-form" style="margin-top: 12px;">
            <?= csrf_field() ?><input type="hidden" name="action" value="raise">
            <?php if ($children !== null): ?>
                <div class="s-field"><label for="tk-child">About</label>
                    <select id="tk-child" name="child" class="s-input" required>
                        <?php foreach ($children as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)($_POST['child'] ?? 0) === (int)$c['id'] ? 'selected' : '' ?>><?= e((string)$c['name']) ?></option><?php endforeach; ?>
                    </select></div>
            <?php endif; ?>
            <div class="s-field"><label for="tk-cat">What it is about</label>
                <select id="tk-cat" name="category" class="s-input" required>
                    <option value="">Choose</option>
                    <?php foreach (Ticket::CATEGORIES as $k => $label): ?><option value="<?= e($k) ?>" <?= ($_POST['category'] ?? '') === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
                </select></div>
            <div class="s-field"><label for="tk-subject">Subject</label>
                <input type="text" id="tk-subject" name="subject" class="s-input" maxlength="150" required value="<?= e((string)($_POST['subject'] ?? '')) ?>"></div>
            <div class="s-field"><label for="tk-body">What happened, or what you need</label>
                <textarea id="tk-body" name="body" class="s-input" rows="5" maxlength="<?= Ticket::BODY_MAX ?>" required><?= e((string)($_POST['body'] ?? '')) ?></textarea></div>
            <div class="s-field"><label for="tk-files">Photos or a PDF <span class="s-small">optional, up to <?= Ticket::MAX_FILES ?></span></label>
                <input type="file" id="tk-files" name="files[]" class="s-input" multiple accept="image/jpeg,image/png,image/webp,application/pdf"></div>
            <button type="submit" class="s-btn">Send to the office</button>
        </form>
    </details>
    <?php foreach ($list as $t): ?>
        <a class="s-card tk-row" href="<?= e(url($page . '?id=' . (int)$t['id'])) ?>">
            <div>
                <h3><?= e((string)$t['subject']) ?></h3>
                <span class="s-small s-muted"><?= e(Ticket::CATEGORIES[$t['category']] ?? '') ?><?= $children !== null && count($children) > 1 ? ' · ' . e((string)$t['student_name']) : '' ?> · raised <?= e(fmt_datetime((string)$t['created_at'])) ?></span>
            </div>
            <span class="s-pill <?= $pill[$t['status']] ?? '' ?>"><?= e(Ticket::STATUS[$t['status']] ?? '') ?></span>
        </a>
    <?php endforeach; ?>
    <?php
}

/** One ticket: its messages, an answer, and "my problem is solved". */
function ticket_person_one(array $v, array $t, string $page, string $filePage, ?string $error): void
{
    ?>
    <style>
        .tk-msg { padding: 12px 0; border-top: 1px solid var(--s-line); }
        .tk-msg:first-of-type { border-top: 0; }
        .tk-msg.office { padding-left: 12px; border-left: 3px solid var(--s-primary); }
        .tk-who { font-weight: 600; font-size: 14px; }
        .tk-body { white-space: pre-wrap; margin: 4px 0 0; }
    </style>
    <p><a href="<?= e(url($page)) ?>">← Your tickets</a></p>
    <?php if ($error): ?><div class="s-note bad"><?= e($error) ?></div><?php endif; ?>
    <section class="s-card">
        <h2 style="margin: 0 0 4px;"><?= e((string)$t['subject']) ?></h2>
        <p class="s-small s-muted" style="margin: 0 0 10px;"><?= e(Ticket::CATEGORIES[$t['category']] ?? '') ?> · <?= e(Ticket::STATUS[$t['status']] ?? '') ?><?= $v['kind'] === 'parent' ? ' · about ' . e((string)$t['student_name']) : '' ?></p>
        <?php foreach (Ticket::messages($v, $t) as $m): ?>
            <div class="tk-msg<?= $m['author_kind'] === 'staff' ? ' office' : '' ?>">
                <span class="tk-who"><?= e($m['who']) ?></span> <span class="s-small s-muted"><?= e(fmt_datetime((string)$m['created_at'])) ?></span>
                <p class="tk-body"><?= e((string)$m['body']) ?></p>
                <?php foreach ($m['files'] as $i => $f): ?>
                    <a class="s-small" style="display: block;" href="<?= e(url($filePage . '?m=' . (int)$m['id'] . '&i=' . $i)) ?>" target="_blank" rel="noopener"><?= e($f['name']) ?></a>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
    </section>
    <section class="s-card">
        <form method="post" action="<?= e(url($page . '?id=' . (int)$t['id'])) ?>" enctype="multipart/form-data">
            <?= csrf_field() ?><input type="hidden" name="action" value="reply"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
            <div class="s-field"><label for="tk-reply"><?= $t['status'] === 'resolved' ? 'Not solved after all? Write and it opens again' : 'Add a message' ?></label>
                <textarea id="tk-reply" name="body" class="s-input" rows="3" maxlength="<?= Ticket::BODY_MAX ?>" required></textarea></div>
            <div class="s-field"><label for="tk-rfiles">Photos or a PDF <span class="s-small">optional</span></label>
                <input type="file" id="tk-rfiles" name="files[]" class="s-input" multiple accept="image/jpeg,image/png,image/webp,application/pdf"></div>
            <button type="submit" class="s-btn">Send</button>
        </form>
        <?php if ($t['status'] !== 'resolved'): ?>
            <form method="post" action="<?= e(url($page . '?id=' . (int)$t['id'])) ?>" style="margin-top: 10px;">
                <?= csrf_field() ?><input type="hidden" name="action" value="resolve"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                <button type="submit" class="s-btn quiet">My problem is solved</button>
            </form>
        <?php endif; ?>
    </section>
    <?php
}
