<?php
/**
 * The Profile's Parent tab (lib/Guardian.php, migration 084): the parents
 * who may follow this student, whether each has confirmed, and adding or
 * taking off one the student named. One the institute added is shown, never
 * taken off here. Drawn inside student/profile.php, which handles the posts.
 *
 * Expects $studentId.
 */

$myParents = Guardian::forStudent($studentId);
$gave = Consent::guardianOf($studentId);
?>
    <section class="pf-panel pf-one" id="pf-parent" role="tabpanel" aria-label="Parent">
        <section class="s-card" id="my-parent" style="display: flex; flex-direction: column; gap: 12px;">
            <h2 style="margin: 0;">Parent sign-in</h2>
            <p class="s-small" style="margin: 0;">A parent or guardian you add signs in at <a href="<?= e(url('parent/login.php')) ?>">the parent sign-in page</a>
                with their email and a code we send them; there is no password. Once they confirm they are your parent, they see your tests and results,
                and your attendance, classes and homework if you are in a batch.</p>
            <?php if ($myParents): ?>
                <ul class="s-list">
                    <?php foreach ($myParents as $p): $mine = ($p['source'] ?? 'staff') === 'student'; ?>
                        <li style="align-items: center;">
                            <span>
                                <b><?= e($p['confirmed_at'] !== null ? (string)$p['name'] : Guardian::maskEmail((string)$p['email'])) ?></b>
                                <span class="s-small s-muted" style="display: block;">
                                    <?= $p['confirmed_at'] !== null ? e(Guardian::maskEmail((string)$p['email'])) . ' · confirmed' : 'Waiting for them to sign in and confirm' ?>
                                    · <?= $mine ? 'added by you' : 'added by the institute' ?>
                                </span>
                            </span>
                            <?php if ($mine): ?>
                                <form method="post" action="<?= e(url('student/profile.php')) ?>#parent" onsubmit="return confirm('Take this parent off? They will no longer see your tests and results.');">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="parent_remove">
                                    <input type="hidden" name="parent_id" value="<?= (int)$p['id'] ?>">
                                    <button type="submit" class="s-btn quiet sm">Take off</button>
                                </form>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php elseif ($gave['phone'] !== null && $gave['email'] === null): ?>
                <div class="s-note warn">When you agreed, you gave your parent's mobile number. Parents sign in with an email, so add their email here for them to follow your results.</div>
            <?php endif; ?>
        </section>
        <form method="post" action="<?= e(url('student/profile.php')) ?>#parent" class="s-card" style="display: flex; flex-direction: column; gap: 12px;">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="parent_add">
            <h2 style="margin: 0;">Add a parent</h2>
            <div class="s-field">
                <label for="pa-email">Parent's or guardian's email</label>
                <input type="email" id="pa-email" name="email" class="s-input" required maxlength="160" autocomplete="off" spellcheck="false" data-rule="email"
                       value="<?= e((string)($_POST['action'] ?? '') === 'parent_add' ? (string)($_POST['email'] ?? '') : '') ?>">
            </div>
            <div class="s-field">
                <label for="pa-phone">Their mobile <span class="s-small s-muted">(optional)</span></label>
                <input type="tel" id="pa-phone" name="phone" class="s-input" maxlength="10" inputmode="numeric" pattern="[6-9][0-9]{9}" data-rule="phone"
                       value="<?= e((string)($_POST['action'] ?? '') === 'parent_add' ? (string)($_POST['phone'] ?? '') : (string)($gave['phone'] ?? '')) ?>">
            </div>
            <p class="s-small s-muted" style="margin: 0;">We email them how to sign in. They see nothing until they confirm they are your parent or guardian.</p>
            <button type="submit" class="s-btn">Add parent</button>
        </form>
    </section>
