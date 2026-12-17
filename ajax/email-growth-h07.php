<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: private, no-store');
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../classes/EmailGrowthH07.php';

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !is_string($_POST['csrf_token'] ?? null)
        || !validateCSRFToken($_POST['csrf_token'])) {
        http_response_code(403);
        echo json_encode(['success' => false]);
        exit;
    }
    $orderId = filter_var($_POST['order'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $action = $_POST['action'] ?? null;
    if (!$orderId || !is_string($action)) {
        http_response_code(400);
        echo json_encode(['success' => false]);
        exit;
    }
    require_once __DIR__ . '/../config/database.php';
    $account = verifiedAccountId($db);
    session_write_close();
    echo json_encode(EmailGrowthH07::interaction($db, (int)$account, $orderId, $action));
} catch (Throwable $e) {
    error_log('H07: ошибка запроса рекомендации');
    http_response_code(500);
    echo json_encode(['success' => false]);
}
