<?php
/**
 * Teacher products (lib/TutorShop.php, migration 065): what teacher users buy,
 * products given by hand, purchases, and their payments. An admin's with
 * the Control access part money.tutor_products (the super admin's alone
 * until 1.82.0). Each change is a staff activity line.
 * Since migration 083 a product may carry study notes (sections ticked, or
 * every section), and offer codes for products are made here (decision F82),
 * kept apart from the admin's plan codes.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/popup.php';

Auth::require(AREA_ADMIN);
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
        } elseif ($action === 'code') {
            $cid = (int)($_POST['code_id'] ?? 0);
            Coupons::save($cid, ['for_kind' => 'products', 'plan_ids' => []] + $_POST, (string)($me['name'] ?? 'staff'));
            StaffAudit::log('tutor.coupon', Coupons::normalise((string)($_POST['code'] ?? '')), ['id' => $cid ?: null], $me);
            flash('Code saved.');
        } elseif ($action === 'trial') {
            TutorShop::setTrialProduct($me, (int)($_POST['trial_product'] ?? 0));
            flash(TutorShop::trialProduct() ? 'New teacher accounts now start with a free trial.' : 'The free trial is off.');
        } elseif ($action === 'end') {
            TutorShop::end($me, (int)($_POST['purchase_id'] ?? 0), (string)($_POST['note'] ?? ''));
            flash('Purchase ended. It covered up to yesterday.');
        }
        redirect('admin/tutor_products.php');
    } catch (InvalidArgumentException | RuntimeException $e) {
        $errors[] = error_text($e);
        if ($action === 'save') {
            $form = $_POST + ['id' => 0, 'name' => '', 'description' => '', 'price' => '', 'days' => '', 'papers_month' => '', 'paper_questions' => '',
                'is_active' => 0, 'sort_order' => '0', 'chapter_ids' => [], 'notes' => 0, 'note_section_ids' => []];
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
        'notes' => (int)($p['notes'] ?? 0), 'note_section_ids' => TutorShop::productNoteSections((int)$p['id']),
    ] : ['id' => 0, 'name' => '', 'description' => '', 'price' => '', 'days' => '30', 'papers_month' => (string)Tutor::DEFAULT_PAPERS_MONTH,
        'paper_questions' => (string)Tutor::DEFAULT_PAPER_QUESTIONS, 'is_active' => 1, 'sort_order' => '0', 'chapter_ids' => [], 'notes' => 0, 'note_section_ids' => []];
}
$picked = array_map('intval', (array)$form['chapter_ids']);
$pickedSections = array_map('intval', (array)($form['note_section_ids'] ?? []));
$noteSections = TutorShop::notesReady() && Notes::treeReady() ? array_filter(Notes::classes(true), static fn($c) => !$c['batch_ids']) : [];
$codesOn = Coupons::kindReady();
$codes = $codesOn ? Db::all("SELECT c.*, (SELECT COUNT(*) FROM coupon_uses u WHERE u.coupon_id = c.id) AS used FROM coupons c WHERE 1=1" . Coupons::kindSql('products', 'c') . ' ORDER BY c.id DESC') : [];
$editCode = $codesOn && (int)($_GET['code'] ?? 0) > 0 ? Db::one('SELECT * FROM coupons c WHERE c.id = ?' . Coupons::kindSql('products', 'c'), [(int)$_GET['code']]) : null;
$productNames = array_column($products, 'name', 'id');
$openChapters = TutorShop::ready() ? Db::all('SELECT c.id, c.name, c.category, c.subject_id, s.name AS subject_name
                                               FROM chapters c LEFT JOIN subjects s ON s.id = c.subject_id
                                              WHERE c.tutor_open = 1 AND c.is_visible = 1 ORDER BY ' . Tutor::CHAPTER_ORDER) : [];
$recent = TutorShop::ready() ? Db::all('SELECT u.*, p.name, t.name AS tutor_name, t.email FROM tutor_purchases u JOIN tutor_products p ON p.id = u.product_id
                                          LEFT JOIN tutors t ON t.id = u.tutor_id ORDER BY u.id DESC LIMIT 100') : [];
$sales = TutorShop::sales();
$month = TutorShop::payReady() ? Db::one("SELECT COUNT(*) n, COALESCE(SUM(amount_paise), 0) total FROM payments
                                           WHERE tutor_id IS NOT NULL AND status = 'paid' AND paid_at >= DATE_FORMAT(NOW(), '%Y-%m-01')") : ['n' => 0, 'total' => 0];

// The product and product code forms are windows (1.93.0): open while one is being changed, or its save came back refused.
$postAction = (string)($_POST['action'] ?? '');
$formOpen = ($errors && $postAction === 'save') || ($_SERVER['REQUEST_METHOD'] === 'GET' && $editId > 0 && (int)$form['id'] > 0);
$codeOpen = ($errors && $postAction === 'code') || ($_SERVER['REQUEST_METHOD'] === 'GET' && $editCode !== null);

$pageTitle = 'Teacher products';
$area      = AREA_ADMIN;
$navKey    = 'tutor-products';
require __DIR__ . '/../includes/header.php';
?>
<?= pp_assets() ?>
<?php if (!$formOpen && !$codeOpen): foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; endif; ?>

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
            <a class="btn" href="<?= e(url('admin/tutors.php')) ?>">Teacher users</a>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head panel-head-split"><span>Products · <?= count($products) ?></span><a class="btn btn-sm btn-primary" href="tutor_products.php?open=product#pp-product"<?= (int)$form['id'] ? '' : ' data-pp="pp-product"' ?>>+ Add a product</a></div>
        <?php if (!$products): ?>
            <div class="panel-body"><span class="cell-sub">None yet. Press Add a product.</span></div>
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
                                <a class="btn btn-sm" href="<?= e(url('admin/tutor_products.php?edit=' . (int)$p['id'])) ?>">Edit</a>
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

    <?= pp_open('product', (int)$form['id'] ? 'Change ' . $form['name'] : 'Add a product', 'Days of the paper builder, with papers a month, questions a paper and the chapters it opens.', $formOpen, 'xwide') ?>
            <form method="post" action="tutor_products.php">
                <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= (int)$form['id'] ?>">
              <div class="pp-body">
                <?php if ($formOpen): foreach ($errors as $err): ?><div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div><?php endforeach; endif; ?>
              <div class="pp-cols"><div class="pp-col">
                <div class="pp-grid">
                    <div class="form-group"><label class="form-label" for="tp-name">Name</label><input type="text" id="tp-name" name="name" class="form-control" maxlength="120" required value="<?= e((string)$form['name']) ?>"></div>
                    <div class="form-group"><label class="form-label" for="tp-price">Price (₹)</label><input type="text" id="tp-price" name="price" class="form-control" inputmode="decimal" required value="<?= e((string)$form['price']) ?>"></div>
                    <div class="form-group"><label class="form-label" for="tp-days">Days</label><input type="number" id="tp-days" name="days" class="form-control" min="1" max="<?= TutorShop::MAX_DAYS ?>" required value="<?= e((string)$form['days']) ?>"></div>
                </div>
                <div class="pp-grid">
                    <div class="form-group"><label class="form-label" for="tp-pm">Papers a month</label><input type="number" id="tp-pm" name="papers_month" class="form-control" min="1" max="1000" required value="<?= e((string)$form['papers_month']) ?>"></div>
                    <div class="form-group"><label class="form-label" for="tp-pq">Questions a paper</label><input type="number" id="tp-pq" name="paper_questions" class="form-control" min="1" max="<?= PrintPaper::MAX_ITEMS ?>" required value="<?= e((string)$form['paper_questions']) ?>"></div>
                    <div class="form-group"><label class="form-label" for="tp-so">Order</label><input type="number" id="tp-so" name="sort_order" class="form-control" value="<?= e((string)$form['sort_order']) ?>"></div>
                </div>
                <div class="form-group"><label class="form-label" for="tp-desc">A line about it (optional)</label><input type="text" id="tp-desc" name="description" class="form-control" maxlength="500" value="<?= e((string)$form['description']) ?>"></div>
                <label class="check-inline"><input type="checkbox" name="is_active" value="1" <?= (int)$form['is_active'] ? 'checked' : '' ?>> <span>On sale</span></label>
                <p class="cell-sub" style="margin: 0;">A change reaches what teachers already bought at once (papers, questions and chapters are read from the product each day); their days stay as they were. A product someone bought cannot be deleted: take it off sale.</p>
              </div><div class="pp-col">
                <details <?= $picked ? 'open' : '' ?>>
                    <summary><b>Chapters</b> <span class="cell-sub"><?= $picked ? count($picked) . ' chosen' : 'none ticked: every chapter open to teachers' ?></span></summary>
                    <?php if (!$openChapters): ?>
                        <p class="cell-sub">No chapter is open to teachers yet. Tick them on <a href="<?= e(url('admin/tutors.php')) ?>#chapters">Teacher users</a>.</p>
                    <?php else: ?>
                        <?php foreach (Tutor::chapterGroups($openChapters) as $group => $chs): ?>
                            <div style="margin: 10px 0 0 16px;"><b><?= e($group) ?></b></div>
                            <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 4px 16px; margin: 6px 0 0 16px;">
                                <?php foreach ($chs as $c): ?>
                                    <label class="check-inline"><input type="checkbox" name="chapter_ids[]" value="<?= (int)$c['id'] ?>" <?= in_array((int)$c['id'], $picked, true) ? 'checked' : '' ?>> <span><?= e((string)$c['name']) ?></span></label>
                                <?php endforeach; ?>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </details>
                <?php if (TutorShop::notesReady()): ?>
                    <details <?= (int)($form['notes'] ?? 0) ? 'open' : '' ?>>
                        <summary><b>Study notes</b> <span class="cell-sub"><?= (int)($form['notes'] ?? 0) ? ($pickedSections ? count($pickedSections) . ' class' . (count($pickedSections) === 1 ? '' : 'es') : 'every class') : 'not in this product' ?></span></summary>
                        <label class="check-inline" style="margin: 8px 0 0 16px;"><input type="checkbox" name="notes" value="1" <?= (int)($form['notes'] ?? 0) ? 'checked' : '' ?>> <span>Buyers read the study notes open to everyone, on the site with their name across each page (downloads only where a note allows)</span></label>
                        <?php if ($noteSections): ?>
                            <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap: 4px 16px; margin: 8px 0 0 16px;">
                                <?php foreach ($noteSections as $s): ?>
                                    <label class="check-inline"><input type="checkbox" name="note_section_ids[]" value="<?= (int)$s['id'] ?>" <?= in_array((int)$s['id'], $pickedSections, true) ? 'checked' : '' ?>> <span><?= e((string)$s['name']) ?></span></label>
                                <?php endforeach; ?>
                            </div>
                            <p class="cell-sub" style="margin: 6px 0 0 16px;">None ticked: every class or exam. A class kept for batches, and a file kept for one batch, are never shown to teacher users.</p>
                        <?php endif; ?>
                        <?php if (!Notes::enabled()): ?><p class="cell-sub" style="margin: 6px 0 0 16px;">Study notes are off for the site, so this does nothing until they are on.</p><?php endif; ?>
                    </details>
                <?php endif; ?>
              </div></div>
              </div>
              <div class="pp-foot"><a class="btn pp-close" href="<?= e(url('admin/tutor_products.php')) ?>">Cancel</a><button type="submit" class="btn btn-primary"><?= (int)$form['id'] ? 'Save' : 'Add the product' ?></button></div>
            </form>
    <?= pp_close() ?>

    <?php if ($codesOn): $cf = $editCode ?? ['id' => 0, 'code' => '', 'kind' => 'percent', 'value' => '', 'product_ids' => '', 'starts_at' => null, 'ends_at' => null, 'max_uses' => null, 'per_student' => 1, 'is_active' => 1, 'note' => ''];
        $cfProducts = $cf['product_ids'] ? array_map('intval', explode(',', (string)$cf['product_ids'])) : []; ?>
    <div class="panel" id="codes">
        <div class="panel-head panel-head-split"><span>Offer codes for products · <?= count($codes) ?> <span class="cell-sub">teachers type one at checkout; the admin's plan codes are separate</span></span><a class="btn btn-sm btn-primary" href="tutor_products.php?open=pcode#pp-pcode"<?= (int)$cf['id'] ? '' : ' data-pp="pp-pcode"' ?>>+ Add a code</a></div>
        <?php if (!Features::on('coupons')): ?><div class="panel-body"><span class="pill pill-warn">Offer codes are off in the Control Panel</span> <span class="hint">Codes saved here work once they are on.</span></div><?php endif; ?>
        <?php if ($codes): ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Code</th><th>Off</th><th>For</th><th>Dates</th><th class="num">Used</th><th>Status</th><th class="actions"></th></tr></thead>
                    <tbody>
                    <?php foreach ($codes as $c): $ids = $c['product_ids'] ? array_map('intval', explode(',', (string)$c['product_ids'])) : []; ?>
                        <tr>
                            <td class="cell-main"><?= e((string)$c['code']) ?><?= $c['note'] ? '<span class="cell-sub" style="display: block;">' . e((string)$c['note']) . '</span>' : '' ?></td>
                            <td><?= $c['kind'] === 'percent' ? (int)$c['value'] . '%' : e(Plans::money((int)$c['value'])) ?></td>
                            <td><?= $ids ? e(implode(', ', array_map(static fn($i) => (string)($productNames[$i] ?? '#' . $i), $ids))) : 'Every product' ?></td>
                            <td class="cell-sub"><?= $c['starts_at'] ? e(date('j M Y', (int)strtotime((string)$c['starts_at']))) : 'now' ?> – <?= $c['ends_at'] ? e(date('j M Y', (int)strtotime((string)$c['ends_at']))) : 'no end' ?></td>
                            <td class="num"><?= (int)$c['used'] ?><?= $c['max_uses'] !== null ? ' / ' . (int)$c['max_uses'] : '' ?></td>
                            <td><?= (int)$c['is_active'] ? '<span class="pill pill-ok">On</span>' : '<span class="pill">Off</span>' ?></td>
                            <td class="actions"><a class="btn btn-sm" href="<?= e(url('admin/tutor_products.php?code=' . (int)$c['id'])) ?>">Edit</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <?= pp_open('pcode', (int)$cf['id'] ? 'Change ' . $cf['code'] : 'Add a code for products', 'Teachers type it at checkout. A use counts only once the payment is made.', $codeOpen, 'wide') ?>
            <form method="post" action="tutor_products.php">
                <?= csrf_field() ?><input type="hidden" name="action" value="code"><input type="hidden" name="code_id" value="<?= (int)$cf['id'] ?>">
              <div class="pp-body">
                <?php if ($codeOpen): foreach ($errors as $err): ?><div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div><?php endforeach; endif; ?>
                <div class="pp-grid">
                    <div class="form-group"><label class="form-label" for="cd-code">Code</label><input type="text" id="cd-code" name="code" class="form-control" maxlength="30" required value="<?= e((string)$cf['code']) ?>" placeholder="TEACHER20" style="text-transform: uppercase;"></div>
                    <div class="form-group"><label class="form-label" for="cd-kind">Off</label>
                        <select id="cd-kind" name="kind" class="form-control"><option value="percent" <?= $cf['kind'] === 'percent' ? 'selected' : '' ?>>Percent</option><option value="flat" <?= $cf['kind'] === 'flat' ? 'selected' : '' ?>>Rupees</option></select></div>
                    <div class="form-group"><label class="form-label" for="cd-value">How much</label><input type="text" id="cd-value" name="value" class="form-control" inputmode="decimal" required
                        value="<?= e($cf['value'] === '' ? '' : ($cf['kind'] === 'flat' ? rtrim(rtrim(number_format((int)$cf['value'] / 100, 2, '.', ''), '0'), '.') : (string)$cf['value'])) ?>"></div>
                </div>
                <div class="pp-grid">
                    <div class="form-group"><label class="form-label" for="cd-starts">From <span class="cell-sub">optional</span></label><input type="date" id="cd-starts" name="starts" class="form-control" value="<?= e($cf['starts_at'] ? substr((string)$cf['starts_at'], 0, 10) : '') ?>"></div>
                    <div class="form-group"><label class="form-label" for="cd-ends">Until <span class="cell-sub">optional</span></label><input type="date" id="cd-ends" name="ends" class="form-control" value="<?= e($cf['ends_at'] ? substr((string)$cf['ends_at'], 0, 10) : '') ?>"></div>
                    <div class="form-group"><label class="form-label" for="cd-max">Uses in all <span class="cell-sub">empty: no limit</span></label><input type="number" id="cd-max" name="max_uses" class="form-control" min="1" value="<?= e($cf['max_uses'] !== null ? (string)$cf['max_uses'] : '') ?>"></div>
                    <div class="form-group"><label class="form-label" for="cd-per">Uses a teacher</label><input type="number" id="cd-per" name="per_student" class="form-control" min="1" max="100" value="<?= (int)$cf['per_student'] ?>"></div>
                </div>
                <?php if ($products): ?>
                    <p class="cell-sub" style="margin: 0 0 4px;">For which products (none ticked: every product)</p>
                    <div style="display: flex; flex-wrap: wrap; gap: 4px 16px;">
                        <?php foreach ($products as $p): ?><label class="check-inline"><input type="checkbox" name="product_ids[]" value="<?= (int)$p['id'] ?>" <?= in_array((int)$p['id'], $cfProducts, true) ? 'checked' : '' ?>> <span><?= e((string)$p['name']) ?></span></label><?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <div class="form-group"><label class="form-label" for="cd-note">Note <span class="cell-sub">for you only</span></label><input type="text" id="cd-note" name="note" class="form-control" maxlength="255" value="<?= e((string)$cf['note']) ?>"></div>
                <label class="check-inline"><input type="checkbox" name="is_active" value="1" <?= (int)$cf['is_active'] ? 'checked' : '' ?>> <span>On</span></label>
                <p class="cell-sub" style="margin: 0;">A code that takes off the whole price starts the product at once, with no payment.</p>
              </div>
              <div class="pp-foot"><a class="btn pp-close" href="<?= e(url('admin/tutor_products.php')) ?>">Cancel</a><button type="submit" class="btn btn-primary"><?= (int)$cf['id'] ? 'Save the code' : 'Add the code' ?></button></div>
            </form>
        <?= pp_close() ?>
    </div>
    <?php endif; ?>

    <div class="panel" id="trial">
        <div class="panel-head">Free trial on sign-up</div>
        <div class="panel-body">
            <?php $trialP = TutorShop::trialProduct(); ?>
            <?php if (!$products): ?>
                <span class="cell-sub">Add a product first. A trial is a product given free when a teacher makes an account.</span>
            <?php else: ?>
                <form method="post" action="tutor_products.php#trial" class="field-row" style="align-items: end;">
                    <?= csrf_field() ?><input type="hidden" name="action" value="trial">
                    <div class="form-group grow-2" style="margin-bottom: 0;"><label class="form-label" for="t-p">Every new teacher account starts free with</label>
                        <select id="t-p" name="trial_product" class="form-control">
                            <option value="0">No free trial</option>
                            <?php foreach ($products as $p): ?><option value="<?= (int)$p['id'] ?>" <?= $trialP && (int)$trialP['id'] === (int)$p['id'] ? 'selected' : '' ?>><?= e((string)$p['name']) ?> · <?= (int)$p['days'] ?> days · <?= (int)$p['papers_month'] ?> papers a month<?= (int)$p['is_active'] ? '' : ' (off sale)' ?></option><?php endforeach; ?>
                        </select></div>
                    <button type="submit" class="btn">Save</button>
                </form>
                <p class="cell-sub" style="margin-bottom: 0;">Once per account, at sign-up; their Buy access page shows it as "Free trial". Make a product just for the trial (a few days and papers) and keep it off sale, so nobody can buy it. An account deleted and made again with the same email gets the trial again.</p>
            <?php endif; ?>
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
                            <td><?= TutorShop::isTrial($u) ? 'Free trial' : match ($u['source']) { 'payment' => 'Online payment', 'coupon' => 'Offer code', default => 'Given' } ?><?php if ($u['note']): ?><span class="cell-sub" style="display: block;"><?= e((string)$u['note']) ?></span><?php endif; ?></td>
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
