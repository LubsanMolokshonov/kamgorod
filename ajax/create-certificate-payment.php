<?php
/**
 * Create Certificate Payment AJAX Handler
 * Adds publication certificate to cart
 */

// Error handling - only log, don't display
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

// Start session if not already started
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/User.php';
require_once __DIR__ . '/../classes/Publication.php';
require_once __DIR__ . '/../classes/PublicationCertificate.php';
require_once __DIR__ . '/../includes/session.php';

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

// Get publication ID
$publicationId = intval($_POST['publication_id'] ?? 0);
if (!$publicationId) {
    echo json_encode(['success' => false, 'message' => 'ID публикации не указан']);
    exit;
}

try {
    $database = new Database($db);
    $publicationObj = new Publication($db);
    $certObj = new PublicationCertificate($db);

    // Get publication
    $publication = $publicationObj->getById($publicationId);
    if (!$publication) {
        echo json_encode(['success' => false, 'message' => 'Публикация не найдена']);
        exit;
    }

    if (!canAccessPurchaseResource($db, 'publication', (int)$publicationId, (int)$publication['user_id'])) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Подтвердите вход по почте владельца документа.']);
        exit;
    }

    if ($publication['status'] !== 'published') {
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => 'Свидетельство можно оформить после публикации материала.']);
        exit;
    }

    foreach (['author_name'=>55,'organization'=>255,'position'=>255,'city'=>255] as $field=>$max) {
        $value = $_POST[$field] ?? '';
        if (!is_string($value) || !mb_check_encoding($value,'UTF-8') || mb_strlen(trim($value))>$max
            || (in_array($field,['author_name','organization'],true) && trim($value)==='')) {
            http_response_code(422);
            echo json_encode(['success'=>false,'message'=>'Проверьте ФИО, организацию и длину полей.']);
            exit;
        }
        $_POST[$field] = trim($value);
    }
    $date = $_POST['publication_date'] ?? '';
    if (!is_string($date) || !preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D', $date, $parts)
        || (int)$parts[1]<1000 || !checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1])
        || !in_array($_POST['template_id'] ?? '', ['1','2','3','4','5','6'], true)) {
        http_response_code(422);
        echo json_encode(['success'=>false,'message'=>'Проверьте дату публикации и шаблон.']);
        exit;
    }

    // Get or create certificate
    $certificate = $certObj->getByPublicationId($publicationId);
    if ($certificate && ($certificate['status'] !== 'pending' || (int)$certificate['user_id'] !== (int)$publication['user_id'])) {
        echo json_encode(['success' => false, 'message' => 'Проверьте уже оформленный документ в кабинете.']);
        exit;
    }
    if (!$certificate) {
        // Create certificate with provided data
        $certificateId = $certObj->create([
            'publication_id' => $publicationId,
            'user_id' => $publication['user_id'],
            'author_name' => $_POST['author_name'] ?? (verifiedAccountId($db) ? $publication['author_name'] : ''),
            'organization' => $_POST['organization'] ?? '',
            'position' => $_POST['position'] ?? '',
            'city' => $_POST['city'] ?? '',
            'publication_date' => $_POST['publication_date'] ?? date('Y-m-d'),
            'template_id' => intval($_POST['template_id'] ?? 1),
            'price' => (float)PUBLICATION_CERTIFICATE_PRICE
        ]);
        $certificate = $certObj->getById($certificateId);
    } else {
        // Update certificate data
        $updateData = [
            'author_name' => $_POST['author_name'] ?? $certificate['author_name'],
            'organization' => $_POST['organization'] ?? $certificate['organization'],
            'position' => $_POST['position'],
            'city' => $_POST['city'],
            'template_id' => intval($_POST['template_id'] ?? $certificate['template_id'])
        ];

        $updateData['publication_date'] = $date;
        $database->update('publication_certificates', $updateData, "id=? AND user_id=? AND status='pending'",
            [$certificate['id'],$publication['user_id']]);

        // Refresh certificate data
        $certificate = $certObj->getById($certificate['id']);
    }

    if (!$certificate || $certificate['status'] !== 'pending') {
        echo json_encode(['success'=>false,'message'=>'Проверьте статус свидетельства в кабинете.']);
        exit;
    }
    grantGuestResource('publication_cert', (int)$certificate['id'], (int)$publication['user_id']);
    // Добавляем позицию в текущую корзину
    addCertificateToCart($certificate['id']);

    // Sync specializations to user profile for recommendations
    if (verifiedAccountId($db)) {
        try {
            syncUserSpecializations($db, $publication['user_id'], 'publication_specializations', 'publication_id', $publicationId);
        } catch (Throwable $e) {
            error_log('Certificate recommendations: ' . get_class($e));
        }
    }

    echo json_encode([
        'success' => true,
        'redirect_url' => '/korzina/',
        'certificate_id' => $certificate['id'],
        'message' => 'Свидетельство добавлено в корзину',
        'ecommerce' => [
            'id' => 'pub-' . $publicationId,
            'name' => $publication['title'],
            'price' => (float)($certificate['price'] ?? PUBLICATION_CERTIFICATE_PRICE),
            'category' => 'Публикации'
        ]
    ]);

} catch (Throwable $e) {
    error_log("Certificate add to cart error: " . $e->getMessage() . " in " . $e->getFile() . ":" . $e->getLine());
    echo json_encode(['success' => false, 'message' => 'Не удалось добавить свидетельство в корзину. Попробуйте ещё раз.']);
}
