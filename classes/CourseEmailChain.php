<?php
if (php_sapi_name() !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(403); die('CLI only'); }
/**
 * CourseEmailChain
 * Email-цепочка дожима для неоплаченных записей на курсы.
 * Touchpoints: welcome (0), 15мин, 1ч, 90мин (bitrix_only), 24ч (+скидка), 2д (+скидка), 3д (+скидка).
 * Синхронизация стадий Bitrix24 при отправке каждого письма.
 * Мониторинг сделок в ЦДО: деактивация цепочки при прохождении «Подготовка документов».
 */

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/EmailDispatcher.php';
require_once __DIR__ . '/../includes/magic-link-helper.php';

class CourseEmailChain {
    private $db;
    private $pdo;
    private const MAX_ATTEMPTS = 3;
    private const BATCH_SIZE = 50;
    private const MAX_AGE_DAYS = 7;
    /** Письма с delay_minutes >= этого порога содержат скидку */
    private const DISCOUNT_THRESHOLD_MINUTES = 1440;

    public function __construct($pdo) {
        $this->pdo = $pdo;
        $this->db = new Database($pdo);
    }

    // ──────────────────────────────────────────────
    //  Планирование / отмена
    // ──────────────────────────────────────────────

    /**
     * Запланировать все touchpoints для новой записи на курс
     */
    public function scheduleForEnrollment($enrollmentId) {
        $enrollment = $this->db->queryOne(
            "SELECT ce.*, COALESCE(NULLIF(ce.course_title_snapshot,''), c.title) AS course_title
             FROM course_enrollments ce
             JOIN courses c ON ce.course_id = c.id
             WHERE ce.id = ? AND ce.status = 'new'",
            [$enrollmentId]
        );

        if (!$enrollment) {
            $this->log("SKIP | Enrollment #{$enrollmentId} not found or not 'new'");
            return false;
        }

        if ($this->isUnsubscribed($enrollment['email'])) {
            $this->log("SKIP | {$enrollment['email']} is unsubscribed");
            return false;
        }

        $touchpoints = $this->getActiveTouchpoints();
        $scheduledCount = 0;

        foreach ($touchpoints as $tp) {
            $scheduledAt = date('Y-m-d H:i:s',
                strtotime($enrollment['created_at']) + ($tp['delay_minutes'] * 60)
            );

            $existing = $this->db->queryOne(
                "SELECT id FROM course_email_log WHERE enrollment_id = ? AND touchpoint_id = ?",
                [$enrollmentId, $tp['id']]
            );
            if ($existing) {
                continue;
            }

            $this->db->insert('course_email_log', [
                'enrollment_id' => $enrollmentId,
                'user_id'       => $enrollment['user_id'],
                'touchpoint_id' => $tp['id'],
                'email'         => $enrollment['email'],
                'status'        => 'pending',
                'scheduled_at'  => $scheduledAt,
            ]);
            $scheduledCount++;
        }

        $this->log("SCHEDULE | Enrollment #{$enrollmentId} | {$scheduledCount} touchpoints");
        return $scheduledCount;
    }

    /**
     * Отменить все неотправленные письма (при оплате)
     */
    public function cancelForEnrollment($enrollmentId) {
        $result = $this->db->execute(
            "UPDATE course_email_log SET status = 'skipped', updated_at = NOW()
             WHERE enrollment_id = ? AND status = 'pending'",
            [$enrollmentId]
        );
        $this->log("CANCEL | Enrollment #{$enrollmentId} | Skipped {$result} pending emails");
        return $result;
    }

    // ──────────────────────────────────────────────
    //  Cron: обработка очереди
    // ──────────────────────────────────────────────

    /**
     * Отправить все письма, у которых наступило время
     */
    public function processPendingEmails() {
        require_once BASE_PATH . '/includes/email-helper.php';
        $now = date('Y-m-d H:i:s');

        $pendingEmails = $this->db->query(
            "SELECT cel.*,
                    t.email_subject, t.email_template, t.code AS touchpoint_code,
                    t.delay_minutes, t.bitrix_stage_id, t.bitrix_only,
                    ce.course_id, ce.full_name, ce.user_id, ce.ab_variant,
                    COALESCE(NULLIF(ce.course_title_snapshot,''), c.title) AS course_title, c.price AS course_price,
                    c.hours AS course_hours, c.program_type AS course_program_type,
                    c.slug AS course_slug
             FROM course_email_log cel
             JOIN course_email_touchpoints t ON cel.touchpoint_id = t.id
             JOIN course_enrollments ce ON cel.enrollment_id = ce.id
             JOIN courses c ON ce.course_id = c.id
             WHERE cel.status = 'pending'
               AND cel.scheduled_at <= ?
               AND cel.attempts < ?
             ORDER BY cel.scheduled_at ASC
             LIMIT ?",
            [$now, self::MAX_ATTEMPTS, self::BATCH_SIZE]
        );

        $results = ['sent' => 0, 'failed' => 0, 'skipped' => 0];

        foreach ($pendingEmails as $email) {
            // Перепроверить статус записи
            $enrollment = $this->db->queryOne(
                "SELECT status FROM course_enrollments WHERE id = ?",
                [$email['enrollment_id']]
            );

            if (!$enrollment || $enrollment['status'] !== 'new') {
                $this->updateEmailStatus($email['id'], 'skipped', 'Enrollment paid or cancelled');
                $results['skipped']++;
                continue;
            }

            // bitrix_only touchpoint — только перевод стадии, без отправки email
            if (!empty($email['bitrix_only'])) {
                if (!empty($email['bitrix_stage_id'])) {
                    $this->moveBitrixStage($email['enrollment_id'], $email['bitrix_stage_id']);
                }
                $this->updateEmailStatus($email['id'], 'sent');
                $results['sent']++;
                $this->log("BITRIX_ONLY | {$email['touchpoint_code']} | Enrollment #{$email['enrollment_id']}");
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

            $success = $this->sendChainEmail($email);

            if ($success === null) {
                $results['skipped']++;
            } elseif ($success) {
                $this->updateEmailStatus($email['id'], 'sent');
                $results['sent']++;

                // Двинуть стадию Bitrix24
                if (!empty($email['bitrix_stage_id'])) {
                    $this->moveBitrixStage($email['enrollment_id'], $email['bitrix_stage_id']);
                }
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

    // ──────────────────────────────────────────────
    //  Отправка письма
    // ──────────────────────────────────────────────

    /** null — осознанный пропуск, без повторной попытки и смены стадии в CRM. */
    private function sendChainEmail($emailData): ?bool {
        require_once BASE_PATH . '/classes/EmailDispatcher.php';
        require_once __DIR__ . '/CourseGrowthMessages.php';

        try {
            $sender = self::pickPersonalSender($emailData['email']);

            // Unsubscribe
            $unsubscribeToken = $this->generateUnsubscribeToken($emailData['email']);
            $unsubscribeUrl = SITE_URL . '/pages/unsubscribe.php?token=' . urlencode($unsubscribeToken);

            // Цена с учётом скидки (фиксированная / AB-тест)
            $abVariant = $emailData['ab_variant'] ?? 'A';
            $basePrice = floatval($emailData['course_price']);
            if (class_exists('CoursePriceAB')) {
                $abPrice = CoursePriceAB::getAdjustedPrice($basePrice, $abVariant, $emailData['course_program_type'] ?? null);
            } else {
                $abPrice = $basePrice;
            }

            // UTM для атрибуции переходов из писем (см. magic-auth.php → cookie 90д
            // и create-payment.php fallback). utm_content = индекс письма в цепочке.
            $journeyUtm = [
                'utm_source'   => 'email',
                'utm_medium'   => 'trigger',
                'utm_campaign' => 'course_chain',
                'utm_content'  => 'delay_' . (int)($emailData['delay_minutes'] ?? 0),
            ];

            // Magic-ссылка на кабинет с оплатой
            $paymentUrl = generateMagicUrl($emailData['user_id'], '/kabinet/?tab=courses', 7, $journeyUtm);

            // Ссылка со скидкой (для писем 24ч, 2д, 3д)
            $discountUrl = null;
            $discountPrice = null;
            if ($emailData['delay_minutes'] >= self::DISCOUNT_THRESHOLD_MINUTES) {
                $discountToken = self::generateDiscountToken($emailData['enrollment_id'], 48);
                $discountUrl = generateMagicUrl(
                    $emailData['user_id'],
                    '/kabinet/?tab=courses&discount_token=' . urlencode($discountToken),
                    7,
                    array_merge($journeyUtm, ['utm_content' => 'discount_' . (int)($emailData['delay_minutes'] ?? 0)])
                );
                $discountPrice = round($abPrice * 0.9);
            }

            $programLabel = $emailData['course_program_type'] === 'pp'
                ? 'Профессиональная переподготовка'
                : 'Повышение квалификации';

            $documentLabel = $emailData['course_program_type'] === 'pp'
                ? 'Диплом о профессиональной переподготовке'
                : 'Удостоверение о повышении квалификации';

            $templateData = [
                'user_name'           => $emailData['full_name'],
                'user_email'          => $emailData['email'],
                'user_id'             => $emailData['user_id'],
                'course_title'        => $emailData['course_title'],
                'course_price'        => $abPrice,
                'course_hours'        => $emailData['course_hours'],
                'course_program_type' => $emailData['course_program_type'],
                'program_label'       => $programLabel,
                'document_label'      => $documentLabel,
                'course_url'          => SITE_URL . '/kursy/' . $emailData['course_slug'] . '/',
                'payment_url'         => $paymentUrl,
                'discount_url'        => $discountUrl,
                'discount_price'      => $discountPrice,
                'unsubscribe_url'     => $unsubscribeUrl,
                'site_url'            => SITE_URL,
                'site_name'           => defined('SITE_NAME') ? SITE_NAME : 'ФГОС-Практикум',
                'footer_reason'       => 'Вы получили это письмо, потому что подали заявку на курс на портале fgos.pro',
            ];

            $templateData['_sender_name'] = self::extractFirstName($sender['from_name']);
            $subject  = $this->interpolateSubject($emailData['email_subject'], $templateData);
            $message = CourseGrowthMessages::prepare(
                $this->pdo, $emailData, $templateData, $subject,
                fn($name, $data) => $this->renderTemplate($name, $data)
            );
            if (empty($message['skip'])) {
                $htmlBody = $message['html'] ?? $this->renderTemplate($emailData['email_template'], $templateData);
                $message['skip'] = !CourseGrowthMessages::canSend($this->pdo, $emailData);
            }
            if ($message['skip']) {
                // За время подготовки другой процесс мог уже завершить это задание.
                $changed = $this->db->update('course_email_log', [
                    'status' => 'skipped', 'error_message' => 'Пропуск по условию эксперимента',
                ], "id = ? AND status = 'pending'", [$emailData['id']]);
                if ($changed) {
                    CourseGrowthMessages::record($this->pdo, $emailData, $message, 'skipped');
                }
                return null;
            }

            $result = EmailDispatcher::send([
                'to_email'        => $emailData['email'],
                'to_name'         => $emailData['full_name'],
                'subject'         => $message['subject'] ?? $subject,
                'html'            => $htmlBody,
                'from_name'       => $sender['from_name'],
                'reply_to'        => $sender['reply_to'],
                'reply_to_name'   => $sender['reply_to_name'],
                'unsubscribe_url' => $unsubscribeUrl,
                'meta'            => [
                    'email_type'      => 'course',
                    'touchpoint_code' => $emailData['touchpoint_code'],
                    'chain_log_id'    => $emailData['id'],
                    'chain_log_table' => 'course_email_log',
                    'user_id'         => $emailData['user_id'] ?? null,
                ],
            ]);

            if (empty($result['ok'])) {
                throw new RuntimeException('Отправка письма не подтверждена');
            }
            CourseGrowthMessages::record($this->pdo, $emailData, $message, 'sent');
            $this->log("SENT | {$emailData['email']} | {$emailData['touchpoint_code']} | Enrollment #{$emailData['enrollment_id']}");
            return true;

        } catch (\Throwable $e) {
            $this->log("ERROR | {$emailData['email']} | {$emailData['touchpoint_code']} | " . $e->getMessage());
            $this->updateEmailStatus($emailData['id'], 'pending', $e->getMessage());
            return false;
        }
    }

    // ──────────────────────────────────────────────
    //  Bitrix24
    // ──────────────────────────────────────────────

    private function moveBitrixStage($enrollmentId, $bitrixStageId) {
        try {
            $enrollment = $this->db->queryOne(
                "SELECT bitrix_lead_id FROM course_enrollments WHERE id = ?",
                [$enrollmentId]
            );

            if (empty($enrollment['bitrix_lead_id'])) {
                $this->log("BITRIX_SKIP | Enrollment #{$enrollmentId} | No deal ID yet");
                return;
            }

            require_once __DIR__ . '/Bitrix24Integration.php';
            $bitrix = new Bitrix24Integration();

            if (!$bitrix->isConfigured()) {
                return;
            }

            $bitrix->moveDeal($enrollment['bitrix_lead_id'], $bitrixStageId);
            $this->db->update('course_enrollments', [
                'bitrix_stage' => $bitrixStageId,
            ], 'id = ?', [$enrollmentId]);

            $this->log("BITRIX | Enrollment #{$enrollmentId} | Deal #{$enrollment['bitrix_lead_id']} → {$bitrixStageId}");

        } catch (\Exception $e) {
            $this->log("BITRIX_ERROR | Enrollment #{$enrollmentId} | " . $e->getMessage());
        }
    }

    // ──────────────────────────────────────────────
    //  Письмо об успешной оплате
    // ──────────────────────────────────────────────

    /**
     * Отправить письмо-подтверждение оплаты курса
     */
    public function sendPaymentConfirmation($enrollmentId, $orderNumber = '') {
        $enrollment = $this->db->queryOne(
            "SELECT ce.*, COALESCE(NULLIF(ce.course_title_snapshot,''), c.title) AS course_title, c.price AS course_price,
                    c.hours AS course_hours, c.program_type AS course_program_type,
                    c.slug AS course_slug
             FROM course_enrollments ce
             JOIN courses c ON ce.course_id = c.id
             WHERE ce.id = ?",
            [$enrollmentId]
        );

        if (!$enrollment) {
            $this->log("PAY_CONFIRM_SKIP | Enrollment #{$enrollmentId} not found");
            return false;
        }

        require_once BASE_PATH . '/classes/EmailDispatcher.php';

        try {
            $sender = self::pickPersonalSender($enrollment['email']);

            // Цена с учётом скидки
            $abVariant = $enrollment['ab_variant'] ?? 'A';
            $basePrice = floatval($enrollment['course_price']);
            if (class_exists('CoursePriceAB')) {
                $abPrice = CoursePriceAB::getAdjustedPrice($basePrice, $abVariant, $enrollment['course_program_type'] ?? null);
            } else {
                $abPrice = $basePrice;
            }

            $programLabel = $enrollment['course_program_type'] === 'pp'
                ? 'Профессиональная переподготовка'
                : 'Повышение квалификации';

            $documentLabel = $enrollment['course_program_type'] === 'pp'
                ? 'Диплом о профессиональной переподготовке'
                : 'Удостоверение о повышении квалификации';

            $cabinetUrl = generateMagicUrl($enrollment['user_id'], '/kabinet/?tab=courses');

            $unsubscribeToken = $this->generateUnsubscribeToken($enrollment['email']);
            $unsubscribeUrl = SITE_URL . '/pages/unsubscribe.php?token=' . urlencode($unsubscribeToken);

            $templateData = [
                'user_name'           => $enrollment['full_name'],
                'course_title'        => $enrollment['course_title'],
                'course_price'        => $abPrice,
                'course_hours'        => $enrollment['course_hours'],
                'course_program_type' => $enrollment['course_program_type'],
                'program_label'       => $programLabel,
                'document_label'      => $documentLabel,
                'course_url'          => SITE_URL . '/kursy/' . $enrollment['course_slug'] . '/',
                'cabinet_url'         => $cabinetUrl,
                'order_number'        => $orderNumber,
                'unsubscribe_url'     => $unsubscribeUrl,
                'site_url'            => SITE_URL,
                'site_name'           => defined('SITE_NAME') ? SITE_NAME : 'ФГОС-Практикум',
                'footer_reason'       => 'Вы получили это письмо, потому что оплатили курс на портале fgos.pro',
            ];

            $templateData['payment_amount'] = $abPrice;
            $templateData['order_number']   = $orderNumber;
            $templateData['_sender_name']   = self::extractFirstName($sender['from_name']);
            $htmlBody = $this->renderTemplate('course_payment_success', $templateData);

            $subject = 'Оплата курса «' . mb_substr($enrollment['course_title'], 0, 60) . '» подтверждена';

            EmailDispatcher::send([
                'to_email'        => $enrollment['email'],
                'to_name'         => $enrollment['full_name'],
                'subject'         => $subject,
                'html'            => $htmlBody,
                'from_name'       => $sender['from_name'],
                'reply_to'        => $sender['reply_to'],
                'reply_to_name'   => $sender['reply_to_name'],
                'unsubscribe_url' => $unsubscribeUrl,
                'meta'            => [
                    'email_type'      => 'course',
                    'touchpoint_code' => 'course_payment_success',
                    'user_id'         => $enrollment['user_id'] ?? null,
                ],
            ]);

            $this->log("PAY_CONFIRM | {$enrollment['email']} | Enrollment #{$enrollmentId} | Order {$orderNumber}");

            // Bitrix24: перевести сделку в «Сделка успешна» (C108:WON)
            $paidStage = defined('BITRIX24_COURSE_STAGE_PAID') ? BITRIX24_COURSE_STAGE_PAID : 'C108:WON';
            $this->moveBitrixStage($enrollmentId, $paidStage);

            return true;

        } catch (\Throwable $e) {
            $this->log("PAY_CONFIRM_ERROR | {$enrollment['email']} | " . $e->getMessage());
            return false;
        }
    }

    /**
     * Отправить письмо-подтверждение подачи заявки на рассрочку.
     * Включает CTA «Написать в Max» для ускорения согласования.
     */
    public function sendInstallmentRequestedConfirmation($enrollmentId, $monthly, $months, ?float $total = null) {
        $enrollment = $this->db->queryOne(
            "SELECT ce.*, COALESCE(NULLIF(ce.course_title_snapshot,''), c.title) AS course_title, c.hours AS course_hours,
                    c.program_type AS course_program_type, c.slug AS course_slug
             FROM course_enrollments ce
             JOIN courses c ON ce.course_id = c.id
             WHERE ce.id = ?",
            [$enrollmentId]
        );

        if (!$enrollment) {
            $this->log("INSTALLMENT_CONFIRM_SKIP | Enrollment #{$enrollmentId} not found");
            return false;
        }

        require_once BASE_PATH . '/classes/EmailDispatcher.php';

        try {
            $sender = self::pickPersonalSender($enrollment['email']);

            $programLabel = $enrollment['course_program_type'] === 'pp'
                ? 'Профессиональная переподготовка'
                : 'Повышение квалификации';
            $documentLabel = $enrollment['course_program_type'] === 'pp'
                ? 'Диплом о профессиональной переподготовке'
                : 'Удостоверение о повышении квалификации';

            $cabinetUrl = generateMagicUrl($enrollment['user_id'], '/kabinet/?tab=courses');

            $unsubscribeToken = $this->generateUnsubscribeToken($enrollment['email']);
            $unsubscribeUrl   = SITE_URL . '/pages/unsubscribe.php?token=' . urlencode($unsubscribeToken);

            require_once __DIR__ . '/EmailGrowthH11.php';
            $h11 = EmailGrowthH11::prepare($this->pdo, $enrollment);
            $templateData = [
                'user_name'           => $enrollment['full_name'],
                'course_title'        => $enrollment['course_title'],
                'course_hours'        => $enrollment['course_hours'],
                'course_program_type' => $enrollment['course_program_type'],
                'program_label'       => $programLabel,
                'document_label'      => $documentLabel,
                'h11_schedule'        => ($h11['variant'] ?? null) === 'B',
                'monthly_payment'     => $h11['monthly'] ?? $monthly,
                'total_amount'        => $h11['total'] ?? $total,
                'months'              => $h11['months'] ?? $months,
                'course_url'          => SITE_URL . '/kursy/' . $enrollment['course_slug'] . '/',
                'cabinet_url'         => $cabinetUrl,
                'unsubscribe_url'     => $unsubscribeUrl,
                'site_url'            => SITE_URL,
                'site_name'           => defined('SITE_NAME') ? SITE_NAME : 'ФГОС-Практикум',
                'footer_reason'       => 'подали заявку на рассрочку по курсу на портале fgos.pro',
                '_sender_name'        => self::extractFirstName($sender['from_name']),
            ];

            $htmlBody = $this->renderTemplate('course_installment_requested', $templateData);

            $subject = $templateData['h11_schedule']
                ? 'Мы получили заявку на рассрочку — график и следующий шаг'
                : 'Заявка на рассрочку принята — напишите менеджеру в Max для ускорения';

            $result = EmailDispatcher::send([
                'to_email'        => $enrollment['email'],
                'to_name'         => $enrollment['full_name'],
                'subject'         => $subject,
                'html'            => $htmlBody,
                'from_name'       => $sender['from_name'],
                'reply_to'        => $sender['reply_to'],
                'reply_to_name'   => $sender['reply_to_name'],
                'unsubscribe_url' => $unsubscribeUrl,
                'meta'            => [
                    'email_type'      => 'course',
                    'touchpoint_code' => 'course_installment_requested',
                    'user_id'         => $enrollment['user_id'] ?? null,
                ],
            ]);

            if (empty($result['ok'])) {
                throw new RuntimeException('Почтовый сервис не подтвердил отправку письма о рассрочке');
            }
            if ($h11 !== null) {
                EmailGrowthH11::record($this->pdo, $enrollment, 'sent');
            }
            $this->log("INSTALLMENT_CONFIRM | {$enrollment['email']} | Enrollment #{$enrollmentId}");
            return true;

        } catch (\Throwable $e) {
            $this->log("INSTALLMENT_CONFIRM_ERROR | {$enrollment['email']} | " . $e->getMessage());
            return false;
        }
    }

    // ──────────────────────────────────────────────
    //  Мониторинг ЦДО: деактивация email при прогрессе сделки
    // ──────────────────────────────────────────────

    /**
     * Проверить сделки, переведённые на менеджера (стадия «Перевод на менеджера»).
     * Если сделка в ЦДО прошла дальше этапа «Подготовка документов» — отменить email-цепочку.
     *
     * @return array ['cancelled' => int, 'checked' => int]
     */
    public function checkCdoDealsAndCancelEmails() {
        $managerStage = defined('BITRIX24_COURSE_STAGE_MANAGER') ? BITRIX24_COURSE_STAGE_MANAGER : 'C108:UC_DLXNLQ';
        $cdoDocsSort  = defined('BITRIX24_CDO_STAGE_DOCS_SORT') ? BITRIX24_CDO_STAGE_DOCS_SORT : 80;

        // Найти записи, у которых сделка была переведена на менеджера и есть pending emails
        $enrollments = $this->db->query(
            "SELECT DISTINCT ce.id AS enrollment_id, ce.bitrix_lead_id, ce.bitrix_stage
             FROM course_enrollments ce
             INNER JOIN course_email_log cel ON cel.enrollment_id = ce.id AND cel.status = 'pending'
             WHERE ce.status = 'new'
               AND ce.bitrix_lead_id IS NOT NULL
               AND ce.bitrix_stage = ?",
            [$managerStage]
        );

        if (empty($enrollments)) {
            return ['cancelled' => 0, 'checked' => 0];
        }

        require_once __DIR__ . '/Bitrix24Integration.php';
        $bitrix = new Bitrix24Integration();

        if (!$bitrix->isConfigured()) {
            return ['cancelled' => 0, 'checked' => 0];
        }

        // Загрузить стадии ЦДО для определения порядка (SORT)
        $cdoStages = $this->getCdoStagesSort($bitrix);
        if (empty($cdoStages)) {
            $this->log("CDO_CHECK | Failed to load ЦДО stages");
            return ['cancelled' => 0, 'checked' => 0];
        }

        $results = ['cancelled' => 0, 'checked' => 0];

        foreach ($enrollments as $enr) {
            $results['checked']++;

            $deal = $bitrix->getDeal($enr['bitrix_lead_id']);
            if (!$deal) {
                continue;
            }

            $dealStage = $deal['STAGE_ID'] ?? '';
            $dealCategory = $deal['CATEGORY_ID'] ?? '';

            // Сделка перешла в ЦДО (pipeline 4)?
            $cdoPipelineId = defined('BITRIX24_CDO_PIPELINE_ID') ? BITRIX24_CDO_PIPELINE_ID : 4;
            if ((int)$dealCategory !== (int)$cdoPipelineId) {
                continue;
            }

            // Проверить, прошла ли стадию «Подготовка документов» (sort > cdoDocsSort)
            $dealSort = $cdoStages[$dealStage] ?? 0;
            if ($dealSort > $cdoDocsSort) {
                $cancelled = $this->cancelForEnrollment($enr['enrollment_id']);
                $this->db->update('course_enrollments', [
                    'bitrix_stage' => $dealStage,
                ], 'id = ?', [$enr['enrollment_id']]);

                $this->log("CDO_CANCEL | Enrollment #{$enr['enrollment_id']} | Deal #{$enr['bitrix_lead_id']} at {$dealStage} (sort {$dealSort}) > docs (sort {$cdoDocsSort}) | Cancelled {$cancelled} emails");
                $results['cancelled']++;
            }
        }

        $this->log("CDO_CHECK | Checked: {$results['checked']}, Cancelled: {$results['cancelled']}");
        return $results;
    }

    /**
     * Получить маппинг стадий ЦДО: STATUS_ID → SORT
     */
    private function getCdoStagesSort($bitrix) {
        $cdoPipelineId = defined('BITRIX24_CDO_PIPELINE_ID') ? BITRIX24_CDO_PIPELINE_ID : 4;

        $url = rtrim(defined('BITRIX24_WEBHOOK_URL') ? BITRIX24_WEBHOOK_URL : '', '/');
        if (empty($url)) {
            return [];
        }

        $response = @file_get_contents($url . '/crm.dealcategory.stage.list.json?' . http_build_query(['id' => $cdoPipelineId]));
        if ($response === false) {
            return [];
        }

        $data = json_decode($response, true);
        if (empty($data['result'])) {
            return [];
        }

        $map = [];
        foreach ($data['result'] as $stage) {
            $map[$stage['STATUS_ID']] = (int)$stage['SORT'];
        }
        return $map;
    }

    // ──────────────────────────────────────────────
    //  Скидка: HMAC-токен
    // ──────────────────────────────────────────────

    /**
     * Сгенерировать подписанный токен скидки
     * @param int $enrollmentId
     * @param int $validityHours Срок действия в часах
     * @return string base64url-encoded токен
     */
    public static function generateDiscountToken($enrollmentId, $validityHours = 48) {
        $expiry  = time() + ($validityHours * 3600);
        $payload = $enrollmentId . ':' . $expiry;
        $secret  = defined('COURSE_EMAIL_DISCOUNT_SECRET') && COURSE_EMAIL_DISCOUNT_SECRET !== ''
            ? COURSE_EMAIL_DISCOUNT_SECRET
            : (defined('MAGIC_LINK_SECRET') ? MAGIC_LINK_SECRET : 'fallback');
        $hmac = hash_hmac('sha256', $payload, $secret);

        return base64url_encode($payload . ':' . $hmac);
    }

    /**
     * Валидировать токен скидки
     * @param string $token
     * @return int|false enrollment_id или false
     */
    public static function validateDiscountToken($token) {
        if (empty($token)) {
            return false;
        }

        $decoded = base64url_decode($token);
        if ($decoded === false) {
            return false;
        }

        $parts = explode(':', $decoded);
        if (count($parts) !== 3) {
            return false;
        }

        list($enrollmentId, $expiry, $hmac) = $parts;

        if (time() > (int)$expiry) {
            return false;
        }

        $payload = $enrollmentId . ':' . $expiry;
        $secret  = defined('COURSE_EMAIL_DISCOUNT_SECRET') && COURSE_EMAIL_DISCOUNT_SECRET !== ''
            ? COURSE_EMAIL_DISCOUNT_SECRET
            : (defined('MAGIC_LINK_SECRET') ? MAGIC_LINK_SECRET : 'fallback');
        $expected = hash_hmac('sha256', $payload, $secret);

        if (!hash_equals($expected, $hmac)) {
            return false;
        }

        return (int)$enrollmentId;
    }

    // ──────────────────────────────────────────────
    //  Вспомогательные
    // ──────────────────────────────────────────────

    private function getActiveTouchpoints() {
        return $this->db->query(
            "SELECT * FROM course_email_touchpoints WHERE is_active = 1 ORDER BY delay_minutes ASC"
        );
    }

    private function updateEmailStatus($id, $status, $errorMessage = null) {
        $data = ['status' => $status];
        if ($status === 'sent') {
            $data['sent_at'] = date('Y-m-d H:i:s');
        }
        if ($errorMessage) {
            $data['error_message'] = $errorMessage;
        }
        return $this->db->update('course_email_log', $data, 'id = ?', [$id]);
    }

    private function incrementAttempts($id) {
        return $this->db->execute(
            "UPDATE course_email_log SET attempts = attempts + 1 WHERE id = ?",
            [$id]
        );
    }

    public function isUnsubscribed($email) {
        $result = $this->db->queryOne(
            "SELECT id FROM email_unsubscribes WHERE email = ?",
            [$email]
        );
        return !empty($result);
    }

    /**
     * Watchdog: заявки есть, а цепочка для них не запланирована.
     * Ловит сценарий «фоновый scheduleForEnrollment молча падает» (инцидент 05.05–19.06.2026).
     *
     * Берём заявки за окно [сейчас−$hours; сейчас−$graceMin] (нижняя граница — чтобы дать
     * фоновому процессу время отработать) и смотрим, у скольких есть строки в course_email_log.
     *
     * @return array{total:int, covered:int}  total — заявок в окне, covered — из них с письмами.
     */
    public function checkSchedulingHealth(int $hours = 6, int $graceMin = 30): array {
        $row = $this->db->queryOne(
            "SELECT
                COUNT(*) AS total,
                COALESCE(SUM(EXISTS(
                    SELECT 1 FROM course_email_log l WHERE l.enrollment_id = ce.id
                )), 0) AS covered
             FROM course_enrollments ce
             WHERE ce.created_at >= NOW() - INTERVAL ? HOUR
               AND ce.created_at <= NOW() - INTERVAL ? MINUTE
               AND ce.status <> 'cancelled'",
            [$hours, $graceMin]
        );
        return [
            'total'   => (int)($row['total'] ?? 0),
            'covered' => (int)($row['covered'] ?? 0),
        ];
    }

    /**
     * Подобрать персональное имя отправителя для Gmail-инбокса.
     * Для Unisender Go from_email всегда UNISENDER_SENDER_EMAIL (info@fgos.pro),
     * но from_name ротируется детерминированно по адресу получателя — у одного
     * получателя всегда один и тот же отправитель (важно для репутации в Gmail),
     * нагрузка делится 50/50 между двумя персонами. Reply-To — info@fgos.pro.
     *
     * @return array{from_name:string, reply_to:string, reply_to_name:string}
     */
    public static function pickPersonalSender(string $recipientEmail): array {
        $useFirst = (crc32(strtolower(trim($recipientEmail))) % 2 === 0);
        $fromName = $useFirst
            ? 'Родион, ФГОС-Практикум'
            : 'Анна Казакова, ФГОС-Практикум';

        return [
            'from_name'     => $fromName,
            'reply_to'      => 'info@fgos.pro',
            'reply_to_name' => 'Поддержка ФГОС-Практикум',
        ];
    }

    /** «Родион, ФГОС-Практикум» → «Родион»; «Анна Казакова, ФГОС-Практикум» → «Анна». */
    public static function extractFirstName(string $fromName): string {
        $first = trim(explode(',', $fromName, 2)[0]);
        $first = trim(explode(' ', $first, 2)[0]);
        return $first !== '' ? $first : 'Команда ФГОС-Практикум';
    }

    public function generateUnsubscribeToken($email) {
        $hash = substr(md5($email . SITE_URL), 0, 16);
        return base64_encode($email . ':' . $hash);
    }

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

    private function interpolateSubject($subject, $data) {
        return str_replace(
            ['{course_title}', '{user_name}'],
            [$data['course_title'], $data['user_name']],
            $subject
        );
    }

    private function log($message) {
        $logFile = (defined('BASE_PATH') ? BASE_PATH : __DIR__ . '/..') . '/logs/course-email-chain.log';
        $logDir  = dirname($logFile);
        if (!file_exists($logDir)) {
            mkdir($logDir, 0755, true);
        }
        error_log('[' . date('Y-m-d H:i:s') . '] ' . $message . "\n", 3, $logFile);
    }
}
