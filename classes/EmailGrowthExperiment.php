<?php
declare(strict_types=1);

/** Назначение группы и учёт первых событий без доступа к почтовому транспорту. */
final class EmailGrowthExperiment
{
    private const GROUPS = [
        [1, 2, 8, 11, 12], [3, 15, 21], [4, 14, 20, 23],
        [5, 7, 13, 16, 18], [6, 17], [10, 19], [9], [22],
    ];

    private const EVENTS = [
        'shown', 'clicked', 'sent', 'skipped', 'opened', 'downloaded', 'started',
        'completed', 'paid', 'failed', 'requested', 'submitted', 'accepted',
        'dismissed', 'suppressed',
    ];

    /** Штатная работа всех сценариев без контрольной группы. */
    public static function live(): bool
    {
        return ($_ENV['EMAIL_GROWTH_EXPERIMENTS'] ?? '') === 'all';
    }

    public static function enabled(int $hypothesis): bool
    {
        if (self::live()) {
            return $hypothesis >= 1 && $hypothesis <= 23;
        }
        $raw = $_ENV['EMAIL_GROWTH_EXPERIMENTS'] ?? '';
        if (!is_string($raw) || trim($raw) === '') {
            return false;
        }

        $active = [];
        foreach (explode(',', $raw) as $token) {
            $token = trim($token);
            if (!preg_match('/^(?:[1-9]|1[0-9]|2[0-3])$/D', $token)) {
                return false;
            }
            $active[(int) $token] = true;
        }
        if (!isset($active[$hypothesis])) {
            return false;
        }
        foreach (self::GROUPS as $group) {
            if (in_array($hypothesis, $group, true)) {
                // Конфликт блокирует всю группу, независимо от порядка номеров.
                return count(array_intersect($group, array_keys($active))) === 1;
            }
        }
        return false;
    }

    /** Вызывать один раз на входе в целевую аудиторию, до показа или отправки. */
    public static function variant(PDO $pdo, int $hypothesis, int $userId, int $entityId = 0): ?string
    {
        if ($userId <= 0 || $entityId < 0 || !self::enabled($hypothesis)) {
            return null;
        }

        $variant = 'B';
        if (!self::live()) {
            $digest = hash('sha256', "email-growth:v1:$hypothesis:$userId", true);
            $variant = (ord($digest[0]) & 1) === 0 ? 'A' : 'B';
        }
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO email_growth_assignments
                    (hypothesis, user_id, variant, entity_id, assigned_at)
                 VALUES (?, ?, ?, ?, ?)' . self::onDuplicate($pdo)
            );
            if (!$stmt->execute([$hypothesis, $userId, $variant, $entityId, gmdate('Y-m-d H:i:s')])) {
                return null;
            }
            // При параллельном входе решает сохранённая строка. Дата и объект неизменны.
            return self::assigned($pdo, $hypothesis, $userId);
        } catch (Throwable $e) {
            self::logFailure($hypothesis, 'variant');
            return null;
        }
    }

    /** Для следующих шагов. Не создаёт назначение, даже если его ещё нет. */
    public static function assigned(PDO $pdo, int $hypothesis, int $userId): ?string
    {
        if ($userId <= 0 || !self::enabled($hypothesis)) {
            return null;
        }
        try {
            $stmt = $pdo->prepare(
                'SELECT variant FROM email_growth_assignments WHERE hypothesis = ? AND user_id = ?'
            );
            if (!$stmt->execute([$hypothesis, $userId])) {
                return null;
            }
            $stored = $stmt->fetchColumn();
            if (!in_array($stored, ['A', 'B'], true)) {
                return null;
            }
            return self::live() ? 'B' : $stored;
        } catch (Throwable $e) {
            self::logFailure($hypothesis, 'assigned');
            return null;
        }
    }

    /** Событие засчитывается только для назначенной группы и только один раз на объект. */
    public static function event(PDO $pdo, int $hypothesis, int $userId, string $event, int $entityId = 0): void
    {
        if ($userId <= 0 || $entityId < 0 || !self::enabled($hypothesis)
            || !in_array($event, self::EVENTS, true)) {
            return;
        }
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO email_growth_events
                    (hypothesis, user_id, event_name, entity_id, occurred_at)
                 SELECT ?, ?, ?, ?, ?
                  WHERE EXISTS (SELECT 1 FROM email_growth_assignments
                                 WHERE hypothesis = ? AND user_id = ?)' . self::onDuplicate($pdo)
            );
            $stmt->execute([$hypothesis, $userId, $event, $entityId, gmdate('Y-m-d H:i:s'), $hypothesis, $userId]);
        } catch (Throwable $e) {
            self::logFailure($hypothesis, 'event');
        }
    }

    private static function onDuplicate(PDO $pdo): string
    {
        return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? ' ON CONFLICT DO NOTHING'
            : ' ON DUPLICATE KEY UPDATE user_id = user_id';
    }

    private static function logFailure(int $hypothesis, string $operation): void
    {
        // Сообщение драйвера может содержать значения из запроса.
        error_log("EmailGrowthExperiment: ошибка $operation, гипотеза $hypothesis");
    }
}
