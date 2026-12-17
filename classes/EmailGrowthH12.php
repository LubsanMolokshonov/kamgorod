<?php
declare(strict_types=1);

/** H12. Вопрос о графике или документах через сутки после заявки. */
final class EmailGrowthH12
{
    private const SUBJECT = 'График обучения и документы для зачисления на курс';

    public static function prepare(PDO $pdo, array $emailData, array $templateData, string $subject): array
    {
        // Статус заявки new уже проверен в processPendingEmails. Здесь status относится к очереди.
        if (($emailData['touchpoint_code'] ?? '') !== 'course_enroll_24h'
            || ($emailData['email_template'] ?? '') !== 'course_enroll_24h'
            || (int)($emailData['delay_minutes'] ?? 0) !== 1440
            || ($emailData['status'] ?? '') !== 'pending'
            || !empty($emailData['bitrix_only']) || !empty($emailData['dry_run']) || !empty($emailData['preview'])
            || (defined('EMAIL_SENDING_ENABLED') && !EMAIL_SENDING_ENABLED)) {
            return [];
        }

        $userId = (int)($emailData['user_id'] ?? 0);
        $enrollmentId = (int)($emailData['enrollment_id'] ?? 0);
        $url = ($templateData['discount_url'] ?? '') ?: ($templateData['payment_url'] ?? '');
        $site = rtrim($templateData['site_url'] ?? '', '/');
        if ($userId <= 0 || $enrollmentId <= 0 || $userId !== (int)($templateData['user_id'] ?? 0)
            || (int)($emailData['id'] ?? 0) <= 0 || (int)($emailData['course_id'] ?? 0) <= 0
            || trim($emailData['email'] ?? '') === '' || trim($templateData['course_title'] ?? '') === '' || $site === ''
            || !str_starts_with($url, $site . '/')
            || !str_starts_with($templateData['unsubscribe_url'] ?? '', $site . '/')) {
            return [];
        }

        if (!class_exists(EmailGrowthExperiment::class, false)) {
            if (!is_file(__DIR__ . '/EmailGrowthExperiment.php')) {
                return [];
            }
            require_once __DIR__ . '/EmailGrowthExperiment.php';
        }
        if (!EmailGrowthExperiment::enabled(12)) {
            return [];
        }

        // Не включаем устаревшие заявки в выборку. После рендера цепочка повторит
        // ту же проверку владельца, адреса и оплаты непосредственно перед отправкой.
        if (!is_file(__DIR__ . '/CourseGrowthMessages.php')) {
            return [];
        }
        require_once __DIR__ . '/CourseGrowthMessages.php';
        if (!is_callable([CourseGrowthMessages::class, 'canSend'])) {
            return [];
        }
        if (!CourseGrowthMessages::canSend($pdo, $emailData)) {
            return ['skip' => true];
        }
        if (EmailGrowthExperiment::variant($pdo, 12, $userId, $enrollmentId) !== 'B') {
            return [];
        }

        // Те же итоговые UTM, что в контроле, без повторных ключей. Путь с токенами остаётся исходным.
        [$path, $query] = array_pad(explode('?', $url, 2), 2, '');
        parse_str($query, $params);
        $params['utm_source'] = 'email';
        $params['utm_medium'] = 'chain';
        $params['utm_campaign'] = 'course-enroll-24h';

        return [
            'template' => 'course_growth_h12',
            'data' => [
                'application_url' => $path . '?' . http_build_query($params),
                'email_subject' => self::SUBJECT,
            ],
            'subject' => self::SUBJECT,
        ];
    }
}
