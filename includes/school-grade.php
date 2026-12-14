<?php

if (php_sapi_name() !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(403);
    die('CLI only');
}

/**
 * Нормализует класс из отдельного поля карточки или формы генератора.
 * Возраст, курс и ступень образования не преобразуются в класс.
 */
function schoolGradeLabel(mixed $value): ?string
{
    if ((!is_string($value) && !is_int($value))
        || !preg_match('/^(1[01]|[1-9])(?:\s*[-–—]\s*(1[01]|[1-9]))?(?:-й)?(?:\s*кл(?:асс(?:ы|ов|а)?|\.))?$/iu', trim((string)$value), $matches)) {
        return null;
    }

    $from = (int)$matches[1];
    $to = isset($matches[2]) ? (int)$matches[2] : $from;
    if ($to < $from) {
        return null;
    }
    return $from === $to ? $from . ' класс' : $from . '–' . $to . ' классы';
}
