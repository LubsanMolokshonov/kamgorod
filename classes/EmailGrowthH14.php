<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/PricingMode.php';

/** Первое напоминание о конкурсе и проверка заявки после входа из письма. */
final class EmailGrowthH14
{
    public const FIELDS = [
        'work_title' => ['Название работы', 255, false],
        'nomination' => ['Номинация', 255, true],
        'participant_name' => ['ФИО участника', 55, true],
        'participant_organization' => ['Название учреждения', 255, true],
        'participant_city' => ['Населённый пункт', 100, false],
    ];

    public static function enabled(): bool
    {
        if (!is_file(__DIR__ . '/EmailGrowthExperiment.php')) {
            return false;
        }
        require_once __DIR__ . '/EmailGrowthExperiment.php';
        return EmailGrowthExperiment::enabled(14);
    }

    public static function path(int $id): string
    {
        return '/pages/competition-review-h14.php?registration_id=' . $id;
    }

    /** Вызывается после проверок очереди, до отправки. Отправки учитывает email_journey_log. */
    public static function forEmail(PDO $db, array $email): ?array
    {
        if (($email['touchpoint_code'] ?? '') !== 'touch_1h' || ($email['email_template'] ?? '') !== 'journey_touch_1h'
            || ($email['status'] ?? '') !== 'pending' || !empty($email['dry_run']) || !empty($email['preview'])
            || (defined('EMAIL_SENDING_ENABLED') && !EMAIL_SENDING_ENABLED)
            || !self::enabled()) {
            return null;
        }
        $userId = (int)($email['user_id'] ?? 0);
        $id = (int)($email['registration_id'] ?? 0);
        if ($userId <= 0 || $id <= 0 || empty($email['id']) || empty($email['email'])) {
            return null;
        }
        // У контрольного письма тоже есть ссылка для входа. Не отправляем её на устаревший адрес.
        $recipient = $db->prepare(
            "SELECT 1 FROM registrations r JOIN users u ON u.id = r.user_id
              WHERE r.id = ? AND u.id = ? AND u.email = ? AND r.status = 'pending'"
        );
        $recipient->execute([$id, $userId, $email['email']]);
        if (!$recipient->fetchColumn()) {
            throw new RuntimeException('H14: получатель или состояние заявки изменились');
        }
        try {
            $row = self::registration($db, $userId, $id, 'pending');
            // Не подменяем тест времени H04. После суток уже наступает следующее касание.
            $age = time() - (int)($row['created_ts'] ?? 0);
            if (!$row || (int)$row['log_id'] !== (int)$email['id']
                || strcasecmp($row['email'], $email['email']) !== 0
                || $age < 3600 || $age >= 86400
                || (!EmailGrowthExperiment::live() && !empty($email['attempts'])
                    && EmailGrowthExperiment::assigned($db, 14, $userId) === null)) {
                return null;
            }
            $amount = self::amount($db, $userId, $row);
            $variant = EmailGrowthExperiment::variant($db, 14, $userId, $id);
            if ($variant !== null) {
                EmailGrowthExperiment::event($db, 14, $userId, 'started', $id);
            }
            if ($variant !== 'B') {
                return null;
            }
            return [
                'work' => trim((string)$row['work_title']),
                'nomination' => $row['nomination'],
                'amount' => $amount,
                'in_order' => $row['order_number'] !== null,
                'url' => generateMagicUrl($userId, self::path($id), 7, [
                    'utm_source' => 'email', 'utm_medium' => 'chain',
                    'utm_campaign' => 'competition-touch-1h', 'utm_content' => 'journey_touch_1h',
                ]),
            ];
        } catch (Throwable $e) {
            error_log('H14: не удалось подготовить помощь по заявке');
            return null;
        }
    }

    /** Заявка должна принадлежать получателю именно этого касания. */
    private static function registration(PDO $db, int $userId, int $id, string $status): ?array
    {
        require_once __DIR__ . '/Registration.php';
        $price = Registration::competitionPriceSql($db);
        $pricing = PricingMode::isActive() ? ' AND u.pricing_variant = ?' : '';
        $stmt = $db->prepare(
            "SELECT r.id, r.competition_id, c.title, {$price} AS price, r.work_title, r.nomination,
                    COALESCE(NULLIF(r.participant_name,''), u.full_name) AS participant_name,
                    COALESCE(r.participant_organization, u.organization) AS participant_organization,
                    COALESCE(r.participant_city, u.city) AS participant_city,
                    UNIX_TIMESTAMP(r.created_at) AS created_ts, j.id AS log_id, u.email,
                    ci.id AS cart_id, ci.reserved_in_order_id
               FROM registrations r
               JOIN users u ON u.id = r.user_id
               JOIN competitions c ON c.id = r.competition_id
               JOIN email_journey_log j ON j.registration_id = r.id AND j.user_id = u.id AND j.email = u.email
               JOIN email_journey_touchpoints t ON t.id = j.touchpoint_id AND t.code = 'touch_1h'
               LEFT JOIN cart_items ci ON ci.user_id = u.id AND ci.item_type = 'registration' AND ci.item_id = r.id
              WHERE r.id = ? AND r.user_id = ? AND r.status = 'pending' AND r.group_batch_id IS NULL
                AND j.status = ? AND NOT EXISTS (
                    SELECT 1 FROM registrations p WHERE p.user_id = r.user_id AND p.competition_id = r.competition_id
                      AND p.status IN ('paid','diploma_ready')
                      AND TRIM(COALESCE(p.work_title,'')) = TRIM(COALESCE(r.work_title,''))
                ){$pricing}"
        );
        $params = [$id, $userId, $status];
        if ($pricing !== '') {
            $params[] = PricingMode::CONTROL;
        }
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }

        // У гостевого заказа резерв в корзине может отсутствовать. Проверяем и сам заказ.
        $stmt = $db->prepare(
            "SELECT o.id, o.user_id, o.payment_status, o.order_number, o.final_amount
               FROM order_items oi JOIN orders o ON o.id = oi.order_id
              WHERE oi.registration_id = ? AND o.payment_status IN ('pending','processing','succeeded') LIMIT 2"
        );
        $stmt->execute([$id]);
        $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $order = $orders[0] ?? null;
        if (count($orders) > 1 || ($order && ((int)$order['user_id'] !== $userId || $order['payment_status'] === 'succeeded'))
            || ($row['reserved_in_order_id'] !== null && (int)$row['reserved_in_order_id'] !== (int)($order['id'] ?? 0))) {
            return null;
        }
        $row['order_number'] = $order['order_number'] ?? null;
        $row['order_total'] = $order['final_amount'] ?? null;
        $row['revision'] = hash('sha256', json_encode([$id, array_intersect_key($row, self::FIELDS)], JSON_THROW_ON_ERROR));
        return $row;
    }

    /** Цена этой заявки отдельно, без предположений о составе корзины на другом устройстве. */
    private static function amount(PDO $db, int $userId, array $row): string
    {
        require_once __DIR__ . '/../includes/cart-quote.php';
        $total = $row['order_total'] ?? quoteCart($db, [[
            'type' => 'registration', 'id' => (int)$row['id'], 'price' => (float)$row['price'],
            'is_free' => false, 'raw_data' => $row,
        ]], $userId)['total'];
        return groupFormatMoney((float)$total);
    }

    public static function review(PDO $db, int $id): ?array
    {
        $userId = verifiedAccountId($db);
        if (!$userId || !self::enabled() || EmailGrowthExperiment::assigned($db, 14, $userId) !== 'B') {
            return null;
        }
        $row = self::registration($db, $userId, $id, 'sent');
        if ($row) {
            $row['amount'] = self::amount($db, $userId, $row);
        }
        return $row;
    }

    /** Сохраняем только данные диплома в исходной заявке. Платёж создаётся штатно в корзине. */
    public static function submit(PDO $db, int $id, array $post): void
    {
        require_once __DIR__ . '/CartPaymentRetry.php';
        require_once __DIR__ . '/Validator.php';
        $userId = verifiedAccountId($db);
        if (!$userId || !is_string($post['csrf_token'] ?? null) || !validateCSRFToken($post['csrf_token'])
            || !self::enabled() || EmailGrowthExperiment::assigned($db, 14, $userId) !== 'B') {
            throw new DomainException('Откройте заявку заново по ссылке из письма.');
        }
        $changes = [];
        foreach (self::FIELDS as $key => [$label, $limit, $required]) {
            $value = $post[$key] ?? null;
            if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $value)
                || ($required && trim($value) === '') || mb_strlen(trim($value)) > $limit) {
                throw new DomainException("Проверьте поле «{$label}». Допустимо до {$limit} символов.");
            }
            $changes[$key] = Validator::sanitize($value);
        }

        $db->beginTransaction();
        try {
            CartPaymentRetry::lockCheckoutAccount($db, $userId);
            $lock = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
            $stmt = $db->prepare("SELECT id FROM registrations WHERE id = ? AND user_id = ? AND status = 'pending'" . $lock);
            $stmt->execute([$id, $userId]);
            $row = $stmt->fetchColumn() ? self::registration($db, $userId, $id, 'sent') : null;
            if (!$row || $row['order_number'] !== null || ($post['revision'] ?? null) !== $row['revision']) {
                throw new DomainException('Заявка изменилась. Проверьте её ещё раз.');
            }
            $model = new Database($db);
            if ($model->queryOne(
                "SELECT id FROM registrations WHERE user_id = ? AND competition_id = ?
                   AND status IN ('paid','diploma_ready') AND TRIM(COALESCE(work_title,'')) = ? LIMIT 1",
                [$userId, $row['competition_id'], $changes['work_title']]
            )) {
                throw new DomainException('Работа с таким названием уже оплачена. Проверьте диплом в кабинете.');
            }
            $changes = array_diff_assoc($changes, $row);
            if ($changes) {
                $model->update('registrations', $changes, "id = ? AND user_id = ? AND status = 'pending'", [$id, $userId]);
            }
            if (!$row['cart_id']) {
                // /korzina/ перечитает cart_items. Остальные позиции и резервы не меняем.
                $model->insert('cart_items', ['user_id' => $userId, 'item_type' => 'registration', 'item_id' => $id]);
            }
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
        EmailGrowthExperiment::event($db, 14, $userId, 'submitted', $id);
    }
}
