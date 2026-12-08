<?php
/**
 * My progress: every chapter at a glance, coloured by accuracy, how
 * pace and accuracy go together, and (with AI on) a week's plan.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';

Student::requireStudent();
Features::guard('progress');
$studentId = Student::id();
if ($studentId === null) {
    redirect('student/select.php');
}
// Not in every plan (lib/Access.php): back to the dashboard, which says so.
if (!Access::allows('progress')) {
    flash(Access::why('The progress map is'), 'error');
    redirect('student/home.php');
}
$showResult = get_setting('show_result_to_student') === '1';
$aiOn = $showResult && Ai::forStudent(Student::id());

$map = $showResult ? StudentStats::chapterMap($studentId) : [];
$tried = array_values(array_filter($map, static fn($c) => (int)$c['attempted'] > 0));
$totalAtt = array_sum(array_map(static fn($c) => (int)$c['attempted'], $tried));
$totalCor = array_sum(array_map(static fn($c) => (int)$c['correct'], $tried));
$times = array_filter(array_map(static fn($c) => (int)$c['avg_sec'], $tried));
$avgSec = $times ? array_sum($times) / count($times) : 0;

/** Where a chapter sits on pace against accuracy. */
function pace_label(array $c, float $avgSec): array
{
    $acc  = (int)$c['attempted'] ? 100 * (int)$c['correct'] / (int)$c['attempted'] : 0;
    $fast = (int)$c['avg_sec'] > 0 && (int)$c['avg_sec'] < $avgSec;
    return match (true) {
        $acc >= 60 && $fast  => ['Quick and sure', 'ok'],
        $acc >= 60 && !$fast => ['Right, but slow — practise for speed', 'warn'],
        $acc < 60 && $fast   => ['Too quick — slow down and read carefully', 'bad'],
        default              => ['Slow and often wrong — revise the basics', 'bad'],
    };
}

$categories = [];
// Under course and subject once the map holds more than one subject (1.98.0).
$mapSubjects = count(array_unique(array_column($map, 'subject_id'))) > 1;
foreach ($map as $c) {
    $categories[$mapSubjects ? $c['category'] . ' · ' . $c['subject_name'] : $c['category']][] = $c;
}

ob_start(); ?>
<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script defer src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script defer src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
<style>
    .map { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 8px; }
    .tile { display: flex; flex-direction: column; gap: 4px; padding: 10px 12px; border-radius: var(--s-radius);
            border: 1px solid var(--s-line); background: var(--s-sunken); text-decoration: none; color: var(--s-ink); min-height: 84px; }
    .tile:hover { border-color: var(--s-primary); }
    .tile.good { background: var(--s-ok-soft); border-color: var(--s-ok); }
    .tile.mid  { background: var(--s-warn-soft); border-color: var(--s-warn); }
    .tile.low  { background: var(--s-danger-soft); border-color: var(--s-danger); }
    .tile b { font-size: 14px; line-height: 1.3; }
    .tile span { font-size: 12px; color: var(--s-ink-dim); }
    .tile .pct { font-size: 18px; font-weight: 700; color: var(--s-ink); margin-top: auto; }
    .key { display: flex; flex-wrap: wrap; gap: 12px; font-size: 13px; color: var(--s-ink-dim); }
    .key i { display: inline-block; width: 12px; height: 12px; border-radius: 3px; margin-right: 4px; vertical-align: -1px; border: 1px solid var(--s-line); }
</style>
<?php
student_shell_start('My progress', 'progress', ['head' => ob_get_clean()]);
?>
<main class="s-main">
    <div class="s-head-row">
        <div class="s-head">
            <h1>My progress</h1>
            <p>Every chapter, coloured by how often you get it right. Tap one to practise it.</p>
        </div>
        <?php if ($showResult): ?>
            <div class="s-head-actions no-print"><button type="button" class="s-btn quiet" onclick="window.print()">Print / PDF</button></div>
        <?php endif; ?>
    </div>

<?php if (!$showResult): ?>
    <div class="s-card"><p class="s-muted">Your institute shares results separately, so progress is not shown here.</p></div>
<?php else: ?>
    <div class="s-stats">
        <div class="s-stat"><div class="s-stat-val"><?= count($tried) ?> <small>/ <?= count($map) ?></small></div><div class="s-stat-lbl">Chapters practised</div></div>
        <div class="s-stat"><div class="s-stat-val"><?= $totalAtt ? (int)round(100 * $totalCor / $totalAtt) . '%' : '—' ?></div><div class="s-stat-lbl">Accuracy</div></div>
        <div class="s-stat"><div class="s-stat-val"><?= $avgSec ? e(fmt_duration((int)round($avgSec))) : '—' ?></div><div class="s-stat-lbl">Average per question</div></div>
    </div>

    <?php if ($aiOn): ?>
        <section class="s-card no-print">
            <div style="display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap;">
                <div>
                    <h2 style="margin: 0;">This week's plan</h2>
                    <p class="s-small" style="margin: 2px 0 0;">The AI coach reads your numbers below and plans seven days of practice.</p>
                </div>
                <button type="button" class="s-btn outline sm" data-ai="plan" data-target="ai-plan">Make my plan</button>
            </div>
            <div id="ai-plan" hidden style="margin-top: 12px;"></div>
        </section>
    <?php endif; ?>

    <section class="s-card">
        <h2>Chapter map</h2>
        <div class="key" style="margin-bottom: 12px;">
            <span><i style="background: var(--s-ok-soft); border-color: var(--s-ok);"></i>70% or more</span>
            <span><i style="background: var(--s-warn-soft); border-color: var(--s-warn);"></i>40–69%</span>
            <span><i style="background: var(--s-danger-soft); border-color: var(--s-danger);"></i>under 40%</span>
            <span><i style="background: var(--s-sunken);"></i>not tried yet</span>
        </div>
        <?php foreach ($categories as $cat => $chs): ?>
            <?php if (count($categories) > 1): ?><div class="s-label" style="margin-top: 10px;"><?= e($cat) ?></div><?php endif; ?>
            <div class="map">
                <?php foreach ($chs as $c):
                    $att = (int)$c['attempted'];
                    $acc = $att ? (int)round(100 * (int)$c['correct'] / $att) : null;
                    $cls = $acc === null ? '' : ($acc >= 70 ? 'good' : ($acc >= 40 ? 'mid' : 'low')); ?>
                    <a class="tile <?= $cls ?>" href="<?= e(url('student/instructions.php?mode=practice&level=mixed&chapter_id=' . (int)$c['id'])) ?>">
                        <b><?= e($c['name']) ?></b>
                        <span><?= $att ? $att . ' answered' . ($c['avg_sec'] ? ' · ' . e(fmt_duration((int)$c['avg_sec'])) . ' each' : '') : 'Not tried yet' ?></span>
                        <span class="pct"><?= $acc === null ? '—' : $acc . '%' ?></span>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
    </section>

    <?php if ($tried): ?>
        <section class="s-card">
            <h2>Speed and accuracy</h2>
            <p class="s-small" style="margin: -4px 0 8px;">"Quick" means faster than your own average of <?= e(fmt_duration((int)round($avgSec))) ?> a question.</p>
            <div class="s-table-wrap">
                <table class="s-table">
                    <thead><tr><th>Chapter</th><th>Accuracy</th><th>Time each</th><th>What it says</th></tr></thead>
                    <tbody>
                    <?php
                    usort($tried, static fn($a, $b) => ((int)$a['correct'] / max(1, (int)$a['attempted'])) <=> ((int)$b['correct'] / max(1, (int)$b['attempted'])));
                    foreach ($tried as $c):
                        [$label, $tone] = pace_label($c, $avgSec); ?>
                        <tr>
                            <td><?= e($c['name']) ?></td>
                            <td><?= (int)round(100 * (int)$c['correct'] / max(1, (int)$c['attempted'])) ?>%</td>
                            <td><?= $c['avg_sec'] ? e(fmt_duration((int)$c['avg_sec'])) : '—' ?></td>
                            <td style="white-space: normal; text-align: left;"><span class="s-pill <?= $tone ?>"><?= e($label) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>
<?php endif; ?>
</main>
<?php student_shell_end(); ?>
