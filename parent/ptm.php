<?php
/**
 * Parent-teacher meetings for a parent (lib/Ptm.php, migration 073): for
 * each child, each meeting day open to them, a time with each of the child's
 * teachers, booked or cancelled until booking closes. Never another
 * student's.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/parent_shell.php';

$parent = Guardian::requireParent();
Features::guard('ptm');
if (!Ptm::ready()) {
    redirect('parent/index.php');
}
$children = Guardian::children((int)$parent['id']);
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        if (($_POST['action'] ?? '') === 'book') {
            Ptm::book($parent, (int)($_POST['ptm'] ?? 0), (int)($_POST['child'] ?? 0), (int)($_POST['teacher'] ?? 0), (string)($_POST['slot'] ?? ''));
            flash('Booked. You get a reminder by email the day before.');
        } elseif (($_POST['action'] ?? '') === 'cancel') {
            Ptm::cancelBooking($parent, (int)($_POST['booking'] ?? 0));
            flash('Your booking is cancelled.');
        }
        redirect('parent/ptm.php');
    } catch (InvalidArgumentException $e) {
        $errors[] = error_text($e);
    }
}
$list = Ptm::forParent($parent);

parent_open('Parent-teacher meetings', $parent, $children, (int)($children[0]['id'] ?? 0), 'ptm');
?>
<style>
    .pm-t { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; padding: 10px 0; border-top: 1px solid var(--s-line); }
    .pm-t form { display: flex; gap: 6px; align-items: center; flex-wrap: wrap; }
    .pm-t select { padding: 6px 8px; border: 1px solid var(--s-line); border-radius: 8px; background: var(--s-card); color: var(--s-ink); }
</style>
<h1 style="margin: 0;">Parent-teacher meetings</h1>
<?php foreach ($errors as $err): ?><div class="notice-flash is-error" role="alert"><?= e($err) ?></div><?php endforeach; ?>
<?php if (!$list): ?>
    <section class="s-card"><p class="s-muted">No meeting is open for booking. When the institute opens one, you are emailed and it shows here.</p></section>
<?php endif; ?>
<?php foreach ($list as $row):
    $d = $row['day'];
    $open = strtotime((string)$d['book_until']) > time();
    $isToday = (string)$d['held_on'] === date('Y-m-d'); ?>
    <section class="s-card">
        <h2 style="margin: 0 0 4px;"><?= e((string)$d['title']) ?><?= count($children) > 1 ? ' · ' . e((string)$row['child']['name']) : '' ?></h2>
        <p class="s-muted"><?= e(date('l j F Y', (int)strtotime((string)$d['held_on']))) ?> · <?= e(Ptm::MODES[$d['mode']]) ?><?= $d['place'] ? ', ' . e((string)$d['place']) : '' ?>
            · <?= (int)$d['slot_min'] ?> minutes each · <?= $open ? 'book or cancel until ' . e(date('j M, g:i a', (int)strtotime((string)$d['book_until']))) : 'booking has closed' ?></p>
        <?php if ($d['instructions']): ?><p class="s-muted" style="white-space: pre-line; margin-top: 6px;"><?= e((string)$d['instructions']) ?></p><?php endif; ?>
        <?php foreach ($row['teachers'] as $t): ?>
            <div class="pm-t">
                <div><b><?= e($t['name']) ?></b> <span class="s-small s-muted"><?= e($t['subjects']) ?><?= $t['room'] ? ' · ' . e((string)$t['room']) : '' ?></span></div>
                <?php if ($t['booking']): ?>
                    <div>
                        <span class="s-pill ok">Your time: <?= e(Timetable::time($t['booking']['slot'])) ?></span>
                        <?php if ($d['mode'] === 'online' && $t['link'] && $isToday): ?><a class="s-btn sm" href="<?= e((string)$t['link']) ?>" target="_blank" rel="noopener noreferrer">Join</a><?php endif; ?>
                        <?php if ($open): ?>
                            <form method="post" action="<?= e(url('parent/ptm.php')) ?>" style="display: inline;"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="booking" value="<?= (int)$t['booking']['id'] ?>">
                                <button type="submit" class="s-btn quiet sm">Cancel</button></form>
                        <?php endif; ?>
                    </div>
                <?php elseif ($open):
                    $free = array_keys(array_filter($t['times'], static fn($s) => $s === 'free')); ?>
                    <?php if ($free): ?>
                        <form method="post" action="<?= e(url('parent/ptm.php')) ?>"><?= csrf_field() ?>
                            <input type="hidden" name="action" value="book"><input type="hidden" name="ptm" value="<?= (int)$d['id'] ?>">
                            <input type="hidden" name="child" value="<?= (int)$row['child']['id'] ?>"><input type="hidden" name="teacher" value="<?= (int)$t['teacher_id'] ?>">
                            <label class="s-small" for="pm-<?= (int)$d['id'] ?>-<?= (int)$row['child']['id'] ?>-<?= (int)$t['teacher_id'] ?>">Time</label>
                            <select id="pm-<?= (int)$d['id'] ?>-<?= (int)$row['child']['id'] ?>-<?= (int)$t['teacher_id'] ?>" name="slot">
                                <?php foreach ($free as $hm): ?><option value="<?= e($hm) ?>"><?= e(Timetable::time($hm)) ?></option><?php endforeach; ?>
                            </select>
                            <button type="submit" class="s-btn sm">Book</button>
                        </form>
                    <?php else: ?>
                        <span class="s-small s-muted">Every time is taken. Write to the office from Messages.</span>
                    <?php endif; ?>
                <?php else: ?>
                    <span class="s-small s-muted">Not booked</span>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </section>
<?php endforeach; ?>
<?php parent_close(); ?>
