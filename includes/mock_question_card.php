<?php
/**
 * One question of an uploaded mock paper, read only, as staff see it: the
 * text and figures, the options with the key marked, the solution folded.
 * Drawn on the preview of a waiting file (figures still in staging) and on
 * the paper's own page. Styles: assets/css/mock-papers.css.
 */

declare(strict_types=1);

/**
 * @param array $q a question row, or a waiting one from SheetImport
 * @param array $o 'problems' (stop a save), 'notes' (worth a look), 'chapter', 'section', 'edit' (url),
 *                 'ai' (['i' => index, 'result' => what the AI said]: the preview's AI fixer)
 */
function mock_q_card(array $q, int $n, array $o = []): void
{
    $type = (string)($q['question_type'] ?? 'single');
    $key = parse_options((string)($q['correct_options'] ?? ''));
    $fig = static function (?string $path, string $alt): string {
        return $path ? '<img class="mq-fig" src="' . e(url($path)) . '" alt="' . e($alt) . '" loading="lazy">' : '';
    };
    $problems = (array)($o['problems'] ?? []);
    $ai = $o['ai'] ?? null;
    ?>
    <article class="mq<?= $problems ? ' has-problem' : '' ?>" id="q<?= $n ?>"<?= $ai ? ' data-mq-i="' . (int)$ai['i'] . '"' : '' ?>>
        <header class="mq-head">
            <span class="mq-no">Q<?= $n ?></span>
            <span class="pill pill-type-<?= e($type) ?>"><?= e(MockPaper::TYPES[$type] ?? ucfirst($type)) ?></span>
            <?php if (!empty($o['section'])): ?><span class="cell-sub"><?= e((string)$o['section']) ?></span><?php endif; ?>
            <?php if (!empty($o['chapter'])): ?><span class="cell-sub">· <?= e((string)$o['chapter']) ?></span><?php endif; ?>
            <?php if (!empty($o['edit'])): ?><a class="btn btn-sm mq-edit" href="<?= e((string)$o['edit']) ?>">Edit</a><?php endif; ?>
            <?php if ($ai): ?><button type="button" class="btn btn-sm mq-edit" data-mq-ai="check"><?= $ai['result'] ? 'Check again with AI' : 'Check with AI' ?></button><?php endif; ?>
        </header>
        <?php foreach ($problems as $p): ?><p class="mq-problem"><?= e((string)$p) ?></p><?php endforeach; ?>
        <?php foreach ((array)($o['notes'] ?? []) as $p): ?><p class="mq-note"><?= e((string)$p) ?></p><?php endforeach; ?>
        <div class="mq-text"><?= rich((string)($q['question'] ?? ''), true) ?></div>
        <?= $fig($q['image'] ?? null, 'Figure for question ' . $n) ?>
        <?php if ($type === 'numerical'): ?>
            <p class="mq-answer">Answer: <b><?= e(rtrim(rtrim(number_format((float)($q['numerical_answer'] ?? 0), 4, '.', ''), '0'), '.')) ?></b>
                <?php if ((float)($q['numerical_tolerance'] ?? 0) > 0): ?><span class="cell-sub">± <?= e((string)(float)$q['numerical_tolerance']) ?></span><?php endif; ?></p>
        <?php elseif (!empty($q['options_in_figure'])): ?>
            <p class="mq-answer">The choices are in the figure. Answer: <b><?= e(implode(', ', array_map(static fn($k) => '(' . option_letter($k) . ')', $key))) ?></b></p>
        <?php else: ?>
            <ol class="mq-opts">
                <?php for ($i = 1; $i <= MAX_OPTIONS; $i++):
                    $t = trim((string)($q["option$i"] ?? ''));
                    $img = $q["option{$i}_image"] ?? null;
                    if ($t === '' && !$img) {
                        continue;
                    }
                    $right = in_array($i, $key, true); ?>
                    <li class="<?= $right ? 'is-key' : '' ?>">
                        <span class="mq-letter">(<?= option_letter($i) ?>)</span>
                        <span class="mq-opt"><?= rich($t, true) ?><?= $fig($img, 'Option ' . option_letter($i)) ?></span>
                        <?php if ($right): ?><span class="mq-tick">Key</span><?php endif; ?>
                    </li>
                <?php endfor; ?>
            </ol>
        <?php endif; ?>
        <?php if (trim((string)($q['solution'] ?? '')) !== '' || !empty($q['solution_image'])): ?>
            <details class="mq-sol"><summary>Solution</summary>
                <div class="mq-text"><?= rich((string)($q['solution'] ?? ''), true) ?></div>
                <?= $fig($q['solution_image'] ?? null, 'Figure for the solution of question ' . $n) ?>
            </details>
        <?php endif; ?>
        <?php if ($ai && $ai['result']) { mock_ai_panel($q, (array)$ai['result']); } ?>
    </article>
    <?php
}

/** What the AI fixer said about a waiting question, each part with its own button. */
function mock_ai_panel(array $q, array $r): void
{
    $used = (array)($r['used'] ?? []);
    $label = static fn(string $f): string => ucfirst(AiFixer::fieldName($f));
    $btn = static fn(string $action, string $text, string $cls = 'btn btn-sm'): string =>
        '<button type="button" class="' . $cls . '" data-mq-ai="' . e($action) . '">' . e($text) . '</button>';
    $nothing = !$r['issues'] && !$r['fixed'] && !$r['proposal'] && empty($r['figure']) && empty($r['ai_answer']);
    ?>
    <section class="mq-ai" aria-label="What the AI found">
        <h4>AI check</h4>
        <?php if ($nothing): ?>
            <p class="mq-ai-ok">The AI found nothing to fix, and its answer agrees with the key.</p>
        <?php endif; ?>
        <?php if ($r['issues']): ?>
            <ul class="mq-ai-issues"><?php foreach ($r['issues'] as $is): ?><li><?= e((string)$is) ?></li><?php endforeach; ?></ul>
        <?php endif; ?>

        <?php if ($r['fixed']): ?>
            <div class="mq-ai-part">
                <b>Fixes (formatting, LaTeX, spelling)</b>
                <?php foreach ($r['fixed'] as $f => $text): ?>
                    <div class="mq-ai-field"><span class="cell-sub"><?= e($label((string)$f)) ?></span><div class="mq-text"><?= rich((string)$text, true) ?></div></div>
                <?php endforeach; ?>
                <?= in_array('fix', $used, true) ? '<p class="mq-ai-done">Used.</p>' : $btn('fix', 'Use the fix', 'btn btn-sm btn-primary') ?>
            </div>
        <?php endif; ?>

        <?php if ($r['proposal']): ?>
            <div class="mq-ai-part">
                <b>A rewrite to read first</b>
                <?php if (!empty($r['proposal']['reason'])): ?><p class="cell-sub"><?= e((string)$r['proposal']['reason']) ?></p><?php endif; ?>
                <?php foreach (AiFixer::FIELDS as $f): if (!isset($r['proposal'][$f]) || !is_string($r['proposal'][$f])) { continue; } ?>
                    <div class="mq-ai-field"><span class="cell-sub"><?= e($label($f)) ?></span><div class="mq-text"><?= rich($r['proposal'][$f], true) ?></div></div>
                <?php endforeach; ?>
                <?= in_array('proposal', $used, true) ? '<p class="mq-ai-done">Used.</p>' : $btn('proposal', 'Use the rewrite') ?>
            </div>
        <?php endif; ?>

        <?php if (!empty($r['ai_answer'])):
            $words = static fn(string $a): string => ($q['question_type'] ?? '') === 'numerical' ? $a
                : implode(', ', array_map(static fn($k) => '(' . option_letter((int)$k) . ')', parse_options($a))); ?>
            <div class="mq-ai-part">
                <b>Answer key</b>
                <p>The AI got <b><?= e($words((string)$r['ai_answer'])) ?></b>; the file's key is
                    <b><?= e($words(($q['question_type'] ?? '') === 'numerical' ? (string)(float)($q['numerical_answer'] ?? 0) : (string)($q['correct_options'] ?? ''))) ?></b>. Check it before changing the key.</p>
                <?= in_array('key', $used, true) ? '<p class="mq-ai-done">The key was changed.</p>' : $btn('key', 'Use the AI\'s answer as the key') ?>
            </div>
        <?php endif; ?>

        <?php if (!empty($r['figure'])): ?>
            <div class="mq-ai-part">
                <b>Figure: <?= $r['figure']['problem'] === 'missing' ? 'missing' : 'does not match the text' ?></b>
                <?php if (!empty($r['figure']['detail'])): ?><p class="cell-sub"><?= e((string)$r['figure']['detail']) ?></p><?php endif; ?>
                <?php if (in_array('figure', $used, true)): ?>
                    <p class="mq-ai-done">The new figure is in.</p>
                <?php else: ?>
                    <?php if (!empty($r['figure_new'])): ?>
                        <img class="mq-fig" src="<?= e(url((string)$r['figure_new'])) ?>" alt="The figure the AI drew">
                        <span class="mp-actions"><?= $btn('figure', 'Use this figure', 'btn btn-sm btn-primary') ?><?= $btn('draw', 'Draw again') ?></span>
                    <?php else: ?>
                        <?= $btn('draw', 'Draw a new figure') ?>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </section>
    <?php
}
