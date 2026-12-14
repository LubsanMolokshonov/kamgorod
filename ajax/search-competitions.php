<?php
/**
 * AJAX: Поиск конкурсов
 * Возвращает JSON с результатами поиска
 *
 * GET параметры:
 *   q - поисковый запрос (минимум 2 символа)
 *   limit - лимит результатов (по умолчанию 8, максимум 20)
 */

header('Content-Type: application/json; charset=UTF-8');

// Отключаем кэширование
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/Competition.php';
require_once __DIR__ . '/../classes/Olympiad.php';
require_once __DIR__ . '/../classes/SearchService.php';

// CORS: только доверенные источники, без credentials (данные поиска публичные).
$allowedOrigins = array_values(array_filter([
    defined('SITE_URL') ? SITE_URL : null,
    'https://fgos.pro',
    'https://www.fgos.pro',
]));
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
}

try {
    $rawQuery = $_GET['q'] ?? '';
    $query = is_string($rawQuery) ? mb_substr(trim($rawQuery), 0, 200) : '';
    $limit = isset($_GET['limit']) ? min((int)$_GET['limit'], 20) : 8;
    $rawContext = $_GET['context'] ?? '';
    $context = is_string($rawContext) ? trim($rawContext) : 'all';

    // Валидация контекста
    if (!in_array($context, ['all', 'competitions', 'olympiads', 'courses'], true)) {
        $context = 'all';
    }

    // Минимальная длина запроса
    if (mb_strlen($query) < 2) {
        echo json_encode([
            'success' => true,
            'results' => [],
            'count' => 0,
            'query' => $query,
            'message' => 'Введите минимум 2 символа'
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $searchService = new SearchService($db);
    $results = $searchService->searchUnified($query, $limit, $context);

    echo json_encode([
        'success' => true,
        'results' => $results,
        'count' => count($results),
        'query' => $query,
        'context' => $context,
        'engine' => $searchService->isTNTAvailable() && $searchService->indexExists() ? 'tnt' : 'mysql'
    ], JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Ошибка поиска',
        'message' => APP_ENV === 'local' ? $e->getMessage() : 'Попробуйте позже'
    ], JSON_UNESCAPED_UNICODE);
}
