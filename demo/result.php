<?php
/**
 * The demo test's result, from this session only (lib/StudentDemo.php): the
 * score, each question with the answer given, the key and the solution, and
 * what an account would keep of it. The test is over, so the key may show.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/demo_shell.php';

if (!StudentDemo::offered()) {
    redirect('index.php');
}
$res = StudentDemo::result();
if (!$res) {
    redirect('demo/test.php');
}

$byId = [];
foreach (StudentDemo::questions(array_column($res['rows'], 'id')) as $q) {
    $byId[(int)$q['id']] = $q;
}
$fmt = static fn(float $n): string => rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
$label = [Scorer::CORRECT => 'Correct', Scorer::PARTIAL => 'Partly right', Scorer::WRONG => 'Wrong', Scorer::UNATTEMPTED => 'Skipped'];
$pill  = [Scorer::CORRECT => 'ok', Scorer::PARTIAL => 'warn', Scorer::WRONG => 'bad', Scorer::UNATTEMPTED => ''];
$join  = StudentDemo::joinLink();
$answered = count($res['rows']) - (int)$res['counts'][Scorer::UNATTEMPTED];
$accuracy = $answered > 0 ? (int)round(100 * ((int)$res['counts'][Scorer::CORRECT]) / $answered) : 0;

$head = '<link rel="stylesheet" href="' . e(url('assets/vendor/katex/katex.min.css')) . '">'
    . '<script defer src="' . e(url('assets/vendor/katex/katex.min.js')) . '"></script>'
    . '<script defer src="' . e(url('assets/vendor/katex/contrib/auto-render.min.js')) . '"></script>'
    . '<script defer src="' . e(asset_url('assets/js/rich-text.js')) . '"></script>'
    . '<script>document.addEventListener("DOMContentLoaded",function(){if(window.RichText)document.querySelectorAll(".tex").forEach(function(el){window.RichText.math(el);});});</script>';

demo_shell_start('Demo result', 'result', ['head' => $head]);
?>
<main class="s-main">
    <div class="s-head-row">
        <div class="s-head">
            <h1>Your demo result</h1>
            <p>Marked on the server when you handed it in. Kept only in this browser until you close it.</p>
        </div>
        <div class="s-head-actions">
            <form method="post" action="test.php">
                <?= csrf_field() ?>
                <input type="hidden" name="ui" value="<?= e((string)$res['ui']) ?>">
                <button type="submit" class="s-btn quiet sm">Take it again</button>
            </form>
            <?php if ($join): ?><a class="s-btn sm" href="<?= e($join[1]) ?>"><?= e($join[0]) ?></a><?php endif; ?>
        </div>
    </div>

    <section class="s-card dm-score">
        <div class="dm-score-big"><b><?= e($fmt((float)$res['total'])) ?></b><span>of <?= e($fmt((float)$res['max'])) ?> marks</span></div>
        <div class="s-stats four">
            <div class="s-stat"><div class="s-stat-val"><?= (int)$res['counts'][Scorer::CORRECT] ?></div><div class="s-stat-lbl">Correct</div></div>
            <div class="s-stat"><div class="s-stat-val"><?= (int)$res['counts'][Scorer::WRONG] + (int)$res['counts'][Scorer::PARTIAL] ?></div><div class="s-stat-lbl">Wrong or partly right</div></div>
            <div class="s-stat"><div class="s-stat-val"><?= (int)$res['counts'][Scorer::UNATTEMPTED] ?></div><div class="s-stat-lbl">Skipped</div></div>
            <div class="s-stat"><div class="s-stat-val"><?= $accuracy ?>%</div><div class="s-stat-lbl">Accuracy · <?= e(fmt_duration((int)$res['seconds'])) ?></div></div>
        </div>
    </section>

    <div class="s-cols">
        <div class="s-grid">
            <?php foreach ($res['rows'] as $i => $r):
                $q = $byId[$r['id']] ?? null;
                if (!$q) continue;
                $key  = parse_options((string)$q['correct_options']);
                $mine = parse_options((string)$r['answer']); ?>
                <article class="s-card dm-q">
                    <div class="dm-q-top">
                        <div><b>Question <?= $i + 1 ?></b><span class="s-small"> · <?= e(ucfirst((string)$q['difficulty'])) ?></span></div>
                        <span class="s-pill <?= e($pill[$r['result']] ?? '') ?>"><?= e($label[$r['result']] ?? '') ?> · <?= $r['marks'] > 0 ? '+' : '' ?><?= e($fmt((float)$r['marks'])) ?></span>
                    </div>
                    <div class="dm-q-body tex">
                        <div><?= rich((string)$q['question']) ?></div>
                        <?php if ($q['image']): ?><img src="<?= e(image_url($q['image'])) ?>" alt="Figure"><?php endif; ?>
                        <?php if ($q['question_type'] === 'numerical'): ?>
                            <dl class="dm-ans">
                                <dt>Your answer</dt><dd><?= $r['answer'] === '' ? 'None' : e($r['answer']) ?></dd>
                                <dt>Correct</dt><dd><?= e(Question::answerLabel($q)) ?></dd>
                            </dl>
                        <?php else: ?>
                            <?php if ((int)$q['options_in_figure'] === 1): ?><p class="s-small" style="margin: 0;">The choices are labelled inside the figure.</p><?php endif; ?>
                            <ul class="dm-opts">
                                <?php for ($o = 1; $o <= MAX_OPTIONS; $o++):
                                    $t = trim((string)($q["option$o"] ?? ''));
                                    $img = (int)$q['options_in_figure'] === 1 ? null : ($q["option{$o}_image"] ?? null);
                                    if ($t === '' && !$img && !((int)$q['options_in_figure'] === 1 && $o <= 4)) continue;
                                    $isKey = in_array($o, $key, true);
                                    $isMine = in_array($o, $mine, true); ?>
                                    <li class="<?= $isKey ? 'is-correct' : ($isMine ? 'is-wrong' : '') ?>">
                                        <strong>(<?= e(option_letter($o)) ?>)</strong>
                                        <span><?php if ($img): ?><img src="<?= e(image_url($img)) ?>" alt="Option <?= e(option_letter($o)) ?>"><?php elseif ((int)$q['options_in_figure'] !== 1): ?><?= rich($t) ?><?php endif; ?></span>
                                        <?php if ($isKey || $isMine): ?><span class="dm-tag"><?= $isKey && $isMine ? 'Your answer · correct' : ($isKey ? 'Correct answer' : 'Your answer') ?></span><?php endif; ?>
                                    </li>
                                <?php endfor; ?>
                            </ul>
                        <?php endif; ?>
                        <?php if (trim((string)$q['solution']) !== '' || $q['solution_image']): ?>
                            <details class="dm-sol">
                                <summary>Solution</summary>
                                <div><?= rich((string)$q['solution']) ?></div>
                                <?php if ($q['solution_image']): ?><img src="<?= e(image_url($q['solution_image'])) ?>" alt="Solution figure"><?php endif; ?>
                            </details>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
        <div class="s-side">
            <section class="s-card">
                <h2>With an account, this result would</h2>
                <ul class="dm-ticks">
                    <li>stay in your results, beside every other test</li>
                    <?php if (Features::on('notebook')): ?><li>send each wrong answer to your mistake notebook</li><?php endif; ?>
                    <?php if (Features::on('progress')): ?><li>add to your chapter map</li><?php endif; ?>
                    <?php if (Features::on('ai_teacher') && Ai::enabled()): ?><li>let the AI teacher explain a question you missed</li><?php endif; ?>
                    <?php if (Features::on('leaderboard')): ?><li>show your rank on a mock test</li><?php endif; ?>
                </ul>
                <?php if ($join): ?><a class="s-btn block" href="<?= e($join[1]) ?>"><?= e($join[0]) ?></a><?php endif; ?>
            </section>
        </div>
    </div>
</main>
<?php demo_shell_end();
