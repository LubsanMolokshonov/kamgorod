<?php
declare(strict_types=1);

/** Первое подтверждение заявки на профессиональную переподготовку. */
final class EmailGrowthH01
{
    public static function prepare(PDO $pdo, array $emailData, array $templateData, string $subject): array
    {
        $userId = (int)($emailData['user_id'] ?? 0);
        $enrollmentId = (int)($emailData['enrollment_id'] ?? 0);
        $courseId = (int)($emailData['course_id'] ?? 0);
        if (($emailData['touchpoint_code'] ?? '') !== 'course_enroll_welcome'
            || ($emailData['email_template'] ?? '') !== 'course_enroll_welcome'
            || ($emailData['course_program_type'] ?? '') !== 'pp'
            || ($templateData['course_program_type'] ?? '') !== 'pp'
            || ($emailData['status'] ?? '') !== 'pending'
            || (int)($emailData['delay_minutes'] ?? 0) !== 0 || !empty($emailData['bitrix_only'])
            || !empty($emailData['dry_run']) || !empty($emailData['preview'])
            || min($userId, $enrollmentId, $courseId) <= 0
            || (int)($templateData['user_id'] ?? 0) !== $userId) {
            return [];
        }

        if (!class_exists(EmailGrowthExperiment::class, false)) {
            if (!is_file(__DIR__ . '/EmailGrowthExperiment.php')) {
                return [];
            }
            require_once __DIR__ . '/EmailGrowthExperiment.php';
        }
        if (!EmailGrowthExperiment::enabled(1)) {
            return [];
        }

        $title = trim((string)preg_replace('/[\p{Cc}\s]+/u', ' ', $templateData['course_title'] ?? ''));
        $hours = (int)($templateData['course_hours'] ?? 0);
        $price = (float)($templateData['course_price'] ?? 0);
        $site = rtrim((string)($templateData['site_url'] ?? ''), '/');
        if ($title === '' || $hours <= 0 || !is_finite($price) || $price <= 0
            || $site === '' || !str_starts_with($templateData['payment_url'] ?? '', $site . '/')
            || !str_starts_with($templateData['unsubscribe_url'] ?? '', $site . '/')) {
            return [];
        }

        // В очереди бывает задержка. До назначения проверяем саму заявку и начало оплаты.
        // За границей первого напоминания (15 минут) оставляем штатное письмо.
        $now = time();
        $stmt = $pdo->prepare(
            "SELECT ce.created_at AS enrolled_at, ce.ab_variant, c.price, c.program_type
               FROM course_enrollments ce JOIN courses c ON c.id = ce.course_id
              WHERE ce.id = ? AND ce.user_id = ? AND ce.course_id = ?
                AND c.program_type = 'pp' AND c.is_active = 1 AND ce.status = 'new'
                AND ce.created_at > ? AND ce.created_at <= ?
                AND (ce.bitrix_stage = ? OR (ce.bitrix_stage IS NULL AND ce.bitrix_lead_id IS NULL))
                AND ce.payment_method IS NULL AND ce.installment_requested_at IS NULL
                AND NOT EXISTS (
                    SELECT 1 FROM order_items oi JOIN orders o ON o.id = oi.order_id
                     WHERE oi.course_enrollment_id = ce.id AND o.payment_status <> 'failed'
                )"
        );
        $stmt->execute([
            $enrollmentId, $userId, $courseId, gmdate('Y-m-d H:i:s', $now - 15 * 60), gmdate('Y-m-d H:i:s', $now),
            defined('BITRIX24_COURSE_STAGE_NEW') ? BITRIX24_COURSE_STAGE_NEW : 'C108:NEW',
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return [];
        }

        require_once __DIR__ . '/../includes/course-card.php';
        require_once __DIR__ . '/SubscriptionService.php';
        // Не назначаем новый ценовой вариант через cookie фоновому процессу.
        $row['ab_variant'] = $row['ab_variant'] ?: 'A';
        if (CoursePriceAB::getAdjustedPrice((float)$row['price'], $row['ab_variant'], 'pp') !== $price) {
            return [];
        }
        $rate = (new SubscriptionService($pdo))->getCourseDiscountPercent($userId, true);
        $quote = courseInstallmentQuote($row, $now, $rate);
        if (EmailGrowthExperiment::variant($pdo, 1, $userId, $enrollmentId) !== 'B') {
            return [];
        }

        $created = new DateTimeImmutable($row['enrolled_at'], new DateTimeZone('UTC'));
        $months = ccMonthsFromHours($hours);
        $shortTitle = mb_strlen($title) > 160 ? mb_substr($title, 0, 159) . '…' : $title;
        return [
            'template' => 'course_growth_h01',
            'subject' => 'План обучения по программе «' . $shortTitle . '»',
            'data' => [
                'course_title' => $title,
                'application_date' => $created->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m.Y'),
                'hours_label' => Course::formatHours($hours),
                // У карточки есть верхний предел. Не показываем заведомо заниженный срок.
                'study_months' => $months * CC_HOURS_PER_MONTH >= $hours ? ccFormatMonths($months) : null,
                'monthly_hours' => Course::formatHours(CC_HOURS_PER_MONTH),
                'full_price' => formatRub($price),
                'installment_months' => $quote['available'] ? $quote['months'] : null,
                'footer_reason' => 'подали заявку на профессиональную переподготовку на портале fgos.pro',
            ],
        ];
    }
}
