<?php
declare(strict_types=1);

/** Одна рекомендация на вторые сутки после первой оплаты документа. */
final class EmailGrowthH18
{
    public static function render(PDO $pdo, int $userId, string $surface, ?int $orderId): string
    {
        if ($surface !== 'cabinet' || $orderId !== null || $userId <= 0
            || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET'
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
            if (!EmailGrowthExperiment::enabled(18) || $pdo->inTransaction()) {
                return '';
            }

            $anchor = self::eligibleOrder($pdo, $userId);
            if ($anchor <= 0 || EmailGrowthExperiment::assigned($pdo, 18, $userId) === 'A') {
                return '';
            }
            $offer = self::recommendation($pdo, $userId, $anchor);
            if ($offer === null) {
                return '';
            }
            $html = self::card($offer);

            // Первой операцией транзакции variant записывает строку с уникальным
            // ключом (18, user_id). Вторая вкладка дождётся фиксации первой.
            if (!$pdo->beginTransaction()) {
                return '';
            }
            try {
                $variant = EmailGrowthExperiment::variant($pdo, 18, $userId, $anchor);
                if ($variant === null || self::eligibleOrder($pdo, $userId) !== $anchor) {
                    return '';
                }
                if ($variant === 'A') {
                    $pdo->commit();
                    return '';
                }
                if ($variant !== 'B') {
                    return '';
                }
                EmailGrowthExperiment::event($pdo, 18, $userId, 'shown', $anchor);
                // event обрабатывает ошибки внутри. Не показываем карточку без записи.
                $check = $pdo->prepare(
                    "SELECT 1 FROM email_growth_events
                     WHERE hypothesis = 18 AND user_id = ? AND event_name = 'shown' AND entity_id = ?"
                );
                $check->execute([$userId, $anchor]);
                return $check->fetchColumn() && $pdo->commit() ? $html : '';
            } finally {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            }
        } catch (Throwable $e) {
            error_log('H18: не удалось подготовить рекомендацию в кабинете');
            return '';
        }
    }

    private static function eligibleOrder(PDO $pdo, int $userId): int
    {
        // Выдача пишет paid_at по Москве. Время PHP-процесса и NOW() БД могут отличаться.
        $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Moscow'));
        $stmt = $pdo->prepare(
            "SELECT o.id FROM orders o
             WHERE o.user_id = ? AND o.payment_status = 'succeeded' AND o.final_amount > 0
               AND o.paid_at > ? AND o.paid_at <= ? AND o.subscription_plan_id IS NULL
               AND NOT EXISTS (SELECT 1 FROM yookassa_refund_totals r
                               WHERE r.payment_id = o.yookassa_payment_id AND r.refunded_amount > 0)
               AND NOT EXISTS (SELECT 1 FROM orders p
                               LEFT JOIN yookassa_refund_totals f ON f.payment_id = p.yookassa_payment_id
                               WHERE p.user_id = o.user_id AND p.id <> o.id
                                 AND p.payment_status IN ('succeeded','refunded')
                                 AND p.final_amount > COALESCE(f.refunded_amount,
                                     CASE WHEN p.payment_status = 'refunded' THEN p.final_amount ELSE 0 END))
               AND NOT EXISTS (SELECT 1 FROM user_subscriptions u
                               WHERE u.user_id = o.user_id AND u.status = 'active'
                                 AND (u.started_at IS NULL OR u.started_at <= CURRENT_TIMESTAMP)
                                 AND (u.expires_at IS NULL OR u.expires_at > CURRENT_TIMESTAMP))
               AND NOT EXISTS (SELECT 1 FROM email_growth_assignments a
                               WHERE a.hypothesis = 18 AND a.user_id = o.user_id AND a.entity_id <> o.id)
               AND NOT EXISTS (SELECT 1 FROM email_growth_events e WHERE e.user_id = o.user_id
                               AND ((e.hypothesis = 18 AND e.event_name = 'shown')
                                    OR (e.hypothesis = 7 AND e.event_name IN ('shown','clicked'))
                                    OR (e.hypothesis IN (5,13,16) AND e.entity_id = o.id
                                        AND e.event_name IN ('sent','shown','clicked'))))
               AND NOT EXISTS (SELECT 1 FROM max_course_recommendations m
                               WHERE m.order_id = o.id AND m.user_id = o.user_id
                                 AND (m.status IN ('pending','processing','sent') OR m.send_started_at IS NOT NULL))
             LIMIT 1"
        );
        $stmt->execute([$userId, $now->modify('-48 hours')->format('Y-m-d H:i:s'),
            $now->modify('-24 hours')->format('Y-m-d H:i:s')]);
        return (int)$stmt->fetchColumn();
    }

    private static function recommendation(PDO $pdo, int $userId, int $anchor): ?array
    {
        $stmt = $pdo->prepare(
            "SELECT i.price, i.is_free_promotion, i.covered_by_subscription,
                    r.competition_id, ol.olympiad_id, w.webinar_id, p.publication_id
             FROM order_items i
             LEFT JOIN registrations r ON r.id = i.registration_id AND r.user_id = ?
                  AND r.status IN ('paid','diploma_ready')
             LEFT JOIN olympiad_registrations ol ON ol.id = i.olympiad_registration_id AND ol.user_id = ?
                  AND ol.status IN ('paid','diploma_ready')
             LEFT JOIN webinar_certificates w ON w.id = i.webinar_certificate_id AND w.user_id = ?
                  AND w.status IN ('paid','ready')
             LEFT JOIN publication_certificates p ON p.id = i.certificate_id AND p.user_id = ?
                  AND p.status IN ('paid','ready')
             WHERE i.order_id = ?"
        );
        $stmt->execute([$userId, $userId, $userId, $userId, $anchor]);
        $cart = $paid = [];
        $types = ['competition' => 'registration', 'olympiad' => 'olympiad_registration',
            'webinar' => 'webinar_certificate', 'publication' => 'certificate'];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            foreach ($types as $kind => $type) {
                $id = (int)$row[$kind . '_id'];
                if ($id > 0) {
                    $cart[] = ['type' => $type, 'raw_data' => [$kind . '_id' => $id]];
                    if ($row['price'] > 0 && !$row['is_free_promotion'] && !$row['covered_by_subscription']) {
                        $paid[$kind][$id] = $id;
                    }
                }
            }
        }
        if (!$paid) {
            return null;
        }

        $candidates = self::candidates($pdo, $userId, $paid);
        if (!$candidates) {
            return null;
        }
        $seen = self::seen($pdo, $userId, $cart);
        foreach ($candidates as $item) {
            if (!isset($seen[$item['kind']][$item['slug']])
                && preg_match('/^[a-z0-9][a-z0-9-]*$/D', $item['slug']) && trim($item['title']) !== '') {
                return $item;
            }
        }
        return null;
    }

    private static function candidates(PDO $pdo, int $userId, array $paid): array
    {
        // Каждая пара «предмет + аудитория» принадлежит одной оплаченной позиции.
        // Имена таблиц только из фиксированного списка выше. Один и тот же предмет
        // в разных справочниках может иметь разные id, сопоставляем по slug.
        $sources = $params = [];
        foreach ($paid as $kind => $ids) {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $sources[] = "SELECT s.slug, t.audience_type_id
                FROM {$kind}_specializations x
                JOIN audience_specializations s ON s.id = x.specialization_id
                JOIN {$kind}_audience_types t ON t.{$kind}_id = x.{$kind}_id
                JOIN audience_types a ON a.id = t.audience_type_id AND a.is_active = 1
                WHERE x.{$kind}_id IN ($marks) AND s.is_active = 1
                  AND s.specialization_type = 'subject' AND s.slug <> ''";
            array_push($params, ...array_values($ids));
        }
        $topics = implode(' UNION ', $sources);
        $stmt = $pdo->prepare(
            "WITH topics AS ($topics), subject_matches AS (
                SELECT DISTINCT s.id AS spec_id, t.audience_type_id
                FROM topics t JOIN audience_specializations s ON s.slug = t.slug
                JOIN audience_type_specializations ats ON ats.specialization_id = s.id
                    AND ats.audience_type_id = t.audience_type_id
                WHERE s.specialization_type = 'subject' AND s.is_active = 1
             )
             SELECT DISTINCT 'olympiad' AS kind, o.id, o.title, o.slug, o.display_order
             FROM subject_matches m
             JOIN olympiad_specializations os ON os.specialization_id = m.spec_id
             JOIN olympiad_audience_types ot ON ot.olympiad_id = os.olympiad_id AND ot.audience_type_id = m.audience_type_id
             JOIN olympiads o ON o.id = os.olympiad_id
             WHERE o.is_active = 1 AND o.diploma_price > 0
               AND EXISTS (SELECT 1 FROM olympiad_questions q WHERE q.olympiad_id = o.id)
               AND NOT EXISTS (SELECT 1 FROM olympiad_registrations r WHERE r.user_id = ? AND r.olympiad_id = o.id)
               AND NOT EXISTS (SELECT 1 FROM olympiad_results r WHERE r.user_id = ? AND r.olympiad_id = o.id)
               AND NOT EXISTS (SELECT 1 FROM olympiad_quiz_email_log l WHERE l.user_id = ? AND l.olympiad_id = o.id
                               AND l.status IN ('sent','pending'))
               AND NOT EXISTS (SELECT 1 FROM silent_reengagement_log l WHERE l.user_id = ?
                               AND l.campaign_code = 'silent_reengagement_10' AND l.status = 'sent' AND l.segment = 'D')
             UNION ALL
             SELECT DISTINCT 'competition', c.id, c.title, c.slug, c.display_order
             FROM subject_matches m
             JOIN competition_specializations cs ON cs.specialization_id = m.spec_id
             JOIN competition_audience_types ct ON ct.competition_id = cs.competition_id AND ct.audience_type_id = m.audience_type_id
             JOIN competitions c ON c.id = cs.competition_id
             WHERE c.is_active = 1 AND c.price > 0 AND COALESCE(c.redirect_to_slug, '') = ''
               AND NOT EXISTS (SELECT 1 FROM registrations r WHERE r.user_id = ? AND r.competition_id = c.id)
               AND NOT EXISTS (SELECT 1 FROM silent_reengagement_log l WHERE l.user_id = ?
                               AND l.campaign_code = 'silent_reengagement_10' AND l.status = 'sent' AND l.segment IN ('A','B','F','G'))
             ORDER BY display_order, kind, id"
        );
        $stmt->execute([...$params, $userId, $userId, $userId, $userId, $userId, $userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function seen(PDO $pdo, int $userId, array $cart): array
    {
        // Корзина не хранит снимок показанных карточек. Исключаем и её текущий
        // подбор по исходному составу, включая акционные позиции.
        require_once __DIR__ . '/Database.php';
        require_once __DIR__ . '/CartRecommendation.php';
        $seen = [];
        foreach ((new CartRecommendation($pdo))->getRecommendationsLegacy($cart, $userId, 3) as $card) {
            if (in_array($card['type'], ['competition', 'olympiad'], true)) {
                $seen[$card['type']][$card['slug']] = true;
            }
        }
        $stmt = $pdo->prepare(
            'SELECT c.url FROM email_events e JOIN email_click_events c ON c.message_id = e.message_id
             WHERE e.user_id = ?
             UNION ALL SELECT first_page_url FROM visits WHERE user_id = ? AND is_bot = 0'
        );
        $stmt->execute([$userId, $userId]);
        while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
            if (preg_match('~/(konkursy|konkurs|olimpiady)/([a-z0-9-]+)(?:/|[?#]|$)~', rawurldecode((string)$row[0]), $m)) {
                $seen[$m[1] === 'olimpiady' ? 'olympiad' : 'competition'][$m[2]] = true;
            }
        }
        return $seen;
    }

    private static function card(array $item): string
    {
        $olympiad = $item['kind'] === 'olympiad';
        $path = $olympiad ? '/olimpiady/' : '/konkursy/';
        $label = $olympiad ? 'Олимпиада по вашему предмету' : 'Конкурс по вашему предмету';
        $title = htmlspecialchars(trim($item['title']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '<aside class="email-growth-h18" style="display:flex;flex-wrap:wrap;align-items:center;gap:16px;'
            . 'padding:20px;margin-bottom:24px;border-radius:16px;background:#f0f3ff;color:#253060">'
            . '<div style="flex:1 1 270px;overflow-wrap:anywhere"><span>' . $label . '</span>'
            . '<strong style="display:block;margin-top:4px">' . $title . '</strong></div>'
            . '<a class="btn btn-primary" href="' . $path . $item['slug'] . '/">Посмотреть условия</a></aside>';
    }
}
