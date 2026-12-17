<?php
/**
 * Download Webinar Certificate
 * Generates and streams the certificate PDF
 */

session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/WebinarCertificate.php';

header('Cache-Control: private, no-store');

// Get certificate ID
$certificateId = intval($_GET['id'] ?? 0);

if (!$certificateId) {
    http_response_code(400);
    die('ID сертификата не указан');
}

$webCertObj = new WebinarCertificate($db);

// Get certificate
$certificate = $webCertObj->getById($certificateId);

if (!$certificate || !canAccessPurchaseResource($db, 'webinar_cert', $certificateId, (int)$certificate['user_id'])) {
    http_response_code(404);
    die('Сертификат не найден');
}

// Check if paid
if ($certificate['status'] !== 'paid' && $certificate['status'] !== 'ready') {
    http_response_code(403);
    die('Сертификат не оплачен');
}

// Generate if not ready
if ($certificate['status'] !== 'ready' || !$certificate['pdf_path']) {
    $result = $webCertObj->generate($certificateId);
    if (!$result['success']) {
        http_response_code(500);
        die('Ошибка генерации: ' . $result['message']);
    }
    $certificate = $webCertObj->getById($certificateId);
}

// Get PDF path
$pdfPath = __DIR__ . '/..' . $certificate['pdf_path'];

if (!file_exists($pdfPath)) {
    // Try to regenerate
    $result = $webCertObj->generate($certificateId);
    if (!$result['success']) {
        http_response_code(500);
        die('Файл сертификата не найден');
    }
    $pdfPath = __DIR__ . '/..' . $result['pdf_path'];
}

// Stream file
$filename = 'sertifikat_' . $certificate['certificate_number'] . '.pdf';

header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . filesize($pdfPath));
header('Cache-Control: no-cache, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

$bytes = readfile($pdfPath);
if ($bytes > 0 && !empty($_ENV['EMAIL_GROWTH_EXPERIMENTS']) && is_file(__DIR__ . '/../classes/EmailGrowthH07.php')) {
    require_once __DIR__ . '/../classes/EmailGrowthH07.php';
    EmailGrowthH07::onDownload($db, 'webinar_cert', (int)$certificateId, $bytes);
}
if ($bytes > 0 && !empty($_ENV['EMAIL_GROWTH_EXPERIMENTS']) && is_file(__DIR__ . '/../classes/EmailGrowthH05.php')) {
    require_once __DIR__ . '/../classes/EmailGrowthH05.php';
    EmailGrowthH05::onDownload($db, 'webinar_cert', (int)$certificateId, $bytes);
}
exit;
