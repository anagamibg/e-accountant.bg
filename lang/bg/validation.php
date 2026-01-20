<?php

/*
|--------------------------------------------------------------------------
| Validation messages
|--------------------------------------------------------------------------
|
| Laravel ships English only, so a Bulgarian form used to answer in English
| the moment anything was wrong. Keys that are missing here still fall back to
| the framework's own file, so this covers the rules the portal actually uses
| rather than all hundred and something of them.
|
*/

return [
    'accepted' => 'Полето :attribute трябва да бъде прието.',
    'active_url' => 'Полето :attribute не е валиден URL адрес.',
    'after' => 'Полето :attribute трябва да бъде дата след :date.',
    'after_or_equal' => 'Полето :attribute трябва да бъде дата след или равна на :date.',
    'alpha' => 'Полето :attribute може да съдържа само букви.',
    'alpha_dash' => 'Полето :attribute може да съдържа само букви, цифри, тире и долна черта.',
    'alpha_num' => 'Полето :attribute може да съдържа само букви и цифри.',
    'array' => 'Полето :attribute трябва да бъде списък.',
    'before' => 'Полето :attribute трябва да бъде дата преди :date.',
    'before_or_equal' => 'Полето :attribute трябва да бъде дата преди или равна на :date.',
    'between' => [
        'array' => 'Полето :attribute трябва да съдържа между :min и :max елемента.',
        'file' => 'Файлът :attribute трябва да бъде между :min и :max килобайта.',
        'numeric' => 'Полето :attribute трябва да бъде между :min и :max.',
        'string' => 'Полето :attribute трябва да бъде между :min и :max знака.',
    ],
    'boolean' => 'Полето :attribute трябва да бъде да или не.',
    'confirmed' => 'Потвърждението на :attribute не съвпада.',
    'current_password' => 'Паролата е грешна.',
    'date' => 'Полето :attribute не е валидна дата.',
    'date_equals' => 'Полето :attribute трябва да бъде дата, равна на :date.',
    'date_format' => 'Полето :attribute не отговаря на формат :format.',
    'declined' => 'Полето :attribute трябва да бъде отказано.',
    'different' => 'Полетата :attribute и :other трябва да са различни.',
    'digits' => 'Полето :attribute трябва да съдържа :digits цифри.',
    'digits_between' => 'Полето :attribute трябва да съдържа между :min и :max цифри.',
    'email' => 'Полето :attribute трябва да бъде валиден имейл адрес.',
    'ends_with' => 'Полето :attribute трябва да завършва с едно от следните: :values.',
    'exists' => 'Избраната стойност за :attribute не съществува.',
    'file' => 'Полето :attribute трябва да бъде файл.',
    'filled' => 'Полето :attribute трябва да бъде попълнено.',
    'gt' => [
        'array' => 'Полето :attribute трябва да съдържа повече от :value елемента.',
        'file' => 'Файлът :attribute трябва да бъде по-голям от :value килобайта.',
        'numeric' => 'Полето :attribute трябва да бъде по-голямо от :value.',
        'string' => 'Полето :attribute трябва да бъде по-дълго от :value знака.',
    ],
    'gte' => [
        'array' => 'Полето :attribute трябва да съдържа поне :value елемента.',
        'file' => 'Файлът :attribute трябва да бъде поне :value килобайта.',
        'numeric' => 'Полето :attribute трябва да бъде поне :value.',
        'string' => 'Полето :attribute трябва да бъде поне :value знака.',
    ],
    'image' => 'Полето :attribute трябва да бъде изображение.',
    'in' => 'Избраната стойност за :attribute не е валидна.',
    'integer' => 'Полето :attribute трябва да бъде цяло число.',
    'ip' => 'Полето :attribute трябва да бъде валиден IP адрес.',
    'json' => 'Полето :attribute трябва да бъде валиден JSON.',
    'lt' => [
        'array' => 'Полето :attribute трябва да съдържа по-малко от :value елемента.',
        'file' => 'Файлът :attribute трябва да бъде по-малък от :value килобайта.',
        'numeric' => 'Полето :attribute трябва да бъде по-малко от :value.',
        'string' => 'Полето :attribute трябва да бъде по-късо от :value знака.',
    ],
    'lte' => [
        'array' => 'Полето :attribute трябва да съдържа най-много :value елемента.',
        'file' => 'Файлът :attribute трябва да бъде най-много :value килобайта.',
        'numeric' => 'Полето :attribute трябва да бъде най-много :value.',
        'string' => 'Полето :attribute трябва да бъде най-много :value знака.',
    ],
    'max' => [
        'array' => 'Полето :attribute не може да съдържа повече от :max елемента.',
        'file' => 'Файлът :attribute не може да бъде по-голям от :max килобайта.',
        'numeric' => 'Полето :attribute не може да бъде по-голямо от :max.',
        'string' => 'Полето :attribute не може да бъде по-дълго от :max знака.',
    ],
    'mimes' => 'Полето :attribute трябва да бъде файл от тип: :values.',
    'mimetypes' => 'Полето :attribute трябва да бъде файл от тип: :values.',
    'min' => [
        'array' => 'Полето :attribute трябва да съдържа поне :min елемента.',
        'file' => 'Файлът :attribute трябва да бъде поне :min килобайта.',
        'numeric' => 'Полето :attribute трябва да бъде поне :min.',
        'string' => 'Полето :attribute трябва да бъде поне :min знака.',
    ],
    'not_in' => 'Избраната стойност за :attribute не е валидна.',
    'not_regex' => 'Форматът на :attribute не е валиден.',
    'numeric' => 'Полето :attribute трябва да бъде число.',
    'password' => [
        'letters' => 'Полето :attribute трябва да съдържа поне една буква.',
        'mixed' => 'Полето :attribute трябва да съдържа поне една главна и една малка буква.',
        'numbers' => 'Полето :attribute трябва да съдържа поне една цифра.',
        'symbols' => 'Полето :attribute трябва да съдържа поне един специален знак.',
        'uncompromised' => 'Тази парола е изтичала при пробив в друг сайт. Изберете друга.',
    ],
    'present' => 'Полето :attribute трябва да присъства.',
    'prohibited' => 'Полето :attribute е забранено.',
    'regex' => 'Форматът на :attribute не е валиден.',
    'required' => 'Полето :attribute е задължително.',
    'required_if' => 'Полето :attribute е задължително, когато :other е :value.',
    'required_with' => 'Полето :attribute е задължително, когато :values е попълнено.',
    'required_without' => 'Полето :attribute е задължително, когато :values не е попълнено.',
    'same' => 'Полетата :attribute и :other трябва да съвпадат.',
    'size' => [
        'array' => 'Полето :attribute трябва да съдържа :size елемента.',
        'file' => 'Файлът :attribute трябва да бъде :size килобайта.',
        'numeric' => 'Полето :attribute трябва да бъде :size.',
        'string' => 'Полето :attribute трябва да бъде :size знака.',
    ],
    'starts_with' => 'Полето :attribute трябва да започва с едно от следните: :values.',
    'string' => 'Полето :attribute трябва да бъде текст.',
    'unique' => 'Тази стойност за :attribute вече се използва.',
    'uploaded' => 'Качването на :attribute не беше успешно.',
    'url' => 'Полето :attribute трябва да бъде валиден URL адрес.',

    'custom' => [
        'password' => [
            'min' => 'Паролата трябва да бъде поне :min знака.',
        ],
        'files.*' => [
            'mimes' => 'Приемат се само файлове от тип: :values.',
            'max' => 'Файлът не може да бъде по-голям от :max килобайта.',
        ],
    ],

    /*
     * Field names as they read on screen. Without these a Bulgarian message
     * ends with the English column name.
     */
    'attributes' => [
        'address' => 'адрес',
        'city' => 'град',
        'client_id' => 'клиент',
        'company_ids' => 'фирми',
        'confirm' => 'потвърждение',
        'current_password' => 'текуща парола',
        'eik' => 'ЕИК',
        'email' => 'имейл',
        'files' => 'файлове',
        'locale' => 'език',
        'mol' => 'МОЛ',
        'month' => 'месец',
        'name' => 'име',
        'notes' => 'бележки',
        'password' => 'парола',
        'password_confirmation' => 'потвърждение на паролата',
        'role' => 'роля',
        'role_in_company' => 'роля във фирмата',
        'user_id' => 'потребител',
        'vat_number' => 'ДДС номер',
        'year' => 'година',
    ],
];
