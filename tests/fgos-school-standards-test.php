<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

// Проверяем опубликованные данные без локальных оригиналов PDF, сервера и вызовов модели.
$base = __DIR__ . '/../editorial/source-library/school/';
$read = static fn(string $name): array => json_decode(file_get_contents($base . $name . '.json'), true, 16, JSON_THROW_ON_ERROR);
$check = static function (bool $ok, string $failure): void {
    if (!$ok) throw new RuntimeException($failure);
};
$expected = [
    'fgos-noo' => [286, '18.06.2025', ['29'=>'три раздела', '31.1'=>'Рабочие программы', '42'=>'Метапредметные результаты']],
    'fgos-ooo' => [287, '18.06.2025', ['30'=>'три раздела', '32.1'=>'Рабочие программы', '43'=>'Метапредметные результаты']],
    'fgos-soo' => [413, '12.02.2025', ['14'=>'три раздела', '18.2.2'=>'Рабочие программы', '8'=>'Метапредметные результаты']],
    'fgos-soo-414' => [414, '11.06.2026', ['25'=>'Целевой раздел', '38'=>'условиям реализации', '50'=>'Метапредметные результаты']],
    'fop-noo' => [372, '19.08.2026', ['19.1'=>'оценки', '169.1'=>'УУД', '170.1.1'=>'программа воспитания',
        '171.1'=>'учебный план', '172.12'=>'Обучение в 1 классе', '173.1'=>'внеурочной деятельности', '174.1'=>'календарный план']],
    'fop-ooo' => [370, '19.08.2026', ['18.27.1'=>'Текущая оценка', '165.1.1'=>'УУД', '166.1.1'=>'программа воспитания',
        '167.1'=>'учебный план', '168.1'=>'график учебного года', '169.1'=>'Внеурочная деятельность', '170.1'=>'календарный план']],
    'fop-soo' => [371, '19.08.2026', ['18.1'=>'Система оценки', '129.1.1'=>'УУД', '130.1.1'=>'программа воспитания',
        '131.9'=>'индивидуальный учебный план', '132.1'=>'график учебного года', '133.1'=>'внеурочной деятельностью', '134.1'=>'календарный план']],
];
$docs = $read('standards');
$check(count($docs) === count($expected), 'Неверное количество документов');
$seen = [];
$total = $fragments = 0;
foreach ($docs as $doc) {
    $id = $doc['id'];
    $check(isset($expected[$id]) && !isset($seen[$id]), "Неизвестный или повторный документ $id");
    $seen[$id] = true;
    [$order, $edition, $examples] = $expected[$id];
    $check($doc['stage'] === explode('-', $id)[1] && str_ends_with($doc['order'], "№ $order")
        && $doc['edition'] === $edition && $doc['scope'] && $doc['applies'] && $doc['checked'], "Реквизиты $id");
    $check(($order === 414) === !str_contains($doc['applies'], '2026/27'), "Переходный период $id");
    $check(str_starts_with($doc['url'], 'https://') && str_starts_with($doc['consolidated'], 'https://sudact.ru/law/'), "Источники $id");
    $check(hash_file('sha256', $base . "standards/$id.json") === $doc['sha256']
        && preg_match('/^[a-f0-9]{64}$/D', $doc['pdfSha256']) === 1, "Контрольная сумма $id");
    $rows = $read('standards/' . $id);
    $points = $urls = [];
    foreach ($rows as $item) {
        ['point'=>$point, 'text'=>$text, 'url'=>$url] = $item;
        $check(is_string($point) && preg_match('/^\d+(?:\.\d+)*(?:\(\d+\))?$/D', $point) === 1, "Номер пункта $id $point");
        $check(str_starts_with($url, $doc['consolidated']) && preg_match('/#\d+$/D', $url) === 1 && !isset($urls[$url]), "Ссылка $id $point");
        $check(trim($text) !== '' && !preg_match('/[<>]|\s\s|утратил[аи]? силу|исключен[ыа]?\. - Приказ/iu', $text), "Выдержка $id $point");
        $urls[$url] = true;
        $points[$point] = ($points[$point] ?? '') . $text;
    }
    $check(count($points) === $doc['points'] && count($rows) === $doc['fragments'], "Неполный индекс $id");
    foreach ($examples as $point=>$phrase) {
        $check(str_contains($points[$point] ?? '', $phrase), "$id п. $point не содержит «{$phrase}»");
    }
    $total += count($points);
    $fragments += count($rows);
}
echo 'Школьные ФГОС и ФОП. Документов ' . count($docs) . ", пунктов $total, фрагментов $fragments.\n";
