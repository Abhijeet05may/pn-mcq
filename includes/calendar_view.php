<?php
/**
 * A month of the institute calendar (lib/Calendar.php): a grid of the month
 * with each day's holidays, exams and events, and the list under it. Shared
 * by the student, parent, teacher and admin pages; styled with the staff
 * tokens, or the student --s- ones inside body.s-themed.
 * Holidays are amber (they change what happens that day); nothing else is
 * coloured.
 */

/** The month asked for ('Y-m' from ?m=), else this month. */
function calendar_month(): string
{
    $m = (string)($_GET['m'] ?? '');
    return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m) ? $m : date('Y-m');
}

/**
 * @param list<array> $events events overlapping the month
 * @param string $base the page's real path with any query of its own, for the month links
 * @param callable|null $actions fn(array $event): string, extra HTML per event in the list (admin)
 */
function calendar_view(array $events, string $month, string $base, ?callable $actions = null): void
{
    $first = strtotime($month . '-01');
    $last = strtotime(date('Y-m-t', $first));
    $sep = str_contains($base, '?') ? '&' : '?';
    $prev = date('Y-m', strtotime('-1 month', $first));
    $next = date('Y-m', strtotime('+1 month', $first));
    $byDay = [];
    foreach ($events as $e) {
        for ($d = max(strtotime((string)$e['starts_on']), $first); $d <= min(strtotime((string)$e['ends_on']), $last); $d = strtotime('+1 day', $d)) {
            $byDay[date('Y-m-d', $d)][] = $e;
        }
    }
    $today = date('Y-m-d');
    ?>
    <style>
        /* The --s- tokens are defined on every page and turn dark only inside body.s-themed, so the staff side
           must not fall back to them: it takes its own, which follow its theme. */
        .cal { --k-line: var(--border); --k-card: var(--surface-raised); --k-sunken: var(--surface-sunken);
               --k-ink: var(--text-primary); --k-dim: var(--text-muted); --k-accent: var(--accent);
               --k-warn: var(--state-warning); --k-warn-soft: var(--state-warning-soft);
               --k-radius: var(--radius, 8px); color: var(--k-ink); display: grid; gap: 12px; }
        .s-themed .cal { --k-line: var(--s-line); --k-card: var(--s-card); --k-sunken: var(--s-sunken);
               --k-ink: var(--s-ink); --k-dim: var(--s-ink-dim); --k-accent: var(--s-primary);
               --k-warn: var(--s-warn); --k-warn-soft: var(--s-warn-soft); --k-radius: var(--s-radius, 8px); }
        .cal-nav { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
        .cal-nav h2 { margin: 0; font-size: 18px; }
        .cal-nav a { color: var(--k-accent); text-decoration: none; font-weight: 600; }
        .cal-grid { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); border: 1px solid var(--k-line); border-radius: var(--k-radius); overflow: hidden; background: var(--k-card); }
        .cal-h { padding: 6px; font-size: 12px; font-weight: 700; color: var(--k-dim); text-align: center; border-bottom: 1px solid var(--k-line); }
        .cal-d { min-height: 64px; padding: 4px; border-top: 1px solid var(--k-line); border-left: 1px solid var(--k-line); font-size: 12px; min-width: 0; }
        .cal-d:nth-child(7n + 1) { border-left: 0; }
        .cal-d.out { background: var(--k-sunken); }
        .cal-d.hol { background: var(--k-warn-soft); }
        .cal-n { font-weight: 700; }
        .cal-d.today .cal-n { color: var(--k-accent); text-decoration: underline; }
        .cal-e { display: block; margin-top: 2px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .cal-e.holiday { color: var(--k-warn); font-weight: 600; }
        .cal-list { display: flex; flex-direction: column; gap: 8px; }
        .cal-item { display: flex; gap: 10px; align-items: flex-start; justify-content: space-between; padding: 10px 12px; border: 1px solid var(--k-line);
                    border-radius: var(--k-radius); background: var(--k-card); flex-wrap: wrap; }
        .cal-item.holiday { border-color: var(--k-warn); }
        .cal-kind { font-size: 11.5px; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; color: var(--k-dim); }
        .cal-item.holiday .cal-kind { color: var(--k-warn); }
        .cal-item p { margin: 2px 0 0; color: var(--k-dim); font-size: 13.5px; white-space: pre-line; }
        @media (max-width: 600px) { .cal-d { min-height: 44px; } .cal-e { display: none; } .cal-d.has::after { content: '•'; color: var(--k-accent); } .cal-d.hol::after { color: var(--k-warn); } }
        /* On a computer the month fills the page: tall days, a larger heading, today ringed. */
        @media (min-width: 900px) {
            .cal { gap: 16px; }
            .cal-nav h2 { font-size: 24px; }
            .cal-nav a { font-size: 16px; padding: 6px 12px; border: 1px solid var(--k-line); border-radius: var(--k-radius); background: var(--k-card); }
            .cal-h { padding: 12px 6px; font-size: 13.5px; text-transform: uppercase; letter-spacing: .05em; }
            .cal-d { min-height: 118px; padding: 8px 10px; font-size: 13px; }
            .cal-n { display: inline-grid; place-items: center; min-width: 30px; height: 30px; font-size: 15px; border-radius: 999px; }
            .cal-d.out .cal-n { color: var(--k-dim); font-weight: 500; }
            .cal-d.today .cal-n { text-decoration: none; border: 2px solid var(--k-accent); }
            .cal-e { margin-top: 6px; padding: 3px 8px; border-radius: 6px; background: var(--k-sunken); font-size: 12.5px; }
            .cal-e.holiday { background: transparent; border: 1px solid var(--k-warn); }
        }
    </style>
    <div class="cal">
        <div class="cal-nav">
            <a href="<?= e(url($base . $sep . 'm=' . $prev)) ?>">‹ <?= e(date('M', strtotime($prev . '-01'))) ?></a>
            <h2><?= e(date('F Y', $first)) ?></h2>
            <a href="<?= e(url($base . $sep . 'm=' . $next)) ?>"><?= e(date('M', strtotime($next . '-01'))) ?> ›</a>
        </div>
        <div class="cal-grid" role="grid" aria-label="<?= e(date('F Y', $first)) ?>">
            <?php foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $h): ?><div class="cal-h"><?= $h ?></div><?php endforeach; ?>
            <?php
            $start = strtotime('-' . ((int)date('N', $first) - 1) . ' days', $first);
            $end = strtotime('+' . (7 - (int)date('N', $last)) . ' days', $last);
            for ($d = $start; $d <= $end; $d = strtotime('+1 day', $d)):
                $ds = date('Y-m-d', $d);
                $list = $byDay[$ds] ?? [];
                $hol = (bool)array_filter($list, static fn($e) => $e['kind'] === 'holiday');
                $cls = 'cal-d' . ($d < $first || $d > $last ? ' out' : '') . ($hol ? ' hol' : '') . ($list ? ' has' : '') . ($ds === $today ? ' today' : ''); ?>
                <div class="<?= $cls ?>" role="gridcell"<?= $list ? ' title="' . e(implode(', ', array_column($list, 'title'))) . '"' : '' ?>>
                    <span class="cal-n"><?= (int)date('j', $d) ?></span>
                    <?php foreach ($list as $e): ?><span class="cal-e <?= e((string)$e['kind']) ?>"><?= e((string)$e['title']) ?></span><?php endforeach; ?>
                </div>
            <?php endfor; ?>
        </div>
        <?php if (!$events): ?>
            <p style="margin: 0; color: var(--k-dim);">Nothing on the calendar this month.</p>
        <?php else: ?>
            <div class="cal-list">
                <?php foreach ($events as $e): ?>
                    <div class="cal-item <?= e((string)$e['kind']) ?>">
                        <div style="min-width: 0; flex: 1;">
                            <span class="cal-kind"><?= e(Calendar::KINDS[$e['kind']] ?? '') ?> · <?= e(Calendar::days($e)) ?></span>
                            <div><b><?= e((string)$e['title']) ?></b><?= $e['kind'] === 'holiday' ? ' <span style="color: var(--k-dim); font-size: 13px;">(no classes)</span>' : '' ?></div>
                            <?php if (!empty($e['details'])): ?><p><?= e((string)$e['details']) ?></p><?php endif; ?>
                            <?php if ($actions): ?><p><?= e(Calendar::scopeLabel($e)) ?></p><?php endif; ?>
                        </div>
                        <?php if ($actions): ?><div><?= $actions($e) ?></div><?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
    <?php
}
