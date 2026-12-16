<?php
session_start();
set_time_limit(120);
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
    $expected = filter_var($_POST['generation_count'] ?? null, FILTER_VALIDATE_INT);
    $result = $generator->generateArticle($sessionToken, $expected === false ? null : $expected);
    echo json_encode(['success' => true] + $result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (ArticleInputError $e) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(503);
    error_log('Generate article error: ' . get_class($e) . ' ' . $e->getCode());
    echo json_encode(['success' => false, 'message' => 'Не удалось подготовить текст. Попробуйте ещё раз через несколько минут.'], JSON_UNESCAPED_UNICODE);
}
