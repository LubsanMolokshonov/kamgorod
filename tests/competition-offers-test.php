<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/regulations-content.php';
require_once __DIR__ . '/../includes/olympiad-terms.php';
require_once __DIR__ . '/../classes/OlympiadPageContent.php';
require_once __DIR__ . '/../includes/faq-helper.php';
require_once __DIR__ . '/../includes/faq-pool-helper.php';

$check = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$competition = ['id'=>1, 'title'=>'Эскиз', 'target_participants'=>'Школьники', 'price'=>359];
foreach ([[false, false, '359 ₽'], [false, true, 'по подписке'], [true, false, 'входит в вашу подписку']] as [$covered, $only, $label]) {
    $subscription = $covered || $only;
    $offer = documentOfferLabel(359, $covered, $only);
    $check($offer === $label, 'Неверная стоимость диплома');
    $terms = $subscription ? 'Диплом ' . $offer . '.' : 'Индивидуальное участие — ' . $offer . '.';
    $faq = competitionFaq($competition, [], ['shkolnikam'], $terms, $subscription);
    $copy = generateRegulationsContent($competition, [], $subscription ? $terms : null);
    foreach ([$copy, implode(' ', array_column($faq, 'a'))] as $text) {
        $check(str_contains($text, $offer), 'Нет условий конкурса');
        $check(str_contains($text, '2+1') === !$subscription, 'Неверно указана акция');
        $check(str_contains($text, '₽') === !$subscription, 'Посторонняя цена конкурса');
    }
    $terms = olympiadDiplomaTerms(359, $covered, $only);
    $check(str_contains($terms, '1–3 место') && str_contains($terms, $label), 'Условия диплома олимпиады');
    $check(str_contains(olympiadDiplomaTerms(359, $covered, $only, true), 'от 359 ₽') === !$subscription, 'Минимальная цена');
    foreach ([false, true] as $cart) {
        $cta = olympiadDiplomaCta(359, $covered, $only, $cart);
        $check(str_contains($cta, $subscription ? 'по подписке' : '359 ₽'), 'Кнопка оформления');
    }
    $catalog = olympiadFaqWithTerms(buildLandingFaq(olympiadsLandingFaqPool(), 'test', ['count'=>3], 5), $terms);
    $check(str_contains($catalog[0]['a'], $terms), 'Нет условий в FAQ каталога');
    for ($id = 1; $id <= 30; $id++) {
        $items = olympiadFaqWithTerms(OlympiadPageContent::buildFaq(['id'=>$id, 'title'=>'Проба']), $terms);
        $schema = buildFaqJsonLd($items);
        $check(count($schema['mainEntity']) === 10, 'Число вопросов на карточке');
        foreach ($items as $i => $item) {
            $check($schema['mainEntity'][$i]['acceptedAnswer']['text'] === $item['a'], 'Расхождение HTML и JSON-LD');
            if (str_starts_with($item['key'], 'payment_')) {
                $check(str_contains($item['a'], $terms), 'В FAQ осталась старая цена');
            }
        }
    }
}
echo "OK: условия конкурсов, олимпиад и подписки.\n";
