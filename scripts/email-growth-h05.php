<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

$args = array_slice($argv, 1);
if (!in_array($args, [[], ['--dry-run'], ['--send']], true)) {
    fwrite(STDERR, "Использование: php scripts/email-growth-h05.php [--dry-run|--send]\n");
    exit(2);
}
try {
    require_once __DIR__ . '/../config/config.php';
    require_once __DIR__ . '/../classes/EmailGrowthH05Mail.php';
    if (!EmailGrowthH05::enabled() || !defined('EMAIL_SENDING_ENABLED') || !EMAIL_SENDING_ENABLED) {
        echo "H05 или отправка писем выключены.\n";
        exit(0);
    }
    if ($args === ['--send']) {
        $lock = fopen(sys_get_temp_dir() . '/fgos-email-growth-h05.lock', 'c');
        if (!$lock) {
            throw new RuntimeException('H05: нет доступа к файлу блокировки');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            echo "H05 уже запущен.\n";
            exit(0);
        }
    }
    require_once __DIR__ . '/../config/database.php';
    $stats = EmailGrowthH05Mail::run($db, $args, [EmailDispatcher::class, 'send']);
    echo json_encode($stats, JSON_THROW_ON_ERROR) . PHP_EOL;
    exit($stats['failed'] ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, "H05: ошибка проверки или обработки очереди.\n");
    exit(1);
}
