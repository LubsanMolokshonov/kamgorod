<?php
declare(strict_types=1);

header('Cache-Control: no-store');
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit;
}
$type = $_GET['type'] ?? '';
if (!in_array($type, ['news', 'yandex', 'dzen'], true)) {
    http_response_code(404);
    exit;
}

try {
    require_once __DIR__ . '/config/config.php';
    require_once __DIR__ . '/classes/NewsFeed.php';
    // Публичные XML запрашивают роботы. Сессия и запись активности не требуются.
    $db = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_TIMEOUT => 5]);
    $xml = NewsFeed::render($db, $type, SITE_URL);
    header('Content-Type: ' . ($type === 'news' ? 'application/xml' : 'application/rss+xml') . '; charset=UTF-8');
    if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') echo $xml;
} catch (Throwable $e) {
    error_log('Ошибка новостной ленты ' . $type . ' (' . get_class($e) . ' ' . $e->getCode() . ')');
    http_response_code(503);
    header('Retry-After: 300');
    header('Content-Type: text/plain; charset=UTF-8');
    if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') echo 'Лента временно недоступна';
}
