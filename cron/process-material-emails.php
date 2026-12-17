#!/usr/bin/env php
<?php
/**
 * Cron Script: Email-цепочки генератора материалов ФОП
 *
 * Треки: onboarding, balance, reactivation и preview_abandon.
 * Планировщики сканеров (balance/reactivation) запускаются раз в сутки (гейт по дате-файлу),
 * рассылка очереди — каждый прогон.
 *
 * Каждые 5 минут с --send. Без флага только чтение текущей пачки.
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die('CLI only');
}

set_time_limit(0);

define('BASE_PATH', dirname(__DIR__));

require_once BASE_PATH . '/config/config.php';
require_once BASE_PATH . '/config/database.php';
require_once BASE_PATH . '/classes/MaterialTokenEmailChain.php';
require_once BASE_PATH . '/classes/TelegramNotifier.php';

$chain = new MaterialTokenEmailChain($db);
if (array_slice($argv, 1) !== ['--send'] || (defined('EMAIL_SENDING_ENABLED') && !EMAIL_SENDING_ENABLED)) {
    $results = $chain->processPendingEmails();
    echo "Без отправки. Подходят: {$results['eligible']}, пропущено: {$results['skipped']}\n";
    exit(0);
}

TelegramNotifier::registerFatalHandler('process-material-emails');
$lock = fopen('/tmp/material_email_chain_cron.lock', 'c');
if (!$lock) exit(1);
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    echo "Обработка писем материалов уже запущена.\n";
    exit(0);
}

try {
    // Сканеры balance/reactivation — раз в сутки (гейт по дате в /tmp)
    $planMarker = '/tmp/material_email_plan_date.txt';
    $today = date('Y-m-d');
    $lastPlan = file_exists($planMarker) ? trim((string)file_get_contents($planMarker)) : '';
    if ($lastPlan !== $today) {
        $balPlanned = $chain->planBalanceCampaign();
        $rePlanned  = $chain->planReactivation();
        file_put_contents($planMarker, $today);
        echo date('Y-m-d H:i:s') . " - Planned: balance {$balPlanned}, reactivation {$rePlanned}\n";
    }

    $results = $chain->processPendingEmails(true);
    echo date('Y-m-d H:i:s') . " - Done. Sent: {$results['sent']}, Failed: {$results['failed']}, Skipped: {$results['skipped']}\n";

    TelegramNotifier::instance($db)->checkEmailFailureThreshold(
        'material_email_log',
        'material_email_mass_failures',
        'цепочка материалов ФОП'
    );

} catch (Throwable $e) {
    echo date('Y-m-d H:i:s') . " - ERROR: " . $e->getMessage() . "\n";
    error_log("Material Email Chain Cron Error: " . $e->getMessage());
    TelegramNotifier::instance($db)->alert(
        'cron_exception_process-material-emails',
        '[Cron] Exception: process-material-emails',
        ['error' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()],
        'critical'
    );

} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
