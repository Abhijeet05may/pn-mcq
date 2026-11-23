<?php
/**
 * The student's report cards (lib/ReportCard.php, migration 060): each
 * published term of their batch, at a glance, and the card itself to open
 * and print. Nothing shows before a term is published, nor while results
 * are hidden from students.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';

Student::requireStudent();
Features::guard('report_cards');
$sid = (int)Student::id();
if ($sid === 0) {
    flash('Report cards are for students of a batch. Sign in to see yours.', 'error');
    redirect('student/select.php');
}
$terms = ReportCard::forStudent($sid);

ob_start(); ?>
<style>
    .rc { display: flex; flex-direction: column; gap: 8px; }
    .rc-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 10px; }
    .rc-facts { display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; }
    .rc-fact { border: 1px solid var(--s-line); border-radius: 10px; padding: 8px; text-align: center; }
    .rc-fact b { display: block; font-size: 20px; color: var(--s-primary); font-variant-numeric: tabular-nums; }
    .rc-list { display: flex; flex-direction: column; gap: 10px; }
    .rc .s-btn { align-self: flex-start; }
</style>
<?php
student_shell_start('Report cards', 'report-cards', ['head' => ob_get_clean()]);
?>
<main class="s-main narrow">
    <div class="s-head">
        <h1>Report cards</h1>
        <p>Your term in one page: marks in each subject, rank, attendance, homework and your teacher's remark.</p>
    </div>
    <?php if (!$terms): ?>
        <section class="s-card"><p class="s-muted">No report card yet. When the institute publishes one for your batch, it shows here.</p></section>
    <?php else: ?>
        <div class="rc-list">
            <?php foreach ($terms as $t):
                $term = ReportCard::find((int)$t['id']);
                $c = ReportCard::card($term, $sid);
                if (!$c) continue; ?>
                <section class="s-card rc">
                    <div class="rc-top">
                        <div>
                            <b><?= e((string)$t['title']) ?></b>
                            <p class="s-small s-muted" style="margin: 2px 0 0;"><?= e((string)$t['batch_name']) ?> · <?= e(date('j M Y', (int)strtotime((string)$t['starts_on']))) ?> to <?= e(date('j M Y', (int)strtotime((string)$t['ends_on']))) ?></p>
                        </div>
                    </div>
                    <div class="rc-facts">
                        <div class="rc-fact"><b><?= $c['overall']['pct'] !== null ? e(ReportCard::num($c['overall']['pct'])) . '%' : '—' ?></b><span class="s-small s-muted">Marks</span></div><?php if (!empty($c['overall']['grade'])): ?><div class="rc-fact"><b><?= e((string)$c['overall']['grade']) ?></b><span class="s-small s-muted">Grade</span></div><?php endif; ?>
                        <div class="rc-fact"><b><?= $c['rank'] !== null && Access::allows('leaderboard') ? (int)$c['rank'] . ' / ' . (int)$c['ranked'] : '—' ?></b><span class="s-small s-muted">Rank</span></div>
                        <div class="rc-fact"><b><?= $c['attendance']['pct'] !== null ? (int)$c['attendance']['pct'] . '%' : '—' ?></b><span class="s-small s-muted">Attendance</span></div>
                    </div>
                    <a class="s-btn" href="<?= e(url('student/report_card_print.php?id=' . (int)$t['id'])) ?>">Open the report card</a>
                </section>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</main>
<?php student_shell_end(); ?>
