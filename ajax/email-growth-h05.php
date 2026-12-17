<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: private, no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    echo json_encode(['success' => false]);
    exit;
}

try {
    require_once __DIR__ . '/../config/database.php';
    require_once __DIR__ . '/../classes/EmailGrowthH05Mail.php';
    $ok = EmailGrowthH05Mail::request($db);
    if (!$ok) {
        http_response_code(400);
    }
    echo json_encode(['success' => $ok]);
} catch (Throwable $e) {
    error_log('H05: ошибка запроса из кабинета');
    http_response_code(500);
    echo json_encode(['success' => false]);
}
