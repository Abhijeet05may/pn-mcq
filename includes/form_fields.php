<?php
/**
 * The detail fields of the student entry pages, one copy each, with the
 * limits lib/Validate.php enforces: data-rule for assets/js/inputs.js,
 * maxlength, the right keyboard on a phone, and the server's message
 * under the field when there is one. Styled by student-entry.css.
 */

/** A small line icon for a field (stroke in currentColor), or ''. */
function ff_icon(string $name): string
{
    $paths = [
        'user'  => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
        'mail'  => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
        'phone' => '<rect x="6" y="2" width="12" height="20" rx="2.5"/><path d="M11 18h2"/>',
        'lock'  => '<rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
        'id'    => '<rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="9" cy="12" r="2.5"/><path d="M14 10h4M14 14h4"/>',
        'key'   => '<circle cx="8" cy="15" r="4"/><path d="m11 12 9-9M17 6l3 3M15 8l2 2"/>',
    ];
    if (!isset($paths[$name])) {
        return '';
    }
    return '<span class="fc-icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor"'
        . ' stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" focusable="false">' . $paths[$name] . '</svg></span>';
}

/**
 * One field: the input, its icon, its label, the server's message and a
 * hint. $after goes right after the input (the show-password button).
 */
function ff_group(string $input, string $name, string $label, ?string $error, string $hint = '', string $icon = '', string $after = ''): string
{
    return '<div class="form-group' . ($icon !== '' ? ' has-icon' : '') . ($after !== '' ? ' has-after' : '') . '">'
        . $input . ff_icon($icon) . $after
        . '<label for="' . e($name) . '" class="form-label">' . $label . '</label>'
        . ($error !== null && $error !== '' ? '<div class="error js-err" data-for="' . e($name) . '">' . e($error) . '</div>' : '')
        . ($hint !== '' ? '<div class="field-hint">' . e($hint) . '</div>' : '')
        . '</div>';
}

/** The eye button that shows a password; only drawn with JavaScript on. */
function ff_eye(string $for): string
{
    return '<button type="button" class="fc-eye" data-eye="' . e($for) . '" aria-label="Show password" aria-pressed="false">'
        . '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"'
        . ' stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/>'
        . '<circle cx="12" cy="12" r="3"/><path class="eye-slash" d="M4 4l16 16"/></svg></button>';
}

function ff_name(string $value, ?string $error, string $label = 'Full name'): string
{
    return ff_group('<input type="text" name="name" id="name" class="form-control" required placeholder=" "'
        . ' maxlength="' . Validate::NAME_MAX . '" autocomplete="name" autocapitalize="words" data-rule="name"'
        . ' value="' . e($value) . '">', 'name', e($label), $error, '', 'user');
}

function ff_phone(string $value, ?string $error, bool $required = false, string $hint = ''): string
{
    return ff_group('<input type="tel" name="phone" id="phone" class="form-control" placeholder=" "'
        . ($required ? ' required' : '') . ' maxlength="10" inputmode="numeric" pattern="[6-9][0-9]{9}"'
        . ' autocomplete="tel-national" data-rule="phone" value="' . e($value) . '">',
        'phone', 'Mobile number' . ($required ? '' : ' <span class="opt">(optional)</span>'), $error, $hint, 'phone');
}

function ff_email(string $value, ?string $error, bool $required = true, string $hint = ''): string
{
    return ff_group('<input type="email" name="email" id="email" class="form-control" placeholder=" "'
        . ($required ? ' required' : '') . ' maxlength="160" autocomplete="email" autocapitalize="none"'
        . ' spellcheck="false" data-rule="email" value="' . e($value) . '">',
        'email', 'Email' . ($required ? '' : ' <span class="opt">(optional)</span>'), $error, $hint, 'mail');
}

/**
 * A new password (with a strength bar) or its confirmation. The bar is a
 * guide only; the rule is Validate::password().
 */
function ff_password(string $name, string $label, ?string $error, bool $confirm = false): string
{
    $meter = $confirm ? '' : '<div class="pw-meter" data-meter="' . e($name) . '" data-score="0" aria-live="polite">'
        . '<span class="pw-bars" aria-hidden="true"><i></i><i></i><i></i><i></i></span><span class="pw-text"></span></div>';
    $input = '<input type="password" name="' . e($name) . '" id="' . e($name) . '" class="form-control" required placeholder=" "'
        . ' minlength="' . Validate::PASSWORD_MIN . '" maxlength="' . Validate::PASSWORD_MAX . '"'
        . ' autocomplete="new-password" data-rule="' . ($confirm ? 'confirm' : 'password') . '">';
    $html = ff_group($input, $name, e($label), $error,
        $confirm ? '' : 'At least ' . Validate::PASSWORD_MIN . ' characters.', 'lock', ff_eye($name));
    // The bar sits under the field, before the hint.
    return $meter === '' ? $html : preg_replace('/(<div class="field-hint">)/', $meter . '$1', $html, 1);
}

/** The sign-in pair: roll number or email, and the current password. */
function ff_login(string $value, string $label, bool $emailOnly): string
{
    return ff_group('<input type="' . ($emailOnly ? 'email' : 'text') . '" name="roll_no" id="roll_no" class="form-control" required placeholder=" "'
            . ' autocomplete="username" autocapitalize="none" spellcheck="false" value="' . e($value) . '">',
            'roll_no', e($label), null, '', $emailOnly ? 'mail' : 'id')
        . ff_group('<input type="password" name="password" id="password" class="form-control" required placeholder=" " autocomplete="current-password">',
            'password', 'Password', null, '', 'lock', ff_eye('password'));
}
