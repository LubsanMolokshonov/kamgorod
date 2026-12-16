<?php
/**
 * Save Publication AJAX Handler
 * Принимает материал и возвращает адрес страницы со статусом проверки.
 */

session_start();
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/account-auth.php';
require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/User.php';
require_once __DIR__ . '/../classes/Publication.php';
require_once __DIR__ . '/../classes/PublicationCertificate.php';
require_once __DIR__ . '/../classes/ChatpushClient.php';
require_once __DIR__ . '/../classes/FileUploader.php';
require_once __DIR__ . '/../includes/session.php';

function sendPublicationSubmission(array $result): void {
    if (str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'text/html')) {
        header('Location: ' . $result['redirect_url'], true, 303);
    } else {
        echo json_encode($result);
    }
}

// Only accept POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

if (FileUploader::publicationRequestTooLarge()) {
    http_response_code(413);
    echo json_encode(['success' => false, 'field' => 'publication_file', 'message' => 'Сервер отклонил большой файл. Прикрепите файл до 10 МБ.']);
    exit;
}

// Validate CSRF token
if (!is_string($_POST['csrf_token'] ?? null) || !validateCSRFToken($_POST['csrf_token'])) {
    echo json_encode(['success' => false, 'message' => 'Недействительный токен безопасности']);
    exit;
}

// Validate required fields
$required = ['email', 'author_name', 'organization', 'title', 'annotation', 'publication_type_id'];
foreach ($required as $field) {
    if (!is_string($_POST[$field] ?? null) || trim($_POST[$field]) === '') {
        echo json_encode(['success' => false, 'message' => "Поле $field обязательно для заполнения"]);
        exit;
    }
}

require_once __DIR__ . '/../classes/PublicationEditorial.php';
$agreement = $_POST['agreement'] ?? '';
if (!in_array($agreement, ['on', PublicationEditorial::SUBMISSION_TERMS], true)) {
    echo json_encode(['success' => false, 'message' => 'Подтвердите авторство материала и согласие с условиями.']);
    exit;
}

$limits = [
    'author_name' => [55, 'ФИО автора'], 'organization' => [255, 'Образовательное учреждение'],
    'position' => [100, 'Должность'], 'title' => [500, 'Название'], 'annotation' => [500, 'Описание'],
];
foreach ($limits as $field => [$max, $label]) {
    $value = $_POST[$field] ?? '';
    if (!is_string($value) || mb_strlen(trim($value)) > $max) {
        echo json_encode(['success' => false, 'field' => $field, 'message' => "$label — до $max символов."]);
        exit;
    }
    if (isset($_POST[$field])) $_POST[$field] = trim($value);
}

// Validate email
$email = filter_var(trim($_POST['email']), FILTER_VALIDATE_EMAIL);
if (!$email) {
    echo json_encode(['success' => false, 'message' => 'Некорректный email']);
    exit;
}

// Телефон обязателен: номер нужен, чтобы наполнить базу и слать уведомления в «Макс».
// Нормализуем к 79XXXXXXXXX; невалидный/пустой → ошибка.
$phone = ChatpushClient::normalizePhone(is_string($_POST['phone'] ?? null) ? $_POST['phone'] : null);
if ($phone === null) {
    echo json_encode(['success' => false, 'message' => 'Укажите корректный номер телефона для связи (например, +7 900 123-45-67).']);
    exit;
}

// Validate file
$file = $_FILES['publication_file'] ?? [];
if (!is_int($file['error'] ?? null) || $file['error'] === UPLOAD_ERR_NO_FILE) {
    echo json_encode(['success' => false, 'field' => 'publication_file', 'message' => 'Необходимо прикрепить файл публикации']);
    exit;
}

if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']) || !$file['size']) {
    echo json_encode(['success' => false, 'field' => 'publication_file', 'message' => 'Не удалось прочитать файл. Выберите его заново.']);
    exit;
}

// Validate tags (at least one direction required)
$tagIds = $_POST['tag_ids'] ?? [];
if (!is_array($tagIds) || !$tagIds || array_filter($tagIds, static fn($id) => !is_string($id) || !ctype_digit($id))) {
    echo json_encode(['success' => false, 'message' => 'Выберите хотя бы одно направление']);
    exit;
}

$tagIds = array_values(array_unique(array_map('intval', $tagIds)));
sort($tagIds);
$submissionLock = 'publication:' . sha1(strtolower($email));
$lockAcquired = false;
$committed = false;
$title = trim($_POST['title']);
$annotation = trim($_POST['annotation']);
try {
    $database = new Database($db);
    $userObj = new User($db);
    $publicationObj = new Publication($db);
    $certObj = new PublicationCertificate($db);
    $uploader = new FileUploader();
    $type = $database->queryOne('SELECT id FROM publication_types WHERE id = ? AND is_active = 1', [$_POST['publication_type_id']]);
    if (!$type || !ctype_digit($_POST['publication_type_id'])) {
        echo json_encode(['success' => false, 'field' => 'publication_type', 'message' => 'Выберите тип публикации.']);
        return;
    }
    $placeholders = implode(',', array_fill(0, count($tagIds), '?'));
    $tags = $database->query("SELECT tag_type FROM publication_tags WHERE is_active = 1 AND id IN ($placeholders)", $tagIds);
    if (count($tags) !== count($tagIds) || !in_array('direction', array_column($tags, 'tag_type'), true)) {
        echo json_encode(['success' => false, 'message' => 'Проверьте выбранные направления и предметы.']);
        return;
    }

    // Проверка дубля и сохранение выполняются последовательно для одного адреса.
    $lock = $database->queryOne('SELECT GET_LOCK(?, 10) AS acquired', [$submissionLock]);
    $lockAcquired = (int)($lock['acquired'] ?? 0) === 1;
    if (!$lockAcquired) {
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => 'Материал уже обрабатывается. Повторите попытку через несколько секунд.']);
        return;
    }

    $accountId = verifiedAccountId($db);
    $user = $userObj->findByEmail($email);
    if ($accountId !== null && $accountId !== (int)($user['id'] ?? 0)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Используйте почту текущего кабинета или выйдите, чтобы отправить материал с другим адресом.']);
        return;
    }
    if ($user) {
        // Совпадения названия недостаточно. Автор может прислать исправленный файл.
        $candidates = $database->query(
            "SELECT p.id, p.file_path FROM publications p
              JOIN publication_certificates pc ON pc.publication_id = p.id AND pc.user_id = p.user_id
             WHERE p.user_id = ? AND p.source = 'upload'
               AND CAST(p.title AS BINARY) = ? AND CAST(p.annotation AS BINARY) = ?
               AND p.publication_type_id = ? AND p.file_size = ? AND p.created_at > NOW() - INTERVAL 30 MINUTE
               AND CAST(pc.author_name AS BINARY) = ? AND CAST(pc.organization AS BINARY) = ?
               AND CAST(COALESCE(pc.position, '') AS BINARY) = ? AND pc.phone = ?
             ORDER BY p.id DESC",
            [$user['id'], $title, $annotation, $type['id'], $file['size'],
             $_POST['author_name'], $_POST['organization'], $_POST['position'] ?? '', $phone]
        );
        foreach ($candidates as $candidate) {
            $id = (int)$candidate['id'];
            if (!$publicationObj->sameUpload($candidate, $file['tmp_name'], $tagIds)) continue;
            $canView = canAccessPurchaseResource($db, 'publication', $id, (int)$user['id']);
            $result = [
                'success' => true,
                'duplicate' => true,
                'redirect_url' => $canView ? '/opublikovat/?sent=' . $id : '/vhod/?return=%2Fkabinet%2F',
                'message' => $canView ? 'Этот материал уже был отправлен.' : 'Проверьте публикацию в личном кабинете.',
            ];
            if ($canView) $result['publication_id'] = $id;
            sendPublicationSubmission($result);
            return;
        }
    }

    $db->beginTransaction();
    if (!$user) {
        $userId = $userObj->create([
            'email' => $email,
            'full_name' => $_POST['author_name'],
            'phone' => $phone,
            'organization' => $_POST['organization'],
            'profession' => $_POST['position'] ?? ''
        ]);
    } else {
        $userId = $user['id'];
        if ($accountId === (int)$userId) {
            // Update user info if needed. Телефон заполняем только если в профиле пусто,
            // чтобы не затирать ранее сохранённый номер.
            $updateData = [
                'full_name' => $_POST['author_name'],
                'organization' => $_POST['organization'],
                'profession' => $_POST['position'] ?? $user['profession']
            ];
            if (empty($user['phone'])) {
                $updateData['phone'] = $phone;
            }
            $userObj->update($userId, $updateData);
        }
    }

    // Upload file
    $uploadResult = $uploader->upload($_FILES['publication_file']);
    if (!$uploadResult['success']) {
        $db->rollBack();
        echo json_encode([
            'success' => false,
            'field' => 'publication_file',
            'message' => $uploadResult['error'],
        ]);
        return;
    }

    // Extract HTML content from uploaded file for inline display
    $htmlContent = null;
    try {
        require_once __DIR__ . '/../classes/DocumentExtractor.php';
        $extractor = new DocumentExtractor();
        $fullFilePath = __DIR__ . '/../uploads/publications/' . $uploadResult['path'];
        $htmlContent = $extractor->extractHtml($fullFilePath);

        // Ensure content is valid UTF-8 (external tools may return other encodings)
        if ($htmlContent && !mb_check_encoding($htmlContent, 'UTF-8')) {
            $htmlContent = mb_convert_encoding($htmlContent, 'UTF-8', 'CP1251');
        }

        // Safety limit: truncate if content exceeds 1MB
        if ($htmlContent && mb_strlen($htmlContent) > 1000000) {
            $htmlContent = mb_substr($htmlContent, 0, 1000000)
                . '<p><em>Содержание публикации сокращено из-за большого объёма.</em></p>';
        }
    } catch (Throwable $extractError) {
        error_log("Content extraction failed: " . get_class($extractError));
        // $htmlContent remains null — publication is saved without inline content
    }

    // Create publication
    $publicationData = [
        'user_id' => $userId,
        'title' => $title,
        'annotation' => $annotation,
        'publication_type_id' => intval($_POST['publication_type_id']),
        'file_path' => $uploadResult['path'],
        'file_original_name' => mb_substr($uploadResult['original_name'], 0, 255),
        'file_size' => $uploadResult['size'],
        'file_type' => $uploadResult['type'],
        'content' => $htmlContent,
        'tag_ids' => $tagIds,
        'status' => 'pending',
        'certificate_status' => 'pending'
    ];

    $publicationId = $publicationObj->create($publicationData);
    if ($agreement === PublicationEditorial::SUBMISSION_TERMS) {
        (new PublicationEditorial($db))->recordSubmission((int)$publicationId, $accountId);
    }

    // Create certificate record
    $certificateId = $certObj->create([
        'publication_id' => $publicationId,
        'user_id' => $userId,
        'author_name' => $_POST['author_name'],
        'phone' => $phone,
        'organization' => $_POST['organization'],
        'position' => $_POST['position'] ?? '',
        'price' => (float)PUBLICATION_CERTIFICATE_PRICE
    ]);

    $db->commit();
    $committed = true;
    grantGuestResource('publication', (int)$publicationId, (int)$userId);
    $database->queryOne('SELECT RELEASE_LOCK(?)', [$submissionLock]);
    $lockAcquired = false;

    // Сохраняем гостевые права до обращения к модели и не блокируем повторный запрос из браузера.
    session_write_close();
    require_once __DIR__ . '/../classes/PublicationModeration.php';
    $outcome = (new PublicationModeration($db))->check((int)$publicationId);
    $moderationStatus = in_array($outcome['status'], ['approved', 'rejected'], true) ? $outcome['status'] : 'pending';
    $moderationMessage = match ($moderationStatus) {
        'approved' => 'Публикация одобрена и размещена в журнале.',
        'rejected' => 'Публикация отклонена. ' . $outcome['reason'],
        default => 'Публикация отправлена на модерацию.',
    };

    sendPublicationSubmission([
        'success' => true,
        'publication_id' => $publicationId,
        'certificate_id' => $certificateId,
        'redirect_url' => '/opublikovat/?sent=' . $publicationId,
        'message' => 'Публикация успешно создана',
        'moderation_status' => $moderationStatus,
        'moderation_message' => $moderationMessage,
    ]);

} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }

    // Delete uploaded file if exists
    if (!$committed && !empty($uploadResult['success'])) {
        $uploader->delete($uploadResult['path']);
    }

    error_log('Save publication error: ' . get_class($e) . ' / ' . $e->getCode());
    if ($committed) {
        sendPublicationSubmission(['success' => true, 'redirect_url' => '/opublikovat/?sent=' . $publicationId]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Не удалось сохранить материал. Попробуйте ещё раз.']);
    }
} finally {
    if ($lockAcquired) {
        try {
            $database->queryOne('SELECT RELEASE_LOCK(?)', [$submissionLock]);
        } catch (Throwable $lockError) {
            error_log('Publication lock release: ' . $lockError->getMessage());
        }
    }
}
