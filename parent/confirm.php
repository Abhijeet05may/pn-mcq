<?php
/**
 * A parent confirms a child who named them (lib/Guardian.php, migration 084).
 *
 * A student who gives a parent's email at sign-up, or on their Profile, makes
 * the link; the parent sees nothing of the child, and gets no alert about
 * them, until they say here that they are the child's parent or guardian and
 * agree for them (kept in consents as context 'parent'). "Not my child" takes
 * the link off, and the account with it when nothing else is left.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/parent_shell.php';

$parent = Guardian::requireParent(true);
$pid = (int)$parent['id'];
$error = null;
$errorFor = 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $sid = (int)($_POST['student'] ?? 0);
    $child = null;
    foreach (Guardian::pending($pid) as $w) {
        if ((int)$w['id'] === $sid) {
            $child = $w;
        }
    }
    try {
        if (!$child) {
            throw new RuntimeException('That student is not waiting for you to confirm.');
        }
        if (($_POST['action'] ?? '') === 'decline') {
            if (!Guardian::decline($pid, $sid)) {
                session_regenerate_id(true);
                flash('Thank you. Nothing about ' . $child['name'] . ' is shown to you, and your email is no longer kept for them.');
                redirect('parent/login.php');
            }
            flash('Thank you. ' . $child['name'] . ' is no longer joined to your account.');
            redirect(Guardian::landing($pid));
        }
        if (($_POST['agree'] ?? '') !== '1') {
            throw new RuntimeException('Please tick the box to confirm that you are ' . $child['name'] . '\'s parent or guardian.');
        }
        Guardian::confirm($pid, $sid, (string)($_POST['relation'] ?? ''), (string)($_POST['name'] ?? ''));
        flash('Thank you. You can now follow ' . $child['name'] . '\'s tests and results here.');
        redirect(Guardian::pending($pid) ? 'parent/confirm.php' : 'parent/index.php?child=' . $sid);
    } catch (RuntimeException $e) {
        $error = error_text($e);
        $errorFor = $sid;
    }
}

$waiting = Guardian::pending($pid);
if (!$waiting) {
    redirect('parent/index.php');
}
$parent = Guardian::find($pid) ?? $parent;
$children = Guardian::children($pid);
$privacy = '<a href="' . e(url('privacy.php')) . '" target="_blank" rel="noopener">Privacy Policy</a>';
$terms = '<a href="' . e(url('terms.php')) . '" target="_blank" rel="noopener">Terms</a>';

parent_open('Confirm your child', $parent, $children, 0, 'confirm');
?>
<div>
    <h1 style="margin: 0;">Confirm your child</h1>
    <p class="s-muted" style="margin: 4px 0 0;">A student gave your email, <?= e((string)$parent['email']) ?>, as their parent's or guardian's. Nothing about them is shown to you until you confirm.</p>
</div>

<?php foreach ($waiting as $w): $sid = (int)$w['id']; ?>
    <section class="s-card" style="display: grid; gap: 12px;">
        <div>
            <div class="s-label">Named you on <?= e(date('j M Y', (int)strtotime((string)$w['created_at']))) ?></div>
            <h2 style="margin: 4px 0 0;"><?= e((string)$w['name']) ?></h2>
        </div>
        <?php if ($error !== null && $errorFor === $sid): ?>
            <div class="notice notice-error" role="alert"><?= e($error) ?></div>
        <?php endif; ?>
        <form method="post" action="<?= e(url('parent/confirm.php')) ?>" style="display: grid; gap: 12px;">
            <?= csrf_field() ?>
            <input type="hidden" name="student" value="<?= $sid ?>">
            <input type="hidden" name="action" value="confirm">
            <div style="display: grid; gap: 12px; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));">
                <label style="display: grid; gap: 4px;"><span class="s-small">Your name</span>
                    <input type="text" name="name" class="s-input" required maxlength="<?= Validate::NAME_MAX ?>" autocomplete="name" data-rule="name"
                           value="<?= e($errorFor === $sid ? (string)($_POST['name'] ?? '') : (str_starts_with((string)$parent['name'], 'Parent of ') ? '' : (string)$parent['name'])) ?>"></label>
                <label style="display: grid; gap: 4px;"><span class="s-small">You are their</span>
                    <select name="relation" class="s-select">
                        <?php foreach (Guardian::RELATIONS as $k => $label): ?>
                            <option value="<?= e($k) ?>" <?= ($errorFor === $sid ? ($_POST['relation'] ?? '') : 'guardian') === $k ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select></label>
            </div>
            <label style="display: flex; gap: 8px; align-items: flex-start; line-height: 1.45;">
                <input type="checkbox" name="agree" value="1" required style="margin-top: 3px; width: 18px; height: 18px; flex: none;">
                <span>I am <?= e((string)$w['name']) ?>'s parent or lawful guardian. For them I agree to the <?= $terms ?> and the <?= $privacy ?>, and to their tests and results being shown to me here.</span>
            </label>
            <div><button type="submit" class="s-btn">Yes, this is my child</button></div>
        </form>
        <form method="post" action="<?= e(url('parent/confirm.php')) ?>" onsubmit="return confirm('Take <?= e(addslashes((string)$w['name'])) ?> off your email?');">
            <?= csrf_field() ?>
            <input type="hidden" name="student" value="<?= $sid ?>">
            <input type="hidden" name="action" value="decline">
            <button type="submit" class="s-btn quiet">Not my child</button>
            <span class="s-small s-muted" style="display: block; margin-top: 6px;">Nothing about them is shown to you, and you are not emailed about them again.</span>
        </form>
    </section>
<?php endforeach; ?>
<?php parent_close(); ?>
