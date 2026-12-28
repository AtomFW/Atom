<?php

/**
 * Texts of the framework itself. An application changes them in its own `resources/lang/pl/atom.php`.
 */

declare(strict_types=1);

return [
    'rule' => [
        'required' => 'To pole jest wymagane',
        'email' => 'Wpisz poprawny adres e-mail',
        'min' => 'Minimalna liczba znaków: {min}',
        'max' => 'Maksymalna liczba znaków: {max}',
        'match' => 'To pole musi być takie samo jak „{match}”',
        'unique' => 'Wpis z taką wartością już istnieje: {field}',
        'int' => 'Wpisz liczbę całkowitą',
        'float' => 'Wpisz liczbę',
        'bool' => 'Wybierz tak lub nie',
        'url' => 'Wpisz poprawny adres strony',
        'regex' => 'Wartość ma niepoprawny format',
        'callback' => 'Wartość jest niepoprawna',
        'in' => 'Tej wartości nie można wybrać',
        'allowed' => 'Tej wartości nie można wybrać',
        'ip' => 'Wpisz poprawny adres IP',
        'uuid' => 'Wpisz poprawny identyfikator UUID',
        'ulid' => 'Wpisz poprawny identyfikator ULID',
        'typeid' => 'Wpisz poprawny identyfikator TypeID',
        'json' => 'Wpisz poprawny JSON',
        'mac' => 'Wpisz poprawny adres MAC',
        'hex_color' => 'Wpisz kolor, na przykład #1a2b3c',
        'slug' => 'Użyj tylko małych liter, cyfr i pojedynczych łączników',
    ],
    'error' => [
        'unauthorized' => 'Klucz jest niepoprawny, wygasł lub został usunięty.',
        'forbidden' => 'Nie masz uprawnień do otwarcia tej strony',
        'foreign_page' => 'Żądanie zostało odrzucone, bo nie wysłano go ze strony tego serwisu. Odśwież stronę i spróbuj ponownie.',
        'foreign_redirect' => 'Przekierowanie zostało odrzucone, bo jego adres prowadzi poza ten serwis.',
        'password' => 'Wpisz ponownie hasło, aby to zrobić.',
        'not_found' => 'Nie znaleziono strony',
        'method' => 'Ten adres nie przyjmuje takiej metody.',
        'too_many' => 'Zbyt wiele żądań. Spróbuj ponownie za chwilę.',
        'server' => 'Coś poszło nie tak. Spróbuj ponownie później.',
    ],
    'login' => [
        'throttled' => 'Zbyt wiele prób. Spróbuj ponownie za {minutes} min.',
        'wrong' => 'Adres e-mail lub hasło jest niepoprawne',
        'inactive' => 'To konto jest nieaktywne',
    ],
    'relative' => [
        'now' => 'przed chwilą',
        'past' => [
            'minute' => ['one' => '{count} minutę temu', 'few' => '{count} minuty temu', 'many' => '{count} minut temu', 'other' => '{count} minuty temu'],
            'hour' => ['one' => '{count} godzinę temu', 'few' => '{count} godziny temu', 'many' => '{count} godzin temu', 'other' => '{count} godziny temu'],
            'day' => ['one' => '{count} dzień temu', 'few' => '{count} dni temu', 'many' => '{count} dni temu', 'other' => '{count} dnia temu'],
            'month' => ['one' => '{count} miesiąc temu', 'few' => '{count} miesiące temu', 'many' => '{count} miesięcy temu', 'other' => '{count} miesiąca temu'],
            'year' => ['one' => '{count} rok temu', 'few' => '{count} lata temu', 'many' => '{count} lat temu', 'other' => '{count} roku temu'],
        ],
        'future' => [
            'minute' => ['one' => 'za {count} minutę', 'few' => 'za {count} minuty', 'many' => 'za {count} minut', 'other' => 'za {count} minuty'],
            'hour' => ['one' => 'za {count} godzinę', 'few' => 'za {count} godziny', 'many' => 'za {count} godzin', 'other' => 'za {count} godziny'],
            'day' => ['one' => 'za {count} dzień', 'few' => 'za {count} dni', 'many' => 'za {count} dni', 'other' => 'za {count} dnia'],
            'month' => ['one' => 'za {count} miesiąc', 'few' => 'za {count} miesiące', 'many' => 'za {count} miesięcy', 'other' => 'za {count} miesiąca'],
            'year' => ['one' => 'za {count} rok', 'few' => 'za {count} lata', 'many' => 'za {count} lat', 'other' => 'za {count} roku'],
        ],
    ],
];
