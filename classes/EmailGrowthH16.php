<?php
declare(strict_types=1);

/** Сравнение разовых оплат с месячной подпиской для подтверждённого аккаунта. */
final class EmailGrowthH16
{
    private const DOCUMENTS = [
        'registration_id', 'olympiad_registration_id', 'webinar_certificate_id', 'certificate_id',
    ];

    public static function render(PDO $pdo, int $userId, string $surface, ?int $orderId): string
    {
        $cabinet = $surface === 'cabinet' && $orderId === null;
        $success = $surface === 'success' && $orderId > 0;
        if ($userId <= 0 || (!$cabinet && !$success) || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET'
            || str_contains(strtolower($_SERVER['HTTP_SEC_PURPOSE'] ?? $_SERVER['HTTP_PURPOSE'] ?? ''), 'prefetch')) {
            return '';
        }

        try {
            if (!class_exists(EmailGrowthExperiment::class, false)) {
                if (!is_file(__DIR__ . '/EmailGrowthExperiment.php')) {
                    return '';
                }
                require_once __DIR__ . '/EmailGrowthExperiment.php';
            }
            if (!EmailGrowthExperiment::enabled(16)) {
                return '';
            }
            require_once __DIR__ . '/PricingMode.php';
            if (PricingMode::isSubscriptionOnly()) {
                return '';
            }

            $plan = self::availablePlan($pdo, $userId);
            if (!$plan) {
                return '';
            }
            $history = self::purchases($pdo, $userId, $orderId);
            if (!$history) {
                return '';
            }
            if (EmailGrowthExperiment::live()) {
                $seen = $pdo->prepare("SELECT 1 FROM email_growth_events WHERE hypothesis=16
                    AND user_id=? AND event_name='shown' AND entity_id=?");
                $seen->execute([$userId, $history['order']]);
                if ($seen->fetchColumn()) {
                    return '';
                }
            }
            if (EmailGrowthExperiment::variant($pdo, 16, $userId, $history['order']) !== 'B') {
                return '';
            }

            $html = self::comparison($history, $plan);
            EmailGrowthExperiment::event($pdo, 16, $userId, 'shown', $history['order']);
            return $html;
        } catch (Throwable $e) {
            error_log('EmailGrowthH16: не удалось подготовить сравнение подписки');
            return '';
        }
    }

    /** Оба доступных в оформлении тарифа покрывают одни и те же четыре вида документов. */
    private static function availablePlan(PDO $pdo, int $userId): ?array
    {
        $stmt = $pdo->prepare(
            "SELECT name, price_monthly FROM subscription_plans
              WHERE is_active = 1 AND slug IN ('basic', 'pro') AND price_monthly > 0 AND TRIM(name) <> ''
                AND NOT EXISTS (
                    SELECT 1 FROM user_subscriptions WHERE user_id = ? AND status = 'active'
                      AND (expires_at IS NULL OR expires_at > CURRENT_TIMESTAMP)
                )
                AND NOT EXISTS (
                    SELECT 1 FROM orders WHERE user_id = ? AND subscription_plan_id IS NOT NULL
                      AND payment_status IN ('pending', 'processing')
                )
              ORDER BY price_monthly, slug LIMIT 1"
        );
        $stmt->execute([$userId, $userId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Порог по разным документам за всё время, расходы только за 30 дней по дату последней покупки. */
    private static function purchases(PDO $pdo, int $userId, ?int $orderId): ?array
    {
        // Выдача документов записывает paid_at по московскому времени PHP.
        $zone = new DateTimeZone('Europe/Moscow');
        $stmt = $pdo->prepare(
            "SELECT o.id, o.paid_at, o.payment_status, o.yookassa_payment_id,
                    o.final_amount - COALESCE(rt.refunded_amount, 0) AS net,
                    r.id AS registration_id, ol.id AS olympiad_registration_id, w.id AS webinar_certificate_id,
                    pc.id AS certificate_id, oi.course_enrollment_id, oi.price,
                    SUM(oi.price) OVER (PARTITION BY o.id) AS items_total
               FROM orders o
               JOIN order_items oi ON oi.order_id = o.id
               LEFT JOIN yookassa_refund_totals rt ON rt.payment_id = o.yookassa_payment_id
               LEFT JOIN registrations r ON r.id = oi.registration_id AND r.user_id = o.user_id
                    AND r.status IN ('paid', 'diploma_ready')
               LEFT JOIN olympiad_registrations ol ON ol.id = oi.olympiad_registration_id AND ol.user_id = o.user_id
                    AND ol.status IN ('paid', 'diploma_ready')
               LEFT JOIN webinar_certificates w ON w.id = oi.webinar_certificate_id AND w.user_id = o.user_id
                    AND w.status IN ('paid', 'ready')
               LEFT JOIN publication_certificates pc ON pc.id = oi.certificate_id AND pc.user_id = o.user_id
                    AND pc.status IN ('paid', 'ready')
              WHERE o.user_id = ? AND o.subscription_plan_id IS NULL
                AND TRIM(o.yookassa_payment_id) <> '' AND o.paid_at IS NOT NULL AND o.paid_at <= ?
                AND (o.payment_status = 'succeeded' OR (o.payment_status = 'refunded' AND rt.refunded_amount > 0))
                AND o.final_amount > COALESCE(rt.refunded_amount, 0)
                AND (rt.payment_id IS NULL OR (rt.currency = 'RUB' AND rt.payment_amount = o.final_amount
                     AND rt.refunded_amount >= 0))
                AND oi.price > 0 AND oi.is_free_promotion = 0 AND oi.covered_by_subscription = 0
              ORDER BY o.paid_at DESC, o.id DESC, oi.id"
        );
        $stmt->execute([$userId, (new DateTimeImmutable('now', $zone))->format('Y-m-d H:i:s')]);

        $seen = $payments = [];
        $history = null;
        $currentOrder = null;
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $id = (int)$row['id'];
            $payment = $row['yookassa_payment_id'];
            if ($id !== $currentOrder) {
                $currentOrder = $id;
                $payments[$payment] ??= $id;
                $total = (int)round($row['items_total'] * 100);
                $net = (int)round($row['net'] * 100);
                $weight = $allocated = 0;
            }
            if ($payments[$payment] !== $id) {
                continue;
            }
            // Скидки и частичный возврат делим по ценам всех платных строк, включая курсы.
            // Округление накопленным итогом сохраняет сумму заказа до копейки.
            $weight += (int)round($row['price'] * 100);
            $through = (int)round($net * $weight / $total);
            $share = $through - $allocated;
            $allocated = $through;
            if ($share <= 0 || $row['course_enrollment_id'] !== null) {
                continue;
            }
            $fields = array_filter(self::DOCUMENTS, static fn($key) => (int)$row[$key] > 0);
            if (count($fields) !== 1) {
                continue;
            }
            $field = reset($fields);
            $key = $field . ':' . $row[$field];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            if ($history === null) {
                // Старая ссылка на первый заказ не должна показывать результат последующих покупок.
                if ($orderId !== null && ($orderId !== $id || $row['payment_status'] !== 'succeeded')) {
                    return null;
                }
                $end = new DateTimeImmutable($row['paid_at'], $zone);
                $start = $end->modify('-29 days')->setTime(0, 0);
                $history = ['order' => $id, 'start' => $start, 'end' => $end, 'count' => 0, 'spent' => 0];
            }
            // Первый более старый документ подтверждает порог, его стоимость уже вне сравнения.
            if ($row['paid_at'] < $history['start']->format('Y-m-d H:i:s')) {
                break;
            }
            $history['orderTotals'][$id] = $net;
            ++$history['count'];
            $history['spent'] += $share;
        }
        return count($seen) >= 2 ? $history : null;
    }

    private static function comparison(array $history, array $plan): string
    {
        require_once __DIR__ . '/../includes/group-pricing.php';
        $money = static fn(int $amount): string => groupFormatMoney($amount / 100) . ' ₽';
        $price = (int)round($plan['price_monthly'] * 100);
        $name = htmlspecialchars($plan['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $difference = $history['spent'] - $price;
        $gap = $money(abs($difference));
        $note = match (true) {
            $difference > 0 => "При таких же расходах на документы за месяц подписка обойдётся на $gap дешевле.",
            $difference < 0 => "Разовая оплата этих документов обошлась на $gap дешевле.",
            default => 'Столько же вы заплатили за документы по отдельности.',
        };
        $count = $history['count'];
        $noun = match (true) {
            $count % 100 >= 11 && $count % 100 <= 14 => 'документов',
            $count % 10 === 1 => 'документ',
            $count % 10 >= 2 && $count % 10 <= 4 => 'документа',
            default => 'документов',
        };
        $dates = $history['start']->format('d.m.Y') . ' по ' . $history['end']->format('d.m.Y');
        $spent = $money($history['spent']);
        $monthly = $money($price);
        $summary = "С $dates вы заплатили за $count $noun <strong>$spent</strong> с учётом скидок и возвратов.";
        if ($history['spent'] < array_sum($history['orderTotals'])) {
            $summary = "С $dates сумма за $count $noun составила примерно <strong>$spent</strong>. "
                . 'В расчёт вошла только доля этих документов в заказах с учётом скидок и возвратов.';
        }

        return <<<HTML
        <section class="eg-h16" style="margin:24px 0;padding:20px;border:1px solid #dfe3ef;border-radius:16px;background:#f8f9ff;color:#232944;text-align:left;overflow-wrap:anywhere">
            <h3 style="margin:0 0 12px;font-size:19px">Как оплачивать следующие документы?</h3>
            <p style="margin:0 0 8px">$summary</p>
            <p style="margin:0 0 8px">Подписка «{$name}» — <strong>$monthly за месяц</strong>. $note</p>
            <p style="margin:0 0 12px">В подписку входят дипломы конкурсов и олимпиад, сертификаты вебинаров и свидетельства о публикации. Прошлые покупки в оплату подписки не засчитываются.</p>
            <a href="/podpiska/" style="color:#4536ad;text-decoration:underline">Посмотреть условия подписки</a>
        </section>
        HTML;
    }
}
