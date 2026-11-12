<?php
/**
 * The detail fields of the student entry pages, one copy each, with the
 * limits lib/Validate.php enforces: data-rule for assets/js/inputs.js,
 * maxlength, the right keyboard on a phone, and the server's message
 * under the field when there is one. Styled by student-entry.css.
 */

function ff_group(string $input, string $name, string $label, ?string $error, string $hint = ''): string
{
    return '<div class="form-group">' . $input
        . '<label for="' . e($name) . '" class="form-label">' . $label . '</label>'
        . ($error !== null && $error !== '' ? '<div class="error js-err" data-for="' . e($name) . '">' . e($error) . '</div>' : '')
        . ($hint !== '' ? '<div class="field-hint">' . e($hint) . '</div>' : '')
        . '</div>';
}

function ff_name(string $value, ?string $error, string $label = 'Full name'): string
{
    return ff_group('<input type="text" name="name" id="name" class="form-control" required placeholder=" "'
        . ' maxlength="' . Validate::NAME_MAX . '" autocomplete="name" autocapitalize="words" data-rule="name"'
        . ' value="' . e($value) . '">', 'name', e($label), $error);
}

function ff_phone(string $value, ?string $error, bool $required = false, string $hint = ''): string
{
    return ff_group('<input type="tel" name="phone" id="phone" class="form-control" placeholder=" "'
        . ($required ? ' required' : '') . ' maxlength="10" inputmode="numeric" pattern="[6-9][0-9]{9}"'
        . ' autocomplete="tel-national" data-rule="phone" value="' . e($value) . '">',
        'phone', 'Mobile number' . ($required ? '' : ' <span class="opt">(optional)</span>'), $error, $hint);
}

function ff_email(string $value, ?string $error, bool $required = true, string $hint = ''): string
{
    return ff_group('<input type="email" name="email" id="email" class="form-control" placeholder=" "'
        . ($required ? ' required' : '') . ' maxlength="160" autocomplete="email" autocapitalize="none"'
        . ' spellcheck="false" data-rule="email" value="' . e($value) . '">',
        'email', 'Email' . ($required ? '' : ' <span class="opt">(optional)</span>'), $error, $hint);
}

function ff_password(string $name, string $label, ?string $error, bool $confirm = false): string
{
    return ff_group('<input type="password" name="' . e($name) . '" id="' . e($name) . '" class="form-control" required placeholder=" "'
        . ' minlength="' . Validate::PASSWORD_MIN . '" maxlength="' . Validate::PASSWORD_MAX . '"'
        . ' autocomplete="new-password" data-rule="' . ($confirm ? 'confirm' : 'password') . '">',
        $name, e($label), $error,
        $confirm ? '' : 'At least ' . Validate::PASSWORD_MIN . ' characters.');
}
