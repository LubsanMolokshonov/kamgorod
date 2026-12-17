<?php
declare(strict_types=1);

/** Условия второго напоминания одинаковы для обеих групп и при выключенном опыте. */
final class PaymentRecoveryH19
{
    // Поле заказа → тип в корзине и источник доступных документов.
    private const DOCUMENTS = [
        'registration_id' => ['registration',
            'registrations d JOIN competitions c ON c.id = d.competition_id AND c.is_active = 1'],
        'certificate_id' => ['publication_cert',
            "publication_certificates d JOIN publications p ON p.id = d.publication_id
             AND p.user_id = d.user_id AND p.status = 'published' AND p.certificate_status IN ('none','pending')"],
        'webinar_certificate_id' => ['webinar_cert',
            "webinar_certificates d JOIN webinars w ON w.id = d.webinar_id AND w.is_active = 1 AND w.status <> 'draft'"],
        'olympiad_registration_id' => ['olympiad_reg',
            'olympiad_registrations d JOIN olympiads ol ON ol.id = d.olympiad_id AND ol.is_active = 1'],
    ];

    /** Один снимок заказа и всех строк. Частичную корзину по прежней сумме не предлагаем. */
    public static function loadOrder(Database $db, int $orderId, int $userId, string $email): ?array
    {
        if ($orderId <= 0 || $userId <= 0 || trim($email) === '') {
            return null;
        }

        // Сравниваем ссылки одного типа независимо от даты создания и владельца другой попытки.
        // В SQL подставляются только имена из константы, значения приходят через параметры.
        $checks = [];
        $types = [];
        foreach (self::DOCUMENTS as $column => [$type, $source]) {
            $types[] = $type;
            $checks[] = "WHEN oi.$column IS NOT NULL THEN EXISTS (
                SELECT 1 FROM $source
                WHERE d.id = oi.$column AND d.id > 0 AND d.user_id = o.user_id AND d.status = 'pending'
                  AND NOT EXISTS (
                      SELECT 1 FROM cart_items ci
                      WHERE ci.item_type = ? AND ci.item_id = d.id AND ci.user_id = d.user_id
                        AND ci.reserved_in_order_id IS NOT NULL
                  )
                  AND NOT EXISTS (
                      SELECT 1 FROM order_items alt JOIN orders attempt ON attempt.id = alt.order_id
                      WHERE alt.$column = d.id
                        AND (attempt.payment_status IS NULL OR attempt.payment_status <> 'failed' OR attempt.paid_at IS NOT NULL)
                  )
            )";
        }

        $items = $db->query(
            "SELECT oi.*, o.order_number, o.final_amount, o.total_amount, o.group_discount_amount, u.full_name, u.email,
                    CASE " . implode("\n", $checks) . " ELSE 0 END AS available
             FROM orders o
             JOIN users u ON u.id = o.user_id
             JOIN order_items oi ON oi.order_id = o.id
             WHERE o.id = ? AND o.user_id = ? AND o.payment_status = 'failed' AND o.paid_at IS NULL
               AND o.created_at >= ? AND o.final_amount > 0 AND o.subscription_plan_id IS NULL
               AND NOT EXISTS (
                   SELECT 1 FROM orders paid
                   WHERE paid.user_id = o.user_id AND paid.payment_status = 'succeeded'
                     AND (paid.created_at >= o.created_at OR paid.paid_at >= o.created_at)
               )
               AND NOT EXISTS (SELECT 1 FROM email_unsubscribes WHERE email = u.email)",
            [...$types, $orderId, $userId, date('Y-m-d H:i:s', strtotime('-7 days'))]
        );
        if (!$items || $items[0]['email'] !== $email) {
            return null;
        }

        $seen = [];
        $subtotal = 0;
        foreach ($items as $item) {
            $ids = array_filter(array_intersect_key($item, self::DOCUMENTS), static fn($id) => $id !== null);
            if (!$item['available'] || count($ids) !== 1 || $item['course_enrollment_id'] !== null
                || !empty($item['covered_by_subscription'])) {
                return null;
            }
            $key = array_key_first($ids) . ':' . reset($ids);
            if (isset($seen[$key])) {
                return null;
            }
            $seen[$key] = true;
            $subtotal += (int)round($item['price'] * 100);
        }
        // При удалении документа каскадно могла исчезнуть и строка заказа.
        // В ценах строк групповая скидка уже учтена, в total_amount ещё нет.
        $groupDiscount = (int)round(($items[0]['group_discount_amount'] ?? 0) * 100);
        if ($subtotal + $groupDiscount !== (int)round($items[0]['total_amount'] * 100)) {
            return null;
        }

        return [
            'order_id' => $orderId,
            'order_number' => $items[0]['order_number'],
            'final_amount' => (float)$items[0]['final_amount'],
            'items' => $items,
            'user_id' => $userId,
            'email' => $email,
            'full_name' => $items[0]['full_name'],
        ];
    }
}
