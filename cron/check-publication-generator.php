<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

// Запуск каждые пять минут. Без --send только сводка, без обращений в Telegram.
$args = array_slice($argv, 1);
if (!in_array($args, [[], ['--dry-run'], ['--send']], true)) {
    fwrite(STDERR, "Использование: php cron/check-publication-generator.php [--dry-run|--send]\n");
    exit(2);
}
$send = $args === ['--send'];
if ($send) {
    $lock = fopen(__FILE__, 'r');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit($lock ? 0 : 1);
}

require_once __DIR__ . '/../config/database.php';
if ($send) require_once __DIR__ . '/../classes/TelegramNotifier.php';

/** Учитываем только известные события. Старый лог может содержать ответы API. */
function generatorFailures(string $path, int $now, int $window): array
{
    $file = is_readable($path) ? fopen($path, 'rb') : false;
    if (!$file) throw new RuntimeException('Журнал недоступен');
    $msk = new DateTimeZone('Europe/Moscow');
    $since = (new DateTimeImmutable('@' . ($now - $window)))->setTimezone($msk)->format('Y-m-d H:i:s');
    $until = (new DateTimeImmutable('@' . $now))->setTimezone($msk)->format('Y-m-d H:i:s');
    $auth = [401 => 0, 403 => 0];
    $finalAuth = $auth;
    $failures = ['generate' => 0, 'edit' => 0];
    try {
        $size = fstat($file)['size'];
        // Не читаем многомесячный журнал целиком. Пропускаем неполную строку в начале.
        if ($size > 2097152) {
            if (fseek($file, -2097152, SEEK_END) !== 0) throw new RuntimeException('Ошибка чтения журнала');
            fgets($file);
        }
        while (($line = fgets($file)) !== false) {
            $ts = substr($line, 0, 19);
            if ($ts <= $since || $ts > $until) continue;
            if (!preg_match('/^.{19} \[GENERATOR\] (API HTTP error|Article generation failed) (\{.*\})$/D', rtrim($line), $hit)) continue;
            $details = json_decode($hit[2], true);
            $code = (int)($details['http_code'] ?? 0);
            if ($hit[1] === 'API HTTP error') {
                if (isset($auth[$code])) $auth[$code]++;
            } elseif (isset($finalAuth[$code])) {
                $finalAuth[$code]++;
            } else {
                // Успех на второй попытке после временного сбоя не считается отказом.
                $failures[($details['operation'] ?? '') === 'edit' ? 'edit' : 'generate']++;
            }
        }
        if (!feof($file)) throw new RuntimeException('Ошибка чтения журнала');
    } finally {
        fclose($file);
    }
    // Один отказ может попасть в лог и на уровне HTTP, и на уровне всей операции.
    foreach ($auth as $code => $count) $auth[$code] = max($count, $finalAuth[$code]);
    return [$auth, $failures];
}

/** В окно должна попасть последняя попытка, предыдущая могла быть гораздо раньше. */
function moderationFailures(PDO $db, int $now, int $window): array
{
    $stmt = $db->prepare(
        "SELECT COUNT(*) AS repeated, COUNT(t.moderated_at) AS manual
         FROM (
             SELECT p.id, p.moderated_at
               FROM publications p JOIN moderation_log m ON m.publication_id = p.id
              WHERE p.source = 'upload' AND p.status = 'pending' AND p.moderation_type = 'pending_manual'
              GROUP BY p.id, p.moderated_at
             HAVING COUNT(*) >= 2 AND COUNT(*) = SUM(CASE WHEN m.action = 'api_failure' THEN 1 ELSE 0 END)
                AND MAX(m.created_at) > ? AND MAX(m.created_at) <= ?
         ) t"
    );
    $stmt->execute([gmdate('Y-m-d H:i:s', $now - $window), gmdate('Y-m-d H:i:s', $now)]);
    return array_map('intval', $stmt->fetch(PDO::FETCH_ASSOC));
}

// Окно перекрывает два запуска. Штатный TelegramNotifier дедуплицирует ключ 600 секунд.
$now = time();
$window = 600;
$alerts = [];
$errors = [];
try {
    [$auth, $failures] = generatorFailures(__DIR__ . '/../logs/generator.log', $now, $window);
    if (array_sum($auth) > 0) {
        $alerts['publication_generator_auth'] = ['critical', 'Нет доступа к модели генератора статей', [
            'HTTP 401' => $auth[401], 'HTTP 403' => $auth[403],
            'Проверить' => 'Действие ключа и права сервисного аккаунта на каталог Yandex Cloud',
        ]];
    }
    if (array_sum($failures) > 0) {
        $alerts['publication_generator_failure'] = [
            array_sum($failures) >= 3 ? 'critical' : 'warning', 'Не удалось подготовить текст статьи',
            ['Генерация' => $failures['generate'], 'Редактирование' => $failures['edit']],
        ];
    }
} catch (Throwable $e) {
    $errors[] = 'generator.log';
}
try {
    $moderation = moderationFailures($db, $now, $window);
    if ($moderation['repeated'] > 0) {
        $alerts['publication_moderation_repeated_failure'] = [
            $moderation['manual'] ? 'critical' : 'warning', 'Повторные ошибки API при проверке публикаций',
            ['Ожидают решения' => $moderation['repeated'], 'Переданы на ручную проверку' => $moderation['manual']],
        ];
    }
} catch (Throwable $e) {
    $errors[] = 'moderation_log';
}
if ($errors) {
    $alerts['publication_generator_monitor'] = [
        'warning', 'Проверка генератора публикаций неполна', ['Нет данных' => implode(', ', $errors)],
    ];
}
$summary = ['mode' => $send ? 'send' : 'dry-run', 'window_seconds' => $window, 'alerts' => []];
foreach ($alerts as $key => [$level, $title, $context]) {
    $context['Период'] = 'Последние 10 минут';
    $result = 'dry-run';
    if ($send) {
        $result = TelegramNotifier::instance($db)->alert($key, $title, $context, $level) ? 'sent' : 'skipped_or_failed';
    }
    $summary['alerts'][$key] = ['level' => $level, 'context' => $context, 'result' => $result];
}
echo json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
exit($errors ? 1 : 0);
