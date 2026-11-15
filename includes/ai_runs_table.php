<?php
/**
 * The list of AI generation runs, shown on the generator and on the
 * review page. Expects $runs (rows of ai_generation_runs) to be set
 * before it is included, and optionally $runsPager:
 *   ['page' => int, 'pages' => int, 'total' => int, 'status' => string,
 *    'counts' => [status => n], 'link' => fn(int $page, string $status): string]
 * which adds the status tabs and the pager.
 */
$rtPager = $runsPager ?? null;
$rtLevel = static fn(string $d): string => $d === 'mix' ? 'Mixed levels' : ucfirst($d);
$rtType = static fn(string $t): string => $t === 'mix' ? 'Mix of types' : (AiGenerator::RUN_TYPES[$t] ?? $t);
$rtShort = static fn(int $n): string => $n >= 1000000 ? round($n / 1000000, 1) . 'M' : ($n >= 1000 ? round($n / 1000) . 'k' : (string)$n);
?>
<?php if ($rtPager): ?>
    <div class="runs-tabs" role="tablist" aria-label="Runs by status">
        <a class="runs-tab<?= $rtPager['status'] === '' ? ' is-on' : '' ?>" href="<?= e(($rtPager['link'])(1, '')) ?>" <?= $rtPager['status'] === '' ? 'aria-current="page"' : '' ?>>All <b><?= array_sum($rtPager['counts']) ?></b></a>
        <?php foreach (AiGenerator::RUN_STATUSES as $rtK => $rtL): if (($rtPager['counts'][$rtK] ?? 0) === 0 && $rtPager['status'] !== $rtK) continue; ?>
            <a class="runs-tab<?= $rtPager['status'] === $rtK ? ' is-on' : '' ?>" href="<?= e(($rtPager['link'])(1, $rtK)) ?>" <?= $rtPager['status'] === $rtK ? 'aria-current="page"' : '' ?>><?= e($rtL) ?> <b><?= (int)($rtPager['counts'][$rtK] ?? 0) ?></b></a>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<div class="table-wrap">
    <table class="table runs-table">
        <thead><tr><th>Run</th><th>Chapters and topics</th><th>Level and type</th><th>Progress</th><th class="num">Cost (approx.)</th><th>Status</th><th class="actions"></th></tr></thead>
        <tbody>
        <?php if (!$runs): ?>
            <tr><td colspan="7"><div class="empty-state"><strong>No runs here yet</strong>Runs appear here once questions have been generated.</div></td></tr>
        <?php endif; ?>
        <?php foreach ($runs as $r):
            $rtCost = AiGenerator::cost((string)$r['gen_provider'], (int)$r['input_tokens'], (int)$r['output_tokens'])
                    + AiGenerator::cost((string)$r['review_provider'], (int)$r['review_input_tokens'], (int)$r['review_output_tokens']);
            $rtAsked = max(0, (int)$r['requested_count']);
            $rtSaved = (int)$r['saved_count'];
            $rtPct = $rtAsked > 0 ? min(100, (int)round(100 * $rtSaved / $rtAsked)) : 0;
            $rtIn = (int)$r['input_tokens'] + (int)$r['review_input_tokens'];
            $rtOut = (int)$r['output_tokens'] + (int)$r['review_output_tokens'];
            $rtStatus = (string)$r['status']; ?>
            <tr>
                <td>
                    <span class="cell-main">#<?= (int)$r['id'] ?></span>
                    <span class="cell-sub"><?= e(fmt_datetime($r['created_at'])) ?></span>
                </td>
                <td class="runs-what"><?= e(AiGenerator::runLabel($r)) ?></td>
                <td>
                    <span class="runs-chip"><?= e($rtLevel((string)$r['difficulty'])) ?></span>
                    <span class="runs-chip"><?= e($rtType((string)$r['question_type'])) ?></span>
                </td>
                <td class="runs-progress">
                    <div class="ai-progress ai-progress-sm" aria-hidden="true"><div class="ai-progress-bar<?= $rtStatus === 'done' ? ' is-done' : '' ?>" style="width: <?= $rtPct ?>%"></div></div>
                    <span class="cell-sub"><b><?= $rtSaved ?></b> of <?= $rtAsked ?> saved<?= (int)$r['duplicate_count'] ? ' · ' . (int)$r['duplicate_count'] . ' duplicate' . ((int)$r['duplicate_count'] === 1 ? '' : 's') : '' ?><?= (int)$r['failed_count'] ? ' · ' . (int)$r['failed_count'] . ' failed' : '' ?></span>
                </td>
                <td class="num">
                    <span class="cell-main"><?= e(AiGenerator::inr($rtCost)) ?></span>
                    <span class="cell-sub" title="Tokens in / out, writer and reviewer"><?= e($rtShort($rtIn)) ?> in · <?= e($rtShort($rtOut)) ?> out</span>
                </td>
                <td><span class="pill <?= $rtStatus === 'done' ? 'pill-ok' : ($rtStatus === 'running' ? 'pill-live' : 'pill-warn') ?>"><?= e(AiGenerator::RUN_STATUSES[$rtStatus] ?? $rtStatus) ?></span></td>
                <td class="actions">
                    <div class="actions-wrap">
                        <a class="btn btn-sm" href="<?= e(url('qbank/ai_review.php?tab=drafts&run=' . (int)$r['id'])) ?>">Review</a>
                        <?php if ($rtStatus === 'running'): ?>
                            <a class="btn btn-sm btn-primary" href="<?= e(url('qbank/ai_generate.php?run=' . (int)$r['id'])) ?>">Resume</a>
                        <?php elseif ($rtStatus !== 'done'): ?>
                            <form method="post" action="<?= e(url('qbank/ai_generate.php')) ?>" class="inline-form">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="resume">
                                <input type="hidden" name="run" value="<?= (int)$r['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-primary">Resume</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php if ($rtPager && $rtPager['pages'] > 1): ?>
    <div class="pager">
        <?php if ($rtPager['page'] > 1): ?>
            <a class="btn btn-sm" href="<?= e(($rtPager['link'])($rtPager['page'] - 1, $rtPager['status'])) ?>">&lsaquo; Previous</a>
        <?php endif;
        $rtPrev = null;
        foreach (page_window($rtPager['page'], $rtPager['pages']) as $rtP):
            if ($rtPrev !== null && $rtP > $rtPrev + 1): ?>
                <span class="pager-gap">…</span>
            <?php endif; ?>
            <a class="btn btn-sm <?= $rtP === $rtPager['page'] ? 'btn-primary' : '' ?>" href="<?= e(($rtPager['link'])($rtP, $rtPager['status'])) ?>"<?= $rtP === $rtPager['page'] ? ' aria-current="page"' : '' ?>><?= $rtP ?></a>
        <?php $rtPrev = $rtP;
        endforeach;
        if ($rtPager['page'] < $rtPager['pages']): ?>
            <a class="btn btn-sm" href="<?= e(($rtPager['link'])($rtPager['page'] + 1, $rtPager['status'])) ?>">Next &rsaquo;</a>
        <?php endif; ?>
        <span class="pager-count">Page <?= (int)$rtPager['page'] ?> of <?= (int)$rtPager['pages'] ?> · <?= number_format((int)$rtPager['total']) ?> run<?= (int)$rtPager['total'] === 1 ? '' : 's' ?></span>
    </div>
<?php endif; ?>
