<?php
/**
 * OlympiadEmailChain Class
 * Управляет email-цепочкой напоминаний для неоплаченных дипломов олимпиад
 */

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/EmailCampaignDiscount.php';
require_once __DIR__ . '/LoyaltyDiscount.php';
require_once __DIR__ . '/EmailDispatcher.php';
require_once __DIR__ . '/../includes/magic-link-helper.php';

class OlympiadEmailChain {
    private $db;
    private $pdo;
    private const MAX_ATTEMPTS = 3;
    private const BATCH_SIZE = 50;
    private const MAX_DELAY = 6 * 3600;

    public function __construct($pdo) {
        $this->pdo = $pdo;
        $this->db = new Database($pdo);
    }

    /**
     * Запланировать все касания для нового заказа диплома
     * Вызывается после создания olympiad_registration со status='pending'
     */
    public function scheduleForRegistration($olympiadRegistrationId, $userId) {
        $registration = $this->db->queryOne(
            "SELECT r.*, u.email, u.full_name,
                    o.title as olympiad_title, o.slug as olympiad_slug, o.diploma_price,
                    res.score, res.placement
             FROM olympiad_registrations r
             JOIN users u ON r.user_id = u.id
             JOIN olympiads o ON r.olympiad_id = o.id
             LEFT JOIN olympiad_results res ON r.olympiad_result_id = res.id
             WHERE r.id = ? AND r.status = 'pending'",
            [$olympiadRegistrationId]
        );

        if (!$registration) {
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
                strtotime($registration['created_at']) + ($touchpoint['delay_hours'] * 3600)
            );

            $existing = $this->db->queryOne(
                "SELECT id FROM olympiad_email_log
                 WHERE olympiad_registration_id = ? AND touchpoint_id = ?",
                [$olympiadRegistrationId, $touchpoint['id']]
            );

            if ($existing) {
                continue;
            }

            $this->db->insert('olympiad_email_log', [
                'olympiad_registration_id' => $olympiadRegistrationId,
                'user_id' => $userId,
                'touchpoint_id' => $touchpoint['id'],
                'email' => $registration['email'],
                'status' => 'pending',
                'scheduled_at' => $scheduledAt
            ]);

            $scheduledCount++;
        }

        $this->log("SCHEDULE | OlympiadRegistration {$olympiadRegistrationId} | Scheduled {$scheduledCount} touchpoints");
        return $scheduledCount;
    }

    /**
     * Отменить все ожидающие касания (при успешной оплате)
     */
    public function cancelForRegistration($olympiadRegistrationId) {
        $result = $this->db->execute(
            "UPDATE olympiad_email_log
             SET status = 'skipped', updated_at = NOW()
             WHERE olympiad_registration_id = ? AND status = 'pending'",
            [$olympiadRegistrationId]
        );

        // Также гасим продающие quiz-письма («диплом готов к оформлению»):
        // после оплаты они только путают — человек уже получил payment_success
        // со ссылкой на кабинет, а quiz_success ведёт обратно в воронку оплаты.
        $quizCancelled = 0;
        $reg = $this->db->queryOne(
            "SELECT user_id, olympiad_id FROM olympiad_registrations WHERE id = ?",
            [$olympiadRegistrationId]
        );
        if ($reg) {
            $quizCancelled = $this->db->execute(
                "UPDATE olympiad_quiz_email_log
                 SET status = 'skipped', updated_at = NOW()
                 WHERE user_id = ? AND olympiad_id = ?
                   AND email_type IN ('quiz_success', 'quiz_success_reminder_24h')
                   AND status = 'pending'",
                [$reg['user_id'], $reg['olympiad_id']]
            );
        }

        $this->log("CANCEL | OlympiadRegistration {$olympiadRegistrationId} | Cancelled {$result} pending emails + {$quizCancelled} quiz emails");
        return $result;
    }

    public function processPendingEmails(bool $dryRun = true): array {
        return $this->processQueue(false, $dryRun);
    }

    public function processQuizEmails(bool $dryRun = true): array {
        return $this->processQueue(true, $dryRun);
    }

    /** За один проход обеих очередей адрес получает не более одного письма. */
    public function processQueues(bool $dryRun = true): array {
        $blocked = [];
        $slots = $this->globalSlots();
        $diplomas = $this->processQueue(false, $dryRun, $blocked, $slots);
        $quizzes = $this->processQueue(true, $dryRun, $blocked, $slots);
        return ['diplomas' => $diplomas, 'quizzes' => $quizzes];
    }

    /**
     * Лимит относится к попыткам отправки. Отложенные адреса и закрытые задания
     * не занимают места в партии. Курсор не сдвигается при изменении статусов.
     */
    private function processQueue(bool $quiz, bool $dryRun, array &$blocked = [], ?int &$globalSlots = null): array {
        require_once BASE_PATH . '/includes/email-helper.php';
        $table = $quiz ? 'olympiad_quiz_email_log' : 'olympiad_email_log';
        $counts = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'expired' => 0, 'deferred' => 0, 'ready' => 0];
        $now = date('Y-m-d H:i:s');
        $cursor = null;
        $remaining = self::BATCH_SIZE;
        $globalSlots ??= $this->globalSlots();

        do {
            $after = $cursor ? 'AND (scheduled_at > ? OR (scheduled_at = ? AND id > ?))' : '';
            $page = $this->db->query(
                "SELECT id, scheduled_at, attempts, email FROM {$table}
                 WHERE status = 'pending' AND scheduled_at <= ? {$after}
                 ORDER BY scheduled_at, id LIMIT " . self::BATCH_SIZE,
                $cursor ? [$now, $cursor['scheduled_at'], $cursor['scheduled_at'], $cursor['id']] : [$now]
            );

            foreach ($page as $row) {
                $cursor = $row;
                $address = strtolower(trim($row['email']));
                $variant = null;
                if ((int)$row['attempts'] >= self::MAX_ATTEMPTS) {
                    $status = 'failed';
                } elseif (strtotime($row['scheduled_at']) <= time() - self::MAX_DELAY) {
                    $status = 'expired';
                } elseif (!($email = $this->currentEmail($quiz, $row))) {
                    $status = 'skipped';
                } elseif ($email['not_due']) {
                    $status = 'deferred';
                } elseif ($globalSlots <= 0 || isset($blocked[$address]) || $this->recipientBlocked($address)) {
                    $status = 'deferred';
                    $blocked[$address] = true;
                } else {
                    if (!$dryRun && $quiz && $email['email_type'] === 'quiz_success_reminder_24h') {
                        $variant = $this->reminderVariant($email);
                    }
                    $status = $dryRun ? 'ready' : $this->deliver($quiz, $email, $variant);
                    if ($status !== 'skipped') {
                        $blocked[$address] = true;
                    }
                    if ($status === 'ready' || $status === 'sent') {
                        $globalSlots--;
                    }
                    if ($status !== 'skipped' && $status !== 'deferred') {
                        $remaining--;
                    }
                }

                $counts[$status]++;
                if (!$dryRun && $status !== 'deferred') {
                    $this->finishEmail($table, $row, $status);
                    if ($variant !== null) {
                        $this->recordReminderOutcome($email, $status);
                    }
                }
                if ($remaining === 0) {
                    break 2;
                }
            }
        } while (count($page) === self::BATCH_SIZE);

        return $counts;
    }

    private function globalSlots(): int {
        if (defined('EMAIL_SENDING_ENABLED') && !EMAIL_SENDING_ENABLED) {
            return 0;
        }
        if (!defined('EMAIL_CAP_GLOBAL_HOUR') || EMAIL_CAP_GLOBAL_HOUR <= 0) {
            return 2 * self::BATCH_SIZE;
        }
        $used = $this->db->queryOne(
            "SELECT COUNT(*) AS n FROM email_events
             WHERE delivery_status = 'sent' AND sent_at >= NOW() - INTERVAL 1 HOUR"
        );
        return EMAIL_CAP_GLOBAL_HOUR - (int)$used['n'];
    }

    private function recipientBlocked(string $address): bool {
        $daily = CHAIN_DAILY_CAP_PER_RECIPIENT;
        if (defined('EMAIL_CAP_RECIPIENT_DAY') && EMAIL_CAP_RECIPIENT_DAY > 0) {
            $daily = $daily > 0 ? min($daily, EMAIL_CAP_RECIPIENT_DAY) : EMAIL_CAP_RECIPIENT_DAY;
        }
        if (recipientRecentlyEmailed($this->pdo, $address, CHAIN_MIN_INTERVAL_MINUTES)
            || recipientReachedDailyCap($this->pdo, $address, $daily)) {
            return true;
        }
        if (!defined('EMAIL_CAP_RECIPIENT_HOUR') || EMAIL_CAP_RECIPIENT_HOUR <= 0) {
            return false;
        }
        $used = $this->db->queryOne(
            'SELECT COUNT(*) AS n FROM email_events WHERE recipient_email = ? AND sent_at >= NOW() - INTERVAL 1 HOUR',
            [$address]
        );
        return (int)$used['n'] >= EMAIL_CAP_RECIPIENT_HOUR;
    }

    /** Повторяем проверку после рендера, в том числе при отмене из webhook. */
    private function currentEmail(bool $quiz, array $row): ?array {
        $table = $quiz ? 'olympiad_quiz_email_log' : 'olympiad_email_log';
        $source = $quiz
            ? "SELECT l.*, res.score, res.placement, res.total_questions,
                      COALESCE(res.completed_at, l.created_at) AS origin_at,"
            : "SELECT l.*, t.email_subject, t.email_template, t.code AS touchpoint_code, t.delay_hours,
                      r.olympiad_id, r.olympiad_result_id, r.placement, r.score, r.has_supervisor,
                      r.supervisor_name, r.created_at AS origin_at,";
        $joins = $quiz
            ? "JOIN olympiads o ON o.id = l.olympiad_id
               LEFT JOIN olympiad_results res ON res.id = l.olympiad_result_id
                    AND res.user_id = l.user_id AND res.olympiad_id = l.olympiad_id"
            : "JOIN olympiad_email_touchpoints t ON t.id = l.touchpoint_id AND t.is_active = 1
               JOIN olympiad_registrations r ON r.id = l.olympiad_registration_id
                    AND r.user_id = l.user_id AND r.status = 'pending'
                    AND NOT EXISTS (SELECT 1 FROM dismissed_pending_items d WHERE d.user_id = r.user_id
                        AND d.item_type = 'olympiad_registration' AND d.item_id = r.id)
                    AND (r.olympiad_result_id IS NULL OR EXISTS (SELECT 1 FROM olympiad_results res
                        WHERE res.id = r.olympiad_result_id AND res.user_id = r.user_id AND res.olympiad_id = r.olympiad_id))
               JOIN olympiads o ON o.id = r.olympiad_id";
        $email = $this->db->queryOne(
            "{$source} u.full_name, u.email AS current_email, o.title AS olympiad_title,
                    o.slug AS olympiad_slug, o.diploma_price, NOW() AS db_now
             FROM {$table} l
             JOIN users u ON u.id = l.user_id
             {$joins}
             WHERE l.id = ? AND l.status = 'pending' AND l.sent_at IS NULL
               AND l.scheduled_at = ? AND l.attempts = ? AND o.is_active = 1
               AND NOT EXISTS (SELECT 1 FROM email_unsubscribes WHERE email = l.email)
               AND NOT EXISTS (SELECT 1 FROM email_events e WHERE e.user_id = l.user_id
                    AND e.chain_log_table = ? AND e.chain_log_id = l.id AND e.delivery_status = 'sent')",
            [$row['id'], $row['scheduled_at'], $row['attempts'], $table]
        );
        if (!$email || !trim($email['email']) || strcasecmp((string)$email['current_email'], $email['email']) !== 0
            || $email['email'] !== $row['email']) {
            return null;
        }

        // scheduled_at мог быть перенесён при разборе завала. Проверяем и исходный срок
        // по часам БД, в которых читаются поля TIMESTAMP.
        $delay = $quiz ? match ($email['email_type']) {
            'reg_reminder_1h' => 1,
            'quiz_success_reminder_24h' => 24,
            default => 0,
        } : (int)$email['delay_hours'];
        $overdue = strtotime($email['db_now']) - strtotime($email['origin_at']) - $delay * 3600;
        unset($email['db_now']);
        $email['not_due'] = $overdue < 0;
        if ($overdue >= self::MAX_DELAY || strtotime($email['scheduled_at']) <= time() - self::MAX_DELAY
            || ($quiz && $email['email_type'] === 'reg_welcome' && $overdue >= 3600)) {
            return null;
        }
        if ($quiz) {
            return $this->quizRelevant($email) ? $email : null;
        }

        // В том числе оплата дубля и подтверждённый заказ до выдачи диплома.
        $paid = $this->db->queryOne(
            "SELECT r.id FROM olympiad_registrations r
             WHERE r.user_id = ? AND (r.id = ? OR r.olympiad_result_id = ?)
               AND (r.status IN ('paid','diploma_ready') OR EXISTS (
                   SELECT 1 FROM order_items i JOIN orders o ON o.id = i.order_id
                   WHERE i.olympiad_registration_id = r.id AND o.payment_status IN ('succeeded','refunded','processing')
               )) LIMIT 1",
            [$email['user_id'], $email['olympiad_registration_id'], $email['olympiad_result_id']]
        );
        if ($paid || ($email['touchpoint_code'] === 'olymp_pay_14d'
            && LoyaltyDiscount::isEligible($this->pdo, (int)$email['user_id']))) {
            return null;
        }
        return $email;
    }

    private function quizRelevant(array $email): bool {
        $ids = [$email['user_id'], $email['olympiad_id']];
        $latest = $this->db->queryOne(
            'SELECT id FROM olympiad_results WHERE user_id = ? AND olympiad_id = ?
             ORDER BY completed_at DESC, id DESC LIMIT 1', $ids
        );
        $type = $email['email_type'];
        if (in_array($type, ['reg_welcome', 'reg_reminder_1h'], true)) {
            return !$latest && !$email['olympiad_result_id'];
        }
        if (!$latest || (int)$latest['id'] !== (int)$email['olympiad_result_id']
            || !$email['total_questions'] || $email['score'] > $email['total_questions']) {
            return false;
        }
        if ($type === 'quiz_fail') {
            return $email['placement'] === null;
        }
        if (!in_array($type, ['quiz_success', 'quiz_success_reminder_24h'], true)
            || !in_array($email['placement'], ['1', '2', '3'], true)) {
            return false;
        }
        // После оформления напоминания берёт на себя дипломная цепочка.
        return !$this->db->queryOne(
            "SELECT r.id FROM olympiad_registrations r WHERE r.user_id = ? AND r.olympiad_id = ?
             AND (? = 'quiz_success_reminder_24h' OR r.status IN ('paid','diploma_ready') OR EXISTS (
                 SELECT 1 FROM order_items i JOIN orders o ON o.id = i.order_id
                 WHERE i.olympiad_registration_id = r.id AND o.payment_status IN ('succeeded','refunded','processing')
             )) LIMIT 1",
            [$ids[0], $ids[1], $type]
        );
    }

    private function finishEmail(string $table, array $row, string $status): void {
        $data = match ($status) {
            'sent' => ['status' => 'sent', 'sent_at' => date('Y-m-d H:i:s'), 'error_message' => null],
            'failed' => [
                'status' => $row['attempts'] + 1 >= self::MAX_ATTEMPTS ? 'failed' : 'pending',
                'attempts' => min(self::MAX_ATTEMPTS, $row['attempts'] + 1),
                'error_message' => 'Ошибка подготовки или отправки письма',
            ],
            'expired' => ['status' => 'skipped', 'error_message' => 'Истёк срок отправки'],
            'skipped' => ['status' => 'skipped', 'error_message' => 'Письмо больше не актуально или уже отправлено'],
        };
        $this->db->update($table, $data, "id = ? AND status = 'pending' AND scheduled_at = ? AND attempts = ?",
            [$row['id'], $row['scheduled_at'], $row['attempts']]);
    }

    private function reminderVariant(array $email): ?string {
        try {
            $path = __DIR__ . '/EmailGrowthExperiment.php';
            if (!class_exists(EmailGrowthExperiment::class, false) && is_file($path)) {
                require_once $path;
            }
            if (!class_exists(EmailGrowthExperiment::class, false) || !EmailGrowthExperiment::enabled(15)) {
                return null;
            }
            $userId = (int)$email['user_id'];
            return EmailGrowthExperiment::assigned($this->pdo, 15, $userId)
                ?? EmailGrowthExperiment::variant($this->pdo, 15, $userId, (int)$email['olympiad_result_id']);
        } catch (\Throwable $e) {
            error_log('H15: не удалось определить вариант напоминания');
            return null;
        }
    }

    private function recordReminderOutcome(array $email, string $status): void {
        if ($status === 'failed' && $email['attempts'] + 1 < self::MAX_ATTEMPTS) {
            return;
        }
        try {
            EmailGrowthExperiment::event($this->pdo, 15, (int)$email['user_id'], $status, (int)$email['olympiad_result_id']);
        } catch (\Throwable $e) {
            // Сбой аналитики после отправки не должен приводить к повтору.
            error_log('H15: не удалось записать событие напоминания');
        }
    }

    private function deliver(bool $quiz, array $email, ?string $variant): string {
        try {
            $params = $quiz ? $this->prepareQuizEmail($email, $variant) : $this->prepareChainEmail($email);
            if ($this->recipientBlocked($email['email'])) {
                return 'deferred';
            }
            if ($this->currentEmail($quiz, $email) !== $email) {
                return 'skipped';
            }
            EmailDispatcher::send($params);
            return 'sent';
        } catch (\PDOException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // За время подготовки мог сработать общий лимит или рубильник.
            if (str_starts_with($e->getMessage(), 'EmailDispatcher: кап на получателя')
                || str_starts_with($e->getMessage(), 'EmailDispatcher: общий кап')
                || str_starts_with($e->getMessage(), 'EmailDispatcher: отправка выключена')) {
                return 'deferred';
            }
            $this->log("ERROR | " . ($quiz ? 'quiz' : 'diploma') . " | id={$email['id']} | " . get_class($e));
            return 'failed';
        }
    }

    private function prepareChainEmail(array $emailData): array {
        $unsubscribeToken = $this->getOrCreateUnsubscribeToken($emailData['email'], $emailData['user_id']);
        $unsubscribeUrl = SITE_URL . '/pages/unsubscribe.php?token=' . rawurlencode($unsubscribeToken);

        $placement = $emailData['placement'] ?? '';
        $placementText = '';
        if ($placement == '1') $placementText = '1 место';
        elseif ($placement == '2') $placementText = '2 место';
        elseif ($placement == '3') $placementText = '3 место';

        $templateData = [
            'user_name' => $emailData['full_name'],
            'user_email' => $emailData['email'],
            'user_id' => $emailData['user_id'],
            'olympiad_title' => $emailData['olympiad_title'],
            'olympiad_slug' => $emailData['olympiad_slug'],
            'olympiad_price' => $emailData['diploma_price'] ?? 229,
            'score' => $emailData['score'] ?? 0,
            'placement' => $placement,
            'placement_text' => $placementText,
            'has_supervisor' => $emailData['has_supervisor'] ?? false,
            'supervisor_name' => $emailData['supervisor_name'] ?? '',
            'payment_url' => generateMagicUrl($emailData['user_id'], '/pages/cart.php', 7, [
                'utm_source'   => 'email',
                'utm_medium'   => 'trigger',
                'utm_campaign' => 'olympiad_chain',
                'utm_content'  => $emailData['touchpoint_code'] ?? '',
            ]),
            'olympiad_url' => SITE_URL . '/olimpiady/' . $emailData['olympiad_slug'],
            'diploma_url' => SITE_URL . '/olimpiada-diplom/' . ($emailData['olympiad_result_id'] ?? ''),
            'unsubscribe_url' => $unsubscribeUrl,
            'site_url' => SITE_URL,
            'site_name' => 'ФГОС-Практикум',
            'touchpoint_code' => $emailData['touchpoint_code'],
            'footer_reason' => 'прошли олимпиаду на нашем портале'
        ];

        // 14d: выписать персональную скидку 15% на 48 часов. Скидка применяется
        // автоматически в корзине через EmailCampaignDiscount::getActive().
        if (($emailData['touchpoint_code'] ?? '') === 'olymp_pay_14d') {
            $discountRate = 0.15;
            $discountHours = 48;
            try {
                EmailCampaignDiscount::upsert(
                    $this->pdo,
                    'olymp_final_14d',
                    (int)$emailData['user_id'],
                    $emailData['email'],
                    $discountRate,
                    date('Y-m-d H:i:s', time() + $discountHours * 3600)
                );
                $this->log("DISCOUNT_UPSERT | User {$emailData['user_id']} | olymp_final_14d | rate={$discountRate} | expires +{$discountHours}h");
            } catch (\Exception $e) {
                $this->log("DISCOUNT_ERROR | User {$emailData['user_id']} | " . $e->getMessage());
            }
            $templateData['discount_rate'] = $discountRate;
            $templateData['discount_hours'] = $discountHours;
        }

        require_once __DIR__ . '/CourseEmailChain.php';
        $sender = \CourseEmailChain::pickPersonalSender($emailData['email']);
        $templateData['_sender_name'] = \CourseEmailChain::extractFirstName($sender['from_name']);
        $templateData['sender_signature'] = $sender['from_name'];

        $htmlBody = $this->renderTemplate($emailData['email_template'], $templateData);
        $subject  = $this->interpolateSubject($emailData['email_subject'], $templateData);

        return [
            'to_email'        => $emailData['email'],
            'to_name'         => $emailData['full_name'],
            'subject'         => $subject,
            'html'            => $htmlBody,
            'from_name'       => $sender['from_name'],
            'reply_to'        => $sender['reply_to'],
            'reply_to_name'   => $sender['reply_to_name'],
            'unsubscribe_url' => $unsubscribeUrl,
            'meta'            => [
                'email_type'      => 'olympiad',
                'touchpoint_code' => $emailData['touchpoint_code'],
                'chain_log_id'    => $emailData['id'],
                'chain_log_table' => 'olympiad_email_log',
                'user_id'         => $emailData['user_id'] ?? null,
            ],
        ];
    }

    /**
     * Рендер HTML-шаблона
     */
    private function renderTemplate($templateName, $data) {
        $templatePath = BASE_PATH . '/includes/email-templates/' . $templateName . '.php';

        if (!file_exists($templatePath)) {
            throw new \Exception("Template not found: {$templateName}");
        }

        extract($data);

        ob_start();
        include $templatePath;
        return ob_get_clean();
    }

    /**
     * Подстановка переменных в тему письма
     */
    private function interpolateSubject($subject, $data) {
        return str_replace(
            ['{olympiad_title}', '{user_name}', '{placement}', '{score}'],
            [$data['olympiad_title'], $data['user_name'], $data['placement_text'], $data['score']],
            $subject
        );
    }

    /**
     * Получить активные touchpoints
     */
    public function getActiveTouchpoints() {
        return $this->db->query(
            "SELECT * FROM olympiad_email_touchpoints
             WHERE is_active = 1
             ORDER BY delay_hours ASC"
        );
    }

    /**
     * Проверить отписку
     */
    public function isUnsubscribed($email) {
        $result = $this->db->queryOne(
            "SELECT id FROM email_unsubscribes WHERE email = ?",
            [$email]
        );
        return !empty($result);
    }

    /**
     * Получить или создать токен отписки
     */
    private function getOrCreateUnsubscribeToken($email, $userId = null) {
        $existing = $this->db->queryOne(
            "SELECT unsubscribe_token FROM email_unsubscribes WHERE email = ?",
            [$email]
        );

        if ($existing) {
            return $existing['unsubscribe_token'];
        }

        return $this->generateUnsubscribeToken($email);
    }

    /**
     * Сгенерировать токен отписки
     */
    public function generateUnsubscribeToken($email) {
        $hash = substr(md5($email . SITE_URL), 0, 16);
        return base64_encode($email . ':' . $hash);
    }

    // =====================================================================
    // Методы для quiz-писем (регистрация, прохождение теста)
    // =====================================================================

    /**
     * Отправить приветственное письмо + запланировать напоминание о незавершённом тесте
     * Вызывается из ajax/register-olympiad-participant.php
     */
    public function scheduleRegistrationEmails($userId, $olympiadId) {
        $data = $this->db->queryOne(
            "SELECT u.email, u.full_name, o.title as olympiad_title, o.slug as olympiad_slug
             FROM users u, olympiads o
             WHERE u.id = ? AND o.id = ?",
            [$userId, $olympiadId]
        );

        if (!$data || $this->isUnsubscribed($data['email'])) {
            return false;
        }

        // Мгновенное приветственное письмо
        $this->scheduleQuizEmail($userId, $olympiadId, null, $data['email'], 'reg_welcome', date('Y-m-d H:i:s'));

        // Напоминание через 1 час (если не начнёт тест)
        $this->scheduleQuizEmail($userId, $olympiadId, null, $data['email'], 'reg_reminder_1h', date('Y-m-d H:i:s', time() + 3600));

        $this->log("QUIZ_SCHEDULE | User {$userId} | Olympiad {$olympiadId} | reg_welcome + reg_reminder_1h");
        return true;
    }

    /**
     * Отправить письмо по результатам теста
     * Вызывается из ajax/submit-olympiad-quiz.php
     */
    public function scheduleQuizResultEmails($userId, $olympiadId, $resultId, $score, $placement) {
        $data = $this->db->queryOne(
            "SELECT u.email, u.full_name FROM users u WHERE u.id = ?",
            [$userId]
        );

        if (!$data || $this->isUnsubscribed($data['email'])) {
            return false;
        }

        // Отменить напоминание о тесте (тест пройден)
        $this->cancelQuizEmail($userId, $olympiadId, 'reg_reminder_1h');

        if ($placement) {
            // Успешно — мгновенное поздравление
            $this->scheduleQuizEmail($userId, $olympiadId, $resultId, $data['email'], 'quiz_success', date('Y-m-d H:i:s'));

            // Напоминание через 24ч если не заказал диплом
            $this->scheduleQuizEmail($userId, $olympiadId, $resultId, $data['email'], 'quiz_success_reminder_24h', date('Y-m-d H:i:s', time() + 86400));

            $this->log("QUIZ_RESULT | User {$userId} | Olympiad {$olympiadId} | SUCCESS score={$score} placement={$placement}");
        } else {
            // Неуспешно — утешительное письмо
            $this->scheduleQuizEmail($userId, $olympiadId, $resultId, $data['email'], 'quiz_fail', date('Y-m-d H:i:s'));

            $this->log("QUIZ_RESULT | User {$userId} | Olympiad {$olympiadId} | FAIL score={$score}");
        }

        return true;
    }

    /**
     * Отменить quiz-письмо при переходе на следующий этап
     */
    public function cancelQuizEmail($userId, $olympiadId, $emailType) {
        return $this->db->execute(
            "UPDATE olympiad_quiz_email_log
             SET status = 'skipped', updated_at = NOW()
             WHERE user_id = ? AND olympiad_id = ? AND email_type = ? AND status = 'pending'",
            [$userId, $olympiadId, $emailType]
        );
    }

    /**
     * Отменить напоминание о дипломе (когда заказал диплом)
     * Вызывается из ajax/save-olympiad-registration.php
     */
    public function cancelDiplomaReminder($userId, $olympiadId) {
        return $this->cancelQuizEmail($userId, $olympiadId, 'quiz_success_reminder_24h');
    }

    /**
     * Запланировать одно quiz-письмо
     */
    private function scheduleQuizEmail($userId, $olympiadId, $resultId, $email, $emailType, $scheduledAt) {
        $existing = $this->db->queryOne(
            "SELECT id FROM olympiad_quiz_email_log
             WHERE user_id = ? AND olympiad_id = ? AND email_type = ?",
            [$userId, $olympiadId, $emailType]
        );

        if ($existing) {
            return false;
        }

        return $this->db->insert('olympiad_quiz_email_log', [
            'user_id' => $userId,
            'olympiad_id' => $olympiadId,
            'olympiad_result_id' => $resultId,
            'email' => $email,
            'email_type' => $emailType,
            'status' => 'pending',
            'scheduled_at' => $scheduledAt
        ]);
    }

    private function prepareQuizEmail(array $emailData, ?string $variant): array {
        $templateMap = [
            'reg_welcome' => ['template' => 'olympiad_reg_welcome', 'subject' => 'Регистрация на олимпиаду «{olympiad_title}»'],
            'reg_reminder_1h' => ['template' => 'olympiad_reg_reminder_1h', 'subject' => 'Олимпиада ждёт вас — начните тест!'],
            'quiz_success' => ['template' => 'olympiad_quiz_success', 'subject' => '{user_name}, поздравляем с {placement}! Ваш диплом готов к оформлению'],
            'quiz_success_reminder_24h' => ['template' => 'olympiad_quiz_success_reminder_24h', 'subject' => '{user_name}, ваш диплом за {placement} ждёт оформления'],
            'quiz_fail' => ['template' => 'olympiad_quiz_fail', 'subject' => 'Спасибо за участие в олимпиаде!'],
        ];

        $emailType = $emailData['email_type'];
        $tplConfig = $templateMap[$emailType];
        $unsubscribeToken = $this->getOrCreateUnsubscribeToken($emailData['email'], $emailData['user_id']);
        $unsubscribeUrl = SITE_URL . '/pages/unsubscribe.php?token=' . rawurlencode($unsubscribeToken);

        $placement = $emailData['placement'] ?? '';
        $placementText = '';
        if ($placement == '1') $placementText = '1 место';
        elseif ($placement == '2') $placementText = '2 место';
        elseif ($placement == '3') $placementText = '3 место';

        $resultId = $emailData['olympiad_result_id'] ?? '';
        $diplomaUrl = $resultId ? (SITE_URL . '/olimpiada-diplom/' . $resultId) : SITE_URL . '/olimpiady/' . $emailData['olympiad_slug'];

        $templateData = [
            'user_name' => $emailData['full_name'],
            'user_email' => $emailData['email'],
            'user_id' => $emailData['user_id'],
            'olympiad_title' => $emailData['olympiad_title'],
            'olympiad_slug' => $emailData['olympiad_slug'],
            'olympiad_price' => $emailData['diploma_price'] ?? 229,
            'score' => $emailData['score'] ?? 0,
            'placement' => $placement,
            'placement_text' => $placementText,
            'olympiad_url' => SITE_URL . '/olimpiady/' . $emailData['olympiad_slug'],
            'diploma_url' => $diplomaUrl,
            'result_id' => $resultId,
            'total_questions' => $emailData['total_questions'],
            'unsubscribe_url' => $unsubscribeUrl,
            'site_url' => SITE_URL,
            'site_name' => 'ФГОС-Практикум',
        ];

        if ($variant === 'B' && $emailType === 'quiz_success_reminder_24h') {
            $tplConfig['subject'] = 'Ваш результат олимпиады сохранён — {placement}';
            $templateData['h15_result_url'] = generateMagicUrl(
                (int)$emailData['user_id'], '/olimpiada-rezultat/' . (int)$resultId, 7,
                ['utm_source' => 'email', 'utm_campaign' => 'olympiad-quiz-24h']
            );
        }

        // Рекомендация курсов (ПП → КПК) — только в первом письме цепочки (регистрация).
        if ($emailType === 'reg_welcome') {
            require_once BASE_PATH . '/includes/email-course-recommendation.php';
            $reco = getCourseRecommendationsForEmail(
                $this->pdo,
                !empty($emailData['user_id']) ? (int)$emailData['user_id'] : null,
                'olympiad'
            );
            $templateData['pp_course']  = $reco['pp'];
            $templateData['kpk_course'] = $reco['kpk'];
        }

        require_once __DIR__ . '/CourseEmailChain.php';
        $sender = \CourseEmailChain::pickPersonalSender($emailData['email']);
        $templateData['_sender_name'] = \CourseEmailChain::extractFirstName($sender['from_name']);
        $templateData['sender_signature'] = $sender['from_name'];

        $htmlBody = $this->renderTemplate($tplConfig['template'], $templateData);
        $subject  = $this->interpolateSubject($tplConfig['subject'], $templateData);

        return [
            'to_email'        => $emailData['email'],
            'to_name'         => $emailData['full_name'],
            'subject'         => $subject,
            'html'            => $htmlBody,
            'from_name'       => $sender['from_name'],
            'reply_to'        => $sender['reply_to'],
            'reply_to_name'   => $sender['reply_to_name'],
            'unsubscribe_url' => $unsubscribeUrl,
            'meta'            => [
                'email_type'      => 'olympiad',
                'touchpoint_code' => $emailType,
                'chain_log_id'    => $emailData['id'] ?? null,
                'chain_log_table' => 'olympiad_quiz_email_log',
                'user_id'         => $emailData['user_id'] ?? null,
            ],
        ];
    }

    /**
     * Статистика для админки
     */
    public function getStats($days = 30) {
        $since = date('Y-m-d', strtotime("-{$days} days"));

        return [
            'total_sent' => $this->db->queryOne(
                "SELECT COUNT(*) as count FROM olympiad_email_log
                 WHERE status = 'sent' AND sent_at >= ?", [$since]
            )['count'],

            'total_pending' => $this->db->queryOne(
                "SELECT COUNT(*) as count FROM olympiad_email_log WHERE status = 'pending'"
            )['count'],

            'total_failed' => $this->db->queryOne(
                "SELECT COUNT(*) as count FROM olympiad_email_log
                 WHERE status = 'failed' AND created_at >= ?", [$since]
            )['count'],

            'by_touchpoint' => $this->db->query(
                "SELECT t.code, t.name,
                        COUNT(CASE WHEN oel.status = 'sent' THEN 1 END) as sent,
                        COUNT(CASE WHEN oel.status = 'pending' THEN 1 END) as pending,
                        COUNT(CASE WHEN oel.status = 'failed' THEN 1 END) as failed
                 FROM olympiad_email_touchpoints t
                 LEFT JOIN olympiad_email_log oel ON t.id = oel.touchpoint_id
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
     * Логирование
     */
    private function log($message) {
        $logFile = BASE_PATH . '/logs/olympiad-email-chain.log';
        $timestamp = date('Y-m-d H:i:s');
        $logMessage = "[{$timestamp}] {$message}\n";

        $logDir = dirname($logFile);
        if (!file_exists($logDir)) {
            mkdir($logDir, 0755, true);
        }

        error_log($logMessage, 3, $logFile);
    }
}
