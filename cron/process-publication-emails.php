#!/usr/bin/env php
<?php
/** Регулярный запуск раз в пять минут с --send. Без флага только проверка, без записей и уведомлений. */
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }
if ($argc > 2 || ($argc === 2 && !in_array($argv[1], ['--send', '--dry-run'], true))) {
    fwrite(STDERR, "Использование: php cron/process-publication-emails.php [--send|--dry-run]\n");
    exit(2);
}
$send = ($argv[1] ?? '') === '--send';
set_time_limit(0);
define('BASE_PATH', dirname(__DIR__));
require_once BASE_PATH . '/config/database.php';
require_once BASE_PATH . '/classes/PublicationEmailChain.php';

if ($send) TelegramNotifier::registerFatalHandler('process-publication-emails');
try {
    $results = (new PublicationEmailChain($db))->processPendingEmails($send);
    echo date('Y-m-d H:i:s') . ($send ? ' Режим отправки ' : ' Проверка без отправки ')
        . json_encode($results, JSON_UNESCAPED_UNICODE) . PHP_EOL;
    if ($send && !$results['busy']) {
        TelegramNotifier::instance($db)->checkEmailFailureThreshold(
            'publication_email_log', 'publication_email_mass_failures', 'цепочка публикаций'
        );
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Не удалось обработать очередь публикаций. ' . get_class($e) . PHP_EOL);
    if ($send) {
        TelegramNotifier::instance($db)->alert(
            'cron_exception_process-publication-emails',
            'Ошибка обработки писем о публикациях',
            ['type' => get_class($e), 'file' => basename($e->getFile()), 'line' => $e->getLine()],
            'critical'
        );
    }
    exit(1);
}
