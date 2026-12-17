<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/SubscriptionService.php';

/** Возврат к заявке по исходному результату. Заказы, документы и корзину не меняет. */
final class EmailGrowthH21
{
    public static function enabled(): bool
    {
        if (!is_file(__DIR__ . '/EmailGrowthExperiment.php')) {
            return false;
        }
        require_once __DIR__ . '/EmailGrowthExperiment.php';
        return EmailGrowthExperiment::enabled(21);
    }

    /**
     * Назначение после сохранения заявки или при первом возврате к ней.
     * Для событий карточки читаем уже назначенную группу.
     */
    public static function view(PDO $db, array $result, float $price, bool $subscriptionOnly, bool $assign, ?int $savedId = null): ?array
    {
        $owner = (int)$result['user_id'];
        $resultId = (int)$result['id'];
        if (!self::enabled() || !in_array($result['placement'], ['1', '2', '3'], true)
            || !canAccessPurchaseResource($db, 'olympiad_result', $resultId, $owner)) {
            return null;
        }

        try {
            // Оплаченная заявка важнее более нового дубля. Открытый заказ ищем
            // по order_items, в том числе если корзина осталась на другом устройстве.
            $stmt = $db->prepare(
                "SELECT r.id, r.status, r.participant_name, r.organization, r.city, r.participation_date,
                        r.competition_type, r.diploma_template_id, r.has_supervisor, r.supervisor_name,
                        d.item_id AS dismissed, c.item_id AS in_cart, c.reserved_in_order_id,
                        oi.order_id, oi.price, oi.is_free_promotion, oi.covered_by_subscription,
                        o.payment_status, o.order_number, o.final_amount, o.subscription_plan_id,
                        CASE WHEN o.yookassa_payment_id IS NOT NULL AND o.yookassa_payment_id <> '' THEN 1 ELSE 0 END AS has_payment,
                        (SELECT COUNT(*) FROM order_items i WHERE i.order_id = o.id) AS line_count
                   FROM olympiad_registrations r
                   LEFT JOIN order_items oi ON oi.olympiad_registration_id = r.id
                   LEFT JOIN orders o ON o.id = oi.order_id AND o.user_id = r.user_id
                   LEFT JOIN dismissed_pending_items d ON d.user_id = r.user_id
                        AND d.item_type = 'olympiad_registration' AND d.item_id = r.id
                   LEFT JOIN cart_items c ON c.user_id = r.user_id AND c.item_type = 'olympiad_reg' AND c.item_id = r.id
                  WHERE r.user_id = ? AND r.olympiad_result_id = ? AND r.olympiad_id = ? AND r.group_batch_id IS NULL
                  ORDER BY CASE WHEN r.status IN ('paid','diploma_ready') THEN 0
                                WHEN o.payment_status = 'succeeded' THEN 1
                                WHEN o.payment_status IN ('pending','processing') THEN 2 ELSE 3 END,
                           r.id DESC, o.id DESC LIMIT 2"
            );
            $stmt->execute([$owner, $resultId, (int)$result['olympiad_id']]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (!$rows) return null;

            $row = $rows[0];
            $id = (int)$row['id'];
            $orderId = (int)$row['order_id'];
            $status = $row['payment_status'];
            $guest = verifiedAccountId($db) === null;
            if (($savedId !== null && $savedId !== $id)
                || !canAccessPurchaseResource($db, 'olympiad_reg', $id, $owner)
                || ($orderId && (!$status || !canAccessPurchaseResource($db, 'order', $orderId, $owner)))
                || $row['subscription_plan_id'] !== null) {
                return null;
            }

            $eligible = false;
            if (in_array($row['status'], CART_PAID_STATUSES['olympiad_reg']['statuses'], true)) {
                $mode = 'ready';
            } elseif ($status === 'succeeded') {
                $mode = 'status';
            } else {
                $open = in_array($status, ['pending', 'processing'], true);
                $inCart = $guest ? in_array($id, array_map('intval', getCartOlympiadRegistrations()), true) : $row['in_cart'];
                if ($row['status'] !== 'pending' || $row['dismissed'] || $status === 'refunded'
                    || (!$open && (!$inCart || $row['reserved_in_order_id']))) {
                    return null;
                }

                $subscriber = (new SubscriptionService($db))->getActiveSubscription($owner, true) !== null;
                $eligible = !$subscriber && !$subscriptionOnly && $price > 0
                    && (!$orderId || ((float)$row['final_amount'] > 0 && (float)$row['price'] > 0
                        && !$row['covered_by_subscription'] && !$row['is_free_promotion']));
                $mode = 'cart';
                if ($open) {
                    $otherOpen = isset($rows[1]) && in_array($rows[1]['payment_status'], ['pending', 'processing'], true);
                    if ($otherOpen) {
                        // Не раскрываем гостю наличие заявок из другого браузера.
                        $canReviewBoth = !$guest || (guestOwnsOrder((int)$rows[1]['order_id'], $owner)
                            && guestOwnsCartItem('olympiad_reg', (int)$rows[1]['id'], $owner));
                        $mode = $canReviewBoth ? 'review' : 'order';
                    } elseif ($status === 'processing') {
                        $mode = 'status';
                    } elseif ($subscriber && !$guest && (float)$row['final_amount'] > 0) {
                        $mode = 'covered';
                    } elseif ($eligible && $row['has_payment'] && (int)$row['line_count'] === 1
                        && (!$row['reserved_in_order_id'] || (int)$row['reserved_in_order_id'] === $orderId)) {
                        $mode = 'resume';
                    } else {
                        $mode = 'order';
                    }
                }
            }

            $variant = $eligible && $assign
                ? EmailGrowthExperiment::variant($db, 21, $owner, $resultId)
                : EmailGrowthExperiment::assigned($db, 21, $owner);
            if ($savedId !== null && $eligible && $variant !== null) {
                EmailGrowthExperiment::event($db, 21, $owner, 'submitted', $resultId);
            }
            if ($variant !== 'B') return null;

            $cartUrl = '/korzina/';
            if ($guest && $mode === 'cart' && $assign && $savedId === null && getCartCount() > 1) {
                $cartUrl = self::guestCartUrl($db, $id);
            }
            return ['mode' => $mode, 'registration' => $row, 'track' => $eligible, 'cart_url' => $cartUrl];
        } catch (Throwable $e) {
            error_log('H21: не удалось проверить заявку на диплом');
            return null;
        }
    }

    /** Корзина делит гостевые документы по владельцам. Ключ задаёт первая доступная позиция группы. */
    private static function guestCartUrl(PDO $db, int $registrationId): string
    {
        require_once __DIR__ . '/CartPaymentRetry.php';
        require_once __DIR__ . '/../includes/cart-quote.php';
        $items = CartPaymentRetry::unreservedItems(loadCartDocuments($db, null), CartPaymentRetry::openOrders($db, null));
        foreach (cartOwnerGroups($items) as $key => $group) {
            foreach ($group as $item) {
                if ($item['type'] === 'olympiad_registration' && (int)$item['id'] === $registrationId) {
                    return '/korzina/?for=' . rawurlencode($key);
                }
            }
        }
        return '/korzina/';
    }

    public static function record(PDO $db, array $result, float $price, bool $subscriptionOnly, array $post): bool
    {
        $event = $post['h21_action'] ?? null;
        if (!is_string($post['csrf_token'] ?? null) || !validateCSRFToken($post['csrf_token'])) {
            return false;
        }
        if ($event === 'assign') {
            $savedId = filter_var($post['registration_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$savedId) return false;
            // В обеих группах это подтверждение сохранения формы, не показ карточки.
            self::view($db, $result, $price, $subscriptionOnly, true, $savedId);
            return true;
        }
        if (!in_array($event, ['shown', 'clicked', 'dismissed'], true)) return false;
        $view = self::view($db, $result, $price, $subscriptionOnly, false);
        if (empty($view['track']) || $view['mode'] !== ($post['mode'] ?? null)
            || (string)$view['registration']['id'] !== ($post['registration_id'] ?? null)
            || (string)(int)$view['registration']['order_id'] !== ($post['order_id'] ?? null)
            || ($view['mode'] === 'resume' && (string)$view['registration']['final_amount'] !== ($post['amount'] ?? null))) {
            return false;
        }
        EmailGrowthExperiment::event($db, 21, (int)$result['user_id'], $event, (int)$result['id']);
        return true;
    }
}
