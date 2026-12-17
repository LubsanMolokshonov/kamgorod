<?php
/**
 * Download Diploma AJAX Endpoint
 * Generates and serves diploma PDF files
 */

session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/Diploma.php';
require_once __DIR__ . '/../includes/session.php';

header('Cache-Control: private, no-store');

// Get parameters
$registrationId = $_GET['registration_id'] ?? null;
$recipientType = $_GET['type'] ?? 'participant'; // 'participant' or 'supervisor'

if (!$registrationId) {
    http_response_code(400);
    die('Registration ID is required');
}

// Validate recipient type
if (!in_array($recipientType, ['participant', 'supervisor'])) {
    http_response_code(400);
    die('Invalid recipient type');
}

try {
    $diploma = new Diploma($db);

    $owner = $db->prepare("SELECT user_id FROM registrations WHERE id=? AND status IN ('paid','diploma_ready')");
    $owner->execute([(int)$registrationId]);
    if (!canAccessPurchaseResource($db, 'registration', (int)$registrationId, (int)$owner->fetchColumn())) {
        http_response_code(403);
        exit('Нет доступа к документу');
    }

    // Generate or retrieve diploma
    $result = $diploma->generate($registrationId, $recipientType);

    if (!$result['success']) {
        http_response_code(400);
        die($result['message']);
    }

    // Get the PDF file path
    $pdfPath = __DIR__ . '/..' . $result['pdf_path'];

    if (!file_exists($pdfPath)) {
        http_response_code(404);
        die('Diploma file not found');
    }

    // Increment download counter
    $stmt = $db->prepare("
        SELECT id FROM diplomas
        WHERE registration_id = ? AND recipient_type = ?
    ");
    $stmt->execute([$registrationId, $recipientType]);
    $diplomaRecord = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($diplomaRecord) {
        $diploma->incrementDownloadCount($diplomaRecord['id']);
    }

    // Set headers for PDF download
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="diploma_' . $registrationId . '_' . $recipientType . '.pdf"');
    header('Content-Length: ' . filesize($pdfPath));
    header('Cache-Control: private, max-age=0, must-revalidate');
    header('Pragma: public');

    // Output file
    $bytes = readfile($pdfPath);
    if ($bytes > 0 && !empty($_ENV['EMAIL_GROWTH_EXPERIMENTS']) && is_file(__DIR__ . '/../classes/EmailGrowthH07.php')) {
        require_once __DIR__ . '/../classes/EmailGrowthH07.php';
        EmailGrowthH07::onDownload($db, 'registration', (int)$registrationId, $bytes);
    }
    if ($bytes > 0 && !empty($_ENV['EMAIL_GROWTH_EXPERIMENTS']) && is_file(__DIR__ . '/../classes/EmailGrowthH05.php')) {
        require_once __DIR__ . '/../classes/EmailGrowthH05.php';
        EmailGrowthH05::onDownload($db, 'registration', (int)$registrationId, $bytes);
    }
    exit;

} catch (Exception $e) {
    error_log("Download diploma error: " . $e->getMessage());
    http_response_code(500);
    die('Server error');
}
