<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/../includes/fop-do/program.php';
$observations = require __DIR__ . '/../includes/fop-do/results.php';
$books = require __DIR__ . '/../includes/fop-do/books.php';

function checkFop(bool $result, string $reason): void
{
    if (!$result) {
        throw new RuntimeException($reason);
    }
}

checkFop(array_keys(FOP_MONTHS) === [9, 10, 11, 12, 1, 2, 3, 4, 5, 6, 7, 8], 'Нарушена последовательность учебного года');
checkFop(array_keys(FOP_THEMES) === array_keys(FOP_MONTHS), 'Неполный тематический план');
checkFop(array_keys($observations) === array_keys(FOP_STAGES), 'Возрастные ориентиры не совпадают');
foreach ($observations as $stage => $examples) {
    checkFop(count($examples) >= 5, FOP_STAGES[$stage]);
    foreach ($examples as $example) {
        checkFop(count($example) === 5 && !in_array('', $example, true), 'В примере пропущены рекомендации');
    }
}
$catalog = [];
foreach ($books as [$age, $author, $title, $genre]) {
    checkFop(isset(FOP_AGES[$age]) && $author !== '' && $genre !== '' && $title !== '', 'Некорректная запись каталога');
    $key = $author . ' / ' . $title;
    checkFop(!isset($catalog[$age][$key]), "Повтор в группе $age — $key");
    $catalog[$age][$key] = $genre;
}
foreach (FOP_AGES as $age => $group) {
    checkFop(count(array_unique($catalog[$age])) >= 3, "Мало жанров для $group");
    checkFop(count(fopProgram($age, '2026/2027')) === 3, "Неполный образец для $group");
    foreach ([2025, 2026, 2027, 2028] as $start) {
        $plan = fopPlan($age, $start);
        foreach (FOP_MONTHS as $month => $name) {
            $year = $start + (int)($month < 9);
            $events = fopCalendarEvents($year, $month, $age);
            checkFop(count($events) >= 2, "Недостаточно сценариев на $name для $group");
            $prev = 0;
            foreach ($events as $event) {
                $day = $event['day'];
                checkFop(checkdate($month, $day, $year) && $day > $prev, "Порядок дат в $name $year");
                $prev = $day;
                checkFop(count($event['steps']) === 3 && count($event['cards']) === 3, 'Неполный сценарий');
                if (in_array($event['title'], ['День отца в России', 'День матери в России'], true)) {
                    $date = new DateTimeImmutable("$year-$month-$day");
                    checkFop($date->format('N') === '7', 'Подвижная дата не выпала на воскресенье');
                    checkFop($month === 10 ? $day >= 15 && $day <= 21 : $day >= 24, 'Неверная неделя праздника');
                }
            }
            checkFop(in_array($plan[$month][3], array_column($events, 'day'), true), 'План ведёт на отсутствующий сценарий');
            $preset = fopGeneratorPreset((string)$age, (string)$month);
            checkFop(str_contains($preset['class'], $group) && str_contains($preset['topic'], $plan[$month][1])
                && $preset['program'] === 'ФОП ДО', 'Несовпадение формы и программы');
        }
    }
}
checkFop(fopGeneratorPreset(['1'], '10') === [] && fopGeneratorPreset('6', '13') === [], 'Недопустимый параметр формы');
echo "ФОП ДО. Календарь, каталог, результаты, программы и параметры генератора проверены.\n";
