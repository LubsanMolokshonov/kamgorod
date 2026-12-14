<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/group-pricing.php';
require_once __DIR__ . '/../classes/PricingMode.php';
require_once __DIR__ . '/../classes/SubscriptionService.php';

/** Условия для показа. Окончательный расчёт остаётся за корзиной. */
function documentOfferLabel(float $price, bool $covered, bool $subscriptionOnly): string
{
    if ($covered) return 'входит в вашу подписку';
    if ($subscriptionOnly) return 'по подписке';
    return groupFormatMoney($price) . ' ₽';
}

function currentDocumentOffer(PDO $db, float $price): string
{
    $userId = (int)($_SESSION['user_id'] ?? 0);
    $covered = $userId > 0 && (new SubscriptionService($db))->coversCertificates($userId);
    return documentOfferLabel($price, $covered, PricingMode::isSubscriptionOnly());
}

function documentTermsLabel(string $name, string $offer): string
{
    return $name . ($offer === 'входит в вашу подписку' ? ' ' : ' — ') . $offer;
}

function publicationTerms(string $offer): string
{
    return 'Размещение в журнале бесплатно. ' . documentTermsLabel('Свидетельство', $offer) . '. Документ оформляется отдельно по желанию.';
}
