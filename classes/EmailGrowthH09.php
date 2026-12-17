<?php
declare(strict_types=1);

if (is_file(__DIR__ . '/EmailGrowthExperiment.php')) {
    require_once __DIR__ . '/EmailGrowthExperiment.php';
}

/** Переход от первой успешной сдачи теста видеолекции к сертификату. */
final class EmailGrowthH09
{
    private static function enabled(): bool
    {
        return class_exists(EmailGrowthExperiment::class, false) && EmailGrowthExperiment::enabled(9);
    }

    /** Сервисное действие вместо повторного оформления, в том числе при выключенном опыте. */
    public static function existingAction(PDO $db, array $registration, array|false|null $certificate): ?array
    {
        if (!$certificate) return null;
        $userId = (int)$registration['user_id'];
        $id = (int)$certificate['id'];
        $login = '/vhod/?return=' . rawurlencode('/kabinet/videolektsiya/' . (int)$registration['id'] . '/#lecture-certificate');
        if (in_array($certificate['status'], ['paid', 'ready'], true)) {
            $canDownload = (int)$certificate['user_id'] === $userId && canAccessPurchaseResource($db, 'webinar_cert', $id, $userId);
            return [
                'title' => $certificate['status'] === 'ready' ? 'Сертификат готов!' : 'Сертификат оплачен',
                'url' => $canDownload ? '/ajax/download-webinar-certificate.php?id=' . $id : $login,
                'label' => $canDownload ? 'Скачать сертификат' : 'Войти для скачивания',
            ];
        }

        $stmt = $db->prepare(
            "SELECT o.id, o.payment_status FROM order_items i JOIN orders o ON o.id=i.order_id
             WHERE i.webinar_certificate_id=? AND o.user_id=? AND o.payment_status IN ('pending','processing','succeeded')
             ORDER BY (o.payment_status='succeeded') DESC, o.id DESC LIMIT 1"
        );
        $stmt->execute([$id, $userId]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!empty($certificate['issued_at']) || ($order['payment_status'] ?? null) === 'succeeded') {
            return ['title' => 'Сертификат уже оформлялся', 'url' => '/kabinet?tab=events', 'label' => 'Проверить в кабинете'];
        }
        if (!$order) return null;
        $canOpen = canAccessPurchaseResource($db, 'order', (int)$order['id'], $userId);
        return [
            'title' => 'Сертификат уже в заказе',
            'url' => $canOpen ? '/pages/cart.php' : $login,
            'label' => $canOpen ? 'Проверить заказ' : 'Войти для проверки заказа',
        ];
    }

    /** Вызывается только после сохранения успешной попытки и проверки доступа к регистрации. */
    public static function afterPass(PDO $db, int $registrationId, int $userId, int $resultId): ?string
    {
        try {
            if (!self::enabled() || $resultId <= 0 || $userId <= 0
                || self::firstPass($db, $registrationId, $userId) !== $resultId) {
                return null;
            }
            $variant = EmailGrowthExperiment::variant($db, 9, $userId, $registrationId);
            if ($variant !== null) {
                // Группа общая для пользователя. Старые лекции и автозачёт не открывают этот сценарий.
                $_SESSION['email_growth_h09'][$registrationId] = $userId;
                EmailGrowthExperiment::event($db, 9, $userId, 'completed', $registrationId);
            }
            return $variant;
        } catch (Throwable $e) {
            error_log('H09: не удалось учесть сдачу теста');
            return null;
        }
    }

    private static function firstPass(PDO $db, int $registrationId, int $userId): int
    {
        $stmt = $db->prepare(
            "SELECT q.id FROM webinar_quiz_results q
             JOIN webinar_registrations r ON r.id=q.registration_id AND r.user_id=q.user_id AND r.webinar_id=q.webinar_id
             JOIN webinars w ON w.id=r.webinar_id AND w.status='videolecture'
             LEFT JOIN webinar_certificates c ON c.registration_id=r.id
             WHERE r.id=? AND r.user_id=? AND r.status='registered' AND q.passed=1
               AND (c.id IS NULL OR (c.status='pending' AND c.user_id=r.user_id AND c.webinar_id=w.id
                    AND c.issued_at IS NULL AND NOT EXISTS (
                       SELECT 1 FROM order_items i JOIN orders o ON o.id=i.order_id
                       WHERE i.webinar_certificate_id=c.id AND o.payment_status IN ('pending','processing','succeeded')
                    )))
             ORDER BY q.id LIMIT 1"
        );
        $stmt->execute([$registrationId, $userId]);
        return (int)$stmt->fetchColumn();
    }

    /** Обе страницы уже проверили регистрацию, тип мероприятия и успешный тест. */
    public static function screen(PDO $db, array $registration, array|false|null $certificate): ?array
    {
        $id = (int)$registration['id'];
        $userId = (int)$registration['user_id'];
        try {
            if (($_SESSION['email_growth_h09'][$id] ?? null) !== $userId || !self::enabled()
                || ($certificate && ($certificate['status'] !== 'pending' || !empty($certificate['issued_at'])))
                || !self::firstPass($db, $id, $userId)) {
                return null;
            }
            $variant = EmailGrowthExperiment::assigned($db, 9, $userId);
            if ($variant !== 'B') {
                return $variant === 'A' ? ['variant' => 'A'] : null;
            }

            $accountId = verifiedAccountId($db);
            $draft = $certificate && canAccessPurchaseResource($db, 'webinar_cert', (int)$certificate['id'], $userId)
                ? $certificate : [];
            $name = trim((string)($draft['full_name'] ?? $registration['full_name'] ?? ''));
            if ($name === '' && $accountId === $userId) {
                $profile = $db->prepare('SELECT full_name FROM users WHERE id=?');
                $profile->execute([$userId]);
                $name = trim((string)$profile->fetchColumn());
            }
            return [
                'variant' => 'B',
                'full_name' => $name,
                'hours' => (int)($certificate['hours'] ?? $registration['certificate_hours'] ?? 2),
                'fields' => array_intersect_key($draft, array_flip(['organization', 'city', 'position'])),
                'offer' => self::offer($db, $accountId, $registration, $certificate ?: []),
            ];
        } catch (Throwable $e) {
            error_log('H09: не удалось подготовить условия сертификата');
            return null;
        }
    }

    private static function offer(PDO $db, ?int $accountId, array $registration, array $certificate): string
    {
        require_once __DIR__ . '/../includes/document-terms.php';
        if ((new SubscriptionService($db))->coversCertificates($accountId)) {
            return 'Входит в вашу подписку · 0 ₽';
        }
        if (PricingMode::isSubscriptionOnly()) {
            return 'Сертификат доступен только по подписке';
        }

        require_once __DIR__ . '/../includes/cart-quote.php';
        require_once __DIR__ . '/CartPaymentRetry.php';
        refreshCheckoutCart($accountId);
        $items = CartPaymentRetry::unreservedItems(loadCartDocuments($db, $accountId), CartPaymentRetry::openOrders($db, $accountId));
        $userId = (int)$registration['user_id'];
        $certId = (int)($certificate['id'] ?? 0);
        // У гостей заказы разделены по владельцу. Уже добавленный черновик учитываем ровно один раз.
        $items = array_values(array_filter($items, static fn(array $item): bool =>
            (int)$item['raw_data']['user_id'] === $userId
            && !($item['type'] === 'webinar_certificate' && (int)$item['id'] === $certId)
        ));
        $before = quoteCart($db, $items, $accountId);
        $items[] = [
            'type' => 'webinar_certificate', 'id' => $certId, 'is_free' => false,
            'price' => (float)($certificate ? ($certificate['price'] ?? 200) : ($registration['certificate_price'] ?? 200)),
            'raw_data' => ['user_id' => $userId],
        ];
        $after = quoteCart($db, $items, $accountId);
        return 'Доплата за сертификат · ' . groupFormatMoney($after['total'] - $before['total']) . ' ₽';
    }

    /** Только сигналы экрана и формы. Оплата и выдача проверяются по заказу и документу. */
    public static function record(PDO $db, int $registrationId, string $event): bool
    {
        $userId = $_SESSION['email_growth_h09'][$registrationId] ?? 0;
        if (!$userId || !in_array($event, ['shown', 'clicked', 'submitted', 'failed'], true)
            || !self::enabled() || !canAccessPurchaseResource($db, 'webinar_registration', $registrationId, $userId)
            || !self::firstPass($db, $registrationId, $userId)
            || !EmailGrowthExperiment::assigned($db, 9, $userId)) {
            return false;
        }
        EmailGrowthExperiment::event($db, 9, $userId, $event, $registrationId);
        return true;
    }
}
