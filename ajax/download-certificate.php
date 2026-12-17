<?php
/**
 * Download Publication Certificate
 * Generates and streams the certificate PDF
 */

session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/PublicationCertificate.php';

header('Cache-Control: private, no-store');

// Get certificate ID
$certificateId = intval($_GET['id'] ?? 0);

if (!$certificateId) {
    http_response_code(400);
    die('ID свидетельства не указан');
}

$certObj = new PublicationCertificate($db);

// Get certificate
$certificate = $certObj->getById($certificateId);

if (!$certificate || !canAccessPurchaseResource($db, 'publication_cert', $certificateId, (int)$certificate['user_id'])) {
    http_response_code(404);
    die('Свидетельство не найдено');
}

// Check if paid
if ($certificate['status'] !== 'paid' && $certificate['status'] !== 'ready') {
    http_response_code(403);
    die('Свидетельство не оплачено');
}

session_write_close();
try {
    $pdfPath = $certObj->downloadPath($certificateId, (int)$certificate['user_id']);
} catch (Throwable $e) {
    error_log('Publication certificate #' . $certificateId . ' ' . get_class($e));
    $pdfPath = null;
}
if (!$pdfPath) {
    http_response_code(409);
    die('Сейчас документ недоступен. Проверьте статус публикации или обратитесь в поддержку. Повторно оплачивать не нужно.');
}

// Stream file
$filename = 'svidetelstvo_' . $certificate['certificate_number'] . '.pdf';

header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . filesize($pdfPath));
header('Cache-Control: no-cache, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

$bytes = readfile($pdfPath);
if ($bytes > 0 && !empty($_ENV['EMAIL_GROWTH_EXPERIMENTS']) && is_file(__DIR__ . '/../classes/EmailGrowthH07.php')) {
    require_once __DIR__ . '/../classes/EmailGrowthH07.php';
    EmailGrowthH07::onDownload($db, 'publication_cert', (int)$certificateId, $bytes);
}
if ($bytes > 0 && !empty($_ENV['EMAIL_GROWTH_EXPERIMENTS']) && is_file(__DIR__ . '/../classes/EmailGrowthH05.php')) {
    require_once __DIR__ . '/../classes/EmailGrowthH05.php';
    EmailGrowthH05::onDownload($db, 'publication_cert', (int)$certificateId, $bytes);
}
exit;
