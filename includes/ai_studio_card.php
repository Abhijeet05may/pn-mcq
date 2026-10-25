<?php
/**
 * One AI draft as an editable card, for qbank/ai_studio.php. Expects
 * $studioDraft: a row of ai_gen_questions with chapter_name and
 * topic_name. Field names are the ones AiGenerator::saveEdit() reads.
 * Runs in the page's scope, so its own variables start with $sd.
 */

$sd = $studioDraft;
$sdId = (int)$sd['id'];
$sdOpen = in_array($sd['status'], ['draft', 'needs_attention'], true);
$sdKey = parse_options((string)$sd['correct_options']);
$sdMine = parse_options((string)$sd['review_answer']);
$sdIssues = AiGenerator::issues($sd['review_issues']);
$sdNumerical = $sd['question_type'] === 'numerical';
$sdNum = static fn($v): string => $v === null || $v === '' ? '' : rtrim(rtrim(number_format((float)$v, 6, '.', ''), '0'), '.');
$sdOff = $sdOpen ? '' : ' disabled';
$sdBulk = $sdOpen && AiGenerator::bulkApprovable($sd) ? '1' : '0';
// A figure, the hidden field that carries it, and the button that has the
// AI draw it again; the same for the question and for the solution.
$sdFigure = static function (string $which) use ($sd, $sdOpen, $sdOff): void {
    $svg = (string)($sd[$which . '_svg'] ?? '');
    ?>
    <div class="studio-figure" data-which="<?= e($which) ?>">
        <div class="ai-figure"<?= $svg === '' ? ' hidden' : '' ?>><?= AiGenerator::inlineSvg($svg) ?></div>
        <textarea name="<?= e($which) ?>_svg" hidden><?= e($svg) ?></textarea>
        <?php if ($svg !== ''): ?>
            <label class="check-inline"><input type="checkbox" name="remove_<?= e($which) ?>_svg" value="1"<?= $sdOff ?>> <span>Remove this figure</span></label>
        <?php endif; ?>
        <?php if ($sdOpen): ?>
            <div class="studio-actions">
                <button type="button" class="btn btn-sm" data-figure="<?= e($which) ?>"><?= $svg === '' ? 'Draw a figure with AI' : 'Draw this figure again with AI' ?></button>
                <span class="hint studio-figure-msg" aria-live="polite"><?= $svg !== '' ? 'Check that its labels and numbers match the ' . e($which) . '.' : '' ?></span>
            </div>
        <?php endif; ?>
    </div>
    <?php
};
?>
<article class="panel studio-card" id="draft-<?= $sdId ?>" data-id="<?= $sdId ?>" data-review="<?= e($sd['review_status']) ?>"
         data-status="<?= e($sd['status']) ?>" data-bulk="<?= $sdBulk ?>">
    <div class="panel-head review-head">
        <span>
            #<?= $sdId ?> · <?= e($sd['chapter_name']) ?><?= !empty($sd['topic_name']) ? ' — ' . e($sd['topic_name']) : '' ?>
            · <?= e(AiGenerator::TYPES[$sd['question_type']] ?? $sd['question_type']) ?><?= str_contains((string)$sd['question'], '[[table]]') ? ' (with a table)' : '' ?>
        </span>
        <span class="studio-pills">
            <?php if ($sd['status'] === 'approved'): ?>
                <span class="pill pill-ok">In the bank</span>
            <?php elseif ($sd['status'] === 'rejected'): ?>
                <span class="pill">Rejected</span>
            <?php elseif ($sd['review_status'] === 'pending'): ?>
                <span class="pill">Being checked</span>
            <?php elseif ($sd['review_status'] === 'error'): ?>
                <span class="pill pill-warn">Reviewer failed</span>
            <?php elseif ($sd['review_agrees']): ?>
                <span class="pill pill-ok">Both models agree</span>
            <?php else: ?>
                <span class="pill pill-danger">Models disagree: reviewer says <?= e($sdNumerical ? $sdNum($sd['review_answer']) : (implode(', ', array_map('option_letter', $sdMine)) ?: '—')) ?></span>
            <?php endif; ?>
        </span>
    </div>
    <div class="panel-body">
        <?php if ($sd['status'] === 'approved'): ?>
            <div class="notice notice-success" style="margin-top: 0;">Added to the bank as
                <a href="question_edit.php?id=<?= (int)$sd['approved_question_id'] ?>" target="_blank" rel="noopener">question #<?= (int)$sd['approved_question_id'] ?></a>.
                Change it there from now on.</div>
        <?php elseif ($sd['status'] === 'rejected'): ?>
            <div class="notice notice-info" style="margin-top: 0;">Rejected. It stays on record so the AI does not write it again.</div>
        <?php endif; ?>

        <form class="studio-form" novalidate>
            <input type="hidden" name="id" value="<?= $sdId ?>">

            <?php if ($sd['question_type'] === 'passage'): ?>
                <div class="form-group">
                    <label class="form-label" for="s<?= $sdId ?>-passage">Passage <span class="hint">(shared by the questions written on it)</span></label>
                    <textarea id="s<?= $sdId ?>-passage" name="passage" class="form-control studio-edit" rows="5"<?= $sdOff ?>><?= e((string)$sd['passage']) ?></textarea>
                    <div class="studio-preview math"></div>
                </div>
            <?php endif; ?>

            <div class="form-group">
                <label class="form-label" for="s<?= $sdId ?>-q">Question</label>
                <textarea id="s<?= $sdId ?>-q" name="question" class="form-control studio-edit" rows="4"<?= $sdOff ?>><?= e((string)$sd['question']) ?></textarea>
                <div class="studio-preview math"></div>
            </div>
            <div class="form-group"><?php $sdFigure('question'); ?></div>

            <?php if ($sdNumerical): ?>
                <div class="field-row">
                    <div class="form-group">
                        <label class="form-label" for="s<?= $sdId ?>-ans">Answer</label>
                        <input type="text" id="s<?= $sdId ?>-ans" name="numerical_answer" class="form-control studio-field" inputmode="decimal" value="<?= e($sdNum($sd['numerical_answer'])) ?>"<?= $sdOff ?>>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="s<?= $sdId ?>-tol">Tolerance (±)</label>
                        <input type="text" id="s<?= $sdId ?>-tol" name="numerical_tolerance" class="form-control studio-field" inputmode="decimal" value="<?= e($sdNum($sd['numerical_tolerance']) ?: '0') ?>"<?= $sdOff ?>>
                    </div>
                </div>
            <?php else: ?>
                <?php for ($sdO = 1; $sdO <= 4; $sdO++): ?>
                    <div class="form-group studio-option<?= in_array($sdO, $sdKey, true) ? ' is-correct' : '' ?>">
                        <label class="check-inline">
                            <input type="checkbox" name="correct[]" value="<?= $sdO ?>" class="studio-field" <?= in_array($sdO, $sdKey, true) ? 'checked' : '' ?><?= $sdOff ?>>
                            <span>Option <?= e(option_letter($sdO)) ?> is correct</span>
                            <?php if (in_array($sdO, $sdMine, true)): ?><span class="tag">Reviewer</span><?php endif; ?>
                        </label>
                        <textarea name="option<?= $sdO ?>" class="form-control studio-edit" rows="1" aria-label="Option <?= e(option_letter($sdO)) ?>"<?= $sdOff ?>><?= e((string)$sd["option$sdO"]) ?></textarea>
                        <div class="studio-preview math"></div>
                    </div>
                <?php endfor; ?>
            <?php endif; ?>

            <details class="solution-box" <?= $sdOpen ? 'open' : '' ?>>
                <summary>Solution</summary>
                <textarea name="solution" class="form-control studio-edit" rows="4" aria-label="Solution" style="margin-top: var(--space-2);"<?= $sdOff ?>><?= e((string)$sd['solution']) ?></textarea>
                <div class="studio-preview math"></div>
                <?php $sdFigure('solution'); ?>
            </details>

            <div class="field-row" style="margin-top: var(--space-3);">
                <div class="form-group">
                    <label class="form-label" for="s<?= $sdId ?>-lv">Level</label>
                    <select id="s<?= $sdId ?>-lv" name="difficulty" class="form-control studio-field"<?= $sdOff ?>>
                        <?php foreach (AiGenerator::LEVELS as $sdL): ?>
                            <option value="<?= e($sdL) ?>" <?= $sd['difficulty'] === $sdL ? 'selected' : '' ?>><?= e(ucfirst($sdL)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php if (in_array($sd['question_type'], ['single', 'multiple'], true)): ?>
                    <div class="form-group">
                        <label class="form-label" for="s<?= $sdId ?>-ty">Type</label>
                        <select id="s<?= $sdId ?>-ty" name="question_type" class="form-control studio-field"<?= $sdOff ?>>
                            <?php foreach (['single', 'multiple'] as $sdT): ?>
                                <option value="<?= e($sdT) ?>" <?= $sd['question_type'] === $sdT ? 'selected' : '' ?>><?= e(AiGenerator::TYPES[$sdT]) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
            </div>

            <?php if ($sdIssues || $sd['notes'] || $sd['similar_question_id'] || ($sd['review_suggested_difficulty'] && $sd['review_suggested_difficulty'] !== $sd['difficulty'])): ?>
                <div class="notice notice-warn" style="margin: 0 0 var(--space-3);">
                    <ul style="margin: 0; padding-left: var(--space-5);">
                        <?php foreach ($sdIssues as $sdIs): ?>
                            <li><strong><?= e(AiGenerator::ISSUE_LABELS[$sdIs['type']] ?? 'Other') ?>:</strong> <span class="math"><?= e($sdIs['detail']) ?></span></li>
                        <?php endforeach; ?>
                        <?php foreach (array_filter(explode("\n", (string)$sd['notes'])) as $sdN): ?>
                            <li><?= e($sdN) ?></li>
                        <?php endforeach; ?>
                        <?php if ($sd['review_suggested_difficulty'] && $sd['review_suggested_difficulty'] !== $sd['difficulty']): ?>
                            <li>The reviewer thinks this is <?= e($sd['review_suggested_difficulty']) ?>, not <?= e($sd['difficulty']) ?>.</li>
                        <?php endif; ?>
                        <?php if ($sd['similar_question_id']): ?>
                            <li><?= e(number_format((float)$sd['similarity'])) ?>% like
                                <?php if ($sd['similar_source'] === 'questions'): ?>
                                    <a href="question_edit.php?id=<?= (int)$sd['similar_question_id'] ?>" target="_blank" rel="noopener">question #<?= (int)$sd['similar_question_id'] ?> in the bank</a>.
                                <?php else: ?>
                                    <a href="ai_review.php?id=<?= (int)$sd['similar_question_id'] ?>" target="_blank" rel="noopener">AI draft #<?= (int)$sd['similar_question_id'] ?></a>.
                                <?php endif; ?>
                            </li>
                        <?php endif; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if ($sdOpen): ?>
                <div class="studio-actions">
                    <button type="button" class="btn btn-primary" data-act="approve">Add to bank</button>
                    <button type="button" class="btn" data-act="save">Save and check again</button>
                    <button type="button" class="btn btn-danger" data-act="reject">Reject</button>
                    <span class="hint studio-msg" aria-live="polite"></span>
                </div>
            <?php endif; ?>
        </form>
    </div>
</article>
