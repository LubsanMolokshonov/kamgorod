<?php
/**
 * MaterialTokenEmailChain
 *
 * Единая email-цепочка вокруг генератора материалов ФОП и токен-экономики.
 * Четыре трека (колонка `track` в material_email_touchpoints / material_email_log):
 *   preview_abandon — возврат к готовому предпросмотру до разблокировки;
 *   onboarding   — довести новичка с бонусными токенами до первой генерации;
 *   balance      — дожать покупку при низком/нулевом балансе (bal_zero — со скидкой);
 *   reactivation — вернуть тех, у кого остались токены, но кто простаивает (re_30d — со скидкой).
 *
 * Транзакционное письмо о покупке (purchase_success) шлётся синхронно из webhook
 * через sendPurchaseConfirmation() — не ставится в очередь.
 *
 * Принцип: планировщики только ставят кандидатов в pending. processPendingEmails()
 * ПЕРЕД отправкой повторно проверяет актуальность состояния (recheckEligibility)
 * и ставит 'skipped', если условие отпало (юзер уже сгенерировал материал, пополнил
 * баланс и т.п.). Это избавляет от хуков в горячих путях генерации/оплаты.
 */

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/EmailDispatcher.php';
require_once __DIR__ . '/MaterialPreviewH22.php';
require_once __DIR__ . '/PricingMode.php';
require_once __DIR__ . '/SubscriptionService.php';
require_once __DIR__ . '/../includes/magic-link-helper.php';
require_once __DIR__ . '/../includes/material-tracking.php';

class MaterialTokenEmailChain
{
    private $db;
    private $pdo;
    private MaterialPreviewH22 $previews;

    private const MAX_ATTEMPTS = 3;
    private const BATCH_SIZE = 50;
    private const MIN_INTERVAL_MINUTES = 240;
    /** Скидка для писем bal_zero / re_30d */
    private const DISCOUNT_PERCENT = 15;
    private const DISCOUNT_HOURS = 48;
    /** Запас по умолчанию для «низкого баланса», если material_types пуста */
    private const FALLBACK_MIN_GEN_COST = 20;
    /** Сколько кандидатов максимум планировать за один прогон каждого сканера */
    private const PLAN_LIMIT = 300;

    public function __construct($pdo)
    {
        $this->pdo = $pdo;
        $this->db = new Database($pdo);
        $this->previews = new MaterialPreviewH22($pdo);
    }

    // ──────────────────────────────────────────────
    //  Планирование
    // ──────────────────────────────────────────────

    /**
     * Запланировать onboarding-письма для пользователя (вызывается при выдаче
     * стартового бонуса). Учитывается и прежний период 'once'.
     */
    public function scheduleOnboarding(int $userId): int
    {
        $user = $this->getUser($userId);
        if (!$user || empty($user['email']) || $this->isUnsubscribed($user['email'])
            || !$this->previews->promotionReady()) {
            return 0;
        }

        $touchpoints = $this->db->query(
            "SELECT * FROM material_email_touchpoints
              WHERE track = 'onboarding' AND is_active = 1
              ORDER BY display_order ASC"
        );

        $count = 0;
        foreach ($touchpoints as $tp) {
            $scheduledAt = date('Y-m-d H:i:s', time() + ((int)$tp['delay_minutes'] * 60));
            $count += $this->queue($userId, $tp, 'once', $user['email'], $scheduledAt);
        }

        $this->log("SCHEDULE onboarding | user #{$userId} | {$count} touchpoints");
        return $count;
    }

    /**
     * При завершении, привязке анонимного результата или нехватке токенов.
     * Отсчёт от завершения, повторный вход не сдвигает срок.
     */
    public function schedulePreviewAbandon(int $userId, ?int $materialId = null): int
    {
        $user = $this->getUser($userId);
        if (!$user || empty($user['email']) || $this->isUnsubscribed($user['email'])
            || !$this->previews->promotionReady() || isUnlimitedMaterialUser($this->pdo, $userId)) {
            return 0;
        }

        // Разные материалы дают разные ключи. Сериализуем проверку месячного лимита
        // и вставку обеих точек при одновременных входе, генерации и разблокировке.
        $own = !$this->pdo->inTransaction();
        if ($own) $this->db->beginTransaction();
        $count = 0;
        try {
            $lock = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
            $this->db->queryOne('SELECT id FROM users WHERE id = ?' . $lock, [$userId]);
            $preview = $this->previews->readyForUser($userId, $materialId);
            if ($preview) {
                $touchpoints = $this->db->query(
                    "SELECT * FROM material_email_touchpoints
                      WHERE track = 'preview_abandon' AND is_active = 1 ORDER BY display_order"
                );
                foreach ($touchpoints as $tp) {
                    $due = strtotime($preview['finished_at']) + (int)$tp['delay_minutes'] * 60;
                    if ($due < time()) continue;
                    $count += $this->queue($userId, $tp, substr($preview['finished_at'], 0, 7),
                        $user['email'], date('Y-m-d H:i:s', $due), $preview['id']);
                }
            }
            if ($own) $this->db->commit();
        } catch (Throwable $e) {
            if ($own && $this->pdo->inTransaction()) $this->db->rollback();
            throw $e;
        }

        if ($count > 0) {
            $this->log("SCHEDULE preview_abandon | user #{$userId} | {$count} touchpoints");
        }
        return $count;
    }

    /** Старые ключи остаются в истории и учитываются для лимита, но рассылке не подлежат. */
    private function queue(int $userId, array $tp, string $period, string $email, string $due, ?int $materialId = null): int
    {
        if ($this->db->queryOne(
            'SELECT id FROM material_email_log WHERE user_id = ? AND touchpoint_id = ?
               AND (period_key = ? OR period_key LIKE ?) LIMIT 1',
            [$userId, $tp['id'], $period, $period . ':%']
        )) {
            return 0;
        }
        // VARCHAR(20): YYYY-MM:p + до 10 цифр UNSIGNED INT.
        $key = $period . ($materialId === null ? ':v2' : ':p' . $materialId);
        $insert = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
        return $this->db->execute(
            "$insert INTO material_email_log (user_id, track, touchpoint_id, period_key, email, status, scheduled_at)
             VALUES (?, ?, ?, ?, ?, 'pending', ?)",
            [$userId, $tp['track'], $tp['id'], $key, $email, $due]
        );
    }

    /** Только расход за предыдущий календарный день. Пропущенные дни не догоняем. */
    public function planBalanceCampaign(): int
    {
        if (!$this->previews->promotionReady()) return 0;
        $period = date('Y-m');
        $scheduled = 0;
        foreach (['mat_bal_zero', 'mat_bal_low'] as $code) {
            $tp = $this->getTouchpointByCode($code);
            if ($tp) $scheduled += $this->enqueue($this->balanceCandidates($code), $tp, $period);
        }

        $this->log("PLAN balance | period {$period} | scheduled {$scheduled}");
        return $scheduled;
    }

    /** Границы дня берём в часовом поясе планировщика, TIMESTAMP сравниваем по часам БД. */
    private function balanceCandidates(string $code, ?int $userId = null): array
    {
        $low = $code === 'mat_bal_low';
        $balance = $low ? 'ut.balance > 0 AND ut.balance < ?' : 'ut.balance = 0';
        $params = $low ? [$this->minGenerationCost()] : [];
        $today = strtotime('today');
        return $this->db->query(
            "SELECT u.id AS user_id, u.email
               FROM user_tokens ut JOIN users u ON u.id = ut.user_id
              WHERE {$balance} AND u.email IS NOT NULL AND u.email <> ''
                AND EXISTS (
                    SELECT 1 FROM token_transactions tt
                     WHERE tt.user_id = ut.user_id AND tt.reason IN ('generation', 'adaptation')
                       AND tt.delta < 0 AND tt.created_at >= FROM_UNIXTIME(?) AND tt.created_at < FROM_UNIXTIME(?)
                )" . ($userId === null ? '' : ' AND u.id = ?') . ' ORDER BY u.id LIMIT ' . self::PLAN_LIMIT,
            array_merge($params, [$today - 86400, $today], $userId === null ? [] : [$userId])
        );
    }

    /** За вчера исполнилось ровно 14 или 30 дней с последней успешной генерации. */
    public function planReactivation(): int
    {
        if (!$this->previews->promotionReady()) return 0;
        $period = date('Y-m');
        $scheduled = 0;
        foreach (['mat_re_30d', 'mat_re_14d'] as $code) {
            $tp = $this->getTouchpointByCode($code);
            if ($tp) $scheduled += $this->enqueue($this->reactivationCandidates($code), $tp, $period);
        }

        $this->log("PLAN reactivation | period {$period} | scheduled {$scheduled}");
        return $scheduled;
    }

    private function reactivationCandidates(string $code, ?int $userId = null): array
    {
        $days = $code === 'mat_re_14d' ? 14 : 30;
        $end = strtotime('today') - $days * 86400;
        $balance = $days === 14 ? 'JOIN user_tokens ut ON ut.user_id = u.id AND ut.balance > 0' : '';
        return $this->db->query(
            "SELECT DISTINCT u.id AS user_id, u.email
               FROM material_generations g JOIN users u ON u.id = g.user_id {$balance}
              WHERE u.email IS NOT NULL AND u.email <> '' AND g.status = 'done'
                AND g.created_at >= FROM_UNIXTIME(?) AND g.created_at < FROM_UNIXTIME(?)
                AND NOT EXISTS (
                    SELECT 1 FROM material_generations newer
                     WHERE newer.user_id = u.id AND newer.status = 'done'
                       AND newer.created_at >= FROM_UNIXTIME(?)
                )" . ($userId === null ? '' : ' AND u.id = ?') . ' ORDER BY u.id LIMIT ' . self::PLAN_LIMIT,
            array_merge([$end - 86400, $end, $end], $userId === null ? [] : [$userId])
        );
    }

    private function enqueue(array $rows, array $touchpoint, string $period): int
    {
        $now = date('Y-m-d H:i:s');
        $count = 0;
        foreach ($rows as $row) {
            if ($this->isUnsubscribed($row['email'])) {
                continue;
            }
            $count += $this->queue((int)$row['user_id'], $touchpoint, $period, $row['email'], $now);
        }
        return $count;
    }

    // ──────────────────────────────────────────────
    //  Отмена
    // ──────────────────────────────────────────────

    /**
     * Погасить неотправленные письма пользователя в указанных треках.
     * Вызывается при покупке токенов (track='balance' больше неактуален).
     */
    public function cancelPendingForUser(int $userId, array $tracks): int
    {
        $tracks = array_values(array_intersect($tracks, ['onboarding', 'balance', 'reactivation', 'preview_abandon']));
        if (empty($tracks)) {
            return 0;
        }
        $placeholders = implode(',', array_fill(0, count($tracks), '?'));
        $params = array_merge([$userId], $tracks);
        $affected = $this->db->execute(
            "UPDATE material_email_log SET status = 'skipped', updated_at = NOW()
              WHERE user_id = ? AND status = 'pending' AND track IN ($placeholders)",
            $params
        );
        if ($affected > 0) {
            $this->log("CANCEL | user #{$userId} | tracks " . implode(',', $tracks) . " | skipped {$affected}");
        }
        return $affected;
    }

    // ──────────────────────────────────────────────
    //  Cron: обработка очереди
    // ──────────────────────────────────────────────

    /** По умолчанию только оценка текущей пачки, без изменения статусов и назначения групп. */
    public function processPendingEmails(bool $send = false): array
    {
        require_once BASE_PATH . '/includes/email-helper.php';
        $send = $send && (!defined('EMAIL_SENDING_ENABLED') || EMAIL_SENDING_ENABLED);
        $now = date('Y-m-d H:i:s');

        $pending = $this->db->query(
            "SELECT l.*, t.code AS touchpoint_code, t.email_subject, t.email_template,
                    t.has_discount, t.delay_minutes, t.is_active, t.track AS expected_track, u.email AS current_email
               FROM material_email_log l
               JOIN material_email_touchpoints t ON l.touchpoint_id = t.id
               JOIN users u ON u.id = l.user_id
              WHERE l.status = 'pending'
                AND l.scheduled_at <= ?
                AND l.attempts < ?
              ORDER BY CASE WHEN l.period_key LIKE '%:%' THEN 0 ELSE 1 END,
                       l.updated_at, l.scheduled_at, l.id
              LIMIT ?",
            [$now, self::MAX_ATTEMPTS, self::BATCH_SIZE]
        );

        $results = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'eligible' => 0];
        $reserved = [];
        $interval = max(self::MIN_INTERVAL_MINUTES, CHAIN_MIN_INTERVAL_MINUTES);
        $daily = CHAIN_DAILY_CAP_PER_RECIPIENT;
        if (defined('EMAIL_CAP_RECIPIENT_DAY') && EMAIL_CAP_RECIPIENT_DAY > 0) {
            $daily = $daily > 0 ? min($daily, EMAIL_CAP_RECIPIENT_DAY) : EMAIL_CAP_RECIPIENT_DAY;
        }
        $slots = self::BATCH_SIZE;
        if ($pending && defined('EMAIL_CAP_GLOBAL_HOUR') && EMAIL_CAP_GLOBAL_HOUR > 0) {
            $used = $this->db->queryOne(
                "SELECT COUNT(*) AS n FROM email_events WHERE delivery_status = 'sent' AND sent_at >= FROM_UNIXTIME(?)",
                [time() - 3600]
            );
            $slots = EMAIL_CAP_GLOBAL_HOUR - (int)$used['n'];
        }

        foreach ($pending as $email) {
            $preview = null;
            if (!$this->currentJob($email) || !$this->previews->promotionReady()
                || !$this->recheckEligibility($email, $preview) || $this->isUnsubscribed($email['email'])) {
                if ($send) $this->updateEmailStatus($email['id'], 'skipped', 'Условия отправки не выполнены');
                $results['skipped']++;
                continue;
            }

            $address = strtolower(trim($email['email']));
            if ($slots <= 0 || isset($reserved[$address])
                || recipientRecentlyEmailed($this->pdo, $email['email'], $interval)
                || recipientReachedDailyCap($this->pdo, $email['email'], $daily)) {
                // Оставляем pending и исходный срок, даём очередь остальным адресатам.
                if ($send) $this->db->execute(
                    "UPDATE material_email_log SET updated_at = NOW() WHERE id = ? AND status = 'pending'",
                    [$email['id']]
                );
                $results['skipped']++;
                continue;
            }

            $reserved[$address] = true;
            $slots--;
            $results['eligible']++;
            if (!$send) continue;

            $sent = $this->sendChainEmail($email, $preview);
            if ($sent === null) {
                $this->updateEmailStatus($email['id'], 'skipped', 'Получатель изменился');
                $results['skipped']++;
            } elseif ($sent) {
                $this->updateEmailStatus($email['id'], 'sent');
                $results['sent']++;
            } else {
                $this->incrementAttempts($email['id']);
                if ((int)$email['attempts'] + 1 >= self::MAX_ATTEMPTS) {
                    $this->updateEmailStatus($email['id'], 'failed', 'Max attempts reached');
                }
                $results['failed']++;
            }
        }

        if ($send) {
            $this->log("PROCESS | Sent: {$results['sent']}, Failed: {$results['failed']}, Skipped: {$results['skipped']}");
        }
        return $results;
    }

    private function currentJob(array $email): bool
    {
        if (empty($email['is_active']) || $email['track'] !== $email['expected_track']
            || empty($email['email']) || $email['email'] !== $email['current_email']
            || strtotime($email['scheduled_at']) < time() - MaterialPreviewH22::GRACE) {
            return false;
        }
        if ($email['track'] === 'preview_abandon') {
            return preg_match('/^\d{4}-\d{2}:p[1-9]\d{0,9}$/D', $email['period_key']) === 1
                && in_array($email['touchpoint_code'], ['mat_pa_1h', 'mat_pa_24h'], true)
                && $email['email_template'] === str_replace('mat_pa_', 'material_pa_', $email['touchpoint_code']);
        }
        if (str_starts_with($email['email_template'], 'material_pa_')
            || !preg_match('/^(once|\d{4}-\d{2}):v2$/D', $email['period_key'])) return false;
        $latest = $this->db->queryOne(
            "SELECT status FROM material_generations WHERE user_id = ? AND mode = 'preview' ORDER BY id DESC LIMIT 1",
            [$email['user_id']]
        );
        return !$latest || $latest['status'] === 'done';
    }

    /**
     * Актуально ли письмо прямо сейчас (состояние могло измениться после планирования).
     */
    private function recheckEligibility(array $email, ?array &$preview = null): bool
    {
        $userId = (int)$email['user_id'];
        $code = $email['touchpoint_code'];

        if (($email['track'] ?? '') === 'preview_abandon') {
            // Сбой проверки тарифа не должен превращаться в предложение купить токены.
            try {
                (new SubscriptionService($this->pdo))->getActiveSubscription($userId, true);
            } catch (Throwable $e) {
                error_log('H22: не удалось проверить тариф');
                return false;
            }
        }
        // Между планированием и отправкой мог появиться безлимит. Таким пользователям
        // не предлагаем пополнение баланса или оплату уже доступного материала.
        if (in_array($code, ['mat_ob_2h', 'mat_bal_low', 'mat_bal_zero', 'mat_re_14d', 'mat_re_30d',
            'mat_pa_1h', 'mat_pa_24h'], true) && isUnlimitedMaterialUser($this->pdo, $userId)) {
            return false;
        }

        switch ($code) {
            case 'mat_ob_2h':
            case 'mat_ob_24h':
            case 'mat_ob_3d':
                // ещё не сгенерировал ни одного материала
                return $this->doneGenerationsCount($userId) === 0;

            case 'mat_bal_low':
            case 'mat_bal_zero':
                return (bool)$this->balanceCandidates($code, $userId);

            case 'mat_re_14d':
            case 'mat_re_30d':
                return (bool)$this->reactivationCandidates($code, $userId);

            case 'mat_pa_1h':
            case 'mat_pa_24h':
                if (($email['track'] ?? '') !== 'preview_abandon') return false;
                if ($code === 'mat_pa_24h') {
                    if (empty($email['has_discount'])) return false;
                    if (PricingMode::isActive()) {
                        $user = $this->db->queryOne('SELECT pricing_variant FROM users WHERE id = ?', [$userId]);
                        if (($user['pricing_variant'] ?? null) !== PricingMode::CONTROL) return false;
                    }
                }
                $preview = $this->previews->readyForUser($userId, (int)substr($email['period_key'], 9));
                return $preview !== null
                    && $email['period_key'] === substr($preview['finished_at'], 0, 7) . ':p' . $preview['id']
                    && strtotime($email['scheduled_at']) === strtotime($preview['finished_at']) + (int)$email['delay_minutes'] * 60;
        }
        return false;
    }

    // ──────────────────────────────────────────────
    //  Отправка письма цепочки
    // ──────────────────────────────────────────────

    private function sendChainEmail(array $emailData, ?array $preview): ?bool
    {
        try {
            $userId = (int)$emailData['user_id'];
            $user = $this->db->queryOne(
                "SELECT u.id, u.email, u.full_name FROM users u
                   JOIN material_email_log l ON l.user_id = u.id
                  WHERE u.id = ? AND l.id = ? AND l.status = 'pending'",
                [$userId, $emailData['id']]
            );
            if (!$user || $user['email'] !== $emailData['email']) {
                return null;
            }

            $sender = self::pickPersonalSender($emailData['email']);
            $balance = $this->getBalance($userId);

            $unsubscribeToken = $this->generateUnsubscribeToken($emailData['email']);
            $unsubscribeUrl = SITE_URL . '/pages/unsubscribe.php?token=' . urlencode($unsubscribeToken);

            $utm = [
                'utm_source'   => 'email',
                'utm_medium'   => 'trigger',
                'utm_campaign' => 'materials_' . $emailData['track'],
                'utm_content'  => $emailData['touchpoint_code'],
            ];

            $generatorUrl = generateMagicUrl($userId, '/material-generator/', 7, $utm);
            $balanceUrl   = generateMagicUrl($userId, '/material-balance/', 7, $utm);

            // Ссылка ведёт только на тот материал, который прошёл повторную проверку.
            $lockedMaterialUrl = $preview
                ? generateMagicUrl($userId, '/material/' . rawurlencode($preview['slug']) . '/', 7, $utm)
                : $generatorUrl;
            $variant = $preview ? MaterialPreviewH22::variant($this->pdo, $userId, $preview['id']) : null;
            $returnToMaterial = $variant === 'B' ? '&unlock_material=' . $preview['id'] : '';

            // Скидочная ссылка для писем со скидкой
            $buyUrlWithDiscount = null;
            $discountPercent = null;
            $discountDeadline = null;
            if (!empty($emailData['has_discount'])) {
                $discountPercent = self::DISCOUNT_PERCENT;
                $discountToken = self::generateDiscountToken($userId, self::DISCOUNT_PERCENT, self::DISCOUNT_HOURS);
                $buyUrlWithDiscount = generateMagicUrl(
                    $userId,
                    '/material-balance/?discount=' . urlencode($discountToken) . $returnToMaterial,
                    7,
                    $utm
                );
                $discountDeadline = date('d.m.Y H:i', time() + self::DISCOUNT_HOURS * 3600);
            }

            $templateData = [
                'user_name'           => $this->firstName($user['full_name']),
                'user_email'          => $emailData['email'],
                'balance'             => $balance,
                'generator_url'       => $generatorUrl,
                'balance_url'         => $balanceUrl,
                'buy_url_with_discount' => $buyUrlWithDiscount ?? $balanceUrl,
                'locked_material_url' => $lockedMaterialUrl,
                'h22_preview'         => $variant === 'B' ? $preview : null,
                'discount_percent'    => $discountPercent,
                'discount_deadline'   => $discountDeadline,
                'material_types'      => $this->topMaterialTypes(),
                'unsubscribe_url'     => $unsubscribeUrl,
                'site_url'            => SITE_URL,
                'site_name'           => defined('SITE_NAME') ? SITE_NAME : 'ФГОС-Практикум',
                'footer_reason'       => 'вы пользуетесь генератором учебных материалов ФОП на портале fgos.pro',
            ];
            $templateData['_sender_name'] = self::extractFirstName($sender['from_name']);

            $htmlBody = $this->renderTemplate($emailData['email_template'], $templateData);
            $subject  = $this->interpolateSubject($emailData['email_subject'], $templateData);

            EmailDispatcher::send([
                'to_email'        => $emailData['email'],
                'to_name'         => $user['full_name'],
                'subject'         => $subject,
                'html'            => $htmlBody,
                'from_name'       => $sender['from_name'],
                'reply_to'        => $sender['reply_to'],
                'reply_to_name'   => $sender['reply_to_name'],
                'unsubscribe_url' => $unsubscribeUrl,
                'meta'            => [
                    'email_type'      => 'materials',
                    'touchpoint_code' => $emailData['touchpoint_code'],
                    'chain_log_id'    => $emailData['id'],
                    'chain_log_table' => 'material_email_log',
                    'user_id'         => $userId,
                ],
            ]);

            if ($variant !== null) {
                MaterialPreviewH22::event($this->pdo, $userId, 'sent', $preview['id']);
            }
            $this->log("SENT | {$emailData['touchpoint_code']} | user #{$userId}");
            return true;
        } catch (\Throwable $e) {
            $this->log("ERROR | {$emailData['touchpoint_code']} | " . get_class($e));
            $this->updateEmailStatus($emailData['id'], 'pending', 'Ошибка подготовки или отправки письма');
            return false;
        }
    }

    // ──────────────────────────────────────────────
    //  Транзакционное письмо о покупке (из webhook)
    // ──────────────────────────────────────────────

    public function sendPurchaseConfirmation(int $userId, array $package, int $totalTokens, string $paymentId): bool
    {
        $user = $this->getUser($userId);
        if (!$user || empty($user['email'])) {
            return false;
        }

        try {
            $sender = self::pickPersonalSender($user['email']);
            $balance = $this->getBalance($userId);

            $unsubscribeToken = $this->generateUnsubscribeToken($user['email']);
            $unsubscribeUrl = SITE_URL . '/pages/unsubscribe.php?token=' . urlencode($unsubscribeToken);

            $utm = [
                'utm_source'   => 'email',
                'utm_medium'   => 'transactional',
                'utm_campaign' => 'materials_purchase',
                'utm_content'  => 'purchase_success',
            ];
            $generatorUrl = generateMagicUrl($userId, '/material-generator/', 7, $utm);

            $templateData = [
                'user_name'       => $this->firstName($user['full_name']),
                'package_name'    => $package['name'] ?? 'Пакет токенов',
                'tokens_added'    => $totalTokens,
                'balance'         => $balance,
                'generator_url'   => $generatorUrl,
                'material_types'  => $this->topMaterialTypes(),
                'unsubscribe_url' => $unsubscribeUrl,
                'site_url'        => SITE_URL,
                'site_name'       => defined('SITE_NAME') ? SITE_NAME : 'ФГОС-Практикум',
                'footer_reason'   => 'вы купили пакет токенов для генератора материалов ФОП на портале fgos.pro',
            ];
            $templateData['_sender_name'] = self::extractFirstName($sender['from_name']);

            $htmlBody = $this->renderTemplate('material_purchase_success', $templateData);
            $subject = "Токены зачислены: +{$totalTokens} на ваш счёт";

            EmailDispatcher::send([
                'to_email'        => $user['email'],
                'to_name'         => $user['full_name'],
                'subject'         => $subject,
                'html'            => $htmlBody,
                'from_name'       => $sender['from_name'],
                'reply_to'        => $sender['reply_to'],
                'reply_to_name'   => $sender['reply_to_name'],
                'unsubscribe_url' => $unsubscribeUrl,
                'meta'            => [
                    'email_type'      => 'materials',
                    'touchpoint_code' => 'purchase_success',
                    'user_id'         => $userId,
                ],
            ]);

            $this->log("PURCHASE_CONFIRM | {$user['email']} | +{$totalTokens} | payment {$paymentId}");
            return true;
        } catch (\Throwable $e) {
            $this->log("PURCHASE_CONFIRM_ERROR | user #{$userId} | " . $e->getMessage());
            return false;
        }
    }

    // ──────────────────────────────────────────────
    //  Скидка: HMAC-токен (user_id + percent + expiry)
    // ──────────────────────────────────────────────

    public static function generateDiscountToken(int $userId, int $percent, int $hours = 48): string
    {
        $expiry = time() + ($hours * 3600);
        $payload = $userId . ':' . $percent . ':' . $expiry;
        $hmac = hash_hmac('sha256', $payload, self::discountSecret());
        return base64url_encode($payload . ':' . $hmac);
    }

    /**
     * @return array{user_id:int, percent:int, expiry:int}|false
     */
    public static function validateDiscountToken(string $token)
    {
        if ($token === '') {
            return false;
        }
        $decoded = base64url_decode($token);
        if ($decoded === false) {
            return false;
        }
        $parts = explode(':', $decoded);
        if (count($parts) !== 4) {
            return false;
        }
        list($userId, $percent, $expiry, $hmac) = $parts;

        if (time() > (int)$expiry) {
            return false;
        }
        $payload = $userId . ':' . $percent . ':' . $expiry;
        $expected = hash_hmac('sha256', $payload, self::discountSecret());
        if (!hash_equals($expected, $hmac)) {
            return false;
        }
        $percentInt = (int)$percent;
        if ($percentInt < 1 || $percentInt > 90) {
            return false;
        }
        return ['user_id' => (int)$userId, 'percent' => $percentInt, 'expiry' => (int)$expiry];
    }

    private static function discountSecret(): string
    {
        if (defined('MATERIAL_EMAIL_DISCOUNT_SECRET') && MATERIAL_EMAIL_DISCOUNT_SECRET !== '') {
            return MATERIAL_EMAIL_DISCOUNT_SECRET;
        }
        return defined('MAGIC_LINK_SECRET') && MAGIC_LINK_SECRET !== ''
            ? MAGIC_LINK_SECRET
            : 'fallback-material-discount';
    }

    // ──────────────────────────────────────────────
    //  Запросы состояния
    // ──────────────────────────────────────────────

    private function getUser(int $userId): ?array
    {
        $row = $this->db->queryOne(
            "SELECT id, email, full_name FROM users WHERE id = ?",
            [$userId]
        );
        return $row ?: null;
    }

    private function getBalance(int $userId): int
    {
        $row = $this->db->queryOne("SELECT balance FROM user_tokens WHERE user_id = ?", [$userId]);
        return (int)($row['balance'] ?? 0);
    }

    private function doneGenerationsCount(int $userId): int
    {
        $row = $this->db->queryOne(
            "SELECT COUNT(*) AS c FROM material_generations WHERE user_id = ? AND status = 'done'",
            [$userId]
        );
        return (int)($row['c'] ?? 0);
    }

    private function minGenerationCost(): int
    {
        $row = $this->db->queryOne(
            "SELECT MIN(token_cost_default) AS m FROM material_types WHERE is_active = 1"
        );
        $min = (int)($row['m'] ?? 0);
        return $min > 0 ? $min : self::FALLBACK_MIN_GEN_COST;
    }

    private function topMaterialTypes(): array
    {
        return $this->db->query(
            "SELECT name, slug, icon, output_format, token_cost_default
               FROM material_types WHERE is_active = 1
              ORDER BY display_order ASC LIMIT 4"
        );
    }

    private function getTouchpointByCode(string $code): ?array
    {
        $row = $this->db->queryOne(
            "SELECT * FROM material_email_touchpoints WHERE code = ? AND is_active = 1",
            [$code]
        );
        return $row ?: null;
    }

    // ──────────────────────────────────────────────
    //  Вспомогательные
    // ──────────────────────────────────────────────

    private function updateEmailStatus(int $id, string $status, ?string $errorMessage = null): int
    {
        $data = ['status' => $status];
        if ($status === 'sent') {
            $data['sent_at'] = date('Y-m-d H:i:s');
            $data['error_message'] = null;
        }
        if ($errorMessage !== null) {
            $data['error_message'] = $errorMessage;
        }
        return $this->db->update('material_email_log', $data, "id = ? AND status = 'pending'", [$id]);
    }

    private function incrementAttempts(int $id): int
    {
        return $this->db->execute(
            "UPDATE material_email_log SET attempts = attempts + 1 WHERE id = ? AND status = 'pending'",
            [$id]
        );
    }

    public function isUnsubscribed(string $email): bool
    {
        $row = $this->db->queryOne("SELECT id FROM email_unsubscribes WHERE email = ?", [$email]);
        return !empty($row);
    }

    /**
     * Детерминированная ротация отправителя по адресу получателя (важно для
     * репутации в Gmail). from_email всегда info@fgos.pro (см. EmailDispatcher),
     * меняется только from_name.
     *
     * @return array{from_name:string, reply_to:string, reply_to_name:string}
     */
    public static function pickPersonalSender(string $recipientEmail): array
    {
        $useFirst = (crc32(strtolower(trim($recipientEmail))) % 2 === 0);
        return [
            'from_name'     => $useFirst ? 'Родион, ФГОС-Практикум' : 'Анна Казакова, ФГОС-Практикум',
            'reply_to'      => 'info@fgos.pro',
            'reply_to_name' => 'Поддержка ФГОС-Практикум',
        ];
    }

    public static function extractFirstName(string $fromName): string
    {
        $first = trim(explode(',', $fromName, 2)[0]);
        $first = trim(explode(' ', $first, 2)[0]);
        return $first !== '' ? $first : 'Команда ФГОС-Практикум';
    }

    /** Имя получателя для приветствия: «Иван Петров» → «Иван». */
    private function firstName(?string $fullName): string
    {
        $fullName = trim((string)$fullName);
        if ($fullName === '') {
            return 'Коллега';
        }
        $parts = preg_split('/\s+/', $fullName);
        // ФИО в формате «Фамилия Имя Отчество» → берём второе слово как имя, иначе первое
        $name = count($parts) >= 2 ? $parts[1] : $parts[0];
        return $name !== '' ? $name : 'Коллега';
    }

    public function generateUnsubscribeToken(string $email): string
    {
        $hash = substr(md5($email . SITE_URL), 0, 16);
        return base64_encode($email . ':' . $hash);
    }

    private function renderTemplate(string $templateName, array $data): string
    {
        $templatePath = BASE_PATH . '/includes/email-templates/' . $templateName . '.php';
        if (!file_exists($templatePath)) {
            throw new \Exception("Template not found: {$templateName}");
        }
        extract($data);
        ob_start();
        include $templatePath;
        return ob_get_clean();
    }

    private function interpolateSubject(string $subject, array $data): string
    {
        return str_replace(
            ['{user_name}', '{balance}'],
            [$data['user_name'] ?? '', (string)($data['balance'] ?? '')],
            $subject
        );
    }

    private function log(string $message): void
    {
        $logFile = (defined('BASE_PATH') ? BASE_PATH : __DIR__ . '/..') . '/logs/material-email-chain.log';
        $logDir = dirname($logFile);
        if (!file_exists($logDir)) {
            @mkdir($logDir, 0755, true);
        }
        error_log('[' . date('Y-m-d H:i:s') . '] ' . $message . "\n", 3, $logFile);
    }
}
