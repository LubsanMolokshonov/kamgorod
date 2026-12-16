<?php
session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/ArticleGenerator.php';
require_once __DIR__ . '/../includes/session.php';

// После долгой работы в редакторе PHP-сессия могла завершиться.
// GET выдаёт только токен текущей сессии, без данных статьи и без сохранения.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['csrf'] ?? '') === '1') {
    echo json_encode(['csrf_token' => generateCSRFToken()]);
    exit;
}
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
    $step = is_string($_POST['step'] ?? null) ? $_POST['step'] : '1';
    if ($step === 'restore') {
        $result = $generator->restore($sessionToken);
    } else {
        $isNew = $sessionToken === '';
        $sessionToken = $generator->saveStep($step, $sessionToken, $_POST);
        if ($isNew) {
            try {
                require_once __DIR__ . '/../classes/AIGeneratorAnalytics.php';
                (new AIGeneratorAnalytics($db))->linkSession($generator->sessionKey($sessionToken), session_id());
            } catch (Throwable $e) {
                error_log('Generator visit link error: ' . get_class($e));
            }
        }
        $result = ['session_token' => $sessionToken];
    }
    echo json_encode(['success' => true] + $result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (ArticleInputError $e) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(503);
    error_log('Save generator step error: ' . get_class($e) . ' ' . $e->getCode());
    echo json_encode(['success' => false, 'message' => 'Не удалось сохранить данные. Повторите попытку.'], JSON_UNESCAPED_UNICODE);
}
