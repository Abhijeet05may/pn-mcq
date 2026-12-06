<?php
/**
 * A teacher user's Paper design (1.80.0, lib/Tutor.php): the institute's
 * name and logo printed at the top of every paper, a line under the name, a
 * footer line, one or two columns, the font size, and the instructions and
 * marks setting new papers start with. Apart from My profile, which is about
 * the person.
 *
 * 1.85.0: four numbered parts beside a whole sample page that redraws as the
 * form changes (logo, name, line, instructions, columns, text size, marks,
 * footer), picture choices for the layout, ready instruction lines, and a
 * save bar that shows once something changed.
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
            flash('Logo removed.', 'success');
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
$logo = !empty($tutor['logo_path']) ? image_url((string)$tutor['logo_path']) : null;
$shownName = (string)($form['institute_name'] !== '' ? $form['institute_name'] : $tutor['name']);
$insLines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string)$form['instructions']) ?: [])));
// Lines a teacher often wants; one press adds one to the instructions.
$readyLines = ['Each question carries 4 marks.', '1 mark is taken off for a wrong answer.', 'Calculators are not allowed.',
    'Use a blue or black pen.', 'Write your roll number on every page.', 'All questions are compulsory.'];

tutor_open('Paper design', $tutor, 'design');
?>
<div class="td-head">
    <div>
        <h1 style="margin: 0;">Paper design</h1>
        <p class="th-note" style="margin: 4px 0 0;">How every paper you print or save as PDF looks. The sample page beside the form shows it as you go.</p>
    </div>
    <a class="s-btn quiet sm td-to-preview" href="#td-preview">See the preview</a>
</div>
<?php if ($error): ?><div class="notice notice-error" role="alert"><?= e($error) ?></div><?php endif; ?>

<?php /* "Remove" sits in the logo box but posts this form of its own (no form inside a form). */ ?>
<form method="post" action="<?= e(url('tutor/design.php')) ?>" id="td-rm-logo" hidden><?= csrf_field() ?><input type="hidden" name="action" value="remove_logo"></form>
<div class="td-grid">
<form method="post" action="<?= e(url('tutor/design.php')) ?>" enctype="multipart/form-data" id="design-form" class="td-form">
    <?= csrf_field() ?>

    <section class="s-card td-part">
        <div class="td-part-head"><span class="td-n">1</span><div><b>Top of the paper</b><span>Your institute, a line under it, and your logo.</span></div></div>
        <div class="t-field"><label for="d-inst">Institute or school name</label><input type="text" id="d-inst" name="institute_name" class="s-input" maxlength="160" placeholder="<?= e((string)$tutor['name']) ?>" value="<?= e((string)$form['institute_name']) ?>" data-pv-in="name"></div>
        <div class="t-field"><label for="d-tag">Line under the name <span class="s-small s-muted">optional: an address, a phone number or a tagline</span></label><input type="text" id="d-tag" name="tagline" class="s-input" maxlength="160" placeholder="Near City Mall, Patna · 98xxxxxx00" value="<?= e((string)$form['tagline']) ?>" data-pv-in="tagline"></div>
        <div class="t-field">
            <span class="td-label">Logo <span class="s-small s-muted">JPG, PNG or WEBP, up to 1 MB</span></span>
            <div class="td-logo">
                <span class="td-logo-box" id="td-logo-box"><?php if ($logo): ?><img src="<?= e((string)$logo) ?>" alt="Your logo"><?php else: ?><span>No logo</span><?php endif; ?></span>
                <div class="td-logo-go">
                    <label class="s-btn quiet sm td-file"><input type="file" name="logo" accept=".jpg,.jpeg,.png,.webp" data-pv-in="logo"><?= tutor_icon('plus') ?> <?= $logo ? 'Change logo' : 'Choose logo' ?></label>
                    <?php if ($logo): ?><button type="submit" form="td-rm-logo" class="s-btn quiet sm td-remove">Remove</button><?php endif; ?>
                    <span class="s-small s-muted" id="td-file-name"></span>
                </div>
            </div>
        </div>
    </section>

    <section class="s-card td-part">
        <div class="td-part-head"><span class="td-n">2</span><div><b>Layout</b><span>How the questions sit on the page.</span></div></div>
        <fieldset class="td-choices">
            <legend class="td-label">Questions in</legend>
            <label class="td-choice"><input type="radio" name="columns" value="2" <?= (int)$form['columns'] !== 1 ? 'checked' : '' ?> data-pv-in="columns">
                <span><i class="td-mini two" aria-hidden="true"><em></em><em></em></i><b>Two columns</b><small>More on a page</small></span></label>
            <label class="td-choice"><input type="radio" name="columns" value="1" <?= (int)$form['columns'] === 1 ? 'checked' : '' ?> data-pv-in="columns">
                <span><i class="td-mini one" aria-hidden="true"><em></em></i><b>One column</b><small>Room for long questions</small></span></label>
        </fieldset>
        <fieldset class="td-choices">
            <legend class="td-label">Text size</legend>
            <label class="td-choice"><input type="radio" name="font" value="normal" <?= $form['font'] !== 'large' ? 'checked' : '' ?> data-pv-in="font">
                <span><i class="td-aa" aria-hidden="true">Aa</i><b>Normal</b><small>As most papers</small></span></label>
            <label class="td-choice"><input type="radio" name="font" value="large" <?= $form['font'] === 'large' ? 'checked' : '' ?> data-pv-in="font">
                <span><i class="td-aa big" aria-hidden="true">Aa</i><b>Large</b><small>Easier to read</small></span></label>
        </fieldset>
    </section>

    <section class="s-card td-part">
        <div class="td-part-head"><span class="td-n">3</span><div><b>Foot of the paper</b><span>A line at the end of every paper.</span></div></div>
        <div class="t-field" style="margin-bottom: 0;"><label for="d-foot">Footer line <span class="s-small s-muted">optional</span></label><input type="text" id="d-foot" name="footer" class="s-input" maxlength="160" placeholder="All the best" value="<?= e((string)$form['footer']) ?>" data-pv-in="footer"></div>
    </section>

    <section class="s-card td-part">
        <div class="td-part-head"><span class="td-n">4</span><div><b>New papers start with</b><span>Each paper can still change these.</span></div></div>
        <div class="t-field"><label for="d-ins">Instructions <span class="s-small s-muted">one a line</span></label>
            <textarea id="d-ins" name="instructions" class="s-input" rows="4" maxlength="2000" placeholder="Each question carries 4 marks." data-pv-in="instructions"><?= e((string)$form['instructions']) ?></textarea>
            <div class="tf-suggest" aria-label="Add a ready line">
                <?php foreach ($readyLines as $line): ?><button type="button" class="tf-tag" data-line="<?= e($line) ?>">+ <?= e($line) ?></button><?php endforeach; ?>
            </div>
        </div>
        <label class="td-switch"><input type="checkbox" name="show_marks" value="1" <?= !empty($form['show_marks']) ? 'checked' : '' ?> data-pv-in="marks"><span aria-hidden="true"></span><b>Print the marks beside each question</b></label>
    </section>

    <div class="td-savebar" id="td-savebar">
        <span class="td-dirty" id="td-dirty">You have changes not saved yet.</span>
        <button type="button" class="s-btn quiet sm" id="td-discard">Discard</button>
        <button type="submit" class="s-btn">Save the design</button>
    </div>
</form>

<aside class="td-side" id="td-preview" aria-label="Preview">
    <div class="td-side-head"><span class="s-label" style="margin: 0;">Preview</span><span class="s-small s-muted">A sample page, as it prints</span></div>
    <div class="td-sheet<?= (int)$form['columns'] === 1 ? ' one' : '' ?><?= $form['font'] === 'large' ? ' large' : '' ?><?= empty($form['show_marks']) ? ' nomarks' : '' ?>" id="td-sheet" role="img" aria-label="A sample page of your paper">
        <div class="td-top">
            <img src="<?= e((string)$logo) ?>" alt="" id="pv-logo"<?= $logo ? '' : ' hidden' ?>>
            <div class="td-inst" id="pv-name"><?= e($shownName) ?></div>
            <div class="td-tag" id="pv-tagline"<?= $form['tagline'] === '' ? ' hidden' : '' ?>><?= e((string)$form['tagline']) ?></div>
            <div class="td-title">DPP 07: Laws of motion</div>
            <div class="td-meta"><span>DPP · Set A</span><span>2 questions · Time: 30 min<span class="td-mk"> · Maximum marks: 8</span></span></div>
        </div>
        <div class="td-who"><span>Name:</span><span>Roll no.:</span><span>Batch:</span></div>
        <ol class="td-ins" id="pv-ins"<?= $insLines ? '' : ' hidden' ?>><?php foreach ($insLines as $l): ?><li><?= e($l) ?></li><?php endforeach; ?></ol>
        <div class="td-cols">
            <div class="td-q"><b>1.</b><div>A body of mass 2 kg moves at 3 m/s. Its kinetic energy is <span class="td-mk">[4]</span>
                <div class="td-opts"><span>(a) 6 J</span><span>(b) 9 J</span><span>(c) 12 J</span><span>(d) 18 J</span></div></div></div>
            <div class="td-q"><b>2.</b><div>Which of these is the unit of electric charge? <span class="td-mk">[4]</span>
                <div class="td-opts"><span>(a) ampere</span><span>(b) coulomb</span><span>(c) volt</span><span>(d) ohm</span></div></div></div>
        </div>
        <div class="td-foot" id="pv-footer"<?= $form['footer'] === '' ? ' hidden' : '' ?>><?= e((string)$form['footer']) ?></div>
        <div class="td-lic"><?= e($shownName) ?> · Licensed to <?= e((string)$tutor['name']) ?> by <?= e(brand_name()) ?></div>
    </div>
    <p class="s-small s-muted" style="margin: 8px 0 0;">The sample questions are only to show the look; your papers carry your own.</p>
</aside>
</div>
<script>
    (function () {
        // The sample page follows the form; nothing is saved until Save.
        var form = document.getElementById('design-form'), sheet = document.getElementById('td-sheet');
        if (!form || !sheet) { return; }
        var $ = function (id) { return document.getElementById(id); };
        var fallback = <?= json_encode((string)$tutor['name']) ?>;
        var bar = $('td-savebar'), start = new FormData(form), startLogo = $('td-logo-box').innerHTML;
        var serial = function (fd) { var out = []; fd.forEach(function (v, k) { if (k !== 'logo' && k !== '_csrf') { out.push(k + '=' + v); } }); return out.sort().join('&'); };
        var startKey = serial(start);
        var text = function (id, v) { var el = $(id); el.textContent = v; el.hidden = v === ''; };
        var draw = function () {
            var name = $('d-inst').value.trim() || fallback;
            $('pv-name').textContent = name;
            text('pv-tagline', $('d-tag').value.trim());
            text('pv-footer', $('d-foot').value.trim());
            var lines = $('d-ins').value.split(/\r?\n/).map(function (l) { return l.trim(); }).filter(Boolean), ol = $('pv-ins');
            ol.innerHTML = '';
            lines.forEach(function (l) { var li = document.createElement('li'); li.textContent = l; ol.appendChild(li); });
            ol.hidden = !lines.length;
            sheet.classList.toggle('one', form.querySelector('input[name=columns]:checked').value === '1');
            sheet.classList.toggle('large', form.querySelector('input[name=font]:checked').value === 'large');
            sheet.classList.toggle('nomarks', !form.querySelector('input[name=show_marks]').checked);
            var file = form.querySelector('input[name=logo]').files[0];
            var dirty = serial(new FormData(form)) !== startKey || !!file;
            bar.classList.toggle('on', dirty);
        };
        form.addEventListener('input', draw);
        form.addEventListener('change', function (ev) {
            if (ev.target.name === 'logo' && ev.target.files && ev.target.files[0] && window.URL) {
                var url = URL.createObjectURL(ev.target.files[0]);
                $('pv-logo').src = url; $('pv-logo').hidden = false;
                $('td-logo-box').innerHTML = '<img src="' + url + '" alt="The new logo">';
                $('td-file-name').textContent = ev.target.files[0].name;
            }
            draw();
        });
        form.querySelectorAll('[data-line]').forEach(function (b) {
            b.addEventListener('click', function () {
                var box = $('d-ins'), line = b.getAttribute('data-line');
                var lines = box.value.split(/\r?\n/).map(function (l) { return l.trim(); }).filter(Boolean);
                if (lines.indexOf(line) !== -1) { return; }
                lines.push(line);
                box.value = lines.join('\n').slice(0, 2000);
                draw();
            });
        });
        $('td-discard').addEventListener('click', function () {
            form.reset();
            $('td-logo-box').innerHTML = startLogo;
            $('td-file-name').textContent = '';
            var orig = <?= json_encode((string)$logo) ?>;
            $('pv-logo').src = orig; $('pv-logo').hidden = !orig;
            draw();
        });
        bar.classList.add('js');
        draw();
    })();
</script>
<?php tutor_close(); ?>
