<?php
/**
 * The frame round a signed-in parent's pages (parent/, lib/Guardian.php):
 * the student pages' look and day/night tokens, a top bar with the
 * children to switch between and Sign out, and the site footer. No
 * sidebar: a parent has two pages.
 *
 *     parent_open('Aarav', $parent, $children, $childId);
 *     ... page ...
 *     parent_close();
 */

declare(strict_types=1);

require_once __DIR__ . '/theme.php';
require_once __DIR__ . '/site_footer.php';

function parent_open(string $title, array $parent, array $children, int $current, string $page = 'index'): void
{
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($title) ?> - <?= e(brand_name()) ?></title>
    <?= favicon_tag() ?>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/tokens.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/student-ui.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/site.css')) ?>">
    <?= theme_head() ?>
    <style>
        body.p-page { margin: 0; font-family: var(--font-ui); background: var(--s-page); color: var(--s-ink); min-height: 100vh; display: flex; flex-direction: column; }
        body.p-page > .site-foot { margin-top: auto; }
        .p-top { background: var(--s-card); border-bottom: 1px solid var(--s-line); }
        .p-top-in { max-width: 960px; margin: 0 auto; padding: 10px 16px; display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
        .p-brand { font-weight: 800; color: var(--s-ink); text-decoration: none; margin-right: auto; }
        .p-brand small { display: block; font-weight: 500; font-size: 12px; color: var(--s-ink-dim); }
        .p-kids { display: flex; gap: 6px; flex-wrap: wrap; }
        .p-kid { padding: 6px 12px; border: 1px solid var(--s-line); border-radius: 999px; color: var(--s-ink); text-decoration: none; font-size: 14px; }
        .p-kid[aria-current="page"] { background: var(--s-primary); border-color: var(--s-primary); color: var(--s-on-primary); }
        .p-top form { margin: 0; }
        .p-links { display: flex; gap: 6px; flex-wrap: wrap; align-items: center; }
        /* On a phone the pages are one row that scrolls, under the name and sign-out. */
        @media (max-width: 600px) {
            .p-links { order: 3; width: 100%; flex-wrap: nowrap; overflow-x: auto; padding-bottom: 2px; }
            .p-links .s-btn { flex: none; }
            .p-kids { order: 4; width: 100%; }
        }
        .p-main { max-width: 960px; width: 100%; margin: 0 auto; padding: 20px 16px 32px; box-sizing: border-box; display: grid; gap: 14px; }
        .p-grid { display: grid; gap: 14px; }
        @media (min-width: 900px) { .p-grid { grid-template-columns: 1fr 1fr; } }
        .p-list { list-style: none; margin: 0; padding: 0; display: grid; gap: 8px; }
        .p-list li { display: flex; justify-content: space-between; gap: 10px; align-items: baseline; border-bottom: 1px solid var(--s-line); padding-bottom: 8px; }
        .p-list li:last-child { border-bottom: 0; padding-bottom: 0; }
        .p-big { font-size: 26px; font-weight: 800; color: var(--s-primary); font-variant-numeric: tabular-nums; }
        .p-note { background: var(--s-sunken); border-radius: var(--s-radius); padding: 10px 12px; white-space: pre-wrap; }
    </style>
</head>
<body class="p-page s-themed">
<header class="p-top">
    <div class="p-top-in">
        <a class="p-brand" href="<?= e(url('parent/index.php')) ?>"><?= e(brand_name()) ?><small>Parent: <?= e(str_starts_with((string)$parent['name'], 'Parent of ') ? (string)$parent['email'] : (string)$parent['name']) ?></small></a>
        <?php if (count($children) > 1): ?>
            <nav class="p-kids" aria-label="Your children">
                <?php foreach ($children as $c): ?>
                    <a class="p-kid" href="<?= e(url('parent/index.php?child=' . (int)$c['id'])) ?>" <?= $page === 'index' && (int)$c['id'] === $current ? 'aria-current="page"' : '' ?>><?= e((string)$c['name']) ?></a>
                <?php endforeach; ?>
            </nav>
        <?php endif; ?>
        <?php // A parent who has confirmed no child yet has only the page to confirm (parent/confirm.php). ?>
        <?php if ($children): ?>
        <nav class="p-links" aria-label="Parent pages">
        <?php if (Inbox::ready()): $pNew = Inbox::badge('parent', (int)$parent['id'], static fn() => Inbox::parent($parent)); ?><a class="s-btn quiet sm" href="<?= e(url('parent/inbox.php')) ?>" <?= $page === 'inbox' ? 'aria-current="page"' : '' ?>>Inbox<?= $pNew ? ' (' . $pNew . ')' : '' ?></a><?php endif; ?>
        <?php if (Chat::on()): $pUnread = Chat::unreadCount(Chat::parentViewer($parent)); ?><a class="s-btn quiet sm" href="<?= e(url('parent/chat.php')) ?>" <?= $page === 'chat' ? 'aria-current="page"' : '' ?>>Messages<?= $pUnread ? ' (' . $pUnread . ')' : '' ?></a><?php endif; ?>
        <?php if (Calendar::on()): ?><a class="s-btn quiet sm" href="<?= e(url('parent/calendar.php')) ?>" <?= $page === 'calendar' ? 'aria-current="page"' : '' ?>>Calendar</a><?php endif; ?>
        <?php if (Ptm::on()): ?><a class="s-btn quiet sm" href="<?= e(url('parent/ptm.php')) ?>" <?= $page === 'ptm' ? 'aria-current="page"' : '' ?>>Meetings</a><?php endif; ?>
        <?php if (Survey::on() && Survey::forParent($parent)): ?><a class="s-btn quiet sm" href="<?= e(url('parent/surveys.php')) ?>" <?= $page === 'surveys' ? 'aria-current="page"' : '' ?>>Surveys</a><?php endif; ?>
        <?php if (Ticket::on()): ?><a class="s-btn quiet sm" href="<?= e(url('parent/tickets.php')) ?>" <?= $page === 'tickets' ? 'aria-current="page"' : '' ?>>Tickets</a><?php endif; ?>
        <a class="s-btn quiet sm" href="<?= e(url('parent/account.php')) ?>" <?= $page === 'account' ? 'aria-current="page"' : '' ?>>My account</a>
        </nav>
        <?php endif; ?>
        <?= theme_button() ?>
        <form method="post" action="<?= e(url('parent/logout.php')) ?>"><?= csrf_field() ?><button type="submit" class="s-btn quiet sm">Sign out</button></form>
    </div>
</header>
<?php foreach (flash_take() as $f): ?>
    <div class="p-main" style="padding-bottom: 0;"><div class="notice-flash"><?= e($f['text']) ?></div></div>
<?php endforeach; ?>
<?php if ($page !== 'confirm' && ($waiting = Guardian::pending((int)$parent['id']))): ?>
    <div class="p-main" style="padding-bottom: 0;"><div class="s-note"><?= e(count($waiting) === 1 ? $waiting[0]['name'] . ' has' : count($waiting) . ' students have') ?> named you as their parent or guardian.
        <a href="<?= e(url('parent/confirm.php')) ?>">Confirm or say it is not your child</a></div></div>
<?php endif; ?>
<main class="p-main">
    <?php
}

function parent_close(): void
{
    echo '</main>' . site_footer() . '</body></html>';
}
