<?php
declare(strict_types=1);

/** После выдачи документа проверяем интерес к новой специальности в кабинете. */
final class EmailGrowthH13
{
    private static function enabled(): bool
    {
        if (!class_exists(EmailGrowthExperiment::class, false)) {
            if (!is_file(__DIR__ . '/EmailGrowthExperiment.php')) {
                return false;
            }
            require_once __DIR__ . '/EmailGrowthExperiment.php';
        }
        return EmailGrowthExperiment::enabled(13);
    }

    /** До назначения берём последнюю подходящую покупку, затем только исходный заказ. */
    private static function documentOrder(PDO $pdo, int $userId): ?array
    {
        // Выдача документов записывает paid_at по московскому времени PHP.
        $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Moscow'));
        $stmt = $pdo->prepare(
            "SELECT o.id, o.paid_at, a.variant
               FROM orders o
               JOIN order_items oi ON oi.order_id = o.id
               LEFT JOIN email_growth_assignments a ON a.hypothesis = 13 AND a.user_id = o.user_id
               LEFT JOIN yookassa_refund_totals rt ON rt.payment_id = o.yookassa_payment_id
               LEFT JOIN registrations r ON r.id = oi.registration_id AND r.user_id = o.user_id
               LEFT JOIN olympiad_registrations olr ON olr.id = oi.olympiad_registration_id AND olr.user_id = o.user_id
               LEFT JOIN webinar_certificates wc ON wc.id = oi.webinar_certificate_id AND wc.user_id = o.user_id
               LEFT JOIN publication_certificates pc ON pc.id = oi.certificate_id AND pc.user_id = o.user_id
              WHERE o.user_id = ? AND (a.entity_id IS NULL OR a.entity_id = o.id)
                AND o.payment_status = 'succeeded' AND o.final_amount > 0
                AND o.subscription_plan_id IS NULL AND TRIM(o.yookassa_payment_id) <> ''
                AND o.paid_at > ? AND o.paid_at <= ?
                AND COALESCE(rt.refunded_amount, 0) = 0
                AND oi.price > 0 AND oi.is_free_promotion = 0 AND oi.covered_by_subscription = 0
                AND (r.status = 'diploma_ready' OR olr.status = 'diploma_ready'
                     OR wc.status = 'ready' OR pc.status = 'ready')
                AND NOT EXISTS (
                    SELECT 1 FROM course_enrollments ce JOIN courses c ON c.id = ce.course_id
                     WHERE ce.user_id = o.user_id AND c.program_type = 'pp' AND ce.status <> 'cancelled'
                )
              ORDER BY o.paid_at DESC, o.id DESC LIMIT 1"
        );
        $stmt->execute([$userId, $now->modify('-30 days')->format('Y-m-d H:i:s'), $now->format('Y-m-d H:i:s')]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);
        // Сначала даём отработать карточкам документа и рекомендации на вторые сутки.
        if (!$order || (EmailGrowthExperiment::live()
            && $order['paid_at'] > $now->modify('-48 hours')->format('Y-m-d H:i:s'))) {
            return null;
        }
        return $order;
    }

    /** Авторизацию вкладки проверяет кабинет. На экране оплаты H13 не участвует. */
    public static function render(PDO $pdo, int $userId, string $surface, ?int $orderId): string
    {
        if ($surface !== 'cabinet' || $orderId !== null || $userId <= 0
            || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            return '';
        }
        try {
            if (!self::enabled()) {
                return '';
            }
            $order = self::documentOrder($pdo, $userId);
            $anchor = (int)($order['id'] ?? 0);
            if ($anchor <= 0) {
                return '';
            }
            if (EmailGrowthExperiment::live()) {
                $seen = $pdo->prepare("SELECT 1 FROM email_growth_events WHERE hypothesis=13
                    AND user_id=? AND event_name='shown' AND entity_id=?");
                $seen->execute([$userId, $anchor]);
                if ($seen->fetchColumn()) {
                    return '';
                }
            }
            $variant = isset($order['variant']) ? EmailGrowthExperiment::assigned($pdo, 13, $userId)
                : EmailGrowthExperiment::variant($pdo, 13, $userId, $anchor);
            if ($variant !== 'B') {
                return '';
            }
            require_once __DIR__ . '/../includes/session.php';
            $csrf = htmlspecialchars(generateCSRFToken(), ENT_QUOTES, 'UTF-8');
            return <<<HTML
<div id="growth-h13" hidden data-order="{$anchor}" data-csrf="{$csrf}"
     style="margin:16px 0;padding:16px;border:1px solid #e5e7eb;border-radius:12px;line-height:1.5">
  <button type="button" style="border:0;padding:0;min-height:44px;background:none;color:#3730a3;font:inherit;text-align:left;text-decoration:underline;cursor:pointer">Хочу освоить новую специальность</button>
  <div role="status" style="font-size:14px;color:#4b5563">Узнайте, с чего начать. Заявка не отправится.</div>
</div>
<script>
(() => {
    const box = document.getElementById('growth-h13');
    const button = box.querySelector('button');
    const status = box.querySelector('[role="status"]');
    function record(event) {
        return fetch('/ajax/email-growth-h13.php', {
            method: 'POST', keepalive: true,
            body: new URLSearchParams({event, order_id: box.dataset.order, csrf_token: box.dataset.csrf})
        });
    }
    button.addEventListener('click', async () => {
        button.disabled = true;
        try {
            const response = await record('started');
            const data = await response.json();
            if (!response.ok || !data.success) throw new Error();
            const link = document.createElement('a');
            link.href = data.url;
            link.textContent = data.label;
            link.addEventListener('click', () => record('clicked').catch(() => {}));
            status.textContent = data.message;
            button.replaceWith(link);
            link.focus();
        } catch {
            status.textContent = 'Не удалось загрузить подсказку. Обновите страницу и попробуйте ещё раз.';
            button.disabled = false;
        }
    });
    box.hidden = false;
    if ('IntersectionObserver' in window) {
        const observer = new IntersectionObserver(([entry]) => {
            if (entry.intersectionRatio < 0.5 || document.hidden) return;
            observer.disconnect();
            document.removeEventListener('visibilitychange', observe);
            record('shown').catch(() => {});
        }, {threshold: 0.5});
        function observe() {
            observer.disconnect();
            if (!document.hidden) observer.observe(button);
        }
        document.addEventListener('visibilitychange', observe);
        observe();
    }
})();
</script>
HTML;
        } catch (Throwable $e) {
            error_log('H13: ошибка подготовки блока в кабинете');
            return '';
        }
    }

    /** Действия существующей группы B. Ни назначений, ни заявок из POST. */
    public static function respond(PDO $pdo): ?array
    {
        try {
            $event = $_POST['event'] ?? null;
            $orderId = filter_var($_POST['order_id'] ?? null, FILTER_VALIDATE_INT);
            $csrf = $_POST['csrf_token'] ?? null;
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || $orderId <= 0
                || !in_array($event, ['shown', 'started', 'clicked'], true)
                || !is_string($csrf) || !self::enabled()) {
                return null;
            }
            require_once __DIR__ . '/../includes/session.php';
            $userId = verifiedAccountId($pdo);
            if (!$userId || !validateCSRFToken($csrf)
                || EmailGrowthExperiment::assigned($pdo, 13, $userId) !== 'B'
                || (int)(self::documentOrder($pdo, $userId)['id'] ?? 0) !== $orderId) {
                return null;
            }
            if ($event === 'clicked') {
                $stmt = $pdo->prepare(
                    "SELECT 1 FROM email_growth_events WHERE hypothesis = 13 AND user_id = ?
                        AND entity_id = ? AND event_name = 'started'"
                );
                $stmt->execute([$userId, $orderId]);
                if (!$stmt->fetchColumn()) {
                    return null;
                }
            }
            if ($event === 'started') {
                // Нажатие также подтверждает показ, даже если запрос наблюдателя ещё в пути.
                EmailGrowthExperiment::event($pdo, 13, $userId, 'shown', $orderId);
            }
            EmailGrowthExperiment::event($pdo, 13, $userId, $event, $orderId);
            if ($event !== 'started') {
                return ['success' => true];
            }
            return [
                'success' => true,
                'url' => '/kursy/perepodgotovka/',
                'label' => 'Перейти за консультацией по переподготовке',
                'message' => 'Вверху страницы с программами нажмите «Получить консультацию». Там можно оставить номер для звонка и обсудить выбор специальности.',
            ];
        } catch (Throwable $e) {
            error_log('H13: ошибка обработки действия в кабинете');
            return null;
        }
    }
}
