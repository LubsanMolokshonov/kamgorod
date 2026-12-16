<?php
session_start();
set_time_limit(90);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/ArticleGenerator.php';
require_once __DIR__ . '/../includes/session.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Требуется POST.']);
    exit;
}
if (!is_string($_POST['csrf_token'] ?? null) || !validateCSRFToken($_POST['csrf_token'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'code' => 'csrf', 'message' => 'Обновите страницу для продолжения.']);
    exit;
}

try {
    $generator = new ArticleGenerator($db);
    $sessionToken = is_string($_POST['session_token'] ?? null) ? $_POST['session_token'] : '';
    $id = is_string($_POST['section_id'] ?? null) ? $_POST['section_id'] : '';
    $instructions = is_string($_POST['instructions'] ?? null) ? trim($_POST['instructions']) : '';
    $revision = is_string($_POST['revision'] ?? null) ? $_POST['revision'] : null;
    $result = $generator->editSection($sessionToken, $id, $instructions, $revision);
    echo json_encode(['success' => true] + $result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (ArticleInputError $e) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(503);
    error_log('Edit article section error: ' . get_class($e) . ' ' . $e->getCode());
    echo json_encode(['success' => false, 'message' => 'Не удалось обновить раздел. Повторите попытку.'], JSON_UNESCAPED_UNICODE);
}
