<?php
declare(strict_types=1);

/** Подтверждение заявки на рассрочку. Условия берём из записи, созданной при подаче. */
final class EmailGrowthH11
{
    /** @return array{variant: string, total: float, monthly: int, months: int}|null */
    public static function prepare(PDO $pdo, array $enrollment): ?array
    {
        $userId = (int)($enrollment['user_id'] ?? 0);
        $id = (int)($enrollment['id'] ?? 0);
        if ($userId <= 0 || $id <= 0 || (defined('EMAIL_SENDING_ENABLED') && !EMAIL_SENDING_ENABLED)
            || !is_file(__DIR__ . '/EmailGrowthExperiment.php')) {
            return null;
        }

        try {
            require_once __DIR__ . '/EmailGrowthExperiment.php';
            if (!EmailGrowthExperiment::enabled(11)) {
                return null;
            }

            $stmt = $pdo->prepare(
                "SELECT q.total_amount, q.months, ce.installment_monthly_amount
                 FROM course_installment_quotes q
                 JOIN course_enrollments ce ON ce.id = q.enrollment_id
                 WHERE ce.id = ? AND ce.user_id = ? AND ce.status = 'installment_requested'
                   AND ce.payment_method = 'installment'
                   AND NOT EXISTS (SELECT 1 FROM email_unsubscribes WHERE email = ce.email)"
            );
            $stmt->execute([$id, $userId]);
            $quote = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$quote) {
                return null;
            }

            $total = (float)$quote['total_amount'];
            $months = (int)$quote['months'];
            $monthly = (float)$quote['installment_monthly_amount'];
            // calculateInstallment округляет до рубля вверх. Цена каталога и текущий срок могли измениться.
            if ($total <= 0 || $months <= 0 || $monthly !== ceil($total / $months)) {
                return null;
            }

            $variant = EmailGrowthExperiment::variant($pdo, 11, $userId, $id);
            if ($variant === null) {
                return null;
            }
            self::record($pdo, $enrollment, 'requested');
            return ['variant' => $variant, 'total' => $total, 'monthly' => (int)$monthly, 'months' => $months];
        } catch (Throwable $e) {
            error_log('H11: не удалось проверить условия рассрочки');
            return null;
        }
    }

    public static function record(PDO $pdo, array $enrollment, string $event): void
    {
        try {
            EmailGrowthExperiment::event($pdo, 11, (int)$enrollment['user_id'], $event, (int)$enrollment['id']);
        } catch (Throwable $e) {
            error_log('H11: не удалось записать событие');
        }
    }
}
