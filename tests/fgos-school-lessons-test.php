<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/../includes/fgos-school/catalog.php';

// Только локальные материалы. База, загрузка документов и создание файлов не нужны.
$verify = static function (bool $valid, string $message): void {
    if (!$valid) {
        throw new RuntimeException($message);
    }
};
$checkText = static function ($text, string $path) use ($verify): void {
    $verify(is_string($text) && trim($text) !== '' && mb_check_encoding($text, 'UTF-8'), "Пустой или повреждённый текст в $path");
    $verify(!preg_match('/[а-яё][a-z]|[a-z][а-яё]/iu', $text), "В слове смешаны алфавиты в $path");
};

$expected = [];
foreach (range(1, 11) as $grade) {
    $subjects = $grade <= 4 ? ['literaturnoe-chtenie', 'okruzhayushchiy-mir'] : ['literatura', 'istoriya'];
    foreach (array_merge(['matematika', 'russkiy-yazyk'], $subjects) as $subject) {
        $expected[] = schoolLessonKey($grade, $subject, 'base');
    }
    if ($grade >= 7) {
        $expected[] = schoolLessonKey($grade, 'matematika', 'advanced');
    }
}
$lessons = schoolLessons();
$missing = array_diff($expected, array_keys($lessons));
$verify(!$missing, 'Отсутствуют комплекты ' . implode(', ', $missing));
$verify(count($expected) === count($lessons), 'Есть комплекты вне списка');
$titles = $exercises = [];
foreach ($lessons as $id => $lesson) {
    $verify(is_int($lesson['grade']), "Некорректный класс в $id");
    foreach (['title', 'goal', 'uud', 'materials', 'start', 'demo', 'support', 'extra'] as $field) {
        $checkText($lesson[$field] ?? null, "$id/$field");
    }
    $verify(!isset($titles[$lesson['title']]), "Повтор темы в $id");
    $titles[$lesson['title']] = true;
    $verify(str_contains($lesson['start'], '?'), "Нет входного вопроса в $id");
    foreach (['practice', 'check'] as $field) {
        $tasks = $lesson[$field] ?? null;
        $verify(is_array($tasks) && count($tasks) >= 3, "Мало заданий в $id/$field");
        foreach ($tasks as $index => $pair) {
            $path = "$id/$field/$index";
            $verify(is_array($pair) && array_keys($pair) === [0, 1], "Нужны задание и ответ в $path");
            $checkText($pair[0], "$path/задание");
            $checkText($pair[1], "$path/ответ");
            $verify(!isset($exercises[$pair[0]]), "Повтор задания в $path");
            $exercises[$pair[0]] = true;
        }
    }
    $keywords = $lesson['keywords'] ?? null;
    $verify(is_array($keywords) && count($keywords) >= 2 && count($keywords) <= 4, "Проверьте ключевые слова в $id");
    foreach ($keywords as $keyword) {
        $checkText($keyword, "$id/keywords");
    }
    $program = schoolProgram($lesson['grade'], $lesson['subject'], $lesson['level']);
    $verify($program !== null, "Не найдена программа для $id");
    $rows = schoolRecords($program['id']);
    foreach (['content', 'result'] as $kind) {
        $matches = array_filter($rows, static fn($row) => $row['grade'] === $lesson['grade'] && $row['kind'] === $kind);
        $excerpt = schoolExcerpt($matches, $keywords);
        $verify(!empty($excerpt['page']) && !empty($excerpt['text']), "Нет выдержки $kind для $id");
        if ($kind === 'content') {
            $text = mb_strtolower($excerpt['text']);
            $hits = array_filter($keywords, static fn($word) => str_contains($text, mb_substr(mb_strtolower($word), 0, 5)));
            $verify(count($hits) > 0, "Тема не найдена в содержании программы для $id");
        }
    }
}
printf("Проверено комплектов — %d, отдельных заданий с ответами — %d.\n", count($lessons), count($exercises));
