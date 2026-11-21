<?php
/**
 * Papers to print, the list and the form to start one (lib/PrintPaper.php,
 * migration 059), shared by qbank/print_papers.php and
 * teacher/print_papers.php. The page has signed the person in and set:
 *   $listPage     its own path ('qbank/print_papers.php')
 *   $builderPage  where one paper is built ('qbank/print_paper.php')
 *   $printPage    the printable page ('qbank/print_paper_out.php')
 *   $area, $navKey for the header.
 */
$me = Auth::user();
$errors = [];
$form = PrintPaper::blank();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $form = array_merge($form, array_intersect_key($_POST, $form), ['show_marks' => empty($_POST['show_marks']) ? 0 : 1]);
    try {
        $id = PrintPaper::create($me, $form);
        flash('Paper started. Add its questions below.');
        redirect($builderPage . '?id=' . $id);
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    } catch (RuntimeException $e) {
        $errors[] = error_text($e);
    }
}
$list = PrintPaper::listFor($me);
$isAdmin = in_array(Auth::role(), [ROLE_ADMIN, ROLE_SUPER], true);

$pageTitle = 'Papers to print';
require __DIR__ . '/header.php';
?>
<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<div class="panel" id="new">
    <div class="panel-head">Start a paper</div>
    <div class="panel-body">
        <form method="post" action="<?= e(basename($listPage)) ?>">
            <?= csrf_field() ?>
            <div class="field-row">
                <div class="form-group">
                    <label class="form-label" for="pp-kind">Kind</label>
                    <select id="pp-kind" name="kind" class="form-control">
                        <?php foreach (PrintPaper::KINDS as $k => $label): ?><option value="<?= e($k) ?>" <?= $form['kind'] === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group grow-2">
                    <label class="form-label" for="pp-title">Title</label>
                    <input type="text" id="pp-title" name="title" class="form-control" maxlength="160" required placeholder="DPP 07: Laws of motion" value="<?= e((string)$form['title']) ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="pp-min">Time <span class="cell-sub">minutes, optional</span></label>
                    <input type="number" id="pp-min" name="duration_min" class="form-control" min="1" max="600" value="<?= e((string)$form['duration_min']) ?>">
                </div>
            </div>
            <div class="field-row">
                <div class="form-group grow-2">
                    <label class="form-label" for="pp-head">Name at the top of the paper</label>
                    <input type="text" id="pp-head" name="header_name" class="form-control" maxlength="160" value="<?= e((string)$form['header_name']) ?>">
                </div>
                <div class="form-group" style="align-self: end;">
                    <label class="check-inline"><input type="checkbox" name="show_marks" value="1" <?= !empty($form['show_marks']) ? 'checked' : '' ?>> <span>Print the marks beside each question</span></label>
                </div>
            </div>
            <div class="form-group">
                <label class="form-label" for="pp-ins">Instructions <span class="cell-sub">optional, one a line</span></label>
                <textarea id="pp-ins" name="instructions" class="form-control" rows="3" maxlength="4000" placeholder="All questions are compulsory.&#10;Use of a calculator is not allowed."><?= e((string)$form['instructions']) ?></textarea>
            </div>
            <button type="submit" class="btn btn-primary">Start and add questions</button>
        </form>
    </div>
</div>

<div class="panel">
    <div class="panel-head"><?= $isAdmin ? 'Papers' : 'Your papers' ?></div>
    <?php if (!$list): ?>
        <div class="panel-body"><span class="cell-sub">None yet.</span></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Paper</th><th>Kind</th><th>Questions</th><?php if ($isAdmin): ?><th>Made by</th><?php endif; ?><th>Changed</th><th class="actions"></th></tr></thead>
                <tbody>
                <?php foreach ($list as $p): ?>
                    <tr>
                        <td class="cell-main"><a href="<?= e(url($builderPage . '?id=' . (int)$p['id'])) ?>"><?= e((string)$p['title']) ?></a></td>
                        <td><?= e(PrintPaper::KINDS[$p['kind']] ?? $p['kind']) ?></td>
                        <td><?= (int)$p['items'] ?></td>
                        <?php if ($isAdmin): ?><td><?= e((string)($p['owner_name'] ?? 'staff')) ?></td><?php endif; ?>
                        <td><?= e(fmt_datetime((string)$p['updated_at'])) ?></td>
                        <td class="actions">
                            <a class="btn btn-sm" href="<?= e(url($builderPage . '?id=' . (int)$p['id'])) ?>"><?= (int)$p['owner_id'] === (int)$me['id'] ? 'Open' : 'View' ?></a>
                            <?php if ((int)$p['items'] > 0): ?><a class="btn btn-sm btn-primary" href="<?= e(url($printPage . '?id=' . (int)$p['id'])) ?>" target="_blank" rel="noopener">Print</a><?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/footer.php'; ?>
