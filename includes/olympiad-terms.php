<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(403);
    exit;
}
require_once __DIR__ . '/document-terms.php';

/** Условия диплома не относятся к прохождению самого теста. */
function olympiadDiplomaTerms(float $price, bool $covered, bool $subscriptionOnly, bool $minimum = false): string
{
    $offer = documentOfferLabel($price, $covered, $subscriptionOnly);
    if ($covered) return 'Диплом за 1–3 место ' . $offer . '.';
    if ($subscriptionOnly) return 'Диплом за 1–3 место можно оформить по подписке.';
    return 'Диплом за 1–3 место — ' . ($minimum ? 'от ' : '') . $offer . '.';
}

function olympiadDiplomaCta(float $price, bool $covered, bool $subscriptionOnly, bool $cart = false): string
{
    if ($covered || $subscriptionOnly) return 'Оформить диплом по подписке';
    return ($cart ? 'Добавить диплом в корзину за ' : 'Оформить диплом за ') . documentOfferLabel($price, false, false);
}

/** На карточке сохраняем десять вопросов, в каталоге добавляем вопрос об условиях. */
function olympiadFaqWithTerms(array $items, string $terms): array
{
    $answer = 'Тест и результат бесплатны. ' . $terms . ' Оформление диплома добровольное.';
    $hasPayment = false;
    foreach ($items as &$item) {
        $key = $item['key'] ?? '';
        if ($key === 'diploma_available') {
            $item['a'] = 'После теста участник, занявший 1–3 место, может по желанию оформить именной электронный диплом.';
        } elseif (str_starts_with($key, 'payment_')) {
            $hasPayment = true;
            $item['a'] = $answer;
            if ($key === 'payment_methods') {
                $item['q'] = 'Как оформить диплом?';
                $item['a'] = $terms . ' Откройте страницу результата и проверьте данные участника перед оформлением.';
            } elseif ($key === 'payment_diploma') {
                $item['q'] = 'Обязательно ли оформлять диплом?';
                $item['a'] = 'Нет, тест и результат бесплатны. ' . $terms;
            }
        }
    }
    unset($item);
    if (!$hasPayment) {
        array_unshift($items, [
            'q' => 'Сколько стоят тест и диплом?',
            'a' => $answer,
        ]);
    }
    return $items;
}
