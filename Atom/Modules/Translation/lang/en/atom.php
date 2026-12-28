<?php

/**
 * Texts of the framework itself. An application changes them in its own `resources/lang/en/atom.php`.
 */

declare(strict_types=1);

return [
    'rule' => [
        'required' => 'This field is required',
        'email' => 'This field must be a valid e-mail address',
        'min' => 'This field needs at least {min} characters',
        'max' => 'This field may have up to {max} characters',
        'match' => 'This field must be the same as "{match}"',
        'unique' => 'A record with this value already exists: {field}',
        'int' => 'This field must be a whole number',
        'float' => 'This field must be a number',
        'bool' => 'This field must be yes or no',
        'url' => 'This field must be a valid web address',
        'regex' => 'This field has a wrong format',
        'callback' => 'This value is not correct',
        'in' => 'The chosen value is not allowed',
        'allowed' => 'The chosen value is not allowed',
        'ip' => 'This field must be a valid IP address',
        'uuid' => 'This field must be a valid UUID',
        'ulid' => 'This field must be a valid ULID',
        'typeid' => 'This field must be a valid TypeID',
        'json' => 'This field must be valid JSON',
        'mac' => 'This field must be a valid MAC address',
        'hex_color' => 'This field must be a colour, for example #1a2b3c',
        'slug' => 'This field may have only small letters, digits and single hyphens',
    ],
    'error' => [
        'unauthorized' => 'The key is wrong, ended or was removed.',
        'forbidden' => 'You do not have permission to open this page',
        'foreign_page' => 'The request was refused, because it was not sent from a page of this site. Reload the page and try again.',
        'foreign_redirect' => 'The redirect was refused, because its address leads outside this site.',
        'password' => 'Type your password again to do this.',
        'not_found' => 'The page was not found',
        'method' => 'This address does not accept this method.',
        'too_many' => 'Too many requests. Try again in a moment.',
        'server' => 'Something went wrong. Try again later.',
    ],
    'login' => [
        'throttled' => 'Too many attempts. Try again in {minutes} min.',
        'wrong' => 'The e-mail address or password is incorrect',
        'inactive' => 'This account is not active',
    ],
    'relative' => [
        'now' => 'just now',
        'past' => [
            'minute' => ['one' => '{count} minute ago', 'other' => '{count} minutes ago'],
            'hour' => ['one' => '{count} hour ago', 'other' => '{count} hours ago'],
            'day' => ['one' => '{count} day ago', 'other' => '{count} days ago'],
            'month' => ['one' => '{count} month ago', 'other' => '{count} months ago'],
            'year' => ['one' => '{count} year ago', 'other' => '{count} years ago'],
        ],
        'future' => [
            'minute' => ['one' => 'in {count} minute', 'other' => 'in {count} minutes'],
            'hour' => ['one' => 'in {count} hour', 'other' => 'in {count} hours'],
            'day' => ['one' => 'in {count} day', 'other' => 'in {count} days'],
            'month' => ['one' => 'in {count} month', 'other' => 'in {count} months'],
            'year' => ['one' => 'in {count} year', 'other' => 'in {count} years'],
        ],
    ],
];
