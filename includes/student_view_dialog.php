<?php
/**
 * The window the eye button on Students and Users opens
 * (assets/js/student-view.js loads admin/student_view.php?part=1 into it),
 * and the eye button itself: sv_eye_button($id, $name) in a table row.
 */
function sv_eye_button(int $id, string $name): string
{
    return '<a class="btn btn-sm sv-eye" href="' . e(url('admin/student_view.php?id=' . $id)) . '" data-view'
        . ' title="View all details" aria-label="View all details of ' . e($name) . '">'
        . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg></a>';
}
?>
<link rel="stylesheet" href="<?= e(asset_url('assets/css/student-view.css')) ?>">
<dialog class="sv-dialog" id="sv-dialog" aria-label="Account details">
    <div class="sv-dialog-bar">
        <span>Account details</span>
        <button type="button" class="btn btn-sm sv-close">Close</button>
    </div>
    <div class="sv-dialog-body" aria-live="polite"></div>
</dialog>
<script src="<?= e(asset_url('assets/js/student-view.js')) ?>"></script>
