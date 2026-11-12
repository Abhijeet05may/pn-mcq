<?php
/**
 * The CAPTCHA box of a student entry form (lib/Captcha.php): the
 * picture, the reload button, the answer field, and the hidden honeypot.
 * Without JavaScript the reload button reloads the page; with it, only
 * the picture is fetched again (student/captcha.php).
 *
 * @param string $form one of Captcha::FORMS
 */
function captcha_field(string $form, ?string $error = null): string
{
    // A new answer each time the form is drawn: after a wrong one, and on a reload.
    Captcha::fresh($form);
    $svg = Captcha::svg($form);
    // A reload icon (owner's request); its name is read out to screen readers.
    $refresh = '<a href="" class="captcha-new" data-captcha-new="' . e(url('student/captcha.php?f=' . $form)) . '"'
        . ' aria-label="Show a new picture" title="New picture">'
        . '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
        . '<path d="M20 11a8 8 0 1 0-2.3 5.7"/><path d="M20 4v7h-7"/></svg></a>';
    // A field no person sees or fills; a bot that fills every box fills it.
    $honeypot = '<div class="hp" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>';
    // Picture, reload and answer on one line where the card is wide
    // enough; the answer drops below on a narrow phone.
    return $honeypot
        . '<div class="captcha-box">'
        . '<div class="captcha-pic"><span class="captcha-img">' . $svg . '</span>' . $refresh . '</div>'
        . '<div class="form-group captcha-answer">'
        . '<input type="text" name="captcha" id="captcha-' . e($form) . '" required maxlength="8" autocomplete="off"'
        . ' autocapitalize="characters" spellcheck="false" class="form-control captcha-input" placeholder=" ">'
        . '<label for="captcha-' . e($form) . '" class="form-label">Type the letters</label>'
        . '</div>'
        . '</div>'
        . ($error !== null && $error !== '' ? '<div class="error captcha-error">' . e($error) . '</div>' : '');
}
