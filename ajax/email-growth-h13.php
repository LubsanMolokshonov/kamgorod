<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    echo json_encode(['success' => false]);
    exit;
}

try {
    session_start();
    require_once __DIR__ . '/../config/database.php';
    require_once __DIR__ . '/../classes/EmailGrowthH13.php';
    $result = EmailGrowthH13::respond($db);
    if ($result === null) {
        http_response_code(400);
    }
    echo json_encode($result ?? ['success' => false], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('H13: ошибка запроса из кабинета');
    http_response_code(500);
    echo json_encode(['success' => false]);
}
