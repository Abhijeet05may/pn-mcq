<?php
/**
 * Pieces of the staff lecture pages (admin/lecture.php, teacher/lecture.php,
 * and the two lists): a lecture's state, the player for staff with their own
 * name over it, and who watched how much (lib/Lectures.php, migration 081).
 * Name and roll number only (F8).
 */

declare(strict_types=1);

function lecture_state_pill(array $l): string
{
    return match ((string)$l['status']) {
        'pending'  => '<span class="pill pill-warn">Waiting for review</span>',
        'rejected' => '<span class="pill">Sent back</span>',
        'hidden'   => '<span class="pill">Hidden</span>',
        default    => '<span class="pill pill-ok">Published</span>',
    };
}

/** "12 watched · 20 opened", or "20 opened" where the host cannot tell. */
function lecture_counts(array $l): string
{
    if ((string)$l['status'] === 'pending' || (string)$l['status'] === 'rejected') {
        return '';
    }
    $opened = (int)($l['opened'] ?? 0);
    if (!Lectures::measured((string)$l['provider'])) {
        return $opened . ' opened';
    }
    return (int)($l['watched'] ?? 0) . ' watched · ' . $opened . ' opened';
}

/** The player, with the staff member's name laid over it. */
function lecture_staff_player(array $l, string $mark): void
{
    try {
        $src = Lectures::embed($l, $mark);
    } catch (RuntimeException $e) {
        echo '<div class="notice notice-error">' . e(error_text($e)) . '</div>';
        return;
    } ?>
    <div class="lec-frame">
        <iframe src="<?= e($src) ?>" title="<?= e((string)$l['title']) ?>" allow="encrypted-media; fullscreen; picture-in-picture" allowfullscreen referrerpolicy="strict-origin-when-cross-origin"></iframe>
    </div>
    <?php
}

/** Who watched it: each student's share, time played, where they stopped and when. */
function lecture_watchers_table(array $l, array $rows): void
{
    $measured = Lectures::measured((string)$l['provider']);
    $opened = count(array_filter($rows, static fn($r) => $r['first_at'] !== null));
    $done = count(array_filter($rows, static fn($r) => $r['completed_at'] !== null));
    ?>
    <div class="panel">
        <div class="panel-head">Who watched it
            <span class="cell-sub"><?= $measured ? $done . ' watched · ' : '' ?><?= $opened ?> opened<?= $l['batch_id'] !== null ? ' · ' . count($rows) . ' in the batch' : '' ?></span>
        </div>
        <?php if (!$measured): ?>
            <div class="panel-body"><span class="cell-sub"><?= e(Lectures::PROVIDERS[$l['provider']] ?? '') ?>'s player does not tell the page how much was played, so only opening it is shown.</span></div>
        <?php endif; ?>
        <?php if (!$rows): ?>
            <div class="panel-body"><span class="cell-sub">Nobody has opened it yet.</span></div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Student</th><?php if ($measured): ?><th>Watched</th><th>Played</th><th>Stopped at</th><?php endif; ?><th>Last opened</th></tr></thead>
                    <tbody>
                    <?php foreach ($rows as $r): ?>
                        <tr class="<?= $r['first_at'] === null ? 'row-muted' : '' ?>">
                            <td class="cell-main"><?= e((string)$r['name']) ?><span class="cell-sub" style="display: block;"><?= e((string)$r['roll_no']) ?></span></td>
                            <?php if ($measured): ?>
                                <td><?php if ($r['first_at'] === null): ?><span class="cell-sub">Not opened</span>
                                    <?php elseif ($r['completed_at'] !== null): ?><span class="pill pill-ok">Watched</span>
                                    <?php else: ?><span class="lec-meter"><span class="lec-track" aria-hidden="true"><span class="lec-fill" style="width: <?= (int)$r['percent'] ?>%"></span></span><?= (int)$r['percent'] ?>%</span><?php endif; ?></td>
                                <td class="cell-sub"><?= $r['first_at'] !== null ? e(Lectures::clock((int)$r['seen_sec'])) : '' ?></td>
                                <td class="cell-sub"><?= $r['first_at'] !== null && (int)$r['position_sec'] > 0 ? e(Lectures::clock((int)$r['position_sec'])) : '' ?></td>
                            <?php endif; ?>
                            <td class="cell-sub"><?= $r['first_at'] !== null ? e(fmt_datetime((string)$r['last_at'])) : ($measured ? '' : 'Not opened') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
    <?php
}
