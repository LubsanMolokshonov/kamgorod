<?php
declare(strict_types=1);

require_once __DIR__ . '/EmailGrowthH05.php';
require_once __DIR__ . '/CourseEmailChain.php';

/** Одно запрошенное письмо во вторые сутки после оплаты. */
final class EmailGrowthH05Mail
{
    private const TOUCH = 'h05_document_kpk';

    /** Кнопка доступна только в первые сутки. Просмотр программы свободный. */
    public static function canRequest(PDO $pdo, int $userId, int $orderId): bool
    {
        if (!EmailGrowthH05::enabled() || !defined('EMAIL_SENDING_ENABLED') || !EMAIL_SENDING_ENABLED) {
            return false;
        }
        $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Moscow'));
        $stmt = $pdo->prepare("SELECT 1 FROM email_growth_h05_offers q
            JOIN orders o ON o.id=q.order_id AND o.user_id=q.user_id
            WHERE q.user_id=? AND q.order_id=? AND q.mail_status='pending'
              AND o.paid_at>? AND o.paid_at<=?");
        $stmt->execute([$userId, $orderId, $now->modify('-24 hours')->format('Y-m-d H:i:s'), $now->format('Y-m-d H:i:s')]);
        return (bool)$stmt->fetchColumn() && self::recipient($pdo, $userId) !== null;
    }

    /** POST из подтверждённого кабинета. Здесь нет вызова транспорта или записи на курс. */
    public static function request(PDO $pdo): bool
    {
        $orderId = filter_var($_POST['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $token = $_POST['csrf_token'] ?? null;
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !$orderId || !is_string($token)) {
            return false;
        }
        require_once __DIR__ . '/../includes/session.php';
        $userId = verifiedAccountId($pdo);
        if (!$userId || !validateCSRFToken($token) || !self::canRequest($pdo, $userId, $orderId)) {
            return false;
        }
        $course = EmailGrowthH05::currentOffer($pdo, $userId, $orderId);
        $email = self::recipient($pdo, $userId);
        if (!$course || !$email) {
            return false;
        }
        $hash = self::requestHash($userId, $orderId, (int)$course['id'], $email);
        $stmt = $pdo->prepare("UPDATE email_growth_h05_offers SET request_hash=?
            WHERE user_id=? AND order_id=? AND course_id=? AND mail_status='pending'
              AND shown_at IS NOT NULL AND request_hash IS NULL");
        $stmt->execute([$hash, $userId, $orderId, $course['id']]);
        if ($stmt->rowCount() === 1) {
            EmailGrowthExperiment::event($pdo, 5, $userId, 'requested', $orderId);
            return true;
        }
        // Повтор после обрыва ответа подтверждает только тот же самый запрос.
        $check = $pdo->prepare("SELECT request_hash FROM email_growth_h05_offers WHERE user_id=? AND order_id=?");
        $check->execute([$userId, $orderId]);
        return hash_equals($hash, (string)$check->fetchColumn());
    }

    private static function requestHash(int $userId, int $orderId, int $courseId, string $email): string
    {
        return hash('sha256', "$userId:$orderId:$courseId:" . strtolower(trim($email)));
    }

    public static function run(PDO $pdo, array $args, callable $dispatch): array
    {
        if (PHP_SAPI !== 'cli' || !in_array($args, [[], ['--dry-run'], ['--send']], true)) {
            throw new InvalidArgumentException('Допустим только --dry-run или --send');
        }
        $send = $args === ['--send'];
        $stats = ['mode' => $send ? 'send' : 'dry-run', 'enabled' => false, 'eligible' => 0,
            'suppressed' => 0, 'limited' => 0, 'sent' => 0, 'failed' => 0];
        if (!EmailGrowthH05::enabled() || !defined('EMAIL_SENDING_ENABLED') || !EMAIL_SENDING_ENABLED) {
            return $stats;
        }
        if ($pdo->inTransaction()) {
            throw new LogicException('Резервирование требует отдельной фиксации');
        }
        $stats['enabled'] = true;
        $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Moscow'));
        $stmt = $pdo->prepare("SELECT q.user_id, q.order_id, q.request_hash FROM email_growth_assignments a
            JOIN email_growth_h05_offers q ON q.user_id=a.user_id AND q.order_id=a.entity_id
            JOIN orders o ON o.user_id=q.user_id AND o.id=q.order_id
            WHERE a.hypothesis=5 AND a.variant='B' AND a.assigned_at<=? AND a.assigned_at>?
              AND o.paid_at<=? AND o.paid_at>?
              AND q.mail_status='pending' AND q.request_hash IS NOT NULL AND q.shown_at IS NOT NULL
            ORDER BY a.assigned_at, q.user_id LIMIT 50");
        $stmt->execute([gmdate('Y-m-d H:i:s', $now->getTimestamp() - 86400),
            gmdate('Y-m-d H:i:s', $now->getTimestamp() - 172800),
            $now->modify('-24 hours')->format('Y-m-d H:i:s'), $now->modify('-48 hours')->format('Y-m-d H:i:s')]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $userId = (int)$row['user_id'];
            $orderId = (int)$row['order_id'];
            if (!EmailGrowthH05::enabled()) {
                break;
            }
            $course = EmailGrowthH05::currentOffer($pdo, $userId, $orderId);
            $email = $course ? self::recipient($pdo, $userId) : null;
            if (!$email || !hash_equals($row['request_hash'], self::requestHash($userId, $orderId, (int)$course['id'], $email))) {
                $stats['suppressed']++;
                if ($send) {
                    self::finish($pdo, $userId, $orderId, 'suppressed', 'pending');
                }
                continue;
            }
            if (self::limited($pdo, $email)) {
                $stats['limited']++;
                continue;
            }
            $stats['eligible']++;
            if (!$send) {
                continue;
            }
            $payload = self::message($pdo, $userId, $email, $course);
            // Сначала фиксируем исключительное право на попытку. После таймаута
            // или обрыва между API и записью результата автоматического повтора нет.
            $claim = $pdo->prepare("UPDATE email_growth_h05_offers SET mail_status='sending', attempted_at=?
                WHERE user_id=? AND order_id=? AND mail_status='pending' AND request_hash=?");
            $claim->execute([gmdate('Y-m-d H:i:s'), $userId, $orderId, $row['request_hash']]);
            if ($claim->rowCount() !== 1) {
                continue;
            }
            try {
                if (self::recipient($pdo, $userId) !== $email) {
                    $status = 'suppressed';
                } else {
                    $result = $dispatch($payload);
                    $status = ($result['ok'] ?? false) === true ? 'sent' : 'failed';
                }
            } catch (Throwable $e) {
                $status = 'failed';
            }
            self::finish($pdo, $userId, $orderId, $status);
            $stats[$status]++;
        }
        return $stats;
    }

    private static function recipient(PDO $pdo, int $userId): ?string
    {
        $stmt = $pdo->prepare('SELECT u.email FROM users u WHERE u.id=?
            AND NOT EXISTS (SELECT 1 FROM email_unsubscribes x WHERE x.user_id=u.id OR x.email=u.email)
            AND NOT EXISTS (SELECT 1 FROM email_events e WHERE e.touchpoint_code=?
                            AND (e.user_id=u.id OR e.recipient_email=u.email))');
        $stmt->execute([$userId, self::TOUCH]);
        $email = $stmt->fetchColumn();
        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    /** Считаем в часовой зоне email_events. Dispatcher дополнительно проверяет общие лимиты. */
    private static function limited(PDO $pdo, string $email): bool
    {
        $now = new DateTimeImmutable($pdo->query('SELECT CURRENT_TIMESTAMP')->fetchColumn(), new DateTimeZone('UTC'));
        $since = static fn(int $minutes) => $now->modify("-$minutes minutes")->format('Y-m-d H:i:s');
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM email_events WHERE recipient_email=? AND sent_at>=?');
        foreach ([[CHAIN_MIN_INTERVAL_MINUTES, 1], [60, EMAIL_CAP_RECIPIENT_HOUR],
                  [1440, EMAIL_CAP_RECIPIENT_DAY], [1440, CHAIN_DAILY_CAP_PER_RECIPIENT]] as [$minutes, $cap]) {
            if ($minutes > 0 && $cap > 0) {
                $stmt->execute([$email, $since($minutes)]);
                if ((int)$stmt->fetchColumn() >= $cap) {
                    return true;
                }
            }
        }
        if (EMAIL_CAP_GLOBAL_HOUR > 0) {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM email_events WHERE delivery_status='sent' AND sent_at>=?");
            $stmt->execute([$since(60)]);
            return (int)$stmt->fetchColumn() >= EMAIL_CAP_GLOBAL_HOUR;
        }
        return false;
    }

    private static function message(PDO $pdo, int $userId, string $email, array $course): array
    {
        $site = rtrim(SITE_URL, '/');
        $url = $site . '/kursy/' . $course['slug'] . '/?utm_source=email&utm_medium=chain&utm_campaign=h05';
        $token = (new CourseEmailChain($pdo))->generateUnsubscribeToken($email);
        $unsubscribe = $site . '/pages/unsubscribe.php?token=' . rawurlencode($token);
        $hours = (int)$course['hours'];
        $text = "Здравствуйте!\n\nВы попросили прислать ссылку на курс по теме «{$course['topic']}».\n"
            . "Продолжительность курса — {$hours} ч.\n"
            . $course['title'] . "\n\nПосмотреть программу\n$url\n\nФГОС-практикум\nОтписаться от писем\n$unsubscribe";
        return CourseEmailChain::pickPersonalSender($email) + [
            'to_email' => $email,
            'subject' => 'Курс повышения квалификации по теме вашей работы',
            'text' => $text,
            'unsubscribe_url' => $unsubscribe,
            'meta' => ['email_type' => 'course_promo', 'touchpoint_code' => self::TOUCH, 'user_id' => $userId],
        ];
    }

    private static function finish(PDO $pdo, int $userId, int $orderId, string $status, string $from = 'sending'): void
    {
        $stmt = $pdo->prepare('UPDATE email_growth_h05_offers SET mail_status=?
            WHERE user_id=? AND order_id=? AND mail_status=?');
        $stmt->execute([$status, $userId, $orderId, $from]);
        if ($stmt->rowCount() === 1) {
            EmailGrowthExperiment::event($pdo, 5, $userId, $status, $orderId);
        }
    }
}
