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
if (!isset($_FILES['publication_file']) || $_FILES['publication_file']['error'] === UPLOAD_ERR_NO_FILE) {
    echo json_encode(['success' => false, 'field' => 'publication_file', 'message' => 'Необходимо прикрепить файл публикации']);
    exit;
}

// Validate tags (at least one direction required)
$tagIds = $_POST['tag_ids'] ?? [];
if (!is_array($tagIds) || !$tagIds) {
    echo json_encode(['success' => false, 'message' => 'Выберите хотя бы одно направление']);
    exit;
}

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
        $duplicate = $database->queryOne(
            "SELECT id FROM publications
             WHERE user_id = ? AND title = ? AND created_at > (NOW() - INTERVAL 30 MINUTE)
             ORDER BY id DESC LIMIT 1",
            [$user['id'], $title]
        );
        if ($duplicate) {
            $id = (int)$duplicate['id'];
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
    } catch (Exception $extractError) {
        error_log("Content extraction failed: " . $extractError->getMessage());
        // $htmlContent remains null — publication is saved without inline content
    }

    // Create publication
    $publicationData = [
        'user_id' => $userId,
        'title' => $title,
        'annotation' => $annotation,
        'publication_type_id' => intval($_POST['publication_type_id']),
        'file_path' => $uploadResult['path'],
        'file_original_name' => $uploadResult['original_name'],
        'file_size' => $uploadResult['size'],
        'file_type' => $uploadResult['type'],
        'content' => $htmlContent,
        'tag_ids' => array_map('intval', $tagIds),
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

    // === AI Moderation via Yandex GPT ===
    $moderationStatus = 'pending';
    $moderationMessage = 'Публикация отправлена на модерацию.';

    try {
        require_once __DIR__ . '/../config/config.php';
        require_once __DIR__ . '/../classes/YandexGPTModerator.php';

        $moderator = new YandexGPTModerator();
        $moderationResult = $moderator->moderate($title, $annotation);

        if ($moderationResult['is_educational']) {
            $publicationObj->approve($publicationId);
            $publicationObj->update($publicationId, [
                'moderation_type' => 'auto_approved',
                'moderated_at' => date('Y-m-d H:i:s'),
                'gpt_confidence' => $moderationResult['confidence'],
            ]);
            $moderationStatus = 'approved';
            $moderationMessage = 'Публикация одобрена и размещена в журнале.';
        } else {
            $publicationObj->reject($publicationId, $moderationResult['reason']);
            $publicationObj->update($publicationId, [
                'moderation_type' => 'auto_rejected',
                'moderated_at' => date('Y-m-d H:i:s'),
                'gpt_confidence' => $moderationResult['confidence'],
            ]);
            $moderationStatus = 'rejected';
            $moderationMessage = 'Публикация отклонена: ' . $moderationResult['reason'];
        }

        // Write to audit log
        $database->insert('moderation_log', [
            'publication_id' => $publicationId,
            'action' => $moderationResult['is_educational'] ? 'auto_approved' : 'auto_rejected',
            'reason' => $moderationResult['reason'],
            'confidence' => $moderationResult['confidence'],
            'gpt_raw_response' => $moderationResult['raw_response'] ?? null,
        ]);

    } catch (Exception $moderationError) {
        // API failure — publication stays as 'pending' for manual review
        error_log("YandexGPT moderation error for publication #{$publicationId}: " . $moderationError->getMessage());

        try {
            $database->insert('moderation_log', [
                'publication_id' => $publicationId,
                'action' => 'api_failure',
                'reason' => $moderationError->getMessage(),
            ]);
            $publicationObj->update($publicationId, [
                'moderation_type' => 'pending_manual',
            ]);
        } catch (Exception $logError) {
            error_log("Failed to log moderation error: " . $logError->getMessage());
        }
    }
    // === End AI Moderation ===

    // === Schedule Email Chain ===
    try {
        require_once __DIR__ . '/../classes/PublicationEmailChain.php';
        $pubEmailChain = new PublicationEmailChain($db);

        if ($moderationStatus === 'approved') {
            $pubEmailChain->scheduleInitialEmail($publicationId);
        } elseif ($moderationStatus === 'rejected') {
            $pubEmailChain->scheduleRejectedEmail($publicationId);
        }
    } catch (Exception $emailChainError) {
        error_log("Publication email chain error for #{$publicationId}: " . $emailChainError->getMessage());
    }
    // === End Email Chain ===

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

    error_log("Save publication error: " . $e->getMessage());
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
