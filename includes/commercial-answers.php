<?php
declare(strict_types=1);

if (php_sapi_name() !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(403);
    die('CLI only');
}

require_once __DIR__ . '/installment-helper.php';
require_once __DIR__ . '/competition-presentation.php';

function commercialSubscriptionOnly(PDO $db): bool
{
    require_once __DIR__ . '/../classes/PricingMode.php';
    require_once __DIR__ . '/../classes/SubscriptionService.php';
    return PricingMode::isSubscriptionOnly() || (!empty($_SESSION['user_id'])
        && (new SubscriptionService($db))->coversCertificates((int)$_SESSION['user_id']));
}

/** У одинаковой цены нет предлога «от». У пустой выдачи нет цены. */
function commercialPriceLabel(array $summary): string
{
    if (empty($summary['count']) || $summary['min'] === null || $summary['max'] === null) {
        return '';
    }
    return ($summary['min'] < $summary['max'] ? 'от ' : '') . formatRub((float)$summary['min']);
}

function competitionPaymentText(array $summary, bool $subscriptionOnly): string
{
    if (empty($summary['count'])) return '';
    if ($subscriptionOnly) {
        return 'Диплом оформляется по подписке без поштучной оплаты.';
    }
    $label = commercialPriceLabel($summary);
    return $label === '' ? '' : $label . ' за индивидуальное участие.';
}

/** Общие вопросы о процессе участия. Формулировки в карточках учитывают роль участника. */
function competitionCatalogFaq(string $intro, string $paymentText, bool $subscriptionOnly, bool $teacher): array
{
    $items = [
        ['q' => 'Кто участвует и кто оформляет заявку?', 'a' => htmlspecialchars($intro, ENT_QUOTES, 'UTF-8')],
        ['q' => 'Сколько стоит участие в конкурсе?', 'a' => $paymentText !== '' ? $paymentText . ' Проверьте условия в форме оформления.' : 'Сейчас в подборке нет доступной цены. Посмотрите условия в карточке конкретного конкурса.'],
        ['q' => 'Нужно ли загружать работу?', 'a' => competitionProcessText()],
        ['q' => 'Как получить диплом?', 'a' => competitionDiplomaAvailabilityText()],
    ];
    if (!$subscriptionOnly && $paymentText !== '') {
        $items[] = ['q' => 'Как действуют акция «2+1» и скидка для группы?', 'a' => htmlspecialchars(competitionDiscountText(), ENT_QUOTES, 'UTF-8')];
    }
    if ($teacher) {
        $items[] = ['q' => 'Подходит ли диплом для аттестации?', 'a' => competitionPortfolioText(['pedagogi'])];
    }
    $items[] = ['q' => 'Где узнать сведения об организаторе?', 'a' => 'Посмотрите <a href="/svedeniya/dokumenty/">документы и реквизиты организации</a> и <a href="/oferta-meropriyatiya/#refund">условия возврата</a>.'];
    return $items;
}

/** Приоритетные ответы каталога учитывают тот же вариант цены, что и карточка. */
function courseSelectionFacts(array $courses, string $variant): array
{
    require_once __DIR__ . '/../classes/CoursePriceAB.php';
    $hours = [];
    $prices = [];
    foreach ($courses as $course) {
        if ((int)$course['hours'] > 0) $hours[] = (int)$course['hours'];
        if ($course['price'] !== null) {
            $prices[] = CoursePriceAB::getAdjustedPrice((float)$course['price'], $variant, $course['program_type']);
        }
    }
    $hoursText = '';
    if ($hours) {
        $hoursText = min($hours) === max($hours) ? min($hours) . ' ч.' : min($hours) . '–' . max($hours) . ' ч.';
    }
    return [
        'hours' => $hoursText,
        'price' => $prices ? commercialPriceLabel(['count' => count($prices), 'min' => min($prices), 'max' => max($prices)]) : '',
    ];
}

function courseStartAnswer(): string
{
    require_once __DIR__ . '/../classes/Course.php';
    return Course::ACCESS_AFTER_PAYMENT_TEXT . ' Дата начала зависит от порядка зачисления.';
}

function courseDocumentSamples(string $programType): string
{
    $links = [];
    if ($programType !== 'pp') {
        $links[] = '<a href="/assets/images/certificates/course-certificate-sample.webp">Образец удостоверения о повышении квалификации</a>';
    }
    if ($programType !== 'kpk') {
        $links[] = '<a href="/assets/images/diplom-perepodgotovki.jpg">Образец диплома о профессиональной переподготовке</a>';
    }
    return implode(' · ', $links);
}

function courseSelectionFaq(array $facts, string $programType): array
{
    $items = [];
    if ($programType === 'all') {
        $items[] = [
            'q' => 'Что выбрать — повышение квалификации или переподготовку?',
            'a' => 'Для освоения методики в своей специальности выберите <a href="/kursy/povyshenie-kvalifikatsii/">повышение квалификации</a>. Для нового вида работы рассмотрите <a href="/kursy/perepodgotovka/">переподготовку</a>. До записи проверьте требования к исходному образованию и содержанию программы.',
        ];
        $items[] = ['q' => 'Какой документ я получу?', 'a' => 'После успешного завершения курса повышения квалификации вы получите удостоверение, после профессиональной переподготовки — диплом.'];
    }
    if ($facts['hours'] !== '') {
        $items[] = ['q' => 'Сколько часов длится обучение?', 'a' => 'Объём программ в этой подборке — ' . $facts['hours'] . ' Календарный срок и расписание уточните по выбранной программе.'];
    }
    if ($facts['price'] !== '') {
        $items[] = ['q' => 'Сколько стоит обучение?', 'a' => 'Стоимость курса в этой подборке — ' . $facts['price'] . '. Перед записью сравните учебные модули, часы и итоговую стоимость в карточках.'];
    }
    $items[] = ['q' => 'Где посмотреть образец документа?', 'a' => courseDocumentSamples($programType)];
    $items[] = ['q' => 'Когда откроется доступ к курсу?', 'a' => courseStartAnswer()];
    $items[] = ['q' => 'Как проверить, подходит ли курс для аттестации?', 'a' => 'Сопоставьте программу, часы и итоговый документ с требованиями вашей организации и комиссии. Перед подачей заявки запросите учебный план у методиста.'];
    return $items;
}
