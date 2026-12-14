<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/../classes/PricingMode.php';
require_once __DIR__ . '/material-tracking.php';

/** Условия показа. Списание определяет UserTokens::charge(), способ пополнения — PricingMode. */
function materialAccessTerms(PDO $db): array
{
    $userId = (int)($_SESSION['user_id'] ?? 0);
    $unlimited = $userId > 0 && isUnlimitedMaterialUser($db, $userId);
    $subscriptionOnly = PricingMode::isSubscriptionOnly();

    return [
        'unlimited' => $unlimited,
        'subscriptionOnly' => $subscriptionOnly,
        'download' => $unlimited
            ? 'Скачивайте файлы без списания токенов.'
            : 'Для скачивания нужны токены.' . ($subscriptionOnly ? ' Пополнение доступно по подписке.' : ''),
        'balanceAction' => $subscriptionOnly ? 'Смотреть тарифы' : 'Пополнить',
    ];
}

function materialCostLabel(int $cost, bool $unlimited): string
{
    if ($cost <= 0) return 'Бесплатно';
    return $unlimited ? 'Без списания' : $cost . ' токенов';
}

function materialAdaptationTerms(int $cost, bool $unlimited): string
{
    return $unlimited ? 'Вы можете адаптировать текст без списания токенов.' : 'Одна адаптация стоит ' . $cost . ' токенов.';
}
