<?php
/**
 * The admission form on the website, as staff set it (lib/Admission.php,
 * decision F85): drawn on admin/control_access.php and on the Forms tab of
 * admin/admission.php, because Control access is the whole institute's
 * page and an admin kept to branches does not open it. Only an admin of
 * every branch opens or closes the form; any admin with the Admission part
 * ticks their own branches' batches (Admission::setPublic() decides).
 */

declare(strict_types=1);

/** May this person change it here at all? */
function admission_public_here(): bool
{
    return Admission::on() && StaffAccess::allows('people.admission');
}

/** The POST with action=admission_public: save, say so, and go back to $back. */
function admission_public_save(array $me, string $back): never
{
    try {
        if (!admission_public_here()) {
            throw new InvalidArgumentException('The admission form is not yours to change.');
        }
        Admission::setPublic($me, Branch::limited($me) ? null : ($_POST['open'] ?? '') === '1', (array)($_POST['batches'] ?? []));
        flash('The admission form is saved.');
    } catch (InvalidArgumentException $e) {
        flash($e->getMessage(), 'error');
    }
    redirect($back);
}

/** The form; $action is the page it posts to (relative, as the page's own forms). */
function admission_public_form(array $me, string $action): void
{
    $switch = !Branch::limited($me);
    $openNow = array_map(static fn($b): int => (int)$b['id'], Admission::openBatches());
    $mine = Admission::batches();
    ?>
    <p style="margin-top: 0; color: var(--text-secondary);">While it is open, anyone can apply on the website's Admission page for a batch ticked here, after proving their email with a code. Forms wait under Admission, Forms from the website.
        <?= $switch ? 'Only an admin of every branch opens or closes it.' : 'An admin of every branch opens or closes it; you tick the batches of your branches.' ?></p>
    <?php if (!Mailer::configured()): ?><div class="notice notice-warn">Email is not set up, so the form stays closed: the applicant's code could not be sent.</div><?php endif; ?>
    <form method="post" action="<?= e($action) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="admission_public">
        <?php if ($switch): ?>
            <label style="display: flex; gap: 8px; align-items: center; margin-bottom: var(--space-3);"><input type="checkbox" name="open" value="1" <?= Admission::publicOn() ? 'checked' : '' ?>> <b>Open the form on the website</b></label>
        <?php else: ?>
            <p><b>The form is <?= Admission::publicOpen() ? 'open' : 'closed' ?>.</b></p>
        <?php endif; ?>
        <?php if (!$mine): ?>
            <p style="color: var(--text-muted);">There is no active batch to tick.</p>
        <?php else: ?>
            <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 6px var(--space-4);">
                <?php foreach ($mine as $b): ?>
                    <label style="display: flex; gap: 8px; align-items: center;"><input type="checkbox" name="batches[]" value="<?= (int)$b['id'] ?>" <?= in_array((int)$b['id'], $openNow, true) ? 'checked' : '' ?>> <?= e((string)$b['name']) ?><?= $b['category'] ? ' <span class="cell-sub">' . e((string)$b['category']) . '</span>' : '' ?></label>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <div style="display: flex; gap: var(--space-3); align-items: center; justify-content: flex-end; margin-top: var(--space-3); flex-wrap: wrap;">
            <?php if (Admission::publicOpen()): ?><a href="<?= e(PublicSite::href('admission')) ?>" target="_blank" rel="noopener">See the form</a><?php endif; ?>
            <button type="submit" class="btn btn-primary">Save</button>
        </div>
    </form>
    <?php
}
