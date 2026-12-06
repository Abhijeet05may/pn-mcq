<?php
/**
 * A teacher user's Paper design (1.80.0, lib/Tutor.php): the institute's
 * name and logo printed at the top of every paper, a line under the name, a
 * footer line, one or two columns, the font size, and the instructions and
 * marks setting new papers start with. Apart from My profile, which is about
 * the person. The preview beside the form redraws as it is changed.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/tutor_shell.php';

$tutor = Tutor::requireTutor();
$id = (int)$tutor['id'];
$design = Tutor::design($tutor['paper_design'] ?? null);
$form = ['institute_name' => (string)($tutor['institute_name'] ?? '')] + $design;
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        if (($_POST['action'] ?? '') === 'remove_logo') {
            Tutor::removeLogo($id);
            flash('Logo removed.');
            redirect('tutor/design.php');
        }
        $form = array_merge($form, array_intersect_key($_POST, $form), ['show_marks' => empty($_POST['show_marks']) ? 0 : 1]);
        // All or nothing: a line too long or a file that is not a picture saves none of it.
        Db::begin();
        try {
            Tutor::setInstitute($id, (string)$form['institute_name']);
            Tutor::saveDesign($id, $form);
            Tutor::setLogo($id, $_FILES['logo'] ?? null);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
        flash('Paper design saved. Every paper you print from now on looks like this.', 'success');
        redirect('tutor/design.php');
    } catch (RuntimeException | InvalidArgumentException $e) {
        $error = error_text($e);
    }
}
tutor_open('Paper design', $tutor, 'design');
?>
<h1 style="margin: 0;">Paper design</h1>
<div class="s-split">
<aside class="s-split-side stick" aria-label="Preview">
    <section class="s-card">
        <div class="s-label">Preview</div>
        <p class="th-note" style="margin: 4px 0 12px;">The top of your paper as it prints. It changes as you fill the form.</p>
        <?= tutor_paper_preview($tutor) ?>
    </section>
</aside>
<div class="s-split-main">
<section class="s-card">
    <?php if ($error): ?><div class="notice notice-error" role="alert"><?= e($error) ?></div><?php endif; ?>
    <form method="post" action="<?= e(url('tutor/design.php')) ?>" enctype="multipart/form-data" id="design-form">
        <?= csrf_field() ?>
        <div class="s-label">Top of the paper</div>
        <div class="t-field"><label for="d-inst">Institute or school name</label><input type="text" id="d-inst" name="institute_name" class="s-input" maxlength="160" placeholder="<?= e((string)$tutor['name']) ?>" value="<?= e((string)$form['institute_name']) ?>" data-pv-in="name"></div>
        <div class="t-field"><label for="d-tag">Line under the name <span class="s-small s-muted">optional: an address, a phone number or a tagline</span></label><input type="text" id="d-tag" name="tagline" class="s-input" maxlength="160" placeholder="Near City Mall, Patna · 98xxxxxx00" value="<?= e((string)$form['tagline']) ?>" data-pv-in="tagline"></div>
        <div class="t-field">
            <label for="d-logo">Logo <span class="s-small s-muted">JPG, PNG or WEBP, up to 1 MB</span></label>
            <input type="file" id="d-logo" name="logo" class="s-input" accept=".jpg,.jpeg,.png,.webp" data-pv-in="logo">
        </div>

        <div class="s-label" style="margin-top: 18px;">Layout</div>
        <div class="t-grid2">
            <fieldset class="t-field tq-seg">
                <legend>Questions in</legend>
                <label><input type="radio" name="columns" value="2" <?= (int)$form['columns'] !== 1 ? 'checked' : '' ?> data-pv-in="columns"><span>Two columns</span></label>
                <label><input type="radio" name="columns" value="1" <?= (int)$form['columns'] === 1 ? 'checked' : '' ?> data-pv-in="columns"><span>One column</span></label>
            </fieldset>
            <fieldset class="t-field tq-seg">
                <legend>Text size</legend>
                <label><input type="radio" name="font" value="normal" <?= $form['font'] !== 'large' ? 'checked' : '' ?> data-pv-in="font"><span>Normal</span></label>
                <label><input type="radio" name="font" value="large" <?= $form['font'] === 'large' ? 'checked' : '' ?> data-pv-in="font"><span>Large</span></label>
            </fieldset>
        </div>
        <div class="t-field"><label for="d-foot">Footer line <span class="s-small s-muted">optional, at the end of every paper</span></label><input type="text" id="d-foot" name="footer" class="s-input" maxlength="160" placeholder="All the best" value="<?= e((string)$form['footer']) ?>" data-pv-in="footer"></div>

        <div class="s-label" style="margin-top: 18px;">New papers start with</div>
        <div class="t-field"><label for="d-ins">Instructions <span class="s-small s-muted">optional, one a line; each paper can still change them</span></label><textarea id="d-ins" name="instructions" class="s-input" rows="4" maxlength="2000" placeholder="Each question carries 4 marks.&#10;1 mark is taken off for a wrong answer."><?= e((string)$form['instructions']) ?></textarea></div>
        <label style="display: flex; gap: 8px; align-items: center; margin-bottom: 14px;"><input type="checkbox" name="show_marks" value="1" <?= !empty($form['show_marks']) ? 'checked' : '' ?>> <span>Print the marks beside each question</span></label>

        <button type="submit" class="s-btn">Save the design</button>
    </form>
    <?php if ($tutor['logo_path']): ?>
        <form method="post" action="<?= e(url('tutor/design.php')) ?>" style="margin-top: 10px;">
            <?= csrf_field() ?><input type="hidden" name="action" value="remove_logo">
            <button type="submit" class="s-btn quiet sm">Remove the logo</button>
        </form>
    <?php endif; ?>
</section>
</div>
</div>
<script>
    (function () {
        // Redraw the preview as the form changes; nothing is saved until Save.
        var form = document.getElementById('design-form'), sheet = document.querySelector('[data-pv="sheet"]');
        if (!form || !sheet) { return; }
        var pv = function (k) { return sheet.querySelector('[data-pv="' + k + '"]'); };
        var fallback = <?= json_encode((string)$tutor['name']) ?>;
        var text = function (k, v, hideEmpty) { var el = pv(k); if (!el) { return; } el.textContent = v; if (hideEmpty) { el.hidden = v === ''; } };
        form.addEventListener('input', function (ev) {
            var t = ev.target, k = t.getAttribute('data-pv-in');
            if (k === 'name') { text('name', t.value.trim() || fallback, false); }
            if (k === 'tagline' || k === 'footer') { text(k, t.value.trim(), true); }
        });
        form.addEventListener('change', function (ev) {
            var t = ev.target, k = t.getAttribute('data-pv-in');
            if (k === 'columns') { sheet.classList.toggle('one', t.value === '1'); }
            if (k === 'font') { sheet.classList.toggle('large', t.value === 'large'); }
            if (k === 'logo' && t.files && t.files[0] && window.URL) {
                var img = pv('logo'); img.src = URL.createObjectURL(t.files[0]); img.hidden = false; pv('nologo').hidden = true;
            }
        });
    })();
</script>
<?php tutor_close(); ?>
