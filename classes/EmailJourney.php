<?php
/**
 * EmailJourney Class
 * Manages Customer Journey email automation for unpaid registrations
 */

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Registration.php';
require_once __DIR__ . '/EmailDispatcher.php';
require_once __DIR__ . '/EmailCampaignDiscount.php';
require_once __DIR__ . '/EmailGrowthExperiment.php';
require_once __DIR__ . '/../includes/magic-link-helper.php';

class EmailJourney {
    private $db;
    private $pdo;
    private const MAX_ATTEMPTS = 3;
    private const BATCH_SIZE = 50;

    public function __construct($pdo) {
        $this->pdo = $pdo;
        $this->db = new Database($pdo);
    }

    /**
     * Schedule all touchpoints for a new registration
     * Called when user registers but doesn't pay immediately
     */
    public function scheduleForRegistration($registrationId, $userId) {
        $live = EmailGrowthExperiment::live();
        $clock = $live ? ', UNIX_TIMESTAMP(r.created_at) AS created_ts' : '';
        $registration = $this->db->queryOne(
            "SELECT r.*, u.email, u.full_name, c.title as competition_title{$clock}
             FROM registrations r
             JOIN users u ON r.user_id = u.id
             JOIN competitions c ON r.competition_id = c.id
             WHERE r.id = ? AND r.status = 'pending'",
            [$registrationId]
        );

        if (!$registration || (int)$registration['user_id'] !== (int)$userId
            || ($live && ($registration['group_batch_id'] !== null || !$registration['created_ts']))) {
            return false;
        }

        if ($this->isUnsubscribed($registration['email'])) {
            $this->log("SKIP | User {$registration['email']} is unsubscribed");
            return false;
        }

        $touchpoints = $this->getActiveTouchpoints();

        $scheduledCount = 0;
        foreach ($touchpoints as $touchpoint) {
            $scheduledAt = date('Y-m-d H:i:s',
                ($registration['created_ts'] ?? strtotime($registration['created_at'])) + ($touchpoint['delay_hours'] * 3600)
            );

            $existing = $this->db->queryOne(
                "SELECT id FROM email_journey_log
                 WHERE registration_id = ? AND touchpoint_id = ?",
                [$registrationId, $touchpoint['id']]
            );

            if ($existing) {
                continue;
            }

            if ($touchpoint['code'] === 'touch_1h') {
                require_once __DIR__ . '/EmailGrowthH04.php';
                $scheduledAt = EmailGrowthH04::firstReminderAt(
                    $this->db, (int)$userId, (int)$registrationId, $scheduledAt
                );
            }

            $this->db->insert('email_journey_log', [
                'registration_id' => $registrationId,
                'user_id' => $userId,
                'touchpoint_id' => $touchpoint['id'],
                'email' => $registration['email'],
                'status' => 'pending',
                'scheduled_at' => $scheduledAt
            ]);

            $scheduledCount++;
        }

        $this->log("SCHEDULE | Registration {$registrationId} | Scheduled {$scheduledCount} touchpoints");
        return $scheduledCount;
    }

    /**
     * Cancel all pending touchpoints for a registration (when payment succeeds)
     */
    public function cancelForRegistration($registrationId) {
        $result = $this->db->execute(
            "UPDATE email_journey_log
             SET status = 'skipped', updated_at = NOW()
             WHERE registration_id = ? AND status = 'pending'",
            [$registrationId]
        );

        $this->log("CANCEL | Registration {$registrationId} | Cancelled {$result} pending emails");
        return $result;
    }

    /**
     * Process pending emails that are due
     * Called by cron job
     */
    public function processPendingEmails() {
        require_once BASE_PATH . '/includes/email-helper.php';
        $now = date('Y-m-d H:i:s');

        $price = Registration::competitionPriceSql($this->pdo);
        $pendingEmails = $this->db->query(
            "SELECT ejl.*,
                    t.email_subject, t.email_template, t.code as touchpoint_code,
                    r.competition_id, r.nomination, r.work_title,
                    u.full_name,
                    c.title as competition_title, {$price} as competition_price, c.slug as competition_slug
             FROM email_journey_log ejl
             JOIN email_journey_touchpoints t ON ejl.touchpoint_id = t.id
             JOIN registrations r ON ejl.registration_id = r.id
             JOIN users u ON ejl.user_id = u.id
             JOIN competitions c ON r.competition_id = c.id
             WHERE ejl.status = 'pending'
               AND ejl.scheduled_at <= ?
               AND r.status = 'pending'
               AND ejl.attempts < ?
             ORDER BY ejl.scheduled_at ASC
             LIMIT ?",
            [$now, self::MAX_ATTEMPTS, self::BATCH_SIZE]
        );

        $results = ['sent' => 0, 'failed' => 0, 'skipped' => 0];

        foreach ($pendingEmails as $email) {
            if (!$this->readyForReminder($email)) {
                $results['skipped']++;
                continue;
            }

            // Защита от дублирующих заявок на тот же конкурс с той же работой:
            // человек оплатил, диплом выпущен, а рядом висит случайная вторая заявка —
            // и цепочка пишет ему «заявка ещё активна, дооформите» поверх готового
            // документа (алерты 178, 184, 203). Сравниваем по работе, а не только по
            // конкурсу: одну и ту же номинацию можно законно пройти с разными работами.
            $paidSibling = $this->db->queryOne(
                "SELECT id FROM registrations
                 WHERE user_id = ?
                   AND competition_id = ?
                   AND id != ?
                   AND TRIM(COALESCE(work_title, '')) = TRIM(COALESCE(?, ''))
                   AND status IN ('paid','diploma_ready')
                 LIMIT 1",
                [$email['user_id'], $email['competition_id'], $email['registration_id'], $email['work_title']]
            );
            if ($paidSibling) {
                $this->updateEmailStatus($email['id'], 'skipped', 'Diploma already paid on a duplicate registration for the same work');
                $results['skipped']++;
                continue;
            }

            if ($this->isUnsubscribed($email['email'])) {
                $this->updateEmailStatus($email['id'], 'skipped', 'User unsubscribed');
                $results['skipped']++;
                continue;
            }

            if (recipientRecentlyEmailed($this->pdo, $email['email'], CHAIN_MIN_INTERVAL_MINUTES)) {
                $results['skipped']++;
                continue;
            }

            if (recipientReachedDailyCap($this->pdo, $email['email'], CHAIN_DAILY_CAP_PER_RECIPIENT)) {
                $results['skipped']++;
                continue;
            }

            $success = $this->sendJourneyEmail($email);

            if ($success) {
                $this->updateEmailStatus($email['id'], 'sent');
                $results['sent']++;
            } else {
                $this->incrementAttempts($email['id']);
                if ($email['attempts'] + 1 >= self::MAX_ATTEMPTS) {
                    $this->updateEmailStatus($email['id'], 'failed', 'Max attempts reached');
                }
                $results['failed']++;
            }
        }

        $this->log("PROCESS | Sent: {$results['sent']}, Failed: {$results['failed']}, Skipped: {$results['skipped']}");
        return $results;
    }

    /** Перепроверяем старую очередь перед отправкой, включая задания, созданные в другом часовом поясе. */
    private function readyForReminder(array $email): bool {
        if (!EmailGrowthExperiment::live()) {
            $registration = $this->db->queryOne(
                "SELECT status FROM registrations WHERE id = ?",
                [$email['registration_id']]
            );
            if (!$registration || $registration['status'] !== 'pending') {
                $this->updateEmailStatus($email['id'], 'skipped', 'Registration already paid or deleted');
                return false;
            }
            return true;
        }
        $row = $this->db->queryOne(
            "SELECT UNIX_TIMESTAMP(r.created_at) AS created_ts, t.delay_hours,
                    (SELECT e.sent_at FROM email_events e
                      WHERE e.user_id = j.user_id AND e.chain_log_id = j.id
                        AND e.chain_log_table = 'email_journey_log' AND e.delivery_status = 'sent'
                      LIMIT 1) AS accepted_at
               FROM email_journey_log j
               JOIN registrations r ON r.id = j.registration_id AND r.user_id = j.user_id
               JOIN users u ON u.id = r.user_id AND u.email = j.email
               JOIN email_journey_touchpoints t ON t.id = j.touchpoint_id AND t.is_active = 1
              WHERE j.id = ? AND j.status = 'pending' AND j.user_id = ? AND j.email = ?
                AND r.id = ? AND r.status = 'pending' AND r.group_batch_id IS NULL
                AND NOT EXISTS (SELECT 1 FROM order_items oi JOIN orders o ON o.id = oi.order_id
                                 WHERE oi.registration_id = r.id AND o.payment_status = 'succeeded')",
            [$email['id'], $email['user_id'], $email['email'], $email['registration_id']]
        );
        // Транспорт уже принял письмо, но предыдущий процесс не успел закрыть задание.
        if (!empty($row['accepted_at'])) {
            $this->db->update('email_journey_log', ['status' => 'sent', 'sent_at' => $row['accepted_at']],
                "id = ? AND status = 'pending'", [$email['id']]);
            return false;
        }
        $first = $email['touchpoint_code'] === 'touch_1h';
        $created = (int)($row['created_ts'] ?? 0);
        $due = $created + ($first ? 1 : (int)($row['delay_hours'] ?? 0)) * 3600;
        if ($created <= 0 || time() >= ($first ? $created : $due) + 86400) {
            $this->db->update('email_journey_log', [
                'status' => 'skipped', 'error_message' => 'Изменились условия или истёк срок напоминания'
            ], "id = ? AND status = 'pending'", [$email['id']]);
            return false;
        }
        if (time() < $due) {
            $this->db->update('email_journey_log', ['scheduled_at' => date('Y-m-d H:i:s', $due)],
                "id = ? AND status = 'pending'", [$email['id']]);
            return false;
        }
        return true;
    }

    /**
     * Send a single journey email
     */
    private function sendJourneyEmail($emailData) {
        require_once BASE_PATH . '/classes/EmailDispatcher.php';

        try {
            $unsubscribeToken = $this->getOrCreateUnsubscribeToken($emailData['email'], $emailData['user_id']);
            $unsubscribeUrl = SITE_URL . '/pages/unsubscribe.php?token=' . $unsubscribeToken;

            $templateData = [
                'user_name' => $emailData['full_name'],
                'user_email' => $emailData['email'],
                'user_id' => $emailData['user_id'],
                'competition_title' => $emailData['competition_title'],
                'competition_price' => $emailData['competition_price'],
                'nomination' => $emailData['nomination'],
                'work_title' => $emailData['work_title'],
                'payment_url' => generateMagicUrl($emailData['user_id'], '/pages/cart.php', 7, [
                    'utm_source'   => 'email',
                    'utm_medium'   => 'trigger',
                    'utm_campaign' => 'registration_journey',
                    'utm_content'  => $emailData['email_template'] ?? '',
                ]),
                'competition_url' => SITE_URL . '/konkursy/' . $emailData['competition_slug'] . '/',
                'unsubscribe_url' => $unsubscribeUrl,
                'site_url' => SITE_URL,
                'site_name' => SITE_NAME ?? 'ФГОС-Практикум',
                'touchpoint_code' => $emailData['touchpoint_code']
            ];

            // H14 заменяет рекомендации помощью с конкретной заявкой только в варианте B.
            if (($emailData['touchpoint_code'] ?? '') === 'touch_1h') {
                require_once __DIR__ . '/EmailGrowthH14.php';
                $help = EmailGrowthH14::forEmail($this->pdo, $emailData);
                if ($help !== null) {
                    $templateData['registrationHelp'] = $help;
                } elseif (EmailGrowthExperiment::live()) {
                    $templateData['hideUnverifiedPrice'] = true;
                } else {
                    require_once BASE_PATH . '/includes/email-course-recommendation.php';
                    $reco = getCourseRecommendationsForEmail(
                        $this->pdo,
                        !empty($emailData['user_id']) ? (int)$emailData['user_id'] : null,
                        'competition'
                    );
                    $templateData['pp_course']  = $reco['pp'];
                    $templateData['kpk_course'] = $reco['kpk'];
                }
            }

            // На третий день сначала проверяем условия, затем фактическое право в корзине.
            $discountHoursByTouch = ['touch_3d' => 72, 'touch_7d' => 48];
            $touchCode = $emailData['touchpoint_code'] ?? '';
            $discountRate = 0.10;
            if ($touchCode === 'touch_3d') {
                require_once __DIR__ . '/EmailGrowthH23.php';
                $h23 = EmailGrowthH23::decide($this->pdo, $emailData, $discountRate, $discountHoursByTouch[$touchCode]);
            }
            if (isset($discountHoursByTouch[$touchCode]) && ($h23['grant'] ?? true)) {
                $discountHours = $discountHoursByTouch[$touchCode];
                try {
                    EmailCampaignDiscount::upsert(
                        $this->pdo,
                        'comp_journey_winback',
                        (int)$emailData['user_id'],
                        $emailData['email'],
                        $discountRate,
                        date('Y-m-d H:i:s', time() + $discountHours * 3600)
                    );
                    $templateData['discount_rate'] = $discountRate;
                    $templateData['discount_hours'] = $discountHours;
                    $this->log("DISCOUNT_UPSERT | User {$emailData['user_id']} | comp_journey_winback | rate={$discountRate} | +{$discountHours}h");
                } catch (\Throwable $e) {
                    $this->log("DISCOUNT_ERROR | User {$emailData['user_id']} | " . $e->getMessage());
                }
            }
            if (isset($h23)) {
                $emailData['email_subject'] = EmailGrowthH23::prepareLetter($this->pdo, $emailData, $h23, $templateData);
            }

            require_once __DIR__ . '/CourseEmailChain.php';
            $sender = \CourseEmailChain::pickPersonalSender($emailData['email']);
            $templateData['_sender_name'] = \CourseEmailChain::extractFirstName($sender['from_name']);
            $templateData['sender_signature'] = $sender['from_name'];

            $htmlBody = $this->renderTemplate($emailData['email_template'], $templateData);
            $subject  = $this->interpolateSubject($emailData['email_subject'], $templateData);

            EmailDispatcher::send([
                'to_email'        => $emailData['email'],
                'to_name'         => $emailData['full_name'],
                'subject'         => $subject,
                'html'            => $htmlBody,
                'text'            => $this->htmlToPlainText($htmlBody),
                'from_name'       => $sender['from_name'],
                'reply_to'        => $sender['reply_to'],
                'reply_to_name'   => $sender['reply_to_name'],
                'unsubscribe_url' => $unsubscribeUrl,
                'meta'            => [
                    'email_type'      => 'journey',
                    'touchpoint_code' => $emailData['touchpoint_code'],
                    'chain_log_id'    => $emailData['id'],
                    'chain_log_table' => 'email_journey_log',
                    'user_id'         => $emailData['user_id'],
                ],
            ]);

            $this->log("SENT | {$emailData['email']} | {$emailData['touchpoint_code']} | Registration {$emailData['registration_id']}");
            return true;

        } catch (\Throwable $e) {
            $this->log("ERROR | {$emailData['email']} | {$emailData['touchpoint_code']} | " . $e->getMessage());
            $this->updateEmailStatus($emailData['id'], 'pending', $e->getMessage());
            return false;
        }
    }

    /**
     * Render HTML email template
     */
    private function renderTemplate($templateName, $data) {
        $templatePath = BASE_PATH . '/includes/email-templates/' . $templateName . '.php';

        if (!file_exists($templatePath)) {
            throw new Exception("Template not found: {$templateName}");
        }

        extract($data);

        ob_start();
        include $templatePath;
        return ob_get_clean();
    }

    /**
     * Построить plain-text часть из HTML-тела.
     * Наличие text-части снижает шанс попасть в Gmail «Промоакции»/спам.
     */
    private function htmlToPlainText($html) {
        // Убираем <style>/<script> вместе с содержимым (иначе CSS попадёт в текст).
        $text = preg_replace('#<(style|script)[^>]*>.*?</\1>#is', '', $html);
        // Переводы строк из блочных тегов.
        $text = preg_replace('#<br\s*/?>#i', "\n", $text);
        $text = preg_replace('#</(p|div|h[1-6]|li|tr)>#i', "\n", $text);
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
        // Схлопываем лишние пробелы/пустые строки.
        $text = preg_replace('/[ \t]+/', ' ', $text);
        $text = preg_replace('/\n{3,}/', "\n\n", $text);
        return trim($text);
    }

    /**
     * Interpolate variables in email subject
     */
    private function interpolateSubject($subject, $data) {
        return str_replace(
            ['{competition_title}', '{user_name}'],
            [$data['competition_title'], $data['user_name']],
            $subject
        );
    }

    /**
     * Get all active touchpoints
     */
    public function getActiveTouchpoints() {
        return $this->db->query(
            "SELECT * FROM email_journey_touchpoints
             WHERE is_active = 1
             ORDER BY delay_hours ASC"
        );
    }

    /**
     * Update email status
     */
    private function updateEmailStatus($id, $status, $errorMessage = null) {
        $data = ['status' => $status];

        if ($status === 'sent') {
            $data['sent_at'] = date('Y-m-d H:i:s');
        }

        if ($errorMessage) {
            $data['error_message'] = $errorMessage;
        }

        return $this->db->update('email_journey_log', $data, 'id = ?', [$id]);
    }

    /**
     * Increment attempt counter
     */
    private function incrementAttempts($id) {
        return $this->db->execute(
            "UPDATE email_journey_log SET attempts = attempts + 1 WHERE id = ?",
            [$id]
        );
    }

    /**
     * Check if email is unsubscribed
     */
    public function isUnsubscribed($email) {
        $result = $this->db->queryOne(
            "SELECT id FROM email_unsubscribes WHERE email = ?",
            [$email]
        );
        return !empty($result);
    }

    /**
     * Get or create unsubscribe token for email
     */
    private function getOrCreateUnsubscribeToken($email, $userId = null) {
        // Детерминированный токен (email:hash) — его умеет декодировать
        // unsubscribeByToken(). Случайный токен ранее не сохранялся в БД и ломал отписку.
        return $this->generateUnsubscribeToken($email);
    }

    /**
     * Process unsubscribe request
     */
    public function unsubscribe($token, $reason = null) {
        $emailLog = $this->db->queryOne(
            "SELECT DISTINCT email, user_id FROM email_journey_log LIMIT 1"
        );

        $email = $this->db->queryOne(
            "SELECT email, user_id FROM email_journey_log WHERE email = (
                SELECT email FROM email_journey_log
                WHERE MD5(CONCAT(email, ?)) = ?
                LIMIT 1
            ) LIMIT 1",
            [SITE_URL, $token]
        );

        if (!$email) {
            $existingUnsubscribe = $this->db->queryOne(
                "SELECT email FROM email_unsubscribes WHERE unsubscribe_token = ?",
                [$token]
            );

            if ($existingUnsubscribe) {
                return true;
            }

            return false;
        }

        $this->db->insert('email_unsubscribes', [
            'user_id' => $email['user_id'],
            'email' => $email['email'],
            'unsubscribe_token' => $token,
            'reason' => $reason
        ]);

        $this->db->execute(
            "UPDATE email_journey_log SET status = 'skipped' WHERE email = ? AND status = 'pending'",
            [$email['email']]
        );

        $this->log("UNSUBSCRIBE | {$email['email']} | Reason: {$reason}");
        return true;
    }

    /**
     * Unsubscribe by token directly
     */
    public function unsubscribeByToken($token, $reason = null) {
        $decoded = base64_decode($token);
        if ($decoded === false) {
            return false;
        }

        $parts = explode(':', $decoded);
        if (count($parts) !== 2) {
            return false;
        }

        list($email, $hash) = $parts;

        $expectedHash = substr(md5($email . SITE_URL), 0, 16);
        if ($hash !== $expectedHash) {
            return false;
        }

        $existing = $this->db->queryOne(
            "SELECT id FROM email_unsubscribes WHERE email = ?",
            [$email]
        );

        if ($existing) {
            return true;
        }

        $user = $this->db->queryOne(
            "SELECT id FROM users WHERE email = ?",
            [$email]
        );

        $this->db->insert('email_unsubscribes', [
            'user_id' => $user ? $user['id'] : null,
            'email' => $email,
            // Поле VARCHAR(64). Проверяем исходную ссылку, длинный токен храним как отпечаток.
            'unsubscribe_token' => strlen($token) > 64 ? hash('sha256', $token) : $token,
            'reason' => is_string($reason) ? mb_substr($reason, 0, 255) : null
        ]);

        $this->db->execute(
            "UPDATE email_journey_log SET status = 'skipped' WHERE email = ? AND status = 'pending'",
            [$email]
        );

        $this->log('UNSUBSCRIBE | Отписка подтверждена');
        return true;
    }

    /**
     * Generate unsubscribe token from email
     */
    public function generateUnsubscribeToken($email) {
        $hash = substr(md5($email . SITE_URL), 0, 16);
        return base64_encode($email . ':' . $hash);
    }

    /**
     * Get statistics for admin dashboard
     */
    public function getStats($days = 30) {
        $since = date('Y-m-d', strtotime("-{$days} days"));

        return [
            'total_sent' => $this->db->queryOne(
                "SELECT COUNT(*) as count FROM email_journey_log
                 WHERE status = 'sent' AND sent_at >= ?", [$since]
            )['count'],

            'total_pending' => $this->db->queryOne(
                "SELECT COUNT(*) as count FROM email_journey_log WHERE status = 'pending'"
            )['count'],

            'total_failed' => $this->db->queryOne(
                "SELECT COUNT(*) as count FROM email_journey_log
                 WHERE status = 'failed' AND created_at >= ?", [$since]
            )['count'],

            'by_touchpoint' => $this->db->query(
                "SELECT t.code, t.name,
                        COUNT(CASE WHEN ejl.status = 'sent' THEN 1 END) as sent,
                        COUNT(CASE WHEN ejl.status = 'pending' THEN 1 END) as pending,
                        COUNT(CASE WHEN ejl.status = 'failed' THEN 1 END) as failed
                 FROM email_journey_touchpoints t
                 LEFT JOIN email_journey_log ejl ON t.id = ejl.touchpoint_id
                 GROUP BY t.id
                 ORDER BY t.display_order"
            ),

            'unsubscribes' => $this->db->queryOne(
                "SELECT COUNT(*) as count FROM email_unsubscribes WHERE unsubscribed_at >= ?",
                [$since]
            )['count']
        ];
    }

    /**
     * Log operations
     */
    private function log($message) {
        $logFile = BASE_PATH . '/logs/email-journey.log';
        $timestamp = date('Y-m-d H:i:s');
        $logMessage = "[{$timestamp}] {$message}\n";

        $logDir = dirname($logFile);
        if (!file_exists($logDir)) {
            mkdir($logDir, 0755, true);
        }

        error_log($logMessage, 3, $logFile);
    }
}
