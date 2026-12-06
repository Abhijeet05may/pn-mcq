<?php
/**
 * A teacher user's own details (lib/Tutor.php): their name, mobile and a line
 * about what they teach. The email is their sign-in and is not changed here.
 * What prints on their papers (institute, logo, layout) is Paper design
 * (tutor/design.php, 1.80.0).
 *
 * 1.84.0: a profile band (who they are, their plan, their papers) over the
 * details form, with the paper preview and the way to their account beside it.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/tutor_shell.php';

$tutor = Tutor::requireTutor();
$id = (int)$tutor['id'];
$form = array_intersect_key($tutor, array_flip(['name', 'phone', 'about']));
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        $form = array_merge($form, array_intersect_key($_POST, $form));
        Tutor::update($id, $form);
        flash('Your details are saved.', 'success');
        redirect('tutor/profile.php');
    } catch (RuntimeException | InvalidArgumentException $e) {
        $error = error_text($e);
    }
}
$access = Tutor::paperAccess($tutor);
$made = count(PrintPaper::listFor(Tutor::who($tutor), 200));
$links = tutor_links($tutor);
$logo = !empty($tutor['logo_path']) ? image_url((string)$tutor['logo_path']) : null;
$initial = mb_strtoupper(mb_substr(trim((string)$tutor['name']) ?: '?', 0, 1));
$planChip = $access['open']
    ? 'Access until ' . date('j M Y', (int)strtotime((string)$access['until']))
    : ($access['free'] ? 'Free plan · ' . (int)$access['per_month'] . ' paper' . ((int)$access['per_month'] === 1 ? '' : 's') . ' a month' : 'No access yet');
// One click adds a subject to "What you teach"; words, never a list kept anywhere.
$subjects = ['Physics', 'Chemistry', 'Maths', 'Biology', 'English', 'Science'];

tutor_open('My profile', $tutor, 'profile');
?>
<section class="tf-band">
    <div class="tf-who">
        <span class="tf-avatar<?= $logo ? ' has-logo' : '' ?>" aria-hidden="true"><?php if ($logo): ?><img src="<?= e((string)$logo) ?>" alt=""><?php else: ?><?= e($initial) ?><?php endif; ?></span>
        <div>
            <p class="th-hi">My profile</p>
            <h1><?= e((string)$tutor['name']) ?></h1>
            <p class="tf-sub"><?= $tutor['institute_name'] ? e((string)$tutor['institute_name']) . ' · ' : '' ?>Teacher account since <?= e(date('j M Y', (int)strtotime((string)$tutor['created_at']))) ?></p>
            <div class="th-chips">
                <span class="th-chip"><?= tutor_icon($access['open'] ? 'key' : 'lock') ?><?= e($planChip) ?></span>
                <span class="th-chip"><?= tutor_icon('papers') ?><?= $made ?> paper<?= $made === 1 ? '' : 's' ?> made</span>
                <?php if ($tutor['about']): ?><span class="th-chip"><?= tutor_icon('profile') ?><?= e(mb_strimwidth((string)$tutor['about'], 0, 60, '…')) ?></span><?php endif; ?>
            </div>
        </div>
    </div>
    <div class="tf-band-go">
        <a class="s-btn" href="<?= e(url('tutor/design.php')) ?>"><?= tutor_icon('design') ?> Paper design</a>
        <a class="s-btn tf-ghost" href="<?= e(url('tutor/settings.php')) ?>"><?= tutor_icon('settings') ?> Settings</a>
    </div>
</section>

<div class="tf-grid">
<section class="s-card tf-form-card">
    <div class="th-card-head"><div class="s-label">Your details</div></div>
    <?php if ($error): ?><div class="notice notice-error" role="alert"><?= e($error) ?></div><?php endif; ?>
    <form method="post" action="<?= e(url('tutor/profile.php')) ?>" id="tf-form">
        <?= csrf_field() ?>
        <div class="t-grid2">
            <div class="t-field"><label for="p-name">Your name</label><input type="text" id="p-name" name="name" class="s-input" maxlength="80" required data-rule="name" autocomplete="name" value="<?= e((string)$form['name']) ?>"></div>
            <div class="t-field"><label for="p-phone">Mobile <span class="s-small s-muted">optional</span></label>
                <div class="tf-prefix"><span aria-hidden="true">+91</span><input type="tel" id="p-phone" name="phone" class="s-input" maxlength="10" inputmode="numeric" data-rule="mobile" autocomplete="tel-national" placeholder="10 digits" value="<?= e((string)$form['phone']) ?>"></div></div>
        </div>
        <div class="t-field"><label for="p-about">What you teach <span class="s-small s-muted">optional</span></label>
            <input type="text" id="p-about" name="about" class="s-input" maxlength="500" placeholder="Physics and Chemistry, Class 11 and 12" value="<?= e((string)$form['about']) ?>">
            <div class="tf-suggest" aria-label="Add a subject">
                <?php foreach ($subjects as $sub): ?><button type="button" class="tf-tag" data-add="<?= e($sub) ?>">+ <?= e($sub) ?></button><?php endforeach; ?>
            </div>
        </div>
        <div class="t-field"><label for="p-email">Email</label>
            <div class="tf-locked"><?= tutor_icon('lock') ?><input type="email" id="p-email" class="s-input" value="<?= e((string)$tutor['email']) ?>" readonly aria-describedby="p-email-note"></div>
            <span class="s-small s-muted" id="p-email-note">Your sign-in: codes come here. To change it, ask the institute.</span>
        </div>
        <div class="tf-actions">
            <span class="s-small s-muted" id="tf-state" aria-live="polite"></span>
            <button type="submit" class="s-btn" id="tf-save">Save changes</button>
        </div>
    </form>
</section>

<aside class="tf-side" aria-label="Your papers and account">
    <section class="s-card">
        <div class="th-card-head"><div class="s-label">On your papers</div><a href="<?= e(url('tutor/design.php')) ?>">Change</a></div>
        <p class="th-note" style="margin: 0 0 12px;">Your institute's name, logo and layout print at the top of every paper.</p>
        <?= tutor_paper_preview($tutor) ?>
    </section>
    <section class="s-card">
        <div class="s-label">Account</div>
        <ul class="tf-links">
            <li><a href="<?= e(url('tutor/settings.php')) ?>#devices"><span class="th-ico"><?= tutor_icon('settings') ?></span><span><b>Devices and sign-ins</b><small>Where you are signed in, with each IP</small></span></a></li>
            <?php if (isset($links['products'])): ?><li><a href="<?= e(url('tutor/products.php')) ?>"><span class="th-ico"><?= tutor_icon('products') ?></span><span><b><?= $access['open'] ? 'Your plan' : 'Buy access' ?></b><small><?= $access['open'] ? 'What you bought and when it ends' : 'Download clean PDFs and make more papers' ?></small></span></a></li><?php endif; ?>
            <li><a href="<?= e(url('tutor/settings.php?download=1')) ?>"><span class="th-ico"><?= tutor_icon('download') ?></span><span><b>Download my data</b><small>A copy of what is kept about you</small></span></a></li>
        </ul>
    </section>
</aside>
</div>
<script>
    (function () {
        // Save stays off until something changes; a subject button adds its word to "What you teach".
        var form = document.getElementById('tf-form'), save = document.getElementById('tf-save'), state = document.getElementById('tf-state');
        if (!form || !save) { return; }
        var fields = ['p-name', 'p-phone', 'p-about'].map(function (i) { return document.getElementById(i); });
        var start = fields.map(function (f) { return f.value; });
        var check = function () {
            var changed = fields.some(function (f, i) { return f.value !== start[i]; });
            save.disabled = !changed;
            state.textContent = changed ? 'You have changes not saved yet.' : '';
        };
        form.addEventListener('input', check);
        form.querySelectorAll('[data-add]').forEach(function (b) {
            b.addEventListener('click', function () {
                var about = document.getElementById('p-about'), word = b.getAttribute('data-add');
                var parts = about.value.split(',').map(function (p) { return p.trim(); }).filter(Boolean);
                if (parts.some(function (p) { return p.toLowerCase() === word.toLowerCase(); })) { return; }
                parts.push(word);
                about.value = parts.join(', ').slice(0, 500);
                check();
                about.focus();
            });
        });
        check();
    })();
</script>
<?php tutor_close(); ?>
