<?php
/**
 * A parent's view of one child (lib/Guardian.php, migration 054): only
 * what the child sees: attendance, the week's classes, homework, results
 * the child may see, notes a teacher chose to show, notices.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/parent_shell.php';
require_once __DIR__ . '/../includes/badges_view.php';

$parent = Guardian::requireParent();
$pid = (int)$parent['id'];
$children = Guardian::children($pid);
$childId = (int)($_GET['child'] ?? ($_SESSION['parent']['child'] ?? 0));
$child = Guardian::child($pid, $childId) ?? $children[0];
$_SESSION['parent']['child'] = (int)$child['id'];
$v = Guardian::overview((int)$child['id']);
$statusLabel = ['absent' => 'Absent', 'late' => 'Late'];
// What is new since they last looked, once after signing in (lib/SignInNews.php).
$signinNews = Inbox::ready() ? SignInNews::take('parent', static fn(): array => Inbox::parent($parent), SignInNews::since(Inbox::seenAt('parent', $pid), 'parent', $pid)) : ['items' => [], 'more' => 0];
$hwLabel = ['submitted' => 'Handed in', 'checked' => 'Checked', 'redo' => 'Do again'];

parent_open((string)$child['name'], $parent, $children, (int)$child['id']);
?>
<div>
    <h1 style="margin: 0;"><?= e((string)$child['name']) ?></h1>
    <p class="s-muted" style="margin: 4px 0 0;"><?= e(Guardian::RELATIONS[$child['relation']] ?? '') ?> · <?= $v['batches'] !== '' ? e($v['batches']) : 'Not in a batch yet' ?></p>
</div>

<div class="p-grid">
    <?php if (Features::on('attendance')): ?>
        <section class="s-card">
            <div class="s-label">Attendance</div>
            <?php if (!$v['attendance']): ?>
                <p class="s-muted">No attendance marked yet.</p>
            <?php else: ?>
                <ul class="p-list" style="margin-top: 8px;">
                    <?php foreach ($v['attendance'] as $a): ?>
                        <li><span><?= e((string)$a['batch_name']) ?><br><span class="s-small s-muted"><?= $a['attended'] ?> of <?= $a['marked'] ?> classes · <?= $a['absent'] ?> absent</span></span>
                            <span class="p-big"><?= $a['pct'] !== null ? $a['pct'] . '%' : '—' ?></span></li>
                    <?php endforeach; ?>
                </ul>
                <?php if (!empty($v['absences'])): ?>
                    <div class="s-label" style="margin-top: 12px;">Absent or late lately</div>
                    <ul class="p-list" style="margin-top: 6px;">
                        <?php foreach ($v['absences'] as $x): ?>
                            <li><span><?= e(date('D j M', (int)strtotime((string)$x['class_date']))) ?> · <?= e((string)$x['batch_name']) ?></span><span class="s-pill <?= $x['status'] === 'absent' ? 'bad' : 'warn' ?>"><?= e($statusLabel[$x['status']] ?? $x['status']) ?></span></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if (Features::on('timetable')): ?>
        <section class="s-card">
            <div class="s-label">Classes: the last few days and this week</div>
            <?php if (!$v['classes']): ?>
                <p class="s-muted">No classes on the timetable these days.</p>
            <?php else: ?>
                <ul class="p-list" style="margin-top: 8px;">
                    <?php foreach ($v['classes'] as $c):
                        $mark = $c['session_id'] !== null ? ($v['class_marks'][$c['session_id']] ?? null) : null;
                        $taught = $c['status'] === 'done' ? implode(' · ', array_filter([(string)($c['chapter_name'] ?? ''), (string)($c['topic'] ?? '')])) : ''; ?>
                        <li><span><?= e(date('D j M', (int)strtotime((string)$c['date']))) ?>, <?= e(date('g:i a', (int)strtotime((string)$c['starts_at']))) ?><br>
                            <span class="s-small s-muted"><?= e(trim(($c['subject_name'] ?? '') . ' · ' . $c['batch_name'], ' ·')) ?></span>
                            <?php if ($taught !== ''): ?><br><span class="s-small">Taught: <?= e($taught) ?></span><?php endif; ?>
                            <?php if ($c['status'] === 'cancelled' && !empty($c['note'])): ?><br><span class="s-small s-muted"><?= e((string)$c['note']) ?></span><?php endif; ?></span>
                            <span style="display: flex; gap: 4px; flex-wrap: wrap; justify-content: flex-end;">
                            <?php if ($c['status'] === 'cancelled'): ?><span class="s-pill bad">Cancelled</span><?php elseif ($c['status'] === 'done'): ?><span class="s-pill ok">Held</span><?php endif; ?>
                            <?php if ($mark !== null): ?><span class="s-pill <?= ['absent' => 'bad', 'late' => 'warn', 'present' => 'ok'][$mark] ?? '' ?>"><?= e(Attendance::STATUS[$mark] ?? ucfirst((string)$mark)) ?></span><?php endif; ?>
                            </span></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php // A meeting open to book for this child (migration 073).
    if (Ptm::on()):
        $ptmOpen = array_values(array_filter(Ptm::openFor((int)$child['id']), static fn(array $d): bool => strtotime((string)$d['book_until']) > time()));
        if ($ptmOpen): ?>
        <section class="s-card">
            <div class="s-label">Parent-teacher meeting</div>
            <ul class="p-list" style="margin-top: 8px;">
                <?php foreach ($ptmOpen as $d): $booked = Ptm::bookedFor((int)$d['id'], (int)$child['id']); ?>
                    <li><span><?= e((string)$d['title']) ?><br><span class="s-small s-muted"><?= e(date('D j M', (int)strtotime((string)$d['held_on']))) ?> · <?= $booked
                        ? 'booked ' . e(implode(', ', array_map(static fn(array $k): string => date('g:i a', (int)strtotime('2000-01-01 ' . $k['slot_at'])) . ' with ' . $k['teacher_name'], $booked)))
                        : 'book a time by ' . e(date('j M, g:i a', (int)strtotime((string)$d['book_until']))) ?></span></span>
                        <a class="s-pill <?= $booked ? 'ok' : 'live' ?>" href="<?= e(url('parent/ptm.php')) ?>"><?= $booked ? 'See' : 'Book a time' ?></a></li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; endif; ?>

    <?php if (Fees::on() && ($feeAccounts = Fees::accountsOf((int)$child['id']))): $feeReceiptPage = 'parent/fee_receipt.php'; $feePayPage = 'parent/fee_pay.php'; $feePayerPhone = (string)($parent['phone'] ?? ''); ?>
        <div style="display: grid; gap: 14px;"><?php require __DIR__ . '/../includes/fee_accounts_view.php'; ?></div>
    <?php endif; ?>

    <section class="s-card">
        <div class="s-label">Test results</div>
        <?php if (get_setting('show_result_to_student') !== '1'): ?>
            <p class="s-muted">The institute shares results separately.</p>
        <?php elseif (!$v['papers'] && !$v['offline']): ?>
            <p class="s-muted">No results yet.</p>
        <?php else: ?>
            <ul class="p-list" style="margin-top: 8px;">
                <?php foreach ($v['papers'] as $a): ?>
                    <li><span><?= e(Attempt::title($a)) ?><br><span class="s-small s-muted"><?= e(date('j M Y', (int)strtotime((string)$a['started_at']))) ?> · <?= (int)$a['correct_count'] ?> right, <?= (int)$a['wrong_count'] ?> wrong</span></span>
                        <b><?= e((string)(float)$a['score']) ?> / <?= e((string)(float)$a['max_score']) ?></b></li>
                <?php endforeach; ?>
                <?php foreach ($v['offline'] as $o): ?>
                    <li><span><?= e((string)$o['title']) ?><br><span class="s-small s-muted"><?= e(implode(' · ', array_filter(['On paper', (string)($o['subject_name'] ?? ''), date('j M Y', (int)strtotime((string)$o['held_on'])),
                            $o['average'] !== null ? 'class average ' . OfflineTest::num((float)$o['average']) : '']))) ?></span>
                            <?php if ($o['remark']): ?><br><span class="s-small">From the teacher: <?= e((string)$o['remark']) ?></span><?php endif; ?></span>
                        <b style="white-space: nowrap;"><?= $o['absent'] ? 'Absent' : e(OfflineTest::num((float)$o['marks'])) . ' / ' . e(OfflineTest::num((float)$o['max_marks'])) ?></b></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

    <?php if ($docs = StudentDocs::of((int)$child['id'])): ?>
        <section class="s-card">
            <div class="s-label">Documents kept by the institute</div>
            <ul class="p-list" style="margin-top: 8px;">
                <?php foreach ($docs as $doc): ?>
                    <li><span><?= e((string)$doc['title']) ?><br><span class="s-small s-muted"><?= e(StudentDocs::KINDS[$doc['kind']] ?? '') ?><?= $doc['verified_at'] ? ' · checked' : '' ?></span></span>
                        <a href="<?= e(url('parent/document.php?id=' . (int)$doc['id'])) ?>" target="_blank" rel="noopener">Open</a></li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>

    <?php if (!empty($v['badges'])): ?>
        <section class="s-card">
            <div class="s-label">Badges · <?= count($v['badges']) ?></div>
            <?= badge_chips($v['badges']) ?>
        </section>
    <?php endif; ?>

    <?php if ($v['reports']): ?>
        <section class="s-card">
            <div class="s-label">Report cards</div>
            <ul class="p-list" style="margin-top: 8px;">
                <?php foreach ($v['reports'] as $rt): ?>
                    <li><span><?= e((string)$rt['title']) ?><br><span class="s-small s-muted"><?= e(date('j M Y', (int)strtotime((string)$rt['starts_on']))) ?> to <?= e(date('j M Y', (int)strtotime((string)$rt['ends_on']))) ?></span></span>
                        <a href="<?= e(url('parent/report_card.php?child=' . (int)$child['id'] . '&id=' . (int)$rt['id'])) ?>">Open</a></li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>

    <?php if (Features::on('homework')): ?>
        <section class="s-card">
            <div class="s-label">Homework</div>
            <?php if (!$v['homework']): ?>
                <p class="s-muted">No homework set yet.</p>
            <?php else: ?>
                <ul class="p-list" style="margin-top: 8px;">
                    <?php foreach ($v['homework'] as $h):
                        $late = $h['status'] === null && strtotime((string)$h['due_at']) < time(); ?>
                        <li><span><?= e((string)$h['title']) ?><br><span class="s-small s-muted">Due <?= e(fmt_datetime((string)$h['due_at'])) ?><?= $h['marks'] !== null && $h['max_marks'] !== null ? ' · ' . e((string)(float)$h['marks']) . ' / ' . e((string)(float)$h['max_marks']) : '' ?></span></span>
                            <span class="s-pill <?= $h['status'] === 'checked' ? 'ok' : ($h['status'] === 'redo' || $late ? 'bad' : ($h['status'] === 'submitted' ? 'live' : 'warn')) ?>"><?= e($h['status'] !== null ? ($hwLabel[$h['status']] ?? $h['status']) : ($late ? 'Not handed in' : 'To do')) ?></span></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if ($v['notes']): ?>
        <section class="s-card">
            <div class="s-label">From the teacher</div>
            <div style="display: grid; gap: 8px; margin-top: 8px;">
                <?php foreach ($v['notes'] as $n): ?>
                    <div class="p-note"><?= e((string)$n['body']) ?><div class="s-small s-muted" style="margin-top: 4px;"><?= e(date('j M Y', (int)strtotime((string)$n['created_at']))) ?></div></div>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($v['notices']): ?>
        <section class="s-card">
            <div class="s-label">Notices</div>
            <div style="display: grid; gap: 8px; margin-top: 8px;">
                <?php foreach ($v['notices'] as $n): ?>
                    <div><b><?= e((string)$n['title']) ?></b><div class="s-small"><?= nl2br(e((string)$n['body'])) ?></div></div>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>
</div>
<?php
require_once __DIR__ . '/../includes/signin_news.php';
signin_news_window($signinNews, 'student', url('parent/inbox.php'), url('parent/news_seen.php'), 'parent/index.php');
parent_close(); ?>
