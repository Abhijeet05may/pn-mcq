<?php
/**
 * Teacher users (lib/Tutor.php, migration 063): teachers outside the
 * institute who buy the paper builder and content. The super admin sees
 * them and closes an account (with a note) or opens it again. Each change is
 * a line in the staff activity log.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_SUPER);
Features::guard('tutors');

$me = Auth::user();
$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $id = (int)($_POST['id'] ?? 0);
    try {
        if (($_POST['action'] ?? '') === 'block') {
            Tutor::setBlocked($me, $id, true, (string)($_POST['note'] ?? ''));
            flash('Account closed. They cannot sign in until it is opened again.');
        } elseif (($_POST['action'] ?? '') === 'unblock') {
            Tutor::setBlocked($me, $id, false);
            flash('Account opened again.');
        } elseif (($_POST['action'] ?? '') === 'access') {
            Tutor::setAccess($me, $id, (string)($_POST['until'] ?? ''), (string)($_POST['papers'] ?? ''), (string)($_POST['questions'] ?? ''));
            flash('Paper builder access saved.');
        } elseif (($_POST['action'] ?? '') === 'chapters') {
            $n = Tutor::setOpenChapters($me, (array)($_POST['chapter_ids'] ?? []));
            flash("$n chapter" . ($n === 1 ? ' is' : 's are') . ' open to teachers.');
        } elseif (($_POST['action'] ?? '') === 'defaults') {
            foreach (['tutor_papers_month' => 1000, 'tutor_paper_questions' => PrintPaper::MAX_ITEMS] as $k => $max) {
                $v = trim((string)($_POST[$k] ?? ''));
                if (!ctype_digit($v) || (int)$v < 1 || (int)$v > $max) {
                    throw new InvalidArgumentException("Give a number from 1 to $max.");
                }
                set_setting($k, $v);
            }
            flash('The usual limits are saved.');
        }
        redirect('super/tutors.php');
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    }
}
$status = (string)($_GET['status'] ?? '');
$q = trim((string)($_GET['q'] ?? ''));
$list = Tutor::ready() ? Tutor::list($status, $q) : [];

$pageTitle = 'Teacher users';
$area      = AREA_SUPER;
$navKey    = 'super-tutors';
require __DIR__ . '/../includes/header.php';
?>
<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<?php if (!Tutor::ready()): ?>
    <div class="notice notice-error">Run the database update first (migration 063).</div>
<?php else: ?>
    <div class="panel">
        <div class="panel-body">
            <p style="margin-top: 0;"><a class="btn btn-sm" href="<?= e(url('super/tutor_products.php')) ?>" style="float: right;">Teacher products</a>Teachers outside the institute sign up at <a href="<?= e(url('tutor/login.php')) ?>" target="_blank" rel="noopener"><?= e(public_url('tutor/login.php')) ?></a> with a code sent to their email.
                <?= Tutor::on() ? '' : '<b>It is switched off in the Control Panel</b>, so nobody can sign up or sign in yet.' ?></p>
            <form method="get" action="tutors.php" class="field-row" style="align-items: end;">
                <div class="form-group grow-2" style="margin-bottom: 0;">
                    <label class="form-label" for="tu-q">Name, email or institute</label>
                    <input type="search" id="tu-q" name="q" class="form-control" value="<?= e($q) ?>">
                </div>
                <div class="form-group" style="margin-bottom: 0;">
                    <label class="form-label" for="tu-s">Status</label>
                    <select id="tu-s" name="status" class="form-control">
                        <option value="">Any</option>
                        <option value="active" <?= $status === 'active' ? 'selected' : '' ?>>Open</option>
                        <option value="blocked" <?= $status === 'blocked' ? 'selected' : '' ?>>Closed</option>
                    </select>
                </div>
                <button type="submit" class="btn">Show</button>
            </form>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head">Teacher users · <?= count($list) ?></div>
        <?php if (!$list): ?>
            <div class="panel-body"><span class="cell-sub">None yet.</span></div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Teacher</th><th>Institute</th><th>Joined</th><th>Last sign-in</th><th>Paper builder</th><th>Status</th><th class="actions"></th></tr></thead>
                    <tbody>
                    <?php foreach ($list as $t): ?>
                        <tr>
                            <td class="cell-main"><?= e((string)$t['name']) ?><span class="cell-sub" style="display: block;"><?= e((string)$t['email']) ?><?= $t['phone'] ? ' · ' . e((string)$t['phone']) : '' ?></span></td>
                            <td><?= e((string)($t['institute_name'] ?? '—')) ?><?php if ($t['about']): ?><span class="cell-sub" style="display: block;"><?= e((string)$t['about']) ?></span><?php endif; ?></td>
                            <td><?= e(date('j M Y', (int)strtotime((string)$t['created_at']))) ?></td>
                            <td><?= $t['last_login_at'] ? e(fmt_datetime((string)$t['last_login_at'])) . ($t['last_login_ip'] ? '<span class="cell-sub" style="display: block;">' . e((string)$t['last_login_ip']) . '</span>' : '') : '<span class="cell-sub">—</span>' ?></td>
                            <td style="min-width: 300px;">
                                <?php $acc = Tutor::paperAccess($t); $held = TutorShop::active((int)$t['id']); ?>
                                <?php if ($held): ?><span class="cell-sub" style="display: block;">Bought: <?= e(implode(', ', array_map(static fn($u) => $u['name'] . ' to ' . date('j M', (int)strtotime((string)$u['ends_on'])), $held))) ?></span><?php endif; ?>
                                <span class="cell-sub" style="display: block;"><?= $acc['open'] ? 'Open until ' . e(date('j M Y', (int)strtotime((string)$acc['until']))) . ' · ' . (int)$acc['used'] . '/' . (int)$acc['per_month'] . ' this month' : ($acc['until'] ? 'Ended ' . e(date('j M Y', (int)strtotime((string)$acc['until']))) : 'No access') ?></span>
                                <form method="post" action="tutors.php" style="display: flex; gap: 4px; flex-wrap: wrap; margin-top: 4px;">
                                    <?= csrf_field() ?><input type="hidden" name="action" value="access"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                                    <input type="date" name="until" class="form-control" style="width: 140px;" value="<?= e((string)($t['access_until'] ?? '')) ?>" aria-label="Last day of access">
                                    <input type="number" name="papers" class="form-control" style="width: 80px;" min="1" max="1000" placeholder="<?= Tutor::limits((int)$t['id'])['papers'] ?>/mo" value="<?= e((string)($t['papers_month'] ?? '')) ?>" aria-label="Papers a month">
                                    <input type="number" name="questions" class="form-control" style="width: 80px;" min="1" max="<?= PrintPaper::MAX_ITEMS ?>" placeholder="<?= Tutor::limits((int)$t['id'])['questions'] ?> Qs" value="<?= e((string)($t['paper_questions'] ?? '')) ?>" aria-label="Questions a paper">
                                    <button type="submit" class="btn btn-sm">Save</button>
                                </form>
                            </td>
                            <td><?= $t['status'] === 'active' ? '<span class="pill pill-ok">Open</span>' : '<span class="pill pill-danger" title="' . e((string)$t['blocked_note']) . '">Closed</span>' ?></td>
                            <td class="actions">
                                <?php if ($t['status'] === 'active'): ?>
                                    <form method="post" action="tutors.php" class="inline-form" style="display: flex; gap: 6px;">
                                        <?= csrf_field() ?><input type="hidden" name="action" value="block"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                                        <input type="text" name="note" class="form-control" maxlength="500" required placeholder="Why" aria-label="Why the account is closed" style="width: 160px;">
                                        <button type="submit" class="btn btn-sm btn-danger">Close</button>
                                    </form>
                                <?php else: ?>
                                    <span class="cell-sub" style="display: block;"><?= e((string)$t['blocked_note']) ?></span>
                                    <form method="post" action="tutors.php" class="inline-form">
                                        <?= csrf_field() ?><input type="hidden" name="action" value="unblock"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                                        <button type="submit" class="btn btn-sm">Open again</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <?php
    $allChapters = Db::all('SELECT c.id, c.name, c.category, c.tutor_open,
                                   (SELECT COUNT(*) FROM questions q WHERE q.chapter_id = c.id AND ' . PrintPaper::bankSql('q') . ') AS n
                              FROM chapters c WHERE c.is_visible = 1 ORDER BY c.category, c.sort_order, c.name');
    $byCourse = [];
    foreach ($allChapters as $c) {
        $byCourse[(string)($c['category'] ?: 'Other')][] = $c;
    }
    ?>
    <div class="panel" id="chapters">
        <div class="panel-head">Chapters teachers may use</div>
        <div class="panel-body">
            <p class="cell-sub" style="margin-top: 0;">Tick only chapters whose questions are wholly the institute's own: questions taken from other publishers' books or DPPs must not be sold. Teachers see nothing of an unticked chapter.</p>
            <form method="post" action="tutors.php#chapters">
                <?= csrf_field() ?><input type="hidden" name="action" value="chapters">
                <?php foreach ($byCourse as $course => $chs): $open = count(array_filter($chs, static fn($c) => (int)$c['tutor_open'] === 1)); ?>
                    <details <?= $open ? 'open' : '' ?> style="margin-bottom: 8px;">
                        <summary><b><?= e($course) ?></b> <span class="cell-sub"><?= $open ?> of <?= count($chs) ?> open</span></summary>
                        <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: 4px 16px; margin: 8px 0 0 16px;">
                            <?php foreach ($chs as $c): ?>
                                <label class="check-inline"><input type="checkbox" name="chapter_ids[]" value="<?= (int)$c['id'] ?>" <?= (int)$c['tutor_open'] === 1 ? 'checked' : '' ?>> <span><?= e((string)$c['name']) ?> <span class="cell-sub">(<?= (int)$c['n'] ?>)</span></span></label>
                            <?php endforeach; ?>
                        </div>
                    </details>
                <?php endforeach; ?>
                <button type="submit" class="btn btn-primary">Save the chapters</button>
            </form>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head">The usual limits</div>
        <div class="panel-body">
            <form method="post" action="tutors.php" class="field-row" style="align-items: end;">
                <?= csrf_field() ?><input type="hidden" name="action" value="defaults">
                <div class="form-group" style="margin-bottom: 0;"><label class="form-label" for="d-pm">Papers a month</label><input type="number" id="d-pm" name="tutor_papers_month" class="form-control" min="1" max="1000" required value="<?= e((string)(get_setting('tutor_papers_month') ?: Tutor::DEFAULT_PAPERS_MONTH)) ?>"></div>
                <div class="form-group" style="margin-bottom: 0;"><label class="form-label" for="d-pq">Questions a paper</label><input type="number" id="d-pq" name="tutor_paper_questions" class="form-control" min="1" max="<?= PrintPaper::MAX_ITEMS ?>" required value="<?= e((string)(get_setting('tutor_paper_questions') ?: Tutor::DEFAULT_PAPER_QUESTIONS)) ?>"></div>
                <button type="submit" class="btn">Save</button>
            </form>
            <p class="cell-sub" style="margin-bottom: 0;">For every teacher without limits of their own. A teacher's own numbers, on their row above, take the place of these.</p>
        </div>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
