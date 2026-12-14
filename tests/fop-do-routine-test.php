<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/../includes/fop-do/routine.php';

$count = 0;
foreach (range(0, 6) as $age) {
    foreach ([540, 600, 660, 720] as $duration) {
        $winterWalk = 0;
        foreach (['cold', 'warm'] as $season) {
            $rows = fopDaySchedule($age, $season, $duration);
            $check = static function (bool $ok, string $reason) use ($age, $season, $duration): void {
                if (!$ok) {
                    throw new RuntimeException("Группа $age, $season, $duration мин. $reason");
                }
            };
            $lastEnd = 7 * 60;
            $sleep = $naps = $walk = $lessons = 0;
            foreach ($rows as [$interval, $activity]) {
                $check((bool) preg_match('/^(\d\d):([0-5]\d)–(\d\d):([0-5]\d)$/u', $interval, $parts), $interval);
                $start = (int) $parts[1] * 60 + (int) $parts[2];
                $end = (int) $parts[3] * 60 + (int) $parts[4];
                $check($lastEnd === $start && $end > $start && trim($activity) !== '', "Ошибка интервала $interval");
                if (str_contains($activity, 'сон')) {
                    $sleep += $end - $start;
                    $naps++;
                }
                if (preg_match('/прогулка/ui', $activity)) {
                    $walk += $end - $start;
                }
                if (str_contains($activity, '2 мин гимнастики')) {
                    $lessons++;
                    $check($start >= 8 * 60 && $end <= 17 * 60, 'Время занятия');
                    $check($end - $start <= [0, 10, 10, 15, 20, 25, 30][$age], 'Продолжительность занятия');
                    $check(str_contains($activity, 'Прогулка') === ($season === 'warm'), 'Место занятия');
                }
                $lastEnd = $end;
            }
            $check($lastEnd === 7 * 60 + $duration, 'Неверное время окончания дня');
            $check($lessons === ($age === 0 ? 0 : 1), 'Число занятий');
            $check($sleep >= ($age <= 3 ? 180 : 150) && $naps === ($age === 0 ? 2 : 1), 'Режим сна');
            $check($walk >= 180, 'Недостаточно времени на улице');
            if ($season === 'cold') {
                $winterWalk = $walk;
            } else {
                $check($walk > $winterWalk, 'Летом прогулки должны быть длиннее');
            }
            $day = implode("\n", array_column($rows, 1));
            foreach (['Завтрак', 'Обед', 'Полдник', 'уход домой'] as $label) {
                $check(str_contains($day, $label), "Пропущено «{$label}»");
            }
            $check(str_contains($day, 'Второй завтрак') === ($age !== 0), 'Второй завтрак');
            $check(str_contains($day, 'Ужин') === ($duration >= 660), 'Ужин');
            $count++;
        }
    }
}

foreach ([[-1, 'warm', 600], [7, 'cold', 600], [1, 'winter', 540], [2, 'warm', 0]] as $args) {
    try {
        fopDaySchedule(...$args);
        throw new RuntimeException('Приняты некорректные параметры');
    } catch (InvalidArgumentException $expected) {
    }
}

echo "Режим дня ФОП ДО. Проверено вариантов — $count.\n";
