<?php
declare(strict_types=1);

/** Варианты писем по заявкам на курсы. Выбор группы остаётся за конкретной гипотезой. */
final class CourseGrowthMessages
{
    private static function activeHypothesis(array $email): ?int
    {
        $id = match ($email['touchpoint_code'] ?? '') {
            'course_enroll_welcome' => match ($email['course_program_type'] ?? '') {
                'pp' => 1,
                'kpk' => 2,
                default => null,
            },
            'course_enroll_15min' => 8,
            'course_enroll_24h' => 12,
            default => null,
        };
        if ($id === null || !is_file(__DIR__ . '/EmailGrowthExperiment.php')
            || !empty($email['dry_run']) || !empty($email['preview']) || !empty($email['bitrix_only'])
            || (defined('EMAIL_SENDING_ENABLED') && !EMAIL_SENDING_ENABLED)) {
            return null;
        }
        require_once __DIR__ . '/EmailGrowthExperiment.php';
        return EmailGrowthExperiment::enabled($id) ? $id : null;
    }

    /**
     * Пустой ответ обработчика сохраняет штатное письмо, в том числе для контроля.
     * @return array{hypothesis?: int, skip?: bool, html?: string, subject?: string}
     */
    public static function prepare(PDO $pdo, array $email, array $data, string $subject, callable $render): array
    {
        $id = self::activeHypothesis($email);
        if ($id === null || (int)($email['user_id'] ?? 0) <= 0 || (int)($email['enrollment_id'] ?? 0) <= 0) {
            return [];
        }

        $bufferLevel = ob_get_level();
        try {
            $handler = sprintf('EmailGrowthH%02d', $id);
            $file = __DIR__ . '/' . $handler . '.php';
            if (!is_file($file)) {
                return [];
            }
            require_once $file;
            $changes = $handler::prepare($pdo, $email, $data, $subject);
            if (($changes['skip'] ?? false) === true) {
                return ['hypothesis' => $id, 'skip' => true];
            }
            $message = ['hypothesis' => $id];
            if (isset($changes['template'])) {
                $template = sprintf('course_growth_h%02d', $id);
                if ($changes['template'] !== $template
                    || !is_readable(BASE_PATH . '/includes/email-templates/' . $template . '.php')) {
                    return [];
                }
            }
            if (isset($changes['subject'])) {
                if (!is_string($changes['subject']) || trim($changes['subject']) === ''
                    || strpbrk($changes['subject'], "\r\n") !== false) {
                    return [];
                }
                $message['subject'] = $changes['subject'];
            }
            if (isset($changes['data']) || isset($changes['template'])) {
                // renderTemplate использует extract(). Сохраняем путь, адресата, отписку и отправителя.
                $extra = array_diff_key($changes['data'] ?? [], array_flip([
                    'templatePath', 'templateName', 'data', 'user_id', 'user_email', 'unsubscribe_url', '_sender_name',
                ]));
                $message['html'] = $render($template ?? $email['email_template'], array_replace($data, $extra));
                if (trim($message['html']) === '') {
                    return [];
                }
            }
            return $message;
        } catch (Throwable $e) {
            // Если include прервался, закрываем только буферы экспериментального шаблона.
            while (ob_get_level() > $bufferLevel) {
                if (!ob_end_clean()) break;
            }
            error_log("CourseGrowthMessages: ошибка подготовки H$id");
            return [];
        }
    }

    /** После рендера проверяем обе группы, включая возврат к штатному письму. */
    public static function canSend(PDO $pdo, array $email): bool
    {
        if (self::activeHypothesis($email) === null) {
            return true;
        }
        $recipient = trim((string)($email['email'] ?? ''));
        if ($recipient === '' || (int)($email['user_id'] ?? 0) <= 0) {
            return false;
        }
        try {
            $stmt = $pdo->prepare(
                "SELECT l.email AS queued_email, ce.email AS enrollment_email, u.email AS owner_email
                   FROM course_email_log l
                   JOIN course_enrollments ce ON ce.id = l.enrollment_id AND ce.user_id = l.user_id
                   JOIN users u ON u.id = ce.user_id
                  WHERE l.id = ? AND l.status = 'pending' AND ce.id = ? AND ce.user_id = ?
                    AND ce.course_id = ? AND ce.status = 'new'
                    AND NOT EXISTS (
                        SELECT 1 FROM order_items oi JOIN orders o ON o.id = oi.order_id
                         WHERE oi.course_enrollment_id = ce.id
                           AND o.payment_status IN ('succeeded','refunded','processing')
                    )"
            );
            if (!$stmt->execute([$email['id'], $email['enrollment_id'], $email['user_id'], $email['course_id']])) {
                throw new RuntimeException();
            }
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            // Очередь повторит попытку. Исключения драйвера могут содержать личные данные.
            throw new RuntimeException('Не удалось проверить получателя и оплату курса');
        }
        return $row && strcasecmp(trim((string)$row['queued_email']), $recipient) === 0
            && strcasecmp(trim((string)$row['enrollment_email']), $recipient) === 0
            && strcasecmp(trim((string)$row['owner_email']), $recipient) === 0;
    }

    /** Учитываем и контроль. Сама запись события проверяет наличие назначения. */
    public static function record(PDO $pdo, array $email, array $message, string $event): void
    {
        if (!isset($message['hypothesis'])) {
            return;
        }
        try {
            EmailGrowthExperiment::event(
                $pdo, $message['hypothesis'], (int)$email['user_id'], $event, (int)$email['enrollment_id']
            );
        } catch (Throwable $e) {
            // После передачи письма провайдеру сбой аналитики не должен вызвать повтор.
            error_log('CourseGrowthMessages: ошибка записи события');
        }
    }
}
