<?php
/**
 * The list of AI generation runs, shown on the generator and on the
 * review page. Expects $runs (rows of ai_generation_runs) to be set
 * before it is included.
 */
?>
<div class="table-wrap">
    <table class="table">
        <thead><tr><th>Started</th><th>Chapters and topics</th><th>Level · type</th><th class="num">Asked / saved</th><th class="num">Duplicates</th><th class="num">Failed</th><th class="num">Tokens in / out</th><th class="num">Cost (approx.)</th><th>Status</th><th class="actions"></th></tr></thead>
        <tbody>
        <?php if (!$runs): ?>
            <tr><td colspan="10"><div class="empty-state"><strong>No runs yet</strong>Runs appear here once questions have been generated.</div></td></tr>
        <?php endif; ?>
        <?php foreach ($runs as $r):
            $cost = AiGenerator::cost((string)$r['gen_provider'], (int)$r['input_tokens'], (int)$r['output_tokens'])
                  + AiGenerator::cost((string)$r['review_provider'], (int)$r['review_input_tokens'], (int)$r['review_output_tokens']); ?>
            <tr>
                <td><?= e(fmt_datetime($r['created_at'])) ?></td>
                <td><?= e(AiGenerator::runLabel($r)) ?></td>
                <td><?= e($r['difficulty'] === 'mix' ? 'Mix' : ucfirst($r['difficulty'])) ?> · <?= e($r['question_type'] === 'mix' ? 'mix of types' : strtolower(AiGenerator::RUN_TYPES[$r['question_type']] ?? $r['question_type'])) ?></td>
                <td class="num"><?= (int)$r['requested_count'] ?> / <?= (int)$r['saved_count'] ?></td>
                <td class="num"><?= (int)$r['duplicate_count'] ?></td>
                <td class="num"><?= (int)$r['failed_count'] ?></td>
                <td class="num"><?= number_format((int)$r['input_tokens'] + (int)$r['review_input_tokens']) ?> / <?= number_format((int)$r['output_tokens'] + (int)$r['review_output_tokens']) ?></td>
                <td class="num">$<?= number_format($cost, 3) ?></td>
                <td><span class="pill <?= $r['status'] === 'done' ? 'pill-ok' : ($r['status'] === 'running' ? '' : 'pill-warn') ?>"><?= e($r['status']) ?></span></td>
                <td class="actions">
                    <a class="btn btn-sm" href="<?= e(url('qbank/ai_review.php?tab=drafts&run=' . (int)$r['id'])) ?>">Review</a>
                    <?php if ($r['status'] === 'running'): ?>
                        <a class="btn btn-sm btn-primary" href="<?= e(url('qbank/ai_generate.php?run=' . (int)$r['id'])) ?>">Resume</a>
                    <?php elseif ($r['status'] !== 'done'): ?>
                        <form method="post" action="<?= e(url('qbank/ai_generate.php')) ?>" class="inline-form">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="resume">
                            <input type="hidden" name="run" value="<?= (int)$r['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-primary">Resume</button>
                        </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
