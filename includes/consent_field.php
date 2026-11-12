<?php
/**
 * The agreement part of a form (lib/Consent.php): a one-line notice of
 * what is used and why, the basis of age (18 or older, or under 18 with
 * a parent's or guardian's agreement and their contact), and the box
 * that must be ticked. Nothing is ticked in advance: consent has to be
 * given, not assumed.
 *
 * @param array $errors from Consent::fromPost()
 * @param array $old    the posted values, to keep them after an error
 */
function consent_field(array $errors = [], array $old = []): string
{
    $privacy = '<a href="' . e(url('privacy.php')) . '" target="_blank" rel="noopener">Privacy Policy</a>';
    $terms   = '<a href="' . e(url('terms.php')) . '" target="_blank" rel="noopener">Terms &amp; Conditions</a>';
    $age     = (string)($old['age'] ?? '');
    $err = static fn(string $k): string => isset($errors[$k]) ? '<div class="error">' . e($errors[$k]) . '</div>' : '';
    $radio = static fn(string $v, string $label): string =>
        '<label class="consent-opt"><input type="radio" name="age" value="' . $v . '" required' . ($age === $v ? ' checked' : '') . '> <span>' . $label . '</span></label>';

    return '<fieldset class="consent">'
        . '<legend>Your agreement <span class="req" aria-hidden="true">*</span></legend>'
        . '<p class="consent-note">We use your name, email and mobile only to run your tests and results, and record your IP address and device for security. '
        . 'You can download or delete your data at any time. ' . $privacy . '.</p>'
        . '<div class="consent-ages" role="radiogroup" aria-label="Your age">'
        . $radio('adult', 'I am 18 or older')
        . $radio('guardian', 'I am under 18, and my parent or guardian agrees')
        . '</div>'
        . $err('age')
        . '<div class="consent-guardian" data-guardian>'
        . '<label for="guardian">Parent\'s or guardian\'s email or mobile <span class="opt">(if under 18)</span></label>'
        . '<input type="text" name="guardian" id="guardian" class="form-control" maxlength="160" autocomplete="off" spellcheck="false"'
        . ' value="' . e((string)($old['guardian'] ?? '')) . '">'
        . $err('guardian')
        . '</div>'
        . '<label class="consent-agree"><input type="checkbox" name="agree" value="1" required' . (($old['agree'] ?? '') === '1' ? ' checked' : '') . '>'
        . ' <span>I have read and agree to the ' . $terms . ' and the ' . $privacy
        . ', including the recording of my IP address and device for security. <span class="req">*</span></span></label>'
        . $err('agree')
        . '</fieldset>';
}
