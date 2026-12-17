<?php
declare(strict_types=1);

/** Вызывается после проверки доступа к результату олимпиады. */
final class OlympiadResultH03
{
    // Учитываем переход с теста и обновление страницы при медленном соединении.
    private const ENTRY_SECONDS = 600;

    public static function registration(PDO $db, int $userId, int $resultId): ?array
    {
        // Старая оплаченная заявка важнее нового черновика на тот же результат.
        $stmt = $db->prepare(
            "SELECT id, status, has_supervisor FROM olympiad_registrations
             WHERE user_id = ? AND olympiad_result_id = ?
             ORDER BY CASE status WHEN 'diploma_ready' THEN 0 WHEN 'paid' THEN 1 ELSE 2 END, id DESC
             LIMIT 1"
        );
        $stmt->execute([$userId, $resultId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function variant(PDO $db, int $userId, int $resultId, bool $allowEntry): ?string
    {
        try {
            if (!is_file(__DIR__ . '/EmailGrowthExperiment.php')) {
                return null;
            }
            require_once __DIR__ . '/EmailGrowthExperiment.php';
            if (!EmailGrowthExperiment::enabled(3)) {
                return null;
            }

            $stmt = $db->prepare(
                "SELECT id, completed_at, CURRENT_TIMESTAMP AS viewed_at FROM olympiad_results
                 WHERE user_id = ? AND placement IN ('1', '2', '3')
                 ORDER BY completed_at, id LIMIT 1"
            );
            $stmt->execute([$userId]);
            $first = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$first || (int)$first['id'] !== $resultId) {
                return null;
            }

            // Обе даты пришли от БД в одной зоне. Старые результаты не пополняют когорту.
            $age = strtotime($first['viewed_at']) - strtotime($first['completed_at']);
            if ($allowEntry && $age >= 0 && $age <= self::ENTRY_SECONDS) {
                return EmailGrowthExperiment::variant($db, 3, $userId, $resultId);
            }
            return EmailGrowthExperiment::assigned($db, 3, $userId);
        } catch (Throwable $e) {
            error_log('H03: не удалось определить группу результата олимпиады');
            return null;
        }
    }

    public static function track(PDO $db, int $userId, int $resultId, array $post): void
    {
        $event = $post['h03_event'] ?? null;
        if (!in_array($event, ['shown', 'clicked'], true)
            || !is_string($post['csrf_token'] ?? null) || !validateCSRFToken($post['csrf_token'])
            || self::variant($db, $userId, $resultId, false) === null) {
            return;
        }
        EmailGrowthExperiment::event($db, 3, $userId, $event, $resultId);
    }
}
