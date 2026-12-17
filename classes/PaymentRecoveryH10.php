<?php
declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Order.php';
require_once __DIR__ . '/../includes/recovery-link-helper.php';
require_once __DIR__ . '/../includes/session.php';

/** Первое напоминание возвращает только полный набор документов исходного владельца. */
final class PaymentRecoveryH10
{
    private const MAX_ORDER_AGE_DAYS = 7;

    // Поле заказа → тип корзины, исходный материал, название, проверка доступности.
    private const TYPES = [
        'registration_id' => ['registration', 'competition_id', 'competition_title',
            'registrations d JOIN competitions c ON c.id = d.competition_id AND c.is_active = 1'],
        'certificate_id' => ['publication_cert', 'publication_id', 'publication_title',
            "publication_certificates d JOIN publications p ON p.id = d.publication_id
             AND p.user_id = d.user_id AND p.status = 'published' AND p.certificate_status IN ('none','pending')"],
        'webinar_certificate_id' => ['webinar_cert', 'webinar_id', 'webinar_title',
            "webinar_certificates d JOIN webinars w ON w.id = d.webinar_id AND w.is_active = 1 AND w.status <> 'draft'"],
        'olympiad_registration_id' => ['olympiad_reg', 'olympiad_id', 'olympiad_title',
            'olympiad_registrations d JOIN olympiads ol ON ol.id = d.olympiad_id AND ol.is_active = 1'],
    ];

    /** И очередь, и переход из письма сравнивают TIMESTAMP с часами той же БД. */
    private static function loadOrder(PDO $pdo, int $orderId, int $userId): ?array
    {
        $order = (new Order($pdo))->getById($orderId);
        if (!$order || (int)$order['user_id'] !== $userId) {
            return null;
        }
        $fresh = (new Database($pdo))->queryOne(
            'SELECT 1 FROM orders WHERE id = ? AND user_id = ? AND updated_at = ?
             AND created_at >= NOW() - INTERVAL ' . self::MAX_ORDER_AGE_DAYS . ' DAY',
            [$orderId, $userId, $order['updated_at']]
        );
        return $fresh ? $order : null;
    }

    public static function forDelivery(PDO $pdo, array $row, ?array $original = null): ?array
    {
        $order = self::loadOrder($pdo, (int)$row['order_id'], (int)$row['user_id']);
        if (!$order || trim($row['email']) === '' || $order['email'] !== $row['email']
            || $order['updated_at'] !== $row['order_updated_at']
            || self::status($pdo, $order) !== 'ready'
            || ($original !== null && self::snapshot($original) !== self::snapshot($order))) {
            return null;
        }

        // Сохраняем прежнее исключение любой последующей покупки, в том числе
        // если другой заказ был создан раньше, а деньги поступили позже.
        $blocked = (new Database($pdo))->queryOne(
            "SELECT 1 FROM orders WHERE user_id = ? AND payment_status = 'succeeded'
               AND (created_at >= ? OR paid_at >= ?)
             UNION ALL SELECT 1 FROM email_unsubscribes WHERE email = ? LIMIT 1",
            [$order['user_id'], $order['created_at'], $order['created_at'], $order['email']]
        );
        return $blocked ? null : $order;
    }

    /** Строки в стабильном порядке. Ключ включает тип, поскольку номера документов пересекаются. */
    private static function lines(array $order): array
    {
        $lines = [];
        foreach ($order['items'] as $item) {
            $ids = array_filter(array_intersect_key($item, self::TYPES), static fn($id) => $id !== null);
            if (count($ids) !== 1 || $item['course_enrollment_id'] !== null || !empty($item['covered_by_subscription'])) {
                return [];
            }
            $column = array_key_first($ids);
            [$type, $parent, $title] = self::TYPES[$column];
            $id = (int)$ids[$column];
            $key = "$type:$id";
            if ($id < 1 || isset($lines[$key]) || empty($item[$parent]) || trim((string)$item[$title]) === '') {
                return [];
            }
            $lines[$key] = [
                'column' => $column, 'type' => $type, 'id' => $id, 'parent' => (int)$item[$parent],
                'title' => $item[$title], 'price' => (int)round($item['price'] * 100),
                'free' => (bool)$item['is_free_promotion'],
            ];
        }
        ksort($lines);
        return $lines;
    }

    private static function snapshot(array $order): array
    {
        return [$order['order_number'], $order['email'], (int)round($order['final_amount'] * 100), self::lines($order)];
    }

    /** Подмена позиции даже на другую позицию той же стоимости делает ссылку недействительной. */
    public static function scope(array $order, bool $review): string
    {
        $data = json_encode(self::snapshot($order), JSON_THROW_ON_ERROR);
        return ($review ? 'review-' : 'restore-') . hash_hmac('sha256', $data, getMagicLinkSecret());
    }

    public static function descriptions(array $items): array
    {
        $labels = [
            'registration' => 'Участие в конкурсе',
            'publication_cert' => 'Свидетельство о публикации',
            'webinar_cert' => 'Сертификат вебинара',
            'olympiad_reg' => 'Диплом олимпиады',
        ];
        return array_map(static fn($line) => $labels[$line['type']] . ' «' . $line['title'] . '»',
            self::lines(['items' => $items]));
    }

    private static function status(PDO $pdo, array $order): string
    {
        if ($order['payment_status'] !== 'failed') {
            return match ($order['payment_status']) {
                'succeeded' => 'paid',
                'refunded' => 'refunded',
                default => 'processing',
            };
        }
        $userId = (int)$order['user_id'];
        $lines = self::lines($order);
        // В order_items уже вычтена групповая скидка. Цена подарка по акции сохранена полностью.
        if (!$lines || $userId < 1 || $order['paid_at'] !== null || $order['subscription_plan_id'] !== null
            || $order['final_amount'] <= 0 || array_sum(array_column($lines, 'price'))
                + (int)round($order['group_discount_amount'] * 100) !== (int)round($order['total_amount'] * 100)) {
            return 'unavailable';
        }

        $db = new Database($pdo);
        $byColumn = [];
        foreach ($lines as $line) {
            $byColumn[$line['column']][] = $line['id'];
        }
        foreach ($byColumn as $column => $ids) {
            [$type, , , $source] = self::TYPES[$column];
            $in = implode(',', array_fill(0, count($ids), '?'));
            // Проверяем все попытки, даже если статус документа ещё не обновился.
            $conflicts = $db->query(
                "SELECT o.user_id, o.payment_status FROM order_items oi JOIN orders o ON o.id = oi.order_id
                 WHERE oi.$column IN ($in) AND (o.payment_status IS NULL OR o.payment_status <> 'failed' OR o.paid_at IS NOT NULL)",
                $ids
            );
            foreach ($conflicts as $conflict) {
                if ((int)$conflict['user_id'] !== $userId) {
                    return 'unavailable';
                }
                if ($conflict['payment_status'] === 'succeeded') {
                    return 'paid_elsewhere';
                }
                if (!in_array($conflict['payment_status'], ['pending','processing'], true)) {
                    return 'unavailable';
                }
            }
            if ($conflicts) {
                return 'processing';
            }
            $available = $db->query(
                "SELECT d.id FROM $source
                 WHERE d.id IN ($in) AND d.user_id = ? AND d.status = 'pending'
                   AND NOT EXISTS (SELECT 1 FROM cart_items ci WHERE ci.item_type = ? AND ci.item_id = d.id
                                   AND ci.user_id = d.user_id AND ci.reserved_in_order_id IS NOT NULL)",
                [...$ids, $userId, $type]
            );
            if (count($available) !== count($ids)) {
                return 'unavailable';
            }
        }
        return 'ready';
    }

    /** GET варианта B только показывает статус. POST повторяет проверку с тем же токеном. */
    public static function open(PDO $pdo, array $claims, ?int $accountId, ?string $csrf): array
    {
        $userId = $claims['user_id'];
        $review = str_starts_with($claims['cart_scope'], 'review-');
        $restore = !$review || $csrf !== null;
        if (($accountId !== null && $accountId !== $userId)
            || ($csrf !== null && !validateCSRFToken($csrf))) {
            return ['state' => 'denied'];
        }

        if ($restore) {
            require_once __DIR__ . '/CartPaymentRetry.php';
            $pdo->beginTransaction();
        }
        try {
            if ($restore) {
                CartPaymentRetry::lockCheckoutAccount($pdo, $userId);
            }
            $order = self::loadOrder($pdo, $claims['order_id'], $userId);
            if (!$order || !hash_equals($claims['cart_scope'], self::scope($order, $review))) {
                return ['state' => 'unavailable'];
            }
            $state = self::status($pdo, $order);
            if ($state !== 'ready') {
                return ['state' => $state];
            }

            $lines = self::lines($order);
            // Не удаляем и не добавляем в этот заказ другие документы из сессии или БД.
            foreach (CART_TYPES as $type => $key) {
                foreach ($_SESSION[$key] ?? [] as $id) {
                    if (!isset($lines["$type:$id"])) {
                        return ['state' => 'other_cart'];
                    }
                }
            }
            $missing = $lines;
            if ($accountId !== null) {
                $db = new Database($pdo);
                $saved = $db->query('SELECT item_type, item_id FROM cart_items WHERE user_id = ?', [$userId]);
                foreach ($saved as $item) {
                    $key = $item['item_type'] . ':' . $item['item_id'];
                    if (!isset($lines[$key])) {
                        return ['state' => 'other_cart'];
                    }
                    unset($missing[$key]);
                }
            }
            if (!$restore) {
                return ['state' => 'ready', 'number' => $order['order_number'], 'lines' => self::descriptions($order['items'])];
            }

            if ($accountId !== null) {
                // В одной транзакции, чтобы при ошибке не восстановить только часть заказа.
                foreach ($missing as $line) {
                    $db->insert('cart_items', [
                        'user_id' => $userId, 'item_type' => $line['type'], 'item_id' => $line['id'],
                    ]);
                }
            }
            $pdo->commit();
            if ($accountId === null) {
                grantGuestOrder($claims['order_id'], $userId);
                foreach ($lines as $line) {
                    grantGuestResource($line['type'], $line['id'], $userId);
                    match ($line['type']) {
                        'registration' => addToCart($line['id']),
                        'publication_cert' => addCertificateToCart($line['id']),
                        'webinar_cert' => addWebinarCertificateToCart($line['id']),
                        'olympiad_reg' => addOlympiadRegistrationToCart($line['id']),
                    };
                }
            } else {
                syncSessionCartWithDb($userId, false);
            }
            return ['state' => 'restored'];
        } finally {
            if ($restore && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }
}
