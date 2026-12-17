<?php
declare(strict_types=1);

/** Первое напоминание об открытом заказе на свидетельство о публикации. */
final class EmailGrowthH06
{
    private static function enabled(): bool
    {
        // В почтовом задании нет браузера, определяющего вариант подписочной модели.
        if ((defined('PRICING_AB_ACTIVE') && PRICING_AB_ACTIVE)
            || !is_file(__DIR__ . '/EmailGrowthExperiment.php')) {
            return false;
        }
        require_once __DIR__ . '/EmailGrowthExperiment.php';
        return EmailGrowthExperiment::enabled(6);
    }

    /** Только после повторной выборки публикации, документа и владельца перед отправкой. */
    public static function usePreview(PDO $pdo, array $pub): bool
    {
        return $pub['pub_status'] === 'published' && $pub['payment_status'] === 'pending'
            && self::enabled()
            && EmailGrowthExperiment::variant($pdo, 6, (int)$pub['user_id'], (int)$pub['publication_id']) === 'B';
    }

    /** Параметры письма не дают прав на работу и не назначают группу. */
    public static function isPreviewVisit(PDO $pdo, ?int $account, array $publication, array $cert, array $query): bool
    {
        if (($query['utm_campaign'] ?? '') !== 'publication_chain' || ($query['utm_content'] ?? '') !== 'pub_pay_1h'
            || !$account || $account !== (int)$publication['user_id'] || $account !== (int)$cert['user_id']
            || (int)$cert['publication_id'] !== (int)$publication['id'] || $publication['status'] !== 'published'
            || !in_array($publication['certificate_status'], ['none', 'pending'], true) || $cert['status'] !== 'pending'
            || !self::enabled() || EmailGrowthExperiment::assigned($pdo, 6, $account) !== 'B') {
            return false;
        }

        // У автора может быть несколько работ. Проверяем письмо именно по этой публикации.
        try {
            $sent = $pdo->prepare("SELECT 1 FROM publication_email_log l
                JOIN publication_email_touchpoints t ON t.id=l.touchpoint_id
                WHERE l.user_id=? AND l.publication_id=? AND l.status='sent' AND t.code='pub_pay_1h' LIMIT 1");
            $sent->execute([$account, (int)$publication['id']]);
            return (bool)$sent->fetchColumn();
        } catch (PDOException $e) {
            error_log('H06: не удалось проверить отправку письма о свидетельстве');
            return false;
        }
    }
}
