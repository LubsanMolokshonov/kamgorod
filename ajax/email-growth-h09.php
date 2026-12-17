<?php
declare(strict_types=1);

session_start();
header('Content-Type: application/json; charset=UTF-8');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../classes/EmailGrowthH09.php';

try {
    $id = filter_var($_POST['registration_id'] ?? null, FILTER_VALIDATE_INT);
    $ok = $_SERVER['REQUEST_METHOD'] === 'POST' && $id > 0
        && is_string($_POST['event'] ?? null)
        && is_string($_POST['csrf_token'] ?? null) && validateCSRFToken($_POST['csrf_token'])
        && EmailGrowthH09::record($db, $id, $_POST['event']);
    if (!$ok) http_response_code(400);
    echo json_encode(['success' => $ok]);
} catch (Throwable $e) {
    error_log('H09: не удалось учесть событие');
    http_response_code(500);
    echo json_encode(['success' => false]);
}
