<?php
declare(strict_types=1);

if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

function indexCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$dir = dirname(__DIR__) . '/editorial/source-library';
$catalog = json_decode(file_get_contents($dir . '/catalog.json'), true, 512, JSON_THROW_ON_ERROR);
$sources = array_column($catalog['sources'], null, 'id');
$documents = ['fgos' => $sources['FGOS-DO-2022'], 'fop' => $sources['FOP-DO-2022']];
$file = $dir . '/fgos/index.json';
$rows = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
$counts = $texts = [];
foreach ($rows as $row) {
    indexCheck(array_keys($row) === ['id','doc','point','text','url','edition'], 'Состав записи изменён.');
    ['id' => $id, 'doc' => $doc, 'point' => $point, 'text' => $text] = $row;
    indexCheck(isset($documents[$doc]), "Чужой источник $id");
    $source = $documents[$doc];
    indexCheck($row['edition'] === $source['edition'], "Устаревшая редакция $id");
    indexCheck(preg_match('~^' . preg_quote($source['url'], '~') . '#page=[1-9]\d*$~D', $row['url']) === 1,
        "Неверная ссылка $id");
    indexCheck(is_string($point) && preg_match('/^\d+(?:\.\d+)*$/D', $point) === 1, "Номер пункта $id");
    $key = "$doc:$point";
    $n = $counts[$key] = ($counts[$key] ?? 0) + 1;
    indexCheck($id === ($n === 1 ? $key : "$key:$n"), "Повтор или пропуск $id");
    indexCheck(trim($text) !== '' && mb_strlen($text) <= 1300, "Длина выдержки $id");
    indexCheck(!preg_match('/[<>�]|----|в ред\. Приказ|ГАРАНТ|КонсультантПлюс|Международная школа Казани/u', $text),
        "Служебное содержимое в $id");
    $texts[$key] = trim(($texts[$key] ?? '') . ' ' . $text);
}

foreach (['fgos' => 61, 'fop' => 395] as $doc => $expected) {
    $keys = array_filter(array_keys($texts), fn($k) => str_starts_with($k, "$doc:"));
    indexCheck(count($keys) === $expected, "Изменилось покрытие $doc");
    foreach ($documents[$doc]['claims'] as $claim) {
        $point = str_replace('пункт ', '', $claim['point']);
        indexCheck(str_contains($texts["$doc:$point"] ?? '', $claim['excerpt']), "Карточка не совпадает с пунктом $doc:$point");
    }
}
foreach (range(1, 36) as $part) {
    indexCheck(isset($texts["fop:$part"]), "Пропущен раздел $part");
}
$groups = ['2 месяцев до 1 года', '1 года до 2 лет', '2 лет до 3 лет', '3 лет до 4 лет',
    '4 лет до 5 лет', '5 лет до 6 лет', '6 лет до 7 лет'];
foreach (range(18, 22) as $area) {
    foreach ($groups as $offset => $name) {
        $key = "fop:$area." . ($offset + 1);
        indexCheck(($texts[$key] ?? '') === "От $name.", "Возрастная группа $key");
        indexCheck(mb_strlen($texts["$key.1"] ?? '') > 100, "Пропущены задачи $key");
        $body = array_filter($texts, fn($k) => $k === "$key.2" || str_starts_with($k, "$key.2."), ARRAY_FILTER_USE_KEY);
        indexCheck(mb_strlen(implode(' ', $body)) > 100, "Пропущено содержание $key");
    }
}
foreach (['fgos:3.2.3' => 'индивидуального развития детей', 'fgos:3.3.2' => 'возможности для уединения',
    'fgos:4.3' => 'не подлежат непосредственной оценке', 'fop:16.5' => 'определяется ДОО',
    'fop:29.2.3.1' => 'Направление воспитания', 'fop:35.12' => 'Возраст — от 4 до 5 лет | Норматив — 20 минут',
    'fop:35.17' => 'Теплый период года', 'fop:36.4' => '31 декабря: Новый год.'] as $key => $excerpt) {
    indexCheck(str_contains($texts[$key] ?? '', $excerpt), "Проверить содержание $key");
}
indexCheck(hash_file('sha256', $file) === '8d55eaf1daad84c1a8517b9ea041d1447ba17ea959cc685d03d4b62e5b2cbdd9',
    'Изменился индекс. Сверьте PDF и таблицы командой php scripts/build-fgos-index.php --verify перед обновлением эталона.');
printf("ФГОС ДО и ФОП ДО. Пунктов %d, фрагментов %d, возрастных сочетаний 35.\n", count($texts), count($rows));
