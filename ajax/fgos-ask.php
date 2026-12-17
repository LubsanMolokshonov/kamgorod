<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/fgos-guide.php';
require_once __DIR__ . '/../classes/FgosAssistant.php';
require_once __DIR__ . '/../classes/FgosQuota.php';

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex');

function fgosRespond(array $reply, int $status): void
{
    header('Cache-Control: no-store');
    http_response_code($status);
    echo json_encode($reply, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        fgosRespond(FgosAssistant::error('Используйте форму справочника.'), 405);
    }
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 16000) {
        fgosRespond(FgosAssistant::error('Сократите вопрос до 500 знаков.'), 413);
    }
    if (!is_string($_POST['csrf_token'] ?? null) || !validateCSRFToken($_POST['csrf_token'])) {
        fgosRespond(FgosAssistant::error('Обновите страницу и повторите вопрос.'), 403);
    }
    $sessionId = session_id();
    $reserve = $chat = null;
    // Отсутствие ключа или миграции не должно отключить поиск по открытым документам.
    if (($_POST['mode'] ?? null) === 'ask' && trim(OPENROUTER_API_KEY) !== '') {
        try {
            $clientFile = __DIR__ . '/../classes/OpenRouterAIService.php';
            if (!is_readable($clientFile)) throw new RuntimeException('Недоступен клиент ИИ');
            require_once $clientFile;
            require_once __DIR__ . '/../config/database.php';
            $userId = verifiedAccountId($db);
            $client = new OpenRouterAIService();
            $quota = new FgosQuota($db, MAGIC_LINK_SECRET ?: OPENROUTER_API_KEY);
            $reserve = static fn() => $quota->reserve($userId, $sessionId, FgosQuota::clientAddress($_SERVER));
            // Своя модель справочника. Смена модели генератора материалов не влияет на формат цитат.
            $model = trim((string)($_ENV['OPENROUTER_MODEL_FGOS'] ?? '')) ?: 'openai/gpt-4.1-mini';
            $chat = static fn(array $messages) => $client->chat($model, $messages, [
                'json_object' => true, 'temperature' => 0.1, 'max_tokens' => 1050, 'timeout' => 20,
            ])['content'];
        } catch (Throwable $e) {
            error_log('fgos-ask init: ' . get_class($e));
        }
    }
    session_write_close();
    $assistant = new FgosAssistant(new FgosSearch());
    $reply = $assistant->respond($_POST, array_keys(fgosGuidePages()), $reserve, $chat);
    fgosRespond($reply, $reply['success'] ? 200 : 422);
} catch (Throwable $e) {
    error_log('fgos-ask request: ' . get_class($e));
    fgosRespond(FgosAssistant::error('Справочник временно недоступен. Попробуйте позже.'), 503);
}
