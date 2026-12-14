<?php
declare(strict_types=1);

const FOP_TOOLS = [
    '' => ['Календарь', 'Календарь воспитателя по ФОП ДО',
        'Выберите месяц и возраст детей. Для каждой даты есть идея игры, сценарий и карточки для печати.'],
    'rezhim-dnya' => ['Режим дня', 'Режим дня в детском саду',
        'Подберите распорядок для своей группы на тёплый или холодный сезон. Скачайте таблицу и уточните время в Word.'],
    'chtenie' => ['Что читать', 'Что читать детям по ФОП ДО',
        'Найдите стихи, сказки и рассказы по возрасту, автору и жанру. Распечатайте подборку для группы или семьи.'],
    'rezultaty' => ['Результаты', 'Планируемые результаты по возрастам',
        'За чем наблюдать в игре и повседневных делах, как поддержать ребёнка в группе и что предложить родителям.'],
    'rabochaya-programma' => ['Рабочая программа', 'Рабочая программа воспитателя',
        'Выберите возраст детей и тему месяца. Скачайте заполненный образец или составьте свою программу в Word.'],
];

const FOP_AGES = [1 => '1–2 года', '2–3 года', '3–4 года', '4–5 лет', '5–6 лет', '6–7 лет'];
const FOP_MONTHS = [9 => 'Сентябрь', 'Октябрь', 'Ноябрь', 'Декабрь',
    1 => 'Январь', 2 => 'Февраль', 3 => 'Март', 4 => 'Апрель', 5 => 'Май', 6 => 'Июнь', 7 => 'Июль', 8 => 'Август'];
const FOP_DATES = [1 => 'января', 'февраля', 'марта', 'апреля', 'мая', 'июня',
    'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
const FOP_STAGES = [0 => 'К одному году', 2 => 'К трём годам', 'К четырём годам',
    'К пяти годам', 'К шести годам', 'К концу дошкольного возраста'];
const FOP_SEASONS = ['cold' => 'Холодный', 'warm' => 'Тёплый'];
const FOP_HOURS = [540 => '9 часов', 600 => '10 часов', 660 => '11 часов', 720 => '12 часов'];
const FOP_ROUTINE_NOTE = 'Сверьте этот пример с графиком питания, погодой и условиями своего сада.';
const FOP_SHORT_DAY_NOTE = ' В прогулку включён утренний приём на участке. Если дети приходят позже, предусмотрите дополнительное время на улице.';
const FOP_LAW = 'https://sudact.ru/law/prikaz-minprosveshcheniia-rossii-ot-25112022-n-1028/federalnaia-obrazovatelnaia-programma-doshkolnogo-obrazovaniia/';

function fopPath(string $slug): string
{
    return '/materialy/fop-do/' . ($slug === '' ? '' : $slug . '/');
}

function fopEscape(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function fopUrl(string $slug, array $params): string
{
    return fopPath($slug) . ($params ? '?' . http_build_query($params) : '');
}

// Принимаем только ключи вариантов, включая 0 для младшей группы.
function fopChoice(mixed $raw, array $options, int|string $fallback): int|string
{
    if (is_string($raw) && array_key_exists($raw, $options)) {
        return is_int(array_key_first($options)) ? (int)$raw : $raw;
    }
    return $fallback;
}

function fopSelect(string $name, string $label, array $options, int|string $value): void
{
    echo '<label><span>' . fopEscape($label) . '</span><select name="' . fopEscape($name) . '">';
    foreach ($options as $key => $text) {
        echo '<option value="' . fopEscape((string)$key) . '"' . ($key === $value ? ' selected' : '')
            . '>' . fopEscape($text) . '</option>';
    }
    echo '</select></label>';
}

function fopIcon(string $key): string
{
    $paths = [
        '' => 'M5 5h14q2 0 2 2v12q0 2-2 2H5q-2 0-2-2V7q0-2 2-2ZM7 3v4m10-4v4M3 10h18M8 15h1m4 0h3',
        'rezhim-dnya' => 'M22 12a10 10 0 1 1-20 0 10 10 0 1 1 20 0ZM12 6v6l4 2',
        'chtenie' => 'M12 6Q7 3 2 5v14q5-2 10 1 5-3 10-1V5q-5-2-10 1v14',
        'rezultaty' => 'M12 21v-6Q3 16 3 8q9 0 9 7v-4q0-8 9-8 0 8-9 8M7 21h10',
        'rabochaya-programma' => 'M9 5H5v16h14V5h-4M9 3h6v4H9zM9 12h6m-6 4h4',
        'print' => 'M6 9V3h12v6M6 17H3V9h18v8h-3M6 14h12v7H6zM17 11.5h1',
        'download' => 'M12 3v12m-5-5 5 5 5-5M4 16v5h16v-5',
        'arrow' => 'M5 12h14m-6-6 6 6-6 6',
        'down' => 'M6 9l6 6 6-6',
    ];
    return '<svg aria-hidden="true" width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="' . $paths[$key] . '"/></svg>';
}
