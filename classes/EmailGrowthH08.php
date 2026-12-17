<?php
declare(strict_types=1);

/** Второе письмо по неоплаченной заявке на курс. */
final class EmailGrowthH08
{
    private const SUBJECT = 'Что уточнить по программе?';

    public static function prepare(PDO $pdo, array $emailData, array $templateData, string $subject): array
    {
        // status в выборке цепочки относится к очереди, а не к самой заявке.
        if (($emailData['touchpoint_code'] ?? '') !== 'course_enroll_15min'
            || ($emailData['email_template'] ?? '') !== 'course_enroll_15min'
            || ($emailData['status'] ?? '') !== 'pending'
            || !empty($emailData['bitrix_only']) || !empty($emailData['dry_run']) || !empty($emailData['preview'])
            || (defined('EMAIL_SENDING_ENABLED') && !EMAIL_SENDING_ENABLED)) {
            return [];
        }

        $userId = (int)($emailData['user_id'] ?? 0);
        $enrollmentId = (int)($emailData['enrollment_id'] ?? 0);
        $recipient = trim((string)($emailData['email'] ?? ''));
        $site = rtrim($templateData['site_url'] ?? '', '/');
        if ($userId <= 0 || $enrollmentId <= 0 || $recipient === '' || $site === ''
            || (int)($templateData['user_id'] ?? 0) !== $userId
            || trim($templateData['course_title'] ?? '') === ''
            || !str_starts_with($templateData['payment_url'] ?? '', $site . '/')
            || !str_starts_with($templateData['unsubscribe_url'] ?? '', $site . '/')) {
            return [];
        }

        if (!class_exists(EmailGrowthExperiment::class, false)) {
            if (!is_file(__DIR__ . '/EmailGrowthExperiment.php')) {
                return [];
            }
            require_once __DIR__ . '/EmailGrowthExperiment.php';
        }
        if (!EmailGrowthExperiment::enabled(8)) {
            return [];
        }

        // Сверяем владельца ссылки. После полного возврата заявка может снова иметь статус new.
        $check = $pdo->prepare(
            "SELECT ce.email, u.email AS owner_email
             FROM course_enrollments ce JOIN users u ON u.id = ce.user_id
             WHERE ce.id = ? AND ce.user_id = ? AND ce.status = 'new'
               AND NOT EXISTS (
                   SELECT 1 FROM order_items oi JOIN orders o ON o.id = oi.order_id
                   WHERE oi.course_enrollment_id = ce.id
                     AND o.payment_status IN ('succeeded', 'refunded', 'processing')
               )"
        );
        $check->execute([$enrollmentId, $userId]);
        $row = $check->fetch(PDO::FETCH_ASSOC);
        // Здесь решаем только вопрос о назначении. Перед отправкой обе группы проверит canSend().
        if (!$row || strcasecmp(trim((string)$row['email']), $recipient) !== 0
            || strcasecmp(trim((string)$row['owner_email']), $recipient) !== 0) {
            return [];
        }
        if (EmailGrowthExperiment::variant($pdo, 8, $userId, $enrollmentId) !== 'B') {
            return [];
        }

        if (self::hasPersonalReply($pdo, $enrollmentId, $userId, $recipient, $site)) {
            return ['skip' => true];
        }

        require_once __DIR__ . '/CourseEmailChain.php';
        $replyTo = CourseEmailChain::pickPersonalSender($recipient)['reply_to'];
        $question = static fn(string $topic, string $body): string => 'mailto:' . $replyTo . '?' . http_build_query([
            'subject' => "$topic по заявке №$enrollmentId",
            'body' => $body,
        ], '', '&', PHP_QUERY_RFC3986);

        // Сохраняем итоговую кампанию контрольного письма без дублирования параметров.
        [$path, $query] = array_pad(explode('?', $templateData['payment_url'], 2), 2, '');
        parse_str($query, $utm);
        $utm['utm_source'] = 'email';
        $utm['utm_campaign'] = 'course-enroll-15min';

        return [
            'template' => 'course_growth_h08',
            'data' => [
                'email_subject' => self::SUBJECT,
                'application_url' => $path . '?' . http_build_query($utm),
                'dates_question' => $question('Сроки обучения', 'Здравствуйте! Когда можно начать обучение и сколько времени займёт курс?'),
                'payment_question' => $question('Оплата', 'Здравствуйте! Какие способы оплаты доступны по моей заявке?'),
            ],
            'subject' => self::SUBJECT,
        ];
    }

    /** Стадия сделки не подтверждает звонок. Учитываем только переписку именно по этой заявке. */
    private static function hasPersonalReply(PDO $pdo, int $enrollmentId, int $userId, string $recipient, string $site): bool
    {
        try {
            // Две явные связи In-Reply-To: ответ на приветствие и ответ сотрудника на него.
            $stmt = $pdo->prepare(
                "SELECT e.message_id, i.in_reply_to
                 FROM course_email_log l
                 JOIN email_events e ON e.chain_log_table = 'course_email_log' AND e.chain_log_id = l.id
                      AND e.user_id = l.user_id AND e.recipient_email = l.email
                 JOIN support_alerts a ON a.source = 'email' AND a.user_email = e.recipient_email
                 JOIN inbound_email_log i ON i.alert_id = a.id AND i.message_id = a.source_message_id
                      AND i.from_email = e.recipient_email AND i.processed_at >= e.sent_at
                 JOIN alert_messages r ON r.alert_id = a.id AND r.in_reply_to = i.message_id
                      AND r.to_email = i.from_email AND r.created_at >= i.processed_at
                 WHERE l.enrollment_id = ? AND l.user_id = ? AND l.email = ? AND l.status = 'sent'
                   AND e.email_type = 'course' AND e.touchpoint_code = 'course_enroll_welcome'
                   AND e.delivery_status = 'sent' AND i.classification = 'alert_new'
                   AND r.direction = 'outbound' AND r.sent_by_admin_id > 0 AND r.message_id <> ''"
            );
            $stmt->execute([$enrollmentId, $userId, $recipient]);
            $host = parse_url($site, PHP_URL_HOST) ?: 'fgos.pro';
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                if ($row['in_reply_to'] === '<' . $row['message_id'] . '@' . $host . '>') {
                    return true;
                }
            }
        } catch (PDOException $e) {
            // Если журналы недоступны, остаётся нейтральное предложение помощи.
            error_log('H08: не удалось проверить переписку по заявке');
        }
        return false;
    }
}
