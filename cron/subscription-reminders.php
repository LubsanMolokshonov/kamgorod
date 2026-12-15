#!/usr/bin/env php
<?php
declare(strict_types=1);

if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

// Штатный ежечасный cron. Проверка кандидатов без отправки и записи в базу — с --dry-run.
if (array_diff(array_slice($argv, 1), ['--dry-run'])) {
    fwrite(STDERR, "Использование: php cron/subscription-reminders.php [--dry-run]\n");
    exit(2);
}
set_time_limit(0);
define('BASE_PATH', dirname(__DIR__));
require_once BASE_PATH . '/config/database.php';
require_once BASE_PATH . '/classes/SubscriptionReminders.php';

try {
    $reminders = new SubscriptionReminders(
        $db, SUBSCRIPTION_AUTORENEW_ENABLED, SUBSCRIPTION_RENEW_NOTICE_DAYS, SUBSCRIPTION_RENEW_LEAD_DAYS
    );
    $send = null;
    if (EMAIL_SENDING_ENABLED && !in_array('--dry-run', $argv, true)) {
        require_once BASE_PATH . '/includes/email-helper.php';
        $send = static fn(bool $auto, int $userId, int $id): bool => $auto
            ? sendSubscriptionAutoRenewNoticeEmail($userId, $id)
            : sendSubscriptionExpiringEmail($userId, $id);
    }
    $stats = $reminders->run($send);
    $mode = $send ? 'Напоминания' : 'Проверка без отправки';
    echo date('Y-m-d H:i:s') . " - $mode " . json_encode($stats, JSON_THROW_ON_ERROR) . PHP_EOL;
    if ($stats['errors']) exit(1);
} catch (Throwable $e) {
    fwrite(STDERR, date('Y-m-d H:i:s') . ' - Сбой напоминаний о подписке (' . get_class($e) . ')' . PHP_EOL);
    exit(1);
}
