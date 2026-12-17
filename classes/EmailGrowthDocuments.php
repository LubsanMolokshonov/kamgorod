<?php
declare(strict_types=1);

require_once __DIR__ . '/EmailGrowthExperiment.php';

/** Одна рекомендация на покупателя. Вариант не влияет на выдачу оплаченных файлов. */
final class EmailGrowthDocuments
{
    private const MODULES = [
        5 => EmailGrowthH05::class,
        7 => EmailGrowthH07::class,
        13 => EmailGrowthH13::class,
        16 => EmailGrowthH16::class,
        18 => EmailGrowthH18::class,
    ];

    /** Только после фиксации успешной оплаты. Не зависим от возврата покупателя из банка. */
    public static function onPaid(PDO $pdo, array $order, array $items): void
    {
        $userId = (int)($order['user_id'] ?? 0);
        $orderId = (int)($order['id'] ?? 0);
        if ($userId <= 0 || $orderId <= 0 || !self::hasPaidDocument($order, $items)) {
            return;
        }
        foreach ([5, 7] as $number) {
            try {
                if ($module = self::activeModule($number)) {
                    $module::onPaid($pdo, $userId, $orderId);
                }
            } catch (Throwable $e) {
                error_log("EmailGrowthDocuments: ошибка назначения H$number после оплаты");
            }
        }
    }

    public static function cabinet(PDO $pdo, ?int $accountId): string
    {
        return $accountId > 0 ? self::render($pdo, $accountId, 'cabinet', null) : '';
    }

    public static function success(PDO $pdo, ?int $accountId, array $order): string
    {
        if (!$accountId || $accountId !== (int)($order['user_id'] ?? 0)
            || ($order['payment_status'] ?? null) !== 'succeeded' || (int)($order['id'] ?? 0) <= 0
            || !self::hasPaidDocument($order, $order['items'] ?? [])) {
            return '';
        }
        return self::render($pdo, $accountId, 'success', (int)$order['id']);
    }

    private static function hasPaidDocument(array $order, array $items): bool
    {
        if ((float)($order['final_amount'] ?? 0) <= 0) {
            return false;
        }
        foreach ($items as $item) {
            if (!empty($item['is_free_promotion']) || !empty($item['covered_by_subscription'])
                || (float)($item['price'] ?? 0) <= 0) {
                continue;
            }
            if (!empty($item['registration_id']) || !empty($item['olympiad_registration_id'])
                || !empty($item['webinar_certificate_id']) || !empty($item['certificate_id'])) {
                return true;
            }
        }
        return false;
    }

    private static function render(PDO $pdo, int $userId, string $surface, ?int $orderId): string
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET'
            || str_contains(strtolower($_SERVER['HTTP_SEC_PURPOSE'] ?? $_SERVER['HTTP_PURPOSE'] ?? ''), 'prefetch')) {
            return '';
        }
        // Если выдача PDF ещё не началась, сохраняем наблюдатель только для
        // пустой страницы. Иначе он мог бы добавить ещё одну карточку по AJAX.
        $watcher = '';
        foreach ([7, 16, 5, 18, 13] as $number) {
            try {
                $module = self::activeModule($number);
                if (!$module) {
                    continue;
                }
                $waiting = false;
                $html = $number === 7
                    ? $module::render($pdo, $userId, $surface, $orderId, $waiting)
                    : $module::render($pdo, $userId, $surface, $orderId);
                if ($waiting) {
                    $watcher = $html;
                } elseif ($html !== '') {
                    return $html;
                }
            } catch (Throwable $e) {
                error_log("EmailGrowthDocuments: ошибка показа H$number");
            }
        }
        return $watcher;
    }

    private static function activeModule(int $number): ?string
    {
        if (!EmailGrowthExperiment::enabled($number)) {
            return null;
        }
        $class = self::MODULES[$number];
        if (!class_exists($class, false)) {
            $path = __DIR__ . '/' . $class . '.php';
            if (!is_file($path)) {
                return null;
            }
            require_once $path;
        }
        return $class;
    }
}
