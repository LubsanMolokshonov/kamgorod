<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

// Без сети, PDF и БД. Для дословной сверки с оригиналами есть build-school-programs.py --verify.
$base = __DIR__ . '/../editorial/source-library/school/';
$read = static fn(string $name): array => json_decode(file_get_contents($base . $name . '.json'), true, 16, JSON_THROW_ON_ERROR);
$check = static function (bool $ok, string $failure): void {
    if (!$ok) throw new RuntimeException($failure);
};
$programs = $read('programs');
$ids = $catalog = [];
$fragments = 0;
foreach ($programs as $program) {
    ['id'=>$id, 'stage'=>$stage, 'subject'=>$subject, 'level'=>$level, 'grades'=>$grades] = $program;
    $check(preg_match('/^[a-z0-9-]+$/D', $id) && !isset($ids[$id])
        && str_starts_with($id, "$stage-$subject-$level") && in_array($level, ['base','advanced'], true), "Ключ ФРП $id");
    $ids[$id] = true;
    $source = $program['url'];
    $check(preg_match('~^https://edsoo\.ru/wp-content/uploads/[a-zA-Z0-9%._/-]+\.pdf$~D', $source)
        || in_array($source, ['https://fgosreestr.edsoo.ru/api/files/foop/33', 'https://fgosreestr.edsoo.ru/api/files/foop/34',
            'https://toipkro.ru/content/editor/4.%20CRPM/FGOS/FOP-OOO-dejstv-s-1-09-26.pdf'], true), "Адрес PDF для $id");
    $check(preg_match('/^[a-f0-9]{64}$/D', $program['sha256']) && $program['name'] && $program['edition'] && $grades, "Описание $id");
    $rows = $read('subjects/' . $id);
    $parts = [];
    foreach ($rows as $item) {
        ['grade'=>$grade, 'kind'=>$kind, 'point'=>$point, 'page'=>$page, 'text'=>$text] = $item;
        $check(in_array($grade, $grades, true) && in_array($kind, ['content','result'], true)
            && is_int($page) && $page > 0 && $point !== '', "Привязка $id к теме и странице $page");
        $check($text !== '' && trim($text) === $text && mb_strlen($text) <= 560
            && !preg_match('/[\p{Cc}\p{Co}�]|\s\s|Федеральная рабочая программа \||КонсультантПлюс|ТЕМАТИЧЕСКОЕ ПЛАНИРОВАНИЕ|Дата сохранения/u', $text),
            "Текст $id, с. $page");
        if (preg_match('/(?:К концу обучения|Содержание обучения) во? (\d+) классе/u', $text, $match)) {
            $check((int)$match[1] === $grade, "Чужой класс в $id, с. $page");
        }
        $parts[$grade][$kind][$point] = true;
        $fragments++;
    }
    foreach ($grades as $grade) {
        $key = "$grade-$subject-$level";
        $check(is_int($grade) && $grade >= 1 && $grade <= 11 && $stage === ($grade < 5 ? 'noo' : ($grade < 10 ? 'ooo' : 'soo'))
            && !isset($catalog[$key]), "Повтор или неверный класс $key");
        $catalog[$key] = $program;
        foreach (['content','result'] as $kind) {
            $check(!empty($parts[$grade][$kind]), "Нет раздела $kind для $key");
            if ($subject === 'matematika' && $grade >= 7) {
                $courses = implode('|', array_keys($parts[$grade][$kind]));
                foreach (['Алгебра','Геометрия','Вероятность и статистика'] as $course) {
                    $check(str_contains($courses, $course), "Нет курса «{$course}» для $key в $kind");
                }
            }
        }
    }
}
$check(count($ids) === 87 && count($catalog) === 243 && count(glob($base . 'subjects/*.json')) === count($ids), 'Полнота каталога');
for ($grade = 1; $grade <= 11; $grade++) {
    $kits = ['russkiy-yazyk','matematika', ...($grade <= 4 ? ['literaturnoe-chtenie','okruzhayushchiy-mir'] : ['literatura','istoriya'])];
    foreach ($kits as $subject) {
        $check(isset($catalog["$grade-$subject-base"]), "Нет программы для комплекта $grade-$subject");
    }
    $check(isset($catalog["$grade-matematika-advanced"]) === ($grade >= 7), "Углублённая математика, $grade класс");
    $check(isset($catalog["$grade-obshchestvoznanie-base"]) === ($grade >= 9), "Обществознание, $grade класс");
    $check(isset($catalog["$grade-dnkr-base"]) === ($grade === 5), "ДНКР, $grade класс");
    $check(isset($catalog["$grade-obzr-base"]) === ($grade >= 8), "ОБЗР, $grade класс");
    foreach (['en','de','fr','es','zh'] as $language) {
        $check(isset($catalog["$grade-$language-base"]) === ($grade >= 2), "Иностранный язык $language, $grade класс");
        $check(isset($catalog["$grade-{$language}2-base"]) === ($grade >= 5), "Второй иностранный язык $language, $grade класс");
        if ($grade >= 5 && $grade <= 9) {
            $check(($catalog["$grade-$language-base"]['edition'] === '19.08.2026') === ($grade === 5), "Переход по иностранному языку $language, $grade класс");
        }
    }
}
$check($catalog['10-obshchestvoznanie-base']['id'] !== $catalog['11-obshchestvoznanie-base']['id'], 'Переход по обществознанию');
foreach ([[14,'content','Сравнение дробей'],[17,'result','Сравнивать и упорядочивать натуральные числа']] as [$page,$kind,$phrase]) {
    $found = array_filter($read('subjects/ooo-matematika-base'), static fn(array $r): bool =>
        $r['grade'] === 5 && $r['kind'] === $kind && $r['page'] === $page && str_contains($r['text'], $phrase));
    $check((bool)$found, "Математика, 5 класс, с. $page");
}
foreach (['base','advanced'] as $level) {
    $formulas = implode(' ', array_column($read('subjects/ooo-matematika-' . $level), 'text'));
    $check(str_contains($formulas, 'y = k/x') && str_contains($formulas, 'x²') && str_contains($formulas, '√x')
        && !str_contains($formulas, '= ,'), "Формулы функций, $level");
}

// Программы с выбором языка и варианта даны по ступеням без фиктивной привязки к классам.
$expected = [
    'noo'=>[372, 'nachalnogo', 91, 60, ['76','141']],
    'ooo'=>[370, 'osnovnogo', 70, 50, ['68','122']],
    'soo'=>[371, 'srednego', 48, 40, ['52','87']],
];
$links = $points = $counts = [];
foreach ($read('languages') as $entry) {
    ['stage'=>$stage, 'kind'=>$kind, 'point'=>$point, 'name'=>$name, 'url'=>$url] = $entry;
    $check(isset($expected[$stage]) && in_array($kind, ['language','literature'], true), "Программа языка $stage, п. $point");
    [$order, $path, , , $expired] = $expected[$stage];
    $check(is_string($point) && preg_match('/^\d+(?:\(\d+\))?$/D', $point) && !isset($points[$stage][$point])
        && !in_array($point, $expired, true), "Повтор или недействующий пункт $point ФОП $order");
    $check($name && !str_contains($name, 'Утратил силу') && !isset($links[$url])
        && preg_match("~^https://sudact\\.ru/law/prikaz-minprosveshcheniia-rossii-ot-18052023-n-$order/federalnaia-obrazovatelnaia-programma-$path-obshchego/iii/[0-9a-z_-]+/$~D", $url),
        "Название или ссылка п. $point ФОП $order");
    $points[$stage][$point] = $links[$url] = true;
    $counts[$stage][$kind] = ($counts[$stage][$kind] ?? 0) + 1;
}
foreach ($expected as $stage=>[$order, , $languages, $literature]) {
    $check(($counts[$stage]['language'] ?? 0) === $languages && ($counts[$stage]['literature'] ?? 0) === $literature,
        "Неполное оглавление языков и литературы ФОП $order");
}
echo 'ФРП школы. Записей ' . count($ids) . ', сочетаний ' . count($catalog)
    . ", фрагментов $fragments. Ссылок по языкам и литературе " . count($links) . ".\n";
