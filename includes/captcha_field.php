<?php
/**
 * The CAPTCHA box of a student entry form (lib/Captcha.php): the
 * picture, "New picture", the answer field, and the hidden honeypot.
 * Without JavaScript "New picture" reloads the page; with it, only the
 * picture is fetched again (student/captcha.php).
 *
 * @param string $form  one of Captcha::FORMS
 * @param string $style 'entry' for student-entry.css, 'home' for the homepage hero
 */
function captcha_field(string $form, string $style = 'entry', ?string $error = null): string
{
    // A new answer each time the form is drawn: after a wrong one, and on a reload.
    Captcha::fresh($form);
    $svg = Captcha::svg($form);
    $refresh = '<a href="" class="captcha-new" data-captcha-new="' . e(url('student/captcha.php?f=' . $form)) . '"'
        . ' aria-label="Show a new picture">New picture</a>';
    // A field no person sees or fills; a bot that fills every box fills it.
    $honeypot = '<div class="hp" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>';
    $input = '<input type="text" name="captcha" id="captcha-' . e($form) . '" required maxlength="8" autocomplete="off"'
        . ' autocapitalize="characters" spellcheck="false" inputmode="text" class="' . ($style === 'home' ? '' : 'form-control') . ' captcha-input"'
        . ($style === 'home' ? '' : ' placeholder=" "') . '>';
    $err = $error !== null && $error !== '' ? '<div class="error">' . e($error) . '</div>' : '';
    $pic = '<div class="captcha-pic"><span class="captcha-img">' . $svg . '</span>' . $refresh . '</div>';
    if ($style === 'home') {
        return $honeypot . '<div class="h-field">' . $pic
            . '<label for="captcha-' . e($form) . '">Type the letters in the picture</label>' . $input
            . ($err !== '' ? str_replace('class="error"', 'class="js-err"', $err) : '') . '</div>';
    }
    return $honeypot . $pic . '<div class="form-group">' . $input
        . '<label for="captcha-' . e($form) . '" class="form-label">Type the letters in the picture</label>' . $err . '</div>';
}
