<?php
/**
 * A class test's paper with its answers, for staff only (teacher/test.php,
 * admin/teacher_test.php). Never included on a student page.
 *
 * Expects $paperItems (TeacherTest::items()) and $paperRemove: the test id
 * when its teacher may still take questions out (a draft), else null; and
 * $paperAction, the page a Remove posts to (a DPP's is dpp_paper.php).
 * The page loads KaTeX and draws every .tt-math element.
 */
$paperRemove = $paperRemove ?? null;
$paperAction = $paperAction ?? ('test.php?id=' . (int)$paperRemove);
?>
<ol class="tt-paper tt-math">
    <?php foreach ($paperItems as $n => $it):
        $q = $it['q']; ?>
        <li class="tt-q">
            <?php if (!$q): ?>
                <span class="cell-sub">This question no longer exists.</span>
            <?php else: ?>
                <div class="tt-q-head">
                    <span class="pill"><?= e(TeacherTest::TYPES[$q['question_type']] ?? $q['question_type']) ?></span>
                    <span class="pill <?= $it['from'] === 'pool' ? 'pill-type' : '' ?>"><?= $it['from'] === 'pool' ? 'Teacher\'s' : 'Bank' ?></span>
                    <span class="cell-sub"><?= e((string)($q['chapter_name'] ?? '')) ?> · <?= e(TeacherTest::LEVELS[$q['difficulty']] ?? '') ?></span>
                    <?php if ($paperRemove): ?>
                        <form method="post" action="<?= e($paperAction) ?>" class="inline-form" style="margin-left: auto;">
                            <?= csrf_field() ?><input type="hidden" name="action" value="remove"><input type="hidden" name="item" value="<?= (int)$it['id'] ?>">
                            <button type="submit" class="btn btn-sm">Remove</button>
                        </form>
                    <?php endif; ?>
                </div>
                <div class="tt-q-text"><?= rich((string)$q['question'], true) ?></div>
                <?php if (!empty($q['image'])): ?><div class="tt-fig"><img src="<?= e(image_url((string)$q['image'])) ?>" alt="Figure"></div><?php endif; ?>
                <?php if ($q['question_type'] === 'subjective'): ?>
                    <p class="tt-ans">Written answer, worth <b><?= e(TeacherTest::num((float)($q['marks'] ?? 0))) ?></b> marks, checked by hand.</p>
                <?php elseif ($q['question_type'] === 'numerical'): ?>
                    <p class="tt-ans">Answer: <b><?= e(TeacherTest::num((float)$q['numerical_answer'])) ?></b><?= (float)($q['numerical_tolerance'] ?? 0) > 0 ? ' ± ' . e(TeacherTest::num((float)$q['numerical_tolerance'])) : '' ?></p>
                <?php else:
                    $right = parse_options((string)$q['correct_options']); ?>
                    <ul class="tt-opts">
                        <?php for ($i = 1; $i <= 6; $i++):
                            $text = (string)($q['option' . $i] ?? '');
                            $pic = (string)($q['option' . $i . '_image'] ?? '');
                            if ($text === '' && $pic === '' && !((int)$q['options_in_figure'] && $i <= 4)) continue; ?>
                            <li class="<?= in_array($i, $right, true) ? 'is-right' : '' ?>">
                                <b>(<?= e(option_letter($i)) ?>)</b>
                                <?= $text !== '' ? rich($text, true) : ((int)$q['options_in_figure'] ? '<span class="cell-sub">in the figure</span>' : '') ?>
                                <?php if ($pic !== ''): ?><img src="<?= e(image_url($pic)) ?>" alt="Option <?= e(option_letter($i)) ?>"><?php endif; ?>
                                <?php if (in_array($i, $right, true)): ?><span class="pill pill-ok">correct</span><?php endif; ?>
                            </li>
                        <?php endfor; ?>
                    </ul>
                <?php endif; ?>
                <?php if (trim((string)($q['solution'] ?? '')) !== '' || !empty($q['solution_image'])): ?>
                    <details class="tt-sol"><summary><?= $q['question_type'] === 'subjective' ? 'Model answer' : 'Solution' ?></summary>
                        <?= rich((string)$q['solution'], true) ?>
                        <?php if (!empty($q['solution_image'])): ?><div class="tt-fig"><img src="<?= e(image_url((string)$q['solution_image'])) ?>" alt="Solution figure"></div><?php endif; ?>
                    </details>
                <?php endif; ?>
            <?php endif; ?>
        </li>
    <?php endforeach; ?>
</ol>
<style>
    .tt-paper { margin: 0; padding: 0 16px 0 40px; }
    .tt-q { padding: 14px 0; border-bottom: 1px solid var(--border); }
    .tt-q:last-child { border-bottom: 0; }
    .tt-q-head { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; margin-bottom: 6px; }
    .tt-q-text { margin-bottom: 6px; }
    .tt-fig { background: var(--figure-paper); display: inline-block; padding: 6px; border-radius: var(--radius); margin: 4px 0; }
    .tt-fig img, .tt-opts img { max-width: 100%; max-height: 260px; }
    .tt-opts { list-style: none; margin: 0; padding: 0; display: grid; gap: 4px; }
    .tt-opts li { display: flex; gap: 6px; align-items: baseline; flex-wrap: wrap; padding: 4px 8px; border-radius: var(--radius); }
    .tt-opts li.is-right { background: var(--state-success-soft); }
    .tt-ans { margin: 4px 0; }
    .tt-sol summary { cursor: pointer; color: var(--text-muted); margin-top: 6px; }
</style>
