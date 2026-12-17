<?php
declare(strict_types=1);

/** H05. Вход только из обработчика новой оплаты после выдачи документов. */
final class EmailGrowthH05
{
    private const PAID_ITEM = 'oi.price > 0 AND oi.is_free_promotion = 0 AND oi.covered_by_subscription = 0';
    private const NET_PAYMENT = "o.payment_status IN ('succeeded','refunded') AND o.paid_at IS NOT NULL
        AND o.final_amount > COALESCE(rt.refunded_amount, CASE WHEN o.payment_status='refunded' THEN o.final_amount ELSE 0 END)";

    // У многих КПК есть только роль «учитель» или «воспитатель». В таком случае
    // требуем одну и ту же фразу в двух названиях и общий уровень образования.
    private const TOPICS = [
        'functional' => ['Функциональная грамотность', 'функциональн(?:ая|ой|ую) грамотност[ьи]'],
        'finance' => ['Финансовая грамотность', 'финансов(?:ая|ой|ую) грамотност[ьи]'],
        'science' => ['Естественнонаучная грамотность', 'естественнонаучн(?:ая|ой|ую) грамотност[ьи]'],
        'project' => ['Проектная деятельность', 'проектн(?:ая|ой|ую) деятельност[ьи]'],
        'patriotic' => ['Патриотическое воспитание', 'патриотическ(?:ое|ого|ому|ом) воспитани[еяию]'],
        'labor' => ['Трудовое воспитание', 'трудов(?:ое|ого|ому|ом) воспитани[еяию]'],
        'triz' => ['ТРИЗ', 'триз'],
        'stem' => ['STEM-образование', 'stem[- ]образовани[еяию]'],
        'speech' => ['Коррекция речевых нарушений', 'коррекци[ияю] речевых нарушений'],
        'autism' => ['Расстройства аутистического спектра', 'расстройств[ао]? аутистического спектра'],
        'vocational' => ['Ранняя профориентация', 'ранн(?:яя|ей|юю) профориентаци[яию]'],
    ];

    public static function enabled(): bool
    {
        if (!class_exists(EmailGrowthExperiment::class, false)) {
            if (!is_file(__DIR__ . '/EmailGrowthExperiment.php')) {
                return false;
            }
            require_once __DIR__ . '/EmailGrowthExperiment.php';
        }
        return EmailGrowthExperiment::enabled(5);
    }

    public static function onPaid(PDO $pdo, int $userId, int $orderId): void
    {
        try {
            if ($userId <= 0 || $orderId <= 0 || !self::enabled() || $pdo->inTransaction()
                || EmailGrowthExperiment::assigned($pdo, 5, $userId) !== null
                || self::firstOrder($pdo, $userId) !== $orderId) {
                return;
            }
            // Сохраняем в знаменателе и тех, для кого нет тематической программы.
            if (EmailGrowthExperiment::variant($pdo, 5, $userId, $orderId) !== 'B'
                || !self::replacesCollections($pdo, $userId, $orderId)) {
                return;
            }
            $course = self::matchCourse($pdo, $userId, $orderId);
            if (!$course) {
                EmailGrowthExperiment::event($pdo, 5, $userId, 'skipped', $orderId);
                return;
            }
            $sql = 'INSERT INTO email_growth_h05_offers (user_id, order_id, item_id, course_id, match_key)
                    VALUES (?, ?, ?, ?, ?)' . ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
                    ? ' ON CONFLICT DO NOTHING' : ' ON DUPLICATE KEY UPDATE user_id=user_id');
            $pdo->prepare($sql)->execute([$userId, $orderId, $course['item_id'], $course['id'], $course['match_key']]);
        } catch (Throwable $e) {
            error_log('H05: не удалось подготовить предложение после оплаты');
        }
    }

    /** Убираем обе общие подборки только из писем исходного заказа B, даже без совпадения. */
    public static function replacesCollections(PDO $pdo, int $userId, int $orderId): bool
    {
        try {
            if ($userId <= 0 || $orderId <= 0 || !self::enabled()
                || EmailGrowthExperiment::assigned($pdo, 5, $userId) !== 'B') {
                return false;
            }
            $stmt = $pdo->prepare("SELECT 1 FROM email_growth_assignments a
                JOIN orders o ON o.id=a.entity_id AND o.user_id=a.user_id
                WHERE a.hypothesis=5 AND a.variant='B' AND a.user_id=? AND a.entity_id=?");
            $stmt->execute([$userId, $orderId]);
            return (bool)$stmt->fetchColumn();
        } catch (Throwable $e) {
            error_log('H05: не удалось проверить назначение для письма');
            return false;
        }
    }

    /** После canAccessPurchaseResource и readfile. Не меняем доступ и не открываем сессию заново. */
    public static function onDownload(PDO $pdo, string $type, int $id, int|false $bytes): void
    {
        try {
            $column = [
                'registration' => 'registration_id', 'olympiad_reg' => 'olympiad_registration_id',
                'publication_cert' => 'certificate_id', 'webinar_cert' => 'webinar_certificate_id',
            ][$type] ?? null;
            if (!$column || $id <= 0 || !$bytes || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || !self::enabled()) {
                return;
            }
            $userId = (int)($_SESSION['verified_account_id'] ?? $_SESSION['guest_resources'][$type][$id] ?? 0);
            if ($userId <= 0 || EmailGrowthExperiment::assigned($pdo, 5, $userId) === null) {
                return;
            }
            $stmt = $pdo->prepare("SELECT a.entity_id FROM email_growth_assignments a
                JOIN orders o ON o.id=a.entity_id AND o.user_id=a.user_id
                JOIN order_items oi ON oi.order_id=o.id
                WHERE a.hypothesis=5 AND a.user_id=? AND oi.$column=? AND " . self::PAID_ITEM);
            $stmt->execute([$userId, $id]);
            $orderId = (int)$stmt->fetchColumn();
            if ($orderId > 0) {
                EmailGrowthExperiment::event($pdo, 5, $userId, 'downloaded', $orderId);
            }
        } catch (Throwable $e) {
            error_log('H05: не удалось учесть выдачу PDF');
        }
    }

    public static function render(PDO $pdo, int $userId, string $surface, ?int $orderId): string
    {
        if ($surface !== 'cabinet' || $orderId !== null || $userId <= 0) {
            return '';
        }
        try {
            $course = self::currentOffer($pdo, $userId, null);
            if (!$course) {
                return '';
            }
            $title = htmlspecialchars($course['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $topic = htmlspecialchars($course['topic'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $hours = (int)$course['hours'];
            $href = '/kursy/' . $course['slug'] . '/?utm_source=cabinet&amp;utm_medium=site&amp;utm_campaign=h05';
            $request = self::mailButton($pdo, $userId, $course['order_id']);
            $html = <<<HTML
                <aside class="h05-course" aria-label="Повышение квалификации"
                       style="margin:20px 0;padding:20px;border:1px solid #d5e4dc;border-radius:16px;background:#f6faf8;color:#193e35">
                    <p style="margin:0 0 8px">По теме «{$topic}» есть курс на {$hours} ч.</p>
                    <strong style="display:block;margin-bottom:12px;overflow-wrap:anywhere">{$title}</strong>
                    <a href="{$href}" style="color:#07614e;text-decoration:underline">Посмотреть программу</a>
                    {$request}
                </aside>
                HTML;
            // Два одновременных открытия кабинета не должны повторять карточку.
            $stmt = $pdo->prepare('UPDATE email_growth_h05_offers SET shown_at=?
                WHERE user_id=? AND order_id=? AND shown_at IS NULL');
            $stmt->execute([gmdate('Y-m-d H:i:s'), $userId, $course['order_id']]);
            if ($stmt->rowCount() !== 1) {
                return '';
            }
            EmailGrowthExperiment::event($pdo, 5, $userId, 'shown', $course['order_id']);
            return $html;
        } catch (Throwable $e) {
            error_log('H05: не удалось показать карточку');
            return '';
        }
    }

    private static function mailButton(PDO $pdo, int $userId, int $orderId): string
    {
        try {
            require_once __DIR__ . '/EmailGrowthH05Mail.php';
            if (!EmailGrowthH05Mail::canRequest($pdo, $userId, $orderId)) {
                return '';
            }
            require_once __DIR__ . '/../includes/session.php';
            $csrf = htmlspecialchars(generateCSRFToken(), ENT_QUOTES, 'UTF-8');
            return <<<HTML
                <div style="margin-top:12px">
                    <button type="button" hidden data-order="{$orderId}" data-csrf="{$csrf}"
                        style="min-height:44px;padding:8px 12px;color:#fff;background:#07614e;border:0;border-radius:8px;cursor:pointer">
                        Прислать ссылку на почту аккаунта
                    </button>
                    <p role="status" hidden style="margin:6px 0 0">Одно письмо на вторые сутки после оплаты документа.</p>
                </div>
                <script>
                (() => {
                    const box = document.currentScript.previousElementSibling;
                    const button = box.querySelector('button');
                    const status = box.querySelector('[role="status"]');
                    button.hidden = status.hidden = false;
                    button.addEventListener('click', async () => {
                        button.disabled = true;
                        try {
                            const response = await fetch('/ajax/email-growth-h05.php', {
                                method: 'POST',
                                body: new URLSearchParams({order_id: button.dataset.order, csrf_token: button.dataset.csrf})
                            });
                            if (!response.ok || !(await response.json()).success) throw new Error();
                            button.hidden = true;
                            status.textContent = 'Запрос принят. Письмо запланировано на вторые сутки после оплаты.';
                        } catch {
                            status.textContent = 'Не удалось подтвердить запрос. Программу можно открыть по ссылке выше.';
                            button.disabled = false;
                        }
                    });
                })();
                </script>
                HTML;
        } catch (Throwable $e) {
            error_log('H05: не удалось проверить доступность письма');
            return '';
        }
    }

    /** В кабинете заказ берём из назначения, для письма дополнительно сверяем с очередью. */
    public static function currentOffer(PDO $pdo, int $userId, ?int $orderId): ?array
    {
        if (!self::enabled() || EmailGrowthExperiment::assigned($pdo, 5, $userId) !== 'B') {
            return null;
        }
        $stmt = $pdo->prepare("SELECT q.* FROM email_growth_h05_offers q
            JOIN email_growth_assignments a ON a.user_id=q.user_id AND a.entity_id=q.order_id
            WHERE a.hypothesis=5 AND a.variant='B' AND a.user_id=? AND a.assigned_at>?"
            . ($orderId === null ? ' AND q.shown_at IS NULL' : ''));
        $stmt->execute([$userId, gmdate('Y-m-d H:i:s', time() - 30 * 86400)]);
        $offer = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$offer || ($orderId !== null && (int)$offer['order_id'] !== $orderId)
            || self::firstOrder($pdo, $userId) !== (int)$offer['order_id']) {
            return null;
        }
        return self::matchCourse($pdo, $userId, (int)$offer['order_id'], $offer);
    }

    private static function firstOrder(PDO $pdo, int $userId): int
    {
        $stmt = $pdo->prepare("SELECT o.id FROM orders o
            LEFT JOIN yookassa_refund_totals rt ON rt.payment_id=o.yookassa_payment_id
            JOIN order_items oi ON oi.order_id=o.id
            LEFT JOIN registrations r ON r.id=oi.registration_id AND r.status IN ('paid','diploma_ready')
            LEFT JOIN olympiad_registrations ol ON ol.id=oi.olympiad_registration_id AND ol.status IN ('paid','diploma_ready')
            LEFT JOIN webinar_certificates w ON w.id=oi.webinar_certificate_id AND w.status IN ('paid','ready')
            LEFT JOIN publication_certificates p ON p.id=oi.certificate_id AND p.status IN ('paid','ready')
            WHERE o.user_id=? AND o.final_amount>0 AND " . self::NET_PAYMENT . ' AND ' . self::PAID_ITEM . '
              AND (r.user_id=o.user_id OR ol.user_id=o.user_id OR w.user_id=o.user_id OR p.user_id=o.user_id)
            ORDER BY o.paid_at, o.id LIMIT 1');
        $stmt->execute([$userId]);
        return (int)$stmt->fetchColumn();
    }

    private static function hasKpk(PDO $pdo, int $userId): bool
    {
        // Учитываем и заявки в работе менеджера, в том числе гостевые, и фактическую оплату.
        $stmt = $pdo->prepare("SELECT 1 FROM course_enrollments ce
            JOIN courses c ON c.id=ce.course_id AND c.program_type='kpk'
            JOIN users u ON u.id=?
            WHERE ce.status<>'cancelled' AND (ce.user_id=u.id OR ce.email=u.email)
            UNION ALL
            SELECT 1 FROM orders o
            LEFT JOIN yookassa_refund_totals rt ON rt.payment_id=o.yookassa_payment_id
            JOIN order_items oi ON oi.order_id=o.id
            JOIN course_enrollments ce ON ce.id=oi.course_enrollment_id
            JOIN courses c ON c.id=ce.course_id AND c.program_type='kpk'
            WHERE o.user_id=? AND " . self::NET_PAYMENT . ' LIMIT 1');
        $stmt->execute([$userId, $userId]);
        return (bool)$stmt->fetchColumn();
    }

    /** Названия работ служат только для сравнения. В карточку и письмо они не попадают. */
    private static function documents(PDO $pdo, int $userId, int $orderId): array
    {
        $parts = [];
        // Только фиксированные имена таблиц и полей, значения заказа передаём параметрами.
        foreach ([
            'competition' => ['registrations', 'registration_id', "COALESCE(NULLIF(TRIM(r.work_title),''), t.title)",
                "JOIN diplomas d ON d.registration_id=r.id AND d.recipient_type='participant'
                    AND d.pdf_path<>'' AND r.status IN ('paid','diploma_ready')"],
            'olympiad' => ['olympiad_registrations', 'olympiad_registration_id', "COALESCE(NULLIF(TRIM(t.subject),''), t.title)",
                "JOIN olympiad_diplomas d ON d.olympiad_registration_id=r.id AND d.recipient_type='participant'
                    AND d.pdf_path<>'' AND r.status IN ('paid','diploma_ready')"],
            'webinar' => ['webinar_certificates', 'webinar_certificate_id', 't.title', "AND r.status='ready' AND r.pdf_path<>''"],
            'publication' => ['publication_certificates', 'certificate_id', 't.title',
                "AND r.status='ready' AND r.pdf_path<>'' AND t.user_id=r.user_id AND t.status='published'"],
        ] as $kind => [$table, $column, $title, $issued]) {
            $parts[] = "SELECT oi.id AS item_id, $title AS topic, s.id AS spec_id, s.name, a.audience_type_id
                FROM items oi JOIN $table r ON r.id=oi.$column AND r.user_id=oi.owner_id
                JOIN {$kind}s t ON t.id=r.{$kind}_id $issued
                LEFT JOIN {$kind}_specializations x ON x.{$kind}_id=t.id
                LEFT JOIN audience_specializations s ON s.id=x.specialization_id AND s.is_active=1
                    AND s.specialization_type='subject'
                LEFT JOIN {$kind}_audience_types a ON a.{$kind}_id=t.id";
        }
        $stmt = $pdo->prepare('WITH items AS (SELECT oi.*, o.user_id AS owner_id
            FROM order_items oi JOIN orders o ON o.id=oi.order_id
            WHERE o.id=? AND o.user_id=? AND ' . self::PAID_ITEM . ') '
            . implode(' UNION ALL ', $parts) . ' ORDER BY item_id');
        $stmt->execute([$orderId, $userId]);
        $docs = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int)$row['item_id'];
            $docs[$id] ??= ['subjects' => [], 'levels' => [], 'topics' => self::topics($row['topic'])];
            if ($row['spec_id'] && trim($row['name']) !== '') {
                $docs[$id]['subjects'][$row['spec_id']] = trim($row['name']);
            }
            if ($row['audience_type_id']) {
                $docs[$id]['levels'][$row['audience_type_id']] = true;
            }
        }
        return array_filter($docs, static fn(array $doc) =>
            count($doc['subjects']) === 1 || ($doc['topics'] && $doc['levels']));
    }

    private static function topics(string $title): array
    {
        $topics = [];
        foreach (self::TOPICS as $code => [$name, $pattern]) {
            if (preg_match('~\b' . $pattern . '\b~iu', $title)) {
                $topics[$code] = $name;
            }
        }
        return $topics;
    }

    private static function matchCourse(PDO $pdo, int $userId, int $orderId, ?array $fixed = null): ?array
    {
        $docs = self::documents($pdo, $userId, $orderId);
        if (!$docs || self::hasKpk($pdo, $userId)) {
            return null;
        }
        // На входе ограничиваем каталог предметами и уровнями выданных документов.
        // При повторной проверке замена закреплённой программы недопустима.
        $where = [];
        $params = [];
        if ($fixed) {
            $where[] = 'c.id=?';
            $params[] = $fixed['course_id'];
        } else {
            $subjects = $levels = [];
            foreach ($docs as $doc) {
                if (count($doc['subjects']) === 1) {
                    $subjects += $doc['subjects'];
                }
                if ($doc['topics']) {
                    $levels += $doc['levels'];
                }
            }
            foreach (['cs.specialization_id' => $subjects, 'ca.audience_type_id' => $levels] as $column => $ids) {
                if ($ids) {
                    $where[] = $column . ' IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
                    array_push($params, ...array_keys($ids));
                }
            }
        }
        $stmt = $pdo->prepare("SELECT c.id, c.title, c.slug, c.hours, cs.specialization_id, ca.audience_type_id
            FROM courses c
            LEFT JOIN course_specializations cs ON cs.course_id=c.id
            LEFT JOIN course_audience_types ca ON ca.course_id=c.id
            WHERE c.is_active=1 AND c.program_type='kpk' AND c.price>0 AND c.hours>0 AND TRIM(c.title)<>''"
            . ' AND (' . implode(' OR ', $where) . ') ORDER BY c.display_order, c.id, cs.specialization_id, ca.audience_type_id');
        $stmt->execute($params);
        $topics = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $course) {
            if (!preg_match('/^[a-z0-9-]+$/D', $course['slug'])) {
                continue;
            }
            foreach ($docs as $itemId => $doc) {
                if ($fixed && $itemId !== (int)$fixed['item_id']) {
                    continue;
                }
                $spec = $course['specialization_id'];
                if (count($doc['subjects']) === 1 && isset($doc['subjects'][$spec])) {
                    $key = 'subject-' . $spec;
                    $topic = $doc['subjects'][$spec];
                } elseif (isset($doc['levels'][$course['audience_type_id']])) {
                    $topics[$course['id']] ??= self::topics($course['title']);
                    $same = array_intersect_key($doc['topics'], $topics[$course['id']]);
                    if (count($same) !== 1) {
                        continue;
                    }
                    $key = array_key_first($same);
                    $topic = $same[$key];
                } else {
                    continue;
                }
                if (!$fixed || $key === $fixed['match_key']) {
                    return $course + ['item_id' => $itemId, 'order_id' => $orderId, 'match_key' => $key, 'topic' => $topic];
                }
            }
        }
        return null;
    }
}
