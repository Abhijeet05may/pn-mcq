<?php
/**
 * Teacher products (lib/TutorShop.php, migration 065): what teacher users buy,
 * products given by hand, purchases, and their payments. The super admin's,
 * like the rest of teacher users. Each change is a staff activity line.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_SUPER);
Features::guard('tutors');

$me = Auth::user();
$errors = [];
$editId = (int)($_GET['edit'] ?? 0);
$form = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'save') {
            $id = (int)($_POST['id'] ?? 0);
            TutorShop::saveProduct($me, $_POST, $id > 0 ? $id : null);
            flash($id > 0 ? 'Product saved.' : 'Product added.');
        } elseif ($action === 'delete') {
            TutorShop::deleteProduct($me, (int)($_POST['id'] ?? 0));
            flash('Product deleted.');
        } elseif ($action === 'grant') {
            $t = Tutor::byEmail((string)($_POST['email'] ?? ''));
            if (!$t) {
                throw new InvalidArgumentException('No teacher user has that email.');
            }
            $note = trim((string)($_POST['note'] ?? ''));
            if ($note === '') {
                throw new InvalidArgumentException('Say why it is given (paid at the office, a trial, …).');
            }
            $pid = TutorShop::grant((int)$t['id'], (int)($_POST['product_id'] ?? 0), 'staff', 0, null, $note, $me);
            $u = Db::one('SELECT starts_on, ends_on FROM tutor_purchases WHERE id = ?', [$pid]);
            flash('Given to ' . $t['name'] . ': ' . date('j M Y', (int)strtotime((string)$u['starts_on'])) . ' to ' . date('j M Y', (int)strtotime((string)$u['ends_on'])) . '.');
        } elseif ($action === 'end') {
            TutorShop::end($me, (int)($_POST['purchase_id'] ?? 0), (string)($_POST['note'] ?? ''));
            flash('Purchase ended. It covered up to yesterday.');
        }
        redirect('super/tutor_products.php');
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
        if ($action === 'save') {
            $form = $_POST + ['id' => 0, 'name' => '', 'description' => '', 'price' => '', 'days' => '', 'papers_month' => '', 'paper_questions' => '',
                'is_active' => 0, 'sort_order' => '0', 'chapter_ids' => []];
            $editId = (int)($_POST['id'] ?? 0);
        }
    }
}

$products = TutorShop::products();
if ($form === null) {
    $p = $editId ? TutorShop::product($editId) : null;
    $form = $p ? [
        'id' => (int)$p['id'], 'name' => $p['name'], 'description' => (string)$p['description'],
        'price' => rtrim(rtrim(number_format((int)$p['price_paise'] / 100, 2, '.', ''), '0'), '.'),
        'days' => (string)$p['days'], 'papers_month' => (string)$p['papers_month'], 'paper_questions' => (string)$p['paper_questions'],
        'is_active' => (int)$p['is_active'], 'sort_order' => (string)$p['sort_order'], 'chapter_ids' => TutorShop::productChapterIds((int)$p['id']),
    ] : ['id' => 0, 'name' => '', 'description' => '', 'price' => '', 'days' => '30', 'papers_month' => (string)Tutor::DEFAULT_PAPERS_MONTH,
        'paper_questions' => (string)Tutor::DEFAULT_PAPER_QUESTIONS, 'is_active' => 1, 'sort_order' => '0', 'chapter_ids' => []];
}
$picked = array_map('intval', (array)$form['chapter_ids']);
$openChapters = TutorShop::ready() ? Db::all('SELECT id, name, category FROM chapters WHERE tutor_open = 1 AND is_visible = 1 ORDER BY category, sort_order, name') : [];
$recent = TutorShop::ready() ? Db::all('SELECT u.*, p.name, t.name AS tutor_name, t.email FROM tutor_purchases u JOIN tutor_products p ON p.id = u.product_id
                                          LEFT JOIN tutors t ON t.id = u.tutor_id ORDER BY u.id DESC LIMIT 100') : [];
$sales = TutorShop::sales();
$month = TutorShop::payReady() ? Db::one("SELECT COUNT(*) n, COALESCE(SUM(amount_paise), 0) total FROM payments
                                           WHERE tutor_id IS NOT NULL AND status = 'paid' AND paid_at >= DATE_FORMAT(NOW(), '%Y-%m-01')") : ['n' => 0, 'total' => 0];

$pageTitle = 'Teacher products';
$area      = AREA_SUPER;
$navKey    = 'super-tutor-products';
require __DIR__ . '/../includes/header.php';
?>
<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<?php if (!TutorShop::payReady()): ?>
    <div class="notice notice-error">Run the database update first (migration 065).</div>
<?php else: ?>
    <div class="panel">
        <div class="panel-body" style="display: flex; gap: var(--space-3); flex-wrap: wrap; align-items: center; justify-content: space-between;">
            <div>
                <?php if (!Payments::ready()): ?>
                    <span class="pill pill-warn">Online payment is off</span>
                    <span class="hint">Teachers see the products but cannot pay until it is set up; you can still give a product below.</span>
                <?php else: ?>
                    <span class="pill pill-ok"><?= e(Payments::GATEWAYS[Payments::gateway()]) ?> · <?= Payments::mode() === 'live' ? 'live' : 'test mode' ?></span>
                <?php endif; ?>
                <span class="hint" style="margin-left: var(--space-2);">This month: <?= (int)$month['n'] ?> paid, <?= e(Plans::money((int)$month['total'])) ?></span>
            </div>
            <a class="btn" href="<?= e(url('super/tutors.php')) ?>">Teacher users</a>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head">Products · <?= count($products) ?></div>
        <?php if (!$products): ?>
            <div class="panel-body"><span class="cell-sub">None yet. Add the first one below.</span></div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Product</th><th class="num">Price</th><th class="num">Days</th><th class="num">Papers a month</th><th class="num">Questions a paper</th><th>Chapters</th><th class="num">Bought</th><th>On sale</th><th class="actions"></th></tr></thead>
                    <tbody>
                    <?php foreach ($products as $p): ?>
                        <tr>
                            <td class="cell-main"><?= e((string)$p['name']) ?><?php if ($p['description']): ?><span class="cell-sub" style="display: block;"><?= e((string)$p['description']) ?></span><?php endif; ?></td>
                            <td class="num-strong"><?= e(Plans::money((int)$p['price_paise'])) ?></td>
                            <td class="num"><?= (int)$p['days'] ?></td>
                            <td class="num"><?= (int)$p['papers_month'] ?></td>
                            <td class="num"><?= (int)$p['paper_questions'] ?></td>
                            <td><?= (int)$p['chapter_count'] ? (int)$p['chapter_count'] . ' chosen' : 'Every open chapter' ?></td>
                            <td class="num"><?= (int)$p['sold'] ?></td>
                            <td><?= (int)$p['is_active'] ? '<span class="pill pill-ok">On sale</span>' : '<span class="pill">Off</span>' ?></td>
                            <td class="actions">
                                <a class="btn btn-sm" href="<?= e(url('super/tutor_products.php?edit=' . (int)$p['id'])) ?>#product-form">Edit</a>
                                <?php if (!(int)$p['sold']): ?>
                                    <form method="post" action="tutor_products.php" class="inline-form" onsubmit="return confirm('Delete this product?');">
                                        <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-danger">Delete</button>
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

    <div class="panel" id="product-form">
        <div class="panel-head"><?= (int)$form['id'] ? 'Change ' . e((string)$form['name']) : 'Add a product' ?></div>
        <div class="panel-body">
            <form method="post" action="tutor_products.php">
                <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= (int)$form['id'] ?>">
                <div class="field-row">
                    <div class="form-group grow-2"><label class="form-label" for="tp-name">Name</label><input type="text" id="tp-name" name="name" class="form-control" maxlength="120" required value="<?= e((string)$form['name']) ?>"></div>
                    <div class="form-group"><label class="form-label" for="tp-price">Price (₹)</label><input type="text" id="tp-price" name="price" class="form-control" inputmode="decimal" required value="<?= e((string)$form['price']) ?>"></div>
                    <div class="form-group"><label class="form-label" for="tp-days">Days</label><input type="number" id="tp-days" name="days" class="form-control" min="1" max="<?= TutorShop::MAX_DAYS ?>" required value="<?= e((string)$form['days']) ?>"></div>
                </div>
                <div class="field-row">
                    <div class="form-group"><label class="form-label" for="tp-pm">Papers a month</label><input type="number" id="tp-pm" name="papers_month" class="form-control" min="1" max="1000" required value="<?= e((string)$form['papers_month']) ?>"></div>
                    <div class="form-group"><label class="form-label" for="tp-pq">Questions a paper</label><input type="number" id="tp-pq" name="paper_questions" class="form-control" min="1" max="<?= PrintPaper::MAX_ITEMS ?>" required value="<?= e((string)$form['paper_questions']) ?>"></div>
                    <div class="form-group"><label class="form-label" for="tp-so">Order</label><input type="number" id="tp-so" name="sort_order" class="form-control" value="<?= e((string)$form['sort_order']) ?>"></div>
                </div>
                <div class="form-group"><label class="form-label" for="tp-desc">A line about it (optional)</label><input type="text" id="tp-desc" name="description" class="form-control" maxlength="500" value="<?= e((string)$form['description']) ?>"></div>
                <label class="check-inline" style="margin-bottom: var(--space-3);"><input type="checkbox" name="is_active" value="1" <?= (int)$form['is_active'] ? 'checked' : '' ?>> <span>On sale</span></label>
                <details <?= $picked ? 'open' : '' ?> style="margin-bottom: var(--space-3);">
                    <summary><b>Chapters</b> <span class="cell-sub"><?= $picked ? count($picked) . ' chosen' : 'none ticked: every chapter open to teachers' ?></span></summary>
                    <?php if (!$openChapters): ?>
                        <p class="cell-sub">No chapter is open to teachers yet. Tick them on <a href="<?= e(url('super/tutors.php')) ?>#chapters">Teacher users</a>.</p>
                    <?php else: ?>
                        <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 4px 16px; margin: 8px 0 0 16px;">
                            <?php foreach ($openChapters as $c): ?>
                                <label class="check-inline"><input type="checkbox" name="chapter_ids[]" value="<?= (int)$c['id'] ?>" <?= in_array((int)$c['id'], $picked, true) ? 'checked' : '' ?>> <span><?= e((string)$c['name']) ?> <span class="cell-sub"><?= e((string)$c['category']) ?></span></span></label>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </details>
                <button type="submit" class="btn btn-primary"><?= (int)$form['id'] ? 'Save' : 'Add the product' ?></button>
                <?php if ((int)$form['id']): ?><a class="btn" href="<?= e(url('super/tutor_products.php')) ?>">Cancel</a><?php endif; ?>
            </form>
            <p class="cell-sub" style="margin-bottom: 0;">A change reaches what teachers already bought at once (papers, questions and chapters are read from the product each day); their days stay as they were. A product someone bought cannot be deleted: take it off sale.</p>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head">Give a product</div>
        <div class="panel-body">
            <?php if (!$products): ?>
                <span class="cell-sub">Add a product first.</span>
            <?php else: ?>
                <form method="post" action="tutor_products.php" class="field-row" style="align-items: end;">
                    <?= csrf_field() ?><input type="hidden" name="action" value="grant">
                    <div class="form-group grow-2" style="margin-bottom: 0;"><label class="form-label" for="g-email">Teacher's email</label><input type="email" id="g-email" name="email" class="form-control" required></div>
                    <div class="form-group" style="margin-bottom: 0;"><label class="form-label" for="g-p">Product</label>
                        <select id="g-p" name="product_id" class="form-control">
                            <?php foreach ($products as $p): ?><option value="<?= (int)$p['id'] ?>"><?= e((string)$p['name']) ?> · <?= (int)$p['days'] ?> days</option><?php endforeach; ?>
                        </select></div>
                    <div class="form-group grow-2" style="margin-bottom: 0;"><label class="form-label" for="g-note">Why</label><input type="text" id="g-note" name="note" class="form-control" maxlength="200" required placeholder="Paid at the office, a trial…"></div>
                    <button type="submit" class="btn">Give</button>
                </form>
                <p class="cell-sub" style="margin-bottom: 0;">It starts today, or the day after the same product they hold ends. No money is recorded.</p>
            <?php endif; ?>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head">Purchases</div>
        <?php if (!$recent): ?>
            <div class="panel-body"><span class="cell-sub">None yet.</span></div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Teacher</th><th>Product</th><th>From</th><th>To</th><th class="num">Paid</th><th>How</th><th class="actions"></th></tr></thead>
                    <tbody>
                    <?php foreach ($recent as $u): $running = $u['ends_on'] >= date('Y-m-d'); ?>
                        <tr>
                            <td class="cell-main"><?= $u['tutor_name'] !== null ? e((string)$u['tutor_name']) . '<span class="cell-sub" style="display: block;">' . e((string)$u['email']) . '</span>' : '<span class="cell-sub">Account deleted</span>' ?></td>
                            <td><?= e((string)$u['name']) ?></td>
                            <td><?= e(date('j M Y', (int)strtotime((string)$u['starts_on']))) ?></td>
                            <td><?= e(date('j M Y', (int)strtotime((string)$u['ends_on']))) ?><?= $running ? '' : ' <span class="pill">over</span>' ?></td>
                            <td class="num"><?= e(Plans::money((int)$u['amount_paise'])) ?></td>
                            <td><?= $u['source'] === 'payment' ? 'Online payment' : 'Given' ?><?php if ($u['note']): ?><span class="cell-sub" style="display: block;"><?= e((string)$u['note']) ?></span><?php endif; ?></td>
                            <td class="actions">
                                <?php if ($running && $u['tutor_name'] !== null): ?>
                                    <form method="post" action="tutor_products.php" class="inline-form" style="display: flex; gap: 6px;">
                                        <?= csrf_field() ?><input type="hidden" name="action" value="end"><input type="hidden" name="purchase_id" value="<?= (int)$u['id'] ?>">
                                        <input type="text" name="note" class="form-control" maxlength="200" required placeholder="Why" aria-label="Why it is ended" style="width: 140px;">
                                        <button type="submit" class="btn btn-sm btn-danger">End</button>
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

    <div class="panel">
        <div class="panel-head">Payments</div>
        <?php if (!$sales): ?>
            <div class="panel-body"><span class="cell-sub">None yet.</span></div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>When</th><th>Teacher</th><th>Product</th><th class="num">Amount</th><th>Status</th><th>Reference</th></tr></thead>
                    <tbody>
                    <?php foreach ($sales as $r): ?>
                        <tr>
                            <td><?= e(fmt_datetime($r['paid_at'] ?? $r['created_at'])) ?></td>
                            <td><?= $r['tutor_name'] !== null ? e((string)$r['tutor_name']) . '<span class="cell-sub" style="display: block;">' . e((string)$r['tutor_email']) . '</span>' : '<span class="cell-sub">Account deleted</span>' ?></td>
                            <td><?= e((string)($r['product_name'] ?? '—')) ?></td>
                            <td class="num-strong"><?= e(Plans::money((int)$r['amount_paise'])) ?></td>
                            <td>
                                <?php $pill = ['paid' => 'pill-ok', 'failed' => 'pill-warn'][$r['status']] ?? ''; ?>
                                <span class="pill <?= $pill ?>"><?= e(['paid' => 'Paid', 'created' => 'Not finished', 'failed' => 'Failed', 'refunded' => 'Refunded'][$r['status']] ?? (string)$r['status']) ?></span>
                                <?= $r['mode'] === 'test' ? '<span class="pill">test</span>' : '' ?>
                                <?php if ($r['error'] || $r['note']): ?><div class="cell-sub"><?= e((string)($r['note'] ?: $r['error'])) ?></div><?php endif; ?>
                            </td>
                            <td><code><?= e((string)$r['order_ref']) ?></code><div class="cell-sub"><?= e(Payments::GATEWAYS[$r['gateway']] ?? (string)$r['gateway']) ?> <?= e((string)$r['gateway_payment_id']) ?></div></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
