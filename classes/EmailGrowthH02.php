<?php
declare(strict_types=1);

/** Первое письмо о заявке на повышение квалификации. */
final class EmailGrowthH02
{
    public static function prepare(PDO $pdo, array $emailData, array $templateData, string $subject): array
    {
        if (($emailData['touchpoint_code'] ?? '') !== 'course_enroll_welcome'
            || ($emailData['email_template'] ?? 'course_enroll_welcome') !== 'course_enroll_welcome'
            || ($emailData['course_program_type'] ?? '') !== 'kpk'
            || !empty($emailData['dry_run']) || !empty($emailData['preview']) || !empty($emailData['bitrix_only'])
            || (defined('EMAIL_SENDING_ENABLED') && !EMAIL_SENDING_ENABLED)) {
            return [];
        }

        $userId = filter_var($emailData['user_id'] ?? null, FILTER_VALIDATE_INT);
        $enrollmentId = filter_var($emailData['enrollment_id'] ?? null, FILTER_VALIDATE_INT);
        $recipient = trim((string)($emailData['email'] ?? ''));
        if ($userId < 1 || $enrollmentId < 1 || $recipient === '') {
            return [];
        }
        if (!class_exists(EmailGrowthExperiment::class, false)) {
            if (!is_file(__DIR__ . '/EmailGrowthExperiment.php')) {
                return [];
            }
            require_once __DIR__ . '/EmailGrowthExperiment.php';
        }
        if (!EmailGrowthExperiment::enabled(2)) {
            return [];
        }

        // Адрес в очереди мог устареть. Ссылку для входа нельзя отправлять
        // на прежний адрес даже в контрольной группе.
        $stmt = $pdo->prepare(
            'SELECT ce.user_id, ce.email, ce.status, ce.ab_variant, u.email AS owner_email, c.hours, c.program_type
             FROM course_enrollments ce
             JOIN courses c ON c.id = ce.course_id
             LEFT JOIN users u ON u.id = ce.user_id
             WHERE ce.id = ?'
        );
        $stmt->execute([$enrollmentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['program_type'] !== 'kpk') {
            return [];
        }
        if ($row['status'] !== 'new' || (int)$row['user_id'] !== $userId
            || strcasecmp(trim((string)$row['email']), $recipient) !== 0
            || strcasecmp(trim((string)$row['owner_email']), $recipient) !== 0) {
            return ['skip' => true];
        }

        require_once __DIR__ . '/CourseCheckout.php';
        // Не назначаем случайный ценовой вариант из cron для старой заявки.
        if (empty($row['ab_variant']) && CoursePriceAB::isActive() && !CoursePriceAB::hasFixedDiscount()) {
            return [];
        }
        try {
            $quote = (new CourseCheckout($pdo))->quote($enrollmentId, $userId);
        } catch (DomainException) {
            return ['skip' => true];
        }
        if ($quote['state'] !== 'ready') {
            // Включая уже оплаченный или возвращённый заказ при запаздывании статуса заявки.
            return ['skip' => true];
        }

        $title = trim((string)preg_replace('/\s+/u', ' ', (string)$quote['title']));
        $hours = (int)$row['hours'];
        $amount = $quote['amount_kopecks'];
        if ($title === '' || $hours < 1 || !is_int($amount) || $amount < 1) {
            return [];
        }
        if (EmailGrowthExperiment::variant($pdo, 2, $userId, $enrollmentId) !== 'B') {
            return [];
        }

        require_once __DIR__ . '/../includes/magic-link-helper.php';
        $url = generateMagicUrl($userId, courseCheckoutPath($enrollmentId), 7, [
            'utm_source' => 'email',
            'utm_medium' => 'trigger',
            'utm_campaign' => 'course-enroll-welcome',
            'utm_content' => 'delay_0',
        ]);
        return [
            'template' => 'course_growth_h02',
            'data' => [
                'course_title' => $title,
                'course_hours' => $hours,
                'amount_kopecks' => $amount,
                'payment_url' => $url,
                'footer_reason' => 'подали заявку на курс на портале fgos.pro',
            ],
            'subject' => "Заявка на «{$title}», {$hours} ч. сохранена",
        ];
    }
}
