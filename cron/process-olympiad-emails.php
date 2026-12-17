#!/usr/bin/env php
<?php
// Без флагов и с --dry-run только читаем. Боевой запуск раз в пять минут с --send.
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die('CLI only');
}

if ($argc > 2 || !in_array($argv[1] ?? '--dry-run', ['--dry-run', '--send'], true)) {
    fwrite(STDERR, "Использование: php cron/process-olympiad-emails.php [--dry-run|--send]\n");
    exit(2);
}
$dryRun = ($argv[1] ?? '') !== '--send';
set_time_limit(0);

define('BASE_PATH', dirname(__DIR__));

require_once BASE_PATH . '/config/config.php';
require_once BASE_PATH . '/config/database.php';
require_once BASE_PATH . '/classes/OlympiadEmailChain.php';
require_once BASE_PATH . '/classes/TelegramNotifier.php';

if (!$dryRun) {
    TelegramNotifier::registerFatalHandler('process-olympiad-emails');
    // Блокировка привязана к соединению. Другой контейнер или долгий прогон
    // не сможет отобрать её по истечении условного таймаута.
    $lock = $db->query("SELECT GET_LOCK('fgos.olympiad_email_chain', 0)")->fetchColumn();
    if ((string)$lock !== '1') {
        if ((string)$lock !== '0') {
            throw new RuntimeException('Не удалось проверить блокировку очереди олимпиад');
        }
        echo "Очередь олимпиад уже обрабатывается.\n";
        exit(0);
    }
}

$exitCode = 0;
try {
    echo date('Y-m-d H:i:s') . ($dryRun ? " — пробный прогон\n" : " — отправка\n");
    $chain = new OlympiadEmailChain($db);
    echo json_encode($chain->processQueues($dryRun)) . "\n";
    if (!$dryRun) {
        TelegramNotifier::instance($db)->checkEmailFailureThreshold(
            'olympiad_email_log',
            'olympiad_email_mass_failures',
            'цепочка олимпиад'
        );
    }
} catch (Throwable $e) {
    $exitCode = 1;
    fwrite(STDERR, "Ошибка очереди олимпиад: " . get_class($e) . " в " . basename($e->getFile()) . ":" . $e->getLine() . "\n");
    if (!$dryRun) {
        TelegramNotifier::instance($db)->alert(
            'cron_exception_process-olympiad-emails',
            '[Cron] Exception: process-olympiad-emails',
            ['error' => get_class($e), 'file' => $e->getFile(), 'line' => $e->getLine()],
            'critical'
        );
    }
} finally {
    if (!$dryRun) {
        $db->query("SELECT RELEASE_LOCK('fgos.olympiad_email_chain')");
    }
}
exit($exitCode);
