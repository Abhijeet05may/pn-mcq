<?php
/**
 * Teacher users (lib/Tutor.php, migration 063): teachers outside the
 * institute who buy the paper builder and content. An admin with the
 * Control access part people.tutors (the super admin's alone until 1.82.0)
 * sees them and closes an account (with a note) or opens it again. Each
 * change is a line in the staff activity log.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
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
            // The ticks as the form holds them, then "Open all" / "Close all" of a
            // course or subject on top, so ticks not yet saved are kept too.
            $ids = array_map('intval', (array)($_POST['chapter_ids'] ?? []));
            $bulk = (string)($_POST['bulk'] ?? '');
            $group = null;
            if ($bulk === 'open-subject' || $bulk === 'close-subject') {
                if ((int)($_POST['bulk_subject'] ?? 0) <= 0) {
                    throw new InvalidArgumentException('Choose a subject first.');
                }
                $group = Tutor::chaptersIn('subject', (string)(int)$_POST['bulk_subject']);
            } elseif (preg_match('/^(open|close)-course:(.*)$/s', $bulk, $bm)) {
                $group = Tutor::chaptersIn('course', $bm[2]);
            }
            if ($group !== null) {
                $ids = str_starts_with($bulk, 'open') ? array_values(array_unique(array_merge($ids, $group))) : array_values(array_diff($ids, $group));
            }
            $n = Tutor::setOpenChapters($me, $ids);
            flash("$n chapter" . ($n === 1 ? ' is' : 's are') . ' open to teachers.');
        } elseif (($_POST['action'] ?? '') === 'templates') {
            $n = PrintPaper::setTemplates($me, (array)($_POST['pattern_ids'] ?? []));
            flash("$n exam pattern" . ($n === 1 ? ' is' : 's are') . ' offered to teachers.');
        } elseif (($_POST['action'] ?? '') === 'defaults') {
            foreach (['tutor_papers_month' => 1000, 'tutor_paper_questions' => PrintPaper::MAX_ITEMS] as $k => $max) {
                $v = trim((string)($_POST[$k] ?? ''));
                if (!ctype_digit($v) || (int)$v < 1 || (int)$v > $max) {
                    throw new InvalidArgumentException("Give a number from 1 to $max.");
                }
                set_setting($k, $v);
            }
            // Days papers still print after a teacher's access ends (1.77.0); 0: printing stops with access.
            $grace = trim((string)($_POST['tutor_print_grace_days'] ?? '0'));
            if (!ctype_digit($grace) || (int)$grace > 30) {
                throw new InvalidArgumentException('Give the days papers still print as a number from 0 to 30.');
            }
            set_setting('tutor_print_grace_days', $grace);
            // The free plan (1.79.0): papers a month without access, seen on screen only; 0 switches it off.
            $free = trim((string)($_POST['tutor_free_papers_month'] ?? (string)Tutor::freePapers()));
            if (!ctype_digit($free) || (int)$free > 100) {
                throw new InvalidArgumentException('Give the free plan\'s papers a month as a number from 0 to 100.');
            }
            set_setting('tutor_free_papers_month', $free);
            // Devices a teacher may be signed in on at once (1.81.0).
            $devices = trim((string)($_POST['tutor_devices'] ?? (string)TutorSession::limit()));
            if (!ctype_digit($devices) || (int)$devices < 1 || (int)$devices > 10) {
                throw new InvalidArgumentException('Give the devices at once as a number from 1 to 10.');
            }
            set_setting('tutor_devices', $devices);
            flash('The usual limits are saved.');
        }
        redirect('admin/tutors.php');
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    }
}
$status = (string)($_GET['status'] ?? '');
$q = trim((string)($_GET['q'] ?? ''));
$list = Tutor::ready() ? Tutor::list($status, $q) : [];

$pageTitle = 'Teacher users';
$area      = AREA_ADMIN;
$navKey    = 'tutors';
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
            <p style="margin-top: 0;"><a class="btn btn-sm" href="<?= e(url('admin/tutor_products.php')) ?>" style="float: right;">Teacher products</a>Teachers outside the institute sign up at <a href="<?= e(url('tutor/login.php')) ?>" target="_blank" rel="noopener"><?= e(public_url('tutor/login.php')) ?></a> with a code sent to their email.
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
                            <td><?= $t['last_login_at'] ? e(fmt_datetime((string)$t['last_login_at'])) . ($t['last_login_ip'] ? '<span class="cell-sub" style="display: block;">IP ' . e((string)$t['last_login_ip']) . '</span>' : '') : '<span class="cell-sub">—</span>' ?>
                                <?php if (TutorSession::ready()): ?><a class="cell-sub" style="display: block;" href="tutor_devices.php?id=<?= (int)$t['id'] ?>">Devices &amp; sign-ins</a><?php endif; ?></td>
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
    $allChapters = Db::all('SELECT c.id, c.name, c.category, c.tutor_open, c.subject_id, s.name AS subject_name,
                                   (SELECT COUNT(*) FROM questions q WHERE q.chapter_id = c.id AND ' . PrintPaper::bankSql('q') . ') AS n
                              FROM chapters c LEFT JOIN subjects s ON s.id = c.subject_id WHERE c.is_visible = 1 ORDER BY ' . Tutor::CHAPTER_ORDER);
    $byCourse = [];
    foreach ($allChapters as $c) {
        $byCourse[(string)($c['category'] ?: 'Other')][] = $c;
    }
    // Inside a course, a heading per subject once the chapters span more than one.
    $manySubjects = count(array_unique(array_map(static fn($c) => (int)($c['subject_id'] ?? 0), $allChapters))) > 1;
    ?>
    <div class="panel" id="chapters">
        <div class="panel-head">Chapters teachers may use</div>
        <div class="panel-body">
            <p class="cell-sub" style="margin-top: 0;">Tick only chapters whose questions are wholly the institute's own: questions taken from other publishers' books or DPPs must not be sold. Teachers see nothing of an unticked chapter.</p>
            <form method="post" action="tutors.php#chapters">
                <?= csrf_field() ?><input type="hidden" name="action" value="chapters">
                <?php $bulkSubjects = Db::all('SELECT s.id, s.name, (SELECT COUNT(*) FROM chapters c WHERE c.subject_id = s.id AND c.is_visible = 1) AS n FROM subjects s ORDER BY s.name'); ?>
                <?php if ($bulkSubjects): ?>
                    <div class="field-row" style="align-items: end; margin-bottom: var(--space-3);">
                        <div class="form-group" style="margin-bottom: 0;"><label class="form-label" for="b-subj">Every chapter of a subject</label>
                            <select id="b-subj" name="bulk_subject" class="form-control">
                                <option value="0">Choose a subject</option>
                                <?php foreach ($bulkSubjects as $bs): ?><option value="<?= (int)$bs['id'] ?>"><?= e((string)$bs['name']) ?> · <?= (int)$bs['n'] ?> chapters</option><?php endforeach; ?>
                            </select></div>
                        <button type="submit" name="bulk" value="open-subject" class="btn btn-sm">Open all</button>
                        <button type="submit" name="bulk" value="close-subject" class="btn btn-sm">Close all</button>
                    </div>
                <?php endif; ?>
                <?php foreach ($byCourse as $course => $chs): $open = count(array_filter($chs, static fn($c) => (int)$c['tutor_open'] === 1)); $rawCourse = (string)($chs[0]['category'] ?? ''); ?>
                    <details <?= $open ? 'open' : '' ?> style="margin-bottom: 8px;">
                        <summary><b><?= e($course) ?></b> <span class="cell-sub"><?= $open ?> of <?= count($chs) ?> open</span></summary>
                        <div style="display: flex; gap: 6px; flex-wrap: wrap; margin: 8px 0 0 16px;">
                            <button type="submit" name="bulk" value="open-course:<?= e($rawCourse) ?>" class="btn btn-sm">Open all of <?= e($course) ?></button>
                            <button type="submit" name="bulk" value="close-course:<?= e($rawCourse) ?>" class="btn btn-sm">Close all of <?= e($course) ?></button>
                        </div>
                        <?php $bySubject = [];
                        foreach ($chs as $c) {
                            $bySubject[$manySubjects ? (string)(($c['subject_name'] ?? '') ?: 'No subject') : ''][] = $c;
                        }
                        foreach ($bySubject as $subjectName => $subChs): ?>
                            <?php if ($subjectName !== ''): $subOpen = count(array_filter($subChs, static fn($c) => (int)$c['tutor_open'] === 1)); ?>
                                <div style="margin: 12px 0 0 16px;"><b><?= e($subjectName) ?></b> <span class="cell-sub"><?= $subOpen ?> of <?= count($subChs) ?> open</span></div>
                            <?php endif; ?>
                            <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: 4px 16px; margin: 8px 0 0 16px;">
                                <?php foreach ($subChs as $c): ?>
                                    <label class="check-inline"><input type="checkbox" name="chapter_ids[]" value="<?= (int)$c['id'] ?>" <?= (int)$c['tutor_open'] === 1 ? 'checked' : '' ?>> <span><?= e((string)$c['name']) ?> <span class="cell-sub">(<?= (int)$c['n'] ?>)</span></span></label>
                                <?php endforeach; ?>
                            </div>
                        <?php endforeach; ?>
                    </details>
                <?php endforeach; ?>
                <button type="submit" class="btn btn-primary">Save the chapters</button>
            </form>
        </div>
    </div>

    <?php $allTemplates = PrintPaper::templates(true); ?>
    <div class="panel" id="templates">
        <div class="panel-head">Exam patterns teachers may start from <span class="cell-sub"><?= count(array_filter($allTemplates, static fn($t) => $t['offered'])) ?> of <?= count($allTemplates) ?> offered</span></div>
        <div class="panel-body">
            <p class="cell-sub" style="margin-top: 0;">A teacher picks a pattern and chapters, and gets a paper with the pattern's sections, kinds of question, counts and marks, filled at random. These are your active practice and mock patterns, so changing a pattern changes what teachers get. Paragraph and written sections are left out: passages are never offered to teachers.</p>
            <?php if (!$allTemplates): ?>
                <span class="cell-sub">No active pattern has a single, multiple or numerical section.</span>
            <?php else: ?>
                <form method="post" action="tutors.php#templates">
                    <?= csrf_field() ?><input type="hidden" name="action" value="templates">
                    <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(320px, 1fr)); gap: 6px 16px; margin-bottom: var(--space-3);">
                        <?php foreach ($allTemplates as $tp): ?>
                            <label class="check-inline"><input type="checkbox" name="pattern_ids[]" value="<?= $tp['id'] ?>" <?= $tp['offered'] ? 'checked' : '' ?>>
                                <span><?= e($tp['name']) ?> <span class="cell-sub">· <?= $tp['total'] ?> questions · <?= e(PrintPaper::num($tp['marks'])) ?> marks<?= $tp['skipped'] ? ' · ' . $tp['skipped'] . ' section' . ($tp['skipped'] === 1 ? '' : 's') . ' left out' : '' ?><?php $tpSubjects = array_values(array_unique(array_filter(array_column($tp['sections'], 'subject')))); ?><?= $tpSubjects ? ' · ' . e(implode(', ', $tpSubjects)) : '' ?></span></span></label>
                        <?php endforeach; ?>
                    </div>
                    <button type="submit" class="btn btn-primary">Save the patterns</button>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head">The usual limits</div>
        <div class="panel-body">
            <form method="post" action="tutors.php" class="field-row" style="align-items: end;">
                <?= csrf_field() ?><input type="hidden" name="action" value="defaults">
                <div class="form-group" style="margin-bottom: 0;"><label class="form-label" for="d-pm">Papers a month</label><input type="number" id="d-pm" name="tutor_papers_month" class="form-control" min="1" max="1000" required value="<?= e((string)(get_setting('tutor_papers_month') ?: Tutor::DEFAULT_PAPERS_MONTH)) ?>"></div>
                <div class="form-group" style="margin-bottom: 0;"><label class="form-label" for="d-pq">Questions a paper</label><input type="number" id="d-pq" name="tutor_paper_questions" class="form-control" min="1" max="<?= PrintPaper::MAX_ITEMS ?>" required value="<?= e((string)(get_setting('tutor_paper_questions') ?: Tutor::DEFAULT_PAPER_QUESTIONS)) ?>"></div>
                <div class="form-group" style="margin-bottom: 0;"><label class="form-label" for="d-pg">Days papers still print after access ends</label><input type="number" id="d-pg" name="tutor_print_grace_days" class="form-control" min="0" max="30" required value="<?= Tutor::printGraceDays() ?>"></div>
                <div class="form-group" style="margin-bottom: 0;"><label class="form-label" for="d-fp">Free plan: papers a month</label><input type="number" id="d-fp" name="tutor_free_papers_month" class="form-control" min="0" max="100" required value="<?= Tutor::freePapers() ?>"></div>
                <div class="form-group" style="margin-bottom: 0;"><label class="form-label" for="d-dv">Devices at once</label><input type="number" id="d-dv" name="tutor_devices" class="form-control" min="1" max="10" required value="<?= TutorSession::limit() ?>"></div>
                <button type="submit" class="btn">Save</button>
            </form>
            <p class="cell-sub" style="margin-bottom: 0;">For every teacher without limits of their own. A teacher's own numbers, on their row above, take the place of these. Printing a paper, its Set B and its answer key comes with access: with 0 days it stops the day access ends; the papers stay, to print again on renewing. Prints made on the free trial carry a "Free trial" mark on every page. The free plan is for a teacher with no access: that many papers a month, seen only inside their panel with their name and email across the page; a print or PDF of it shows only "NOT TO BE SOLD". 0 switches the free plan off. A teacher may be signed in on that many devices at once; signing in on one more asks which to sign out.</p>
        </div>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
