<?php
declare(strict_types=1);

if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

/**
 * Проверка очереди без вызовов модели и изменения БД
 * php scripts/retry-publication-moderation.php --ids=1132,1133,1134,1135
 * Периодическое восстановление только новых работ после 1135
 * php scripts/retry-publication-moderation.php --since-id=1135 --send
 * Ручная проверка архивных оплаченных работ без решения и текста. Почту не ставит в очередь.
 * php scripts/retry-publication-moderation.php --legacy-paid --ids=6,10,11,12,13,14
 */
$ids = [];
$sinceId = null;
$send = false;
$legacyPaid = false;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--send' && !$send) {
        $send = true;
    } elseif ($arg === '--legacy-paid' && !$legacyPaid) {
        $legacyPaid = true;
    } elseif (!$ids && $sinceId === null && preg_match('/^--ids=([1-9]\d{0,9}(?:,[1-9]\d{0,9}){0,9})$/D', $arg, $match)) {
        $ids = array_values(array_unique(array_map('intval', explode(',', $match[1]))));
    } elseif (!$ids && $sinceId === null && preg_match('/^--since-id=([1-9]\d{0,9})$/D', $arg, $match)) {
        $sinceId = (int)$match[1];
    } else {
        fwrite(STDERR, "Проверьте параметры. Разрешены --ids=1,2 либо --since-id=2 и необязательный --send.\n");
        exit(2);
    }
}
if ($legacyPaid && !$ids) {
    fwrite(STDERR, "Архивные оплаченные работы можно проверять только по явному списку --ids.\n");
    exit(2);
}
if (!$ids && $sinceId === null) {
    fwrite(STDERR, "Нужны --ids=1,2 (до 10 номеров) либо --since-id=2 (строго после указанного номера).\n");
    exit(2);
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../classes/PublicationModeration.php';

$lock = 'fgos:retry_publication_moderation';
$locked = false;
$code = 0;
try {
    if ($send) {
        $helper = new Database($db);
        $locked = (int)$helper->queryOne('SELECT GET_LOCK(?, 0) AS acquired', [$lock])['acquired'] === 1;
        if (!$locked) {
            fwrite(STDERR, "Повторная проверка уже выполняется.\n");
            exit(1);
        }
    }
    $moderation = new PublicationModeration($db);
    $batch = $legacyPaid ? array_map(static fn($id) => ['id' => $id], $ids) : $moderation->candidates($ids, $sinceId);
    printf("%s. К проверке %d.\n", $send ? 'Повторная проверка' : 'Предпросмотр', count($batch));
    foreach ($batch as $item) {
        $id = (int)$item['id'];
        $failures = (int)($item['failures'] ?? 0);
        if (!$send && !$legacyPaid) {
            printf("#%d, прошлых ошибок %d\n", $id, $failures);
            continue;
        }
        try {
            $status = $legacyPaid ? $moderation->legacyPaid($id, $send) : $moderation->check($id, $failures)['status'];
            printf("#%d %s\n", $id, $status);
            if (($legacyPaid && !in_array($status, ['eligible', 'approved'], true))
                || in_array($status, ['api_failure', 'manual'], true)) {
                error_log("Publication moderation retry: #{$id} {$status}");
                $code = 1;
            }
        } catch (Throwable $e) {
            error_log("Publication moderation retry: #{$id} " . get_class($e));
            $code = 1;
        }
        if ($send) usleep(400000);
    }
} catch (Throwable $e) {
    error_log('Publication moderation retry: ' . get_class($e));
    $code = 1;
} finally {
    if ($locked) $helper->queryOne('SELECT RELEASE_LOCK(?)', [$lock]);
}
exit($code);
