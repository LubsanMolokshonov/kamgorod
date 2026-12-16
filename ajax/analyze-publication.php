<?php
/**
 * Analyze Publication File AJAX Handler
 * Extracts text from uploaded file, sends to Yandex GPT for analysis,
 * returns suggested metadata (title, annotation, type, directions, subjects)
 */

session_start();
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/PublicationType.php';
require_once __DIR__ . '/../classes/PublicationTag.php';
require_once __DIR__ . '/../classes/DocumentExtractor.php';
require_once __DIR__ . '/../classes/FileUploader.php';
require_once __DIR__ . '/../classes/YandexGPTModerator.php';
require_once __DIR__ . '/../includes/session.php';

// Only accept POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

if (FileUploader::publicationRequestTooLarge()) {
    http_response_code(413);
    echo json_encode(['success' => false, 'message' => 'Сервер отклонил большой файл. Прикрепите файл до 10 МБ.']);
    exit;
}

if (!is_string($_POST['csrf_token'] ?? null) || !validateCSRFToken($_POST['csrf_token'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Обновите страницу для продолжения.']);
    exit;
}
session_write_close();

$file = $_FILES['publication_file'] ?? [];
if (!is_int($file['error'] ?? null) || $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
    echo json_encode(['success' => false, 'message' => 'Выберите файл заново.']);
    exit;
}

try {
    $uploader = new FileUploader();
    if (!$uploader->validate($file)) {
        echo json_encode(['success' => false, 'field' => 'publication_file', 'message' => implode(', ', $uploader->getErrors())]);
        exit;
    }
    $text = (new DocumentExtractor())->extractText($file['tmp_name']);

    // Check if enough text was extracted
    if (mb_strlen($text) < 50) {
        echo json_encode([
            'success' => false,
            'message' => 'В файле мало текста. Заполните данные вручную.'
        ]);
        exit;
    }

    // Analyze content with Yandex GPT
    $moderator = new YandexGPTModerator();
    $analysis = $moderator->analyzeContent($text);

    if (empty($analysis['title']) && empty($analysis['annotation'])) throw new UnexpectedValueException();

    // Map slugs to IDs
    $typeObj = new PublicationType($db);
    $tagObj = new PublicationTag($db);

    $publicationTypeId = null;
    if (!empty($analysis['publication_type'])) {
        $type = $typeObj->getBySlug($analysis['publication_type']);
        if ($type) {
            $publicationTypeId = $type['id'];
        }
    }

    $directionIds = [];
    if (!empty($analysis['directions'])) {
        foreach ($analysis['directions'] as $slug) {
            $tag = $tagObj->getBySlug($slug);
            if ($tag && $tag['tag_type'] === 'direction') {
                $directionIds[] = intval($tag['id']);
            }
        }
    }

    $subjectIds = [];
    if (!empty($analysis['subjects'])) {
        foreach ($analysis['subjects'] as $slug) {
            $tag = $tagObj->getBySlug($slug);
            if ($tag && $tag['tag_type'] === 'subject') {
                $subjectIds[] = intval($tag['id']);
            }
        }
    }

    echo json_encode([
        'success' => true,
        'suggestions' => [
            'title' => $analysis['title'] ?? '',
            'annotation' => $analysis['annotation'] ?? '',
            'publication_type_id' => $publicationTypeId,
            'direction_ids' => $directionIds,
            'subject_ids' => $subjectIds,
        ],
    ]);

} catch (Throwable $e) {
    error_log("Analyze publication error: " . get_class($e));
    echo json_encode([
        'success' => false,
        'message' => 'Автозаполнение недоступно. Заполните данные вручную.'
    ]);
}
