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
 * @param array $o 'problems' (stop a save), 'notes' (worth a look), 'chapter', 'section', 'edit' (url)
 */
function mock_q_card(array $q, int $n, array $o = []): void
{
    $type = (string)($q['question_type'] ?? 'single');
    $key = parse_options((string)($q['correct_options'] ?? ''));
    $fig = static function (?string $path, string $alt): string {
        return $path ? '<img class="mq-fig" src="' . e(url($path)) . '" alt="' . e($alt) . '" loading="lazy">' : '';
    };
    $problems = (array)($o['problems'] ?? []);
    ?>
    <article class="mq<?= $problems ? ' has-problem' : '' ?>" id="q<?= $n ?>">
        <header class="mq-head">
            <span class="mq-no">Q<?= $n ?></span>
            <span class="pill pill-type-<?= e($type) ?>"><?= e(MockPaper::TYPES[$type] ?? ucfirst($type)) ?></span>
            <?php if (!empty($o['section'])): ?><span class="cell-sub"><?= e((string)$o['section']) ?></span><?php endif; ?>
            <?php if (!empty($o['chapter'])): ?><span class="cell-sub">· <?= e((string)$o['chapter']) ?></span><?php endif; ?>
            <?php if (!empty($o['edit'])): ?><a class="btn btn-sm mq-edit" href="<?= e((string)$o['edit']) ?>">Edit</a><?php endif; ?>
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
    </article>
    <?php
}
