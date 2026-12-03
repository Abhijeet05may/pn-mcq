<?php
/**
 * The inbox list (lib/Inbox.php), shared by student/inbox.php and
 * parent/inbox.php. Styled with the student pages' --s- tokens, which the
 * parent pages use too. What came after $seen is marked new.
 */

function inbox_list(array $items, ?string $seen, string $empty): void
{
    $labels = [
        'homework' => 'Homework', 'timetable' => 'Class', 'class-tests' => 'Class test', 'doubts' => 'Doubt',
        'fees' => 'Fees', 'notices' => 'Notice', 'report-cards' => 'Report card', 'offline-marks' => 'Test marks',
        'attendance' => 'Attendance', 'messages' => 'Messages', 'calendar' => 'Calendar', 'ptm' => 'Meeting',
        'badges' => 'Badge', 'surveys' => 'Survey', 'tickets' => 'Ticket',
    ];
    ?>
    <style>
        .ib-list { display: flex; flex-direction: column; gap: 8px; }
        .ib-item { display: flex; gap: 12px; align-items: flex-start; padding: 12px 14px; border: 1px solid var(--s-line); border-radius: 12px;
                   background: var(--s-card); color: var(--s-ink); text-decoration: none; }
        .ib-item:hover { background: var(--s-sunken); }
        .ib-item.new { border-color: var(--s-primary); }
        .ib-dot { flex: none; width: 9px; height: 9px; margin-top: 6px; border-radius: 50%; background: transparent; }
        .ib-item.new .ib-dot { background: var(--s-primary); }
        .ib-body { flex: 1; min-width: 0; }
        .ib-top { display: flex; justify-content: space-between; gap: 10px; align-items: baseline; flex-wrap: wrap; }
        .ib-top b { font-size: 15px; }
        .ib-when { font-size: 12.5px; color: var(--s-ink-dim); white-space: nowrap; }
        .ib-text { margin: 2px 0 0; font-size: 14px; color: var(--s-ink-dim); overflow-wrap: anywhere; }
        .ib-kind { font-size: 11.5px; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; color: var(--s-ink-dim); }
    </style>
    <?php if (!$items): ?>
        <section class="s-card"><p class="s-muted"><?= e($empty) ?></p></section>
        <?php return;
    endif; ?>
    <div class="ib-list">
        <?php foreach ($items as $it):
            $new = $seen === null || (string)$it['at'] > $seen;
            $ts = (int)strtotime((string)$it['at']);
            $when = date('Y-m-d', $ts) === date('Y-m-d') ? 'Today, ' . date('g:i a', $ts) : date('j M, g:i a', $ts); ?>
            <a class="ib-item<?= $new ? ' new' : '' ?>" href="<?= e(url((string)$it['link'])) ?>">
                <span class="ib-dot" aria-hidden="true"></span>
                <span class="ib-body">
                    <span class="ib-kind"><?= e($labels[$it['key']] ?? '') ?><?= $new ? ' · New' : '' ?></span>
                    <span class="ib-top"><b><?= e((string)$it['title']) ?></b><span class="ib-when"><?= e($when) ?></span></span>
                    <span class="ib-text" style="display: block;"><?= e((string)$it['text']) ?></span>
                </span>
            </a>
        <?php endforeach; ?>
    </div>
    <?php
}
