<?php
declare(strict_types=1);

/** Срок первого напоминания о конкурсе для теста времени H04 и теста текста H14. */
final class EmailGrowthH04
{
    public static function firstReminderAt(Database $db, int $userId, int $registrationId, string $control): string
    {
        if (!is_file(__DIR__ . '/EmailGrowthExperiment.php')) {
            return $control;
        }
        require_once __DIR__ . '/EmailGrowthExperiment.php';
        $h04 = EmailGrowthExperiment::enabled(4);
        $h14 = EmailGrowthExperiment::enabled(14);
        $live = EmailGrowthExperiment::live();
        if (!$live && $h04 === $h14) {
            return $control;
        }

        // TIMESTAMP читаем как момент времени, без разбора строки в часовом поясе PHP.
        // При повторной постановке даже частично созданная цепочка сохраняет штатный срок.
        $singleOnly = $h14 ? ' AND r.group_batch_id IS NULL' : '';
        try {
            $registration = $db->queryOne(
                "SELECT UNIX_TIMESTAMP(r.created_at) AS created_ts
                 FROM registrations r
                 WHERE r.id = ? AND r.user_id = ?{$singleOnly}
                   AND NOT EXISTS (SELECT 1 FROM email_journey_log l WHERE l.registration_id = r.id)",
                [$registrationId, $userId]
            );
        } catch (Throwable $e) {
            error_log('H04/H14 — не удалось определить время регистрации, сохранено штатное расписание');
            return $control;
        }
        $created = (int)($registration['created_ts'] ?? 0);
        if ($created <= 0) {
            return $control;
        }

        // H14 назначает группу перед отправкой. На этапе регистрации обе группы ждут час.
        if ($h04) {
            $pdo = $db->getPDO();
            $variant = EmailGrowthExperiment::variant($pdo, 4, $userId, $registrationId);
            if ($variant === null && !$live) {
                return $control;
            }
            EmailGrowthExperiment::event($pdo, 4, $userId, 'submitted', $registrationId);
            if (!$live && $variant !== 'B') {
                return $control;
            }
        }

        // scheduled_at — DATETIME в тех же часах PHP, что и граница выборки cron.
        return date('Y-m-d H:i:s', $created + 3600);
    }
}
