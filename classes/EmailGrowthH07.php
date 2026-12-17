<?php
declare(strict_types=1);

/** Одна рекомендация после начала выдачи PDF из первого платного заказа документов. */
final class EmailGrowthH07
{
    private const RESOURCE = [
        'registration' => 'r.id',
        'olympiad_reg' => 'ol.id',
        'webinar_cert' => 'w.id',
        'publication_cert' => 'p.id',
    ];

    // У позиции и заказа один владелец. Скидка на заказ не делает платной
    // бесплатную позицию. Старый refunded без суммы сверки означает полный возврат.
    private const DOCUMENTS = <<<'SQL'
        FROM orders o
        JOIN order_items i ON i.order_id = o.id
        LEFT JOIN yookassa_refund_totals f ON f.payment_id = o.yookassa_payment_id
        LEFT JOIN registrations r ON r.id = i.registration_id
            AND r.user_id = o.user_id AND r.status IN ('paid','diploma_ready')
        LEFT JOIN olympiad_registrations ol ON ol.id = i.olympiad_registration_id
            AND ol.user_id = o.user_id AND ol.status IN ('paid','diploma_ready')
        LEFT JOIN webinar_certificates w ON w.id = i.webinar_certificate_id
            AND w.user_id = o.user_id AND w.status IN ('paid','ready')
        LEFT JOIN publication_certificates p ON p.id = i.certificate_id
            AND p.user_id = o.user_id AND p.status IN ('paid','ready')
        WHERE o.user_id = ? AND o.paid_at IS NOT NULL AND o.final_amount > 0
          AND o.payment_status IN ('succeeded','refunded')
          AND o.final_amount > COALESCE(f.refunded_amount, CASE WHEN o.payment_status = 'refunded' THEN o.final_amount ELSE 0 END)
          AND i.price > 0 AND i.is_free_promotion = 0 AND i.covered_by_subscription = 0
          AND COALESCE(r.id, ol.id, w.id, p.id) IS NOT NULL
        SQL;

    private const ASSIGNED_ORDER = <<<'SQL'

          AND o.payment_status = 'succeeded'
          AND o.id = (SELECT entity_id FROM email_growth_assignments
                      WHERE hypothesis = 7 AND user_id = ? AND assigned_at > ?)
        SQL;

    private static function windowStart(): string
    {
        return gmdate('Y-m-d H:i:s', time() - 30 * 86400);
    }

    private static function enabled(): bool
    {
        if (!class_exists(EmailGrowthExperiment::class, false)) {
            if (!is_file(__DIR__ . '/EmailGrowthExperiment.php')) {
                return false;
            }
            require_once __DIR__ . '/EmailGrowthExperiment.php';
        }
        return EmailGrowthExperiment::enabled(7);
    }

    public static function onPaid(PDO $pdo, int $userId, int $orderId): void
    {
        try {
            if ($userId <= 0 || $orderId <= 0 || !self::enabled() || $pdo->inTransaction()
                || EmailGrowthExperiment::assigned($pdo, 7, $userId) !== null) {
                return;
            }
            $query = $pdo->prepare('SELECT o.id, o.payment_status ' . self::DOCUMENTS .
                ' ORDER BY o.paid_at, o.id LIMIT 1');
            $query->execute([$userId]);
            $first = $query->fetch(PDO::FETCH_ASSOC);
            if ($first && (int)$first['id'] === $orderId && $first['payment_status'] === 'succeeded') {
                EmailGrowthExperiment::variant($pdo, 7, $userId, $orderId);
            }
        } catch (Throwable $e) {
            error_log('H07: ошибка проверки первой оплаты');
        }
    }

    /** Только после canAccessPurchaseResource и штатного readfile. Сессию повторно не открываем. */
    public static function onDownload(PDO $pdo, string $type, int $id, int|false $bytes): void
    {
        try {
            if ($bytes < 1 || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET'
                || !isset(self::RESOURCE[$type]) || $id <= 0 || !self::enabled()) {
                return;
            }
            $account = $_SESSION['verified_account_id'] ?? null;
            $userId = (int)($account ?? $_SESSION['guest_resources'][$type][$id] ?? 0);
            $variant = $userId > 0 ? EmailGrowthExperiment::assigned($pdo, 7, $userId) : null;
            if ($variant === null) {
                return;
            }
            $query = $pdo->prepare('SELECT o.id, i.id AS item_id ' . self::DOCUMENTS .
                ' AND ' . self::RESOURCE[$type] . ' = ?' . self::ASSIGNED_ORDER);
            $query->execute([$userId, $id, $userId, self::windowStart()]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
            if (!$row || ($account === null && !guestOwnsOrder((int)$row['id'], $userId))) {
                return;
            }
            // Считаем только начало серверной выдачи. Браузер мог отменить сохранение.
            EmailGrowthExperiment::event($pdo, 7, $userId, 'started', (int)$row['id']);
            if ($variant === 'B' && session_status() === PHP_SESSION_ACTIVE) {
                $_SESSION['h07_item'] = ['order' => (int)$row['id'], 'item' => (int)$row['item_id']];
            }
        } catch (Throwable $e) {
            error_log('H07: ошибка учёта выдачи документа');
        }
    }

    /** Перед показом повторно проверяем исходный заказ, доступ и факт выдачи. */
    private static function state(PDO $pdo, int $userId, ?int $orderId, bool $forDisplay): ?array
    {
        if ($userId <= 0 || !self::enabled() || EmailGrowthExperiment::assigned($pdo, 7, $userId) !== 'B') {
            return null;
        }
        $sql = "SELECT DISTINCT o.id, r.competition_id, ol.olympiad_id, w.webinar_id, p.publication_id,
                    EXISTS (SELECT 1 FROM email_growth_events e WHERE e.hypothesis = 7
                        AND e.user_id = o.user_id AND e.entity_id = o.id AND e.event_name = 'started') AS started "
            . self::DOCUMENTS . self::ASSIGNED_ORDER;
        $params = [$userId, $userId, self::windowStart()];
        if ($forDisplay && EmailGrowthExperiment::live()) {
            // Повторный переход по уже открытой ссылке учитываем, но новую
            // карточку мероприятия после показа H07 или H18 больше не выдаём.
            $sql .= " AND NOT EXISTS (SELECT 1 FROM email_growth_events prev
                        WHERE prev.user_id=o.user_id AND prev.hypothesis IN (7,18)
                          AND prev.event_name IN ('shown','clicked'))";
        }
        if ($orderId !== null) {
            $sql .= ' AND o.id = ?';
            $params[] = $orderId;
        }
        // Событие хранит только заказ. Если в этой сессии неизвестна конкретная
        // позиция, безопасно выбрать тему лишь при одном мероприятии на весь заказ.
        $last = $_SESSION['h07_item'] ?? null;
        if (isset($last['order'], $last['item'])) {
            $sql .= ' AND (o.id <> ? OR i.id = ?)';
            array_push($params, $last['order'], $last['item']);
        }
        $query = $pdo->prepare($sql . ' LIMIT 2');
        $query->execute($params);
        $source = $query->fetch(PDO::FETCH_ASSOC);
        if (!$source) {
            return null;
        }
        return [
            'order' => (int)$source['id'],
            'started' => (bool)$source['started'],
            'card' => $source['started'] && !$query->fetchColumn() ? self::card($pdo, $userId, $source) : '',
        ];
    }

    /** Общая активная специализация и тот же тип аудитории. Без случайной подстановки. */
    private static function card(PDO $pdo, int $userId, array $source): string
    {
        foreach (['competition', 'olympiad', 'webinar', 'publication'] as $kind) {
            $sourceId = (int)$source[$kind . '_id'];
            if ($sourceId > 0) {
                break;
            }
        }
        if ($sourceId <= 0) {
            return '';
        }

        // Имена таблиц и полей только из закрытых списков выше и ниже.
        $choices = [];
        $params = [];
        foreach (['competition' => 'registrations', 'olympiad' => 'olympiad_registrations'] as $target => $table) {
            $redirect = $target === 'competition' ? " AND COALESCE(t.redirect_to_slug, '') = ''" : '';
            $choices[] = "SELECT '$target' AS kind, t.id AS target_id, t.title, t.slug, t.display_order,
                                 COUNT(DISTINCT s.id) AS matches_count
                FROM {$kind}_specializations src
                JOIN audience_specializations s ON s.id = src.specialization_id AND s.is_active = 1
                JOIN {$target}_specializations dest ON dest.specialization_id = s.id
                JOIN {$target}s t ON t.id = dest.{$target}_id
                WHERE src.{$kind}_id = ? AND t.is_active = 1 $redirect
                  AND EXISTS (SELECT 1 FROM {$kind}_audience_types a
                              JOIN audience_types atp ON atp.id = a.audience_type_id AND atp.is_active = 1
                              JOIN {$target}_audience_types b ON b.audience_type_id = a.audience_type_id
                              WHERE a.{$kind}_id = src.{$kind}_id AND b.{$target}_id = t.id)
                  AND NOT EXISTS (SELECT 1 FROM $table own WHERE own.user_id = ? AND own.{$target}_id = t.id)
                GROUP BY t.id, t.title, t.slug, t.display_order";
            array_push($params, $sourceId, $userId);
        }
        $query = $pdo->prepare(implode(' UNION ALL ', $choices) .
            ' ORDER BY matches_count DESC, display_order, kind, target_id LIMIT 1');
        $query->execute($params);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!$row || !preg_match('/^[a-z0-9-]+$/D', (string)$row['slug']) || trim((string)$row['title']) === '') {
            return '';
        }
        [$path, $label] = $row['kind'] === 'competition' ? ['konkursy', 'Конкурс'] : ['olimpiady', 'Олимпиада'];
        $title = htmlspecialchars($row['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '<aside style="margin:16px 0;padding:16px;border-radius:12px;background:#eff6ff;color:#172554;overflow-wrap:anywhere">'
            . '<strong>Хотите добавить ещё одну работу по этой теме?</strong>'
            . '<a style="display:block;margin-top:8px;color:#1e40af;text-decoration:underline" href="/'
            . $path . '/' . $row['slug'] . '/">' . $label . ' «' . $title . '»</a></aside>';
    }

    public static function render(PDO $pdo, int $userId, string $surface, ?int $orderId, bool &$waiting = false): string
    {
        $waiting = false;
        if (!(($surface === 'cabinet' && $orderId === null) || ($surface === 'success' && $orderId > 0))) {
            return '';
        }
        try {
            $state = self::state($pdo, $userId, $orderId, true);
            if (!$state || ($state['started'] && $state['card'] === '')) {
                return '';
            }
            require_once __DIR__ . '/../includes/session.php';
            require_once __DIR__ . '/../includes/asset-helpers.php';
            $csrf = htmlspecialchars(generateCSRFToken(), ENT_QUOTES, 'UTF-8');
            $script = assetUrl('/assets/js/email-growth-h07.js');
            // До первого started нет ни ссылки, ни текста предложения.
            $waiting = !$state['started'];
            return '<div aria-live="polite"' . ($waiting ? ' hidden' : '') . '>' . $state['card'] . '</div>'
                . '<script defer src="' . $script . '" data-order="' . $state['order'] . '" data-csrf="' . $csrf . '"></script>';
        } catch (Throwable $e) {
            error_log('H07: ошибка подготовки рекомендации');
            return '';
        }
    }

    /** Клиент не может назначить вариант или сообщить о скачивании. */
    public static function interaction(PDO $pdo, int $userId, int $orderId, string $action): array
    {
        try {
            if ($orderId > 0 && in_array($action, ['check', 'shown', 'clicked'], true)) {
                $state = self::state($pdo, $userId, $orderId, $action === 'check');
                if ($state && $action === 'check') {
                    return ['success' => true, 'started' => $state['started'], 'card' => $state['card']];
                }
                if ($state && $state['card'] !== '') {
                    EmailGrowthExperiment::event($pdo, 7, $userId, $action, $orderId);
                    return ['success' => true];
                }
            }
        } catch (Throwable $e) {
            error_log('H07: ошибка проверки действия');
        }
        return ['success' => false];
    }
}
