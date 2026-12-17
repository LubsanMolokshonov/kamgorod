<?php
declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die('CLI only');
}

require_once __DIR__ . '/../classes/CatalogListing.php';
require_once __DIR__ . '/../includes/commercial-answers.php';
require_once __DIR__ . '/../includes/faq-helper.php';
require_once __DIR__ . '/../includes/cart-quote.php';
require_once __DIR__ . '/../includes/regulations-content.php';

define('GROUP_DISCOUNT_TIERS', '[{"min":2,"max":10,"percent":5}]');

function checkCommercial(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$db = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec('CREATE TABLE competitions (id INTEGER PRIMARY KEY, title TEXT, category TEXT, is_active INTEGER, redirect_to_slug TEXT, price NUMERIC)');
$insert = $db->prepare('INSERT INTO competitions (category, is_active, redirect_to_slug, price) VALUES (?, ?, ?, ?)');
for ($i = 0; $i < 360; ++$i) {
    $insert->execute(['teacher', 1, $i % 2 ? '' : null, 149]);
}
$insert->execute(['teacher', 0, null, 149]);
$insert->execute(['teacher', 1, 'other', 149]);

$db->exec("CREATE TABLE registrations (id INTEGER PRIMARY KEY, competition_id INTEGER, nomination TEXT, status TEXT, user_id INTEGER, group_batch_id TEXT);
    INSERT INTO registrations VALUES (1,1,'Тест','pending',7,NULL),(2,2,'Тест','pending',7,NULL),(3,3,'Тест','pending',7,NULL);
    CREATE TABLE participant_groups (id TEXT, discount_percent INTEGER);
    INSERT INTO participant_groups VALUES ('group',10);
    CREATE TABLE orders (id INTEGER PRIMARY KEY, final_amount NUMERIC);
    INSERT INTO orders VALUES (1,149);
    CREATE TABLE order_items (order_id INTEGER, registration_id INTEGER, price NUMERIC);
    INSERT INTO order_items VALUES (1,1,149);");
initSession();
$_SESSION['cart'] = [1];
$quote = static fn() => quoteCart($db, loadCartDocuments($db, 7), null);
$previous = $quote();
checkCommercial($previous['total'] === 149.0, 'Исходная цена в корзине');
$history = file_get_contents(__DIR__ . '/../database/migrations/210_competition_price_history.sql');
$db->exec(preg_replace('/ ENGINE=InnoDB[^;]+;/', ';', $history));
$migration = file_get_contents(__DIR__ . '/../database/migrations/211_competition_price_169.sql');
checkCommercial($db->exec($migration) === 360, 'Обновлены только активные конкурсы без переадресации');
checkCommercial((int)$db->query('SELECT COUNT(*) FROM competitions WHERE price=149')->fetchColumn() === 2, 'Изменена скрытая карточка');
checkCommercial((int)$db->query('SELECT final_amount FROM orders')->fetchColumn() === 149
    && (int)$db->query('SELECT price FROM order_items')->fetchColumn() === 149, 'Затронута история заказа');
$current = $quote();
checkCommercial($current['total'] === 149.0 && $current['revision'] === $previous['revision'], 'Старая заявка изменила цену');
$db->exec("INSERT INTO registrations VALUES (4,1,'Тест','pending',7,NULL),(5,2,'Тест','pending',7,NULL),(6,3,'Тест','pending',7,NULL)");
$_SESSION['cart'] = [4];
checkCommercial($quote()['total'] === 169.0, 'Цена новой заявки');
$_SESSION['cart'] = [1,4];
checkCommercial($quote()['total'] === 318.0, 'Цена старой и новой заявки вместе');
$_SESSION['cart'] = [4,5,6];
checkCommercial($quote()['total'] === 338.0, 'Акция 2+1 при цене 169 ₽');
$_SESSION['cart'] = [4,5];
$db->exec("UPDATE registrations SET group_batch_id='group' WHERE id IN (4,5)");
checkCommercial($quote()['total'] === 304.0, 'Группа из двух участников со скидкой 10%');
session_abort();

$db->exec('CREATE TABLE competition_catalog_facts (competition_id INTEGER)');
$sample = ['id'=>1, 'title'=>'Конкурс', 'target_participants'=>'Педагоги', 'nomination_options'=>'[]', 'price'=>169];
foreach ([false, true] as $subscribed) {
    $terms = $subscribed ? 'Диплом входит в вашу подписку.' : null;
    $conditions = generateRegulationsContent($sample, [], $terms);
    checkCommercial(str_contains($conditions, '169 ₽') === !$subscribed, 'Неверная стоимость в условиях оформления');
    checkCommercial(str_contains($conditions, '2+1') === !$subscribed, 'Условия акции не соответствуют варианту оплаты');
    checkCommercial(str_contains(buildRegulationsPdfHtml($sample, $terms), $conditions), 'Условия в PDF отличаются от карточки');
}

$catalog = new CatalogListing($db, 'konkursy');
$summary = $catalog->priceSummary();
checkCommercial($summary === ['count' => 360, 'min' => 169.0, 'max' => 169.0], 'В выборку попали скрытые или перенаправленные конкурсы');
$payment = competitionPaymentText($summary, false);
checkCommercial($payment === '169 ₽ за индивидуальное участие.', 'Предлог «от» у единственной цены');
$faq = competitionCatalogFaq(competitionCatalogIntro('pedagogi'), $payment, false, true);
ob_start();
renderFaqList($faq);
$html = ob_get_clean();
$json = buildFaqJsonLd($faq);
checkCommercial(substr_count($html, 'itemprop="acceptedAnswer"') === count($json['mainEntity']), 'Неверное количество ответов');
foreach ($json['mainEntity'] as $entry) {
    checkCommercial(str_contains($html, $entry['name']) && str_contains($html, $entry['acceptedAnswer']['text']), 'Содержимое FAQ не совпадает с JSON-LD');
}
checkCommercial(str_contains($html, $payment) && str_contains($html, '2+1') && str_contains($html, '5%'), 'Условия оплаты или скидки отсутствуют');
$subscriberFaq = competitionCatalogFaq(competitionCatalogIntro('pedagogi'), competitionPaymentText($summary, true), true, true);
$subscriberText = implode(' ', array_column($subscriberFaq, 'a'));
checkCommercial(str_contains($subscriberText, 'по подписке') && !str_contains($subscriberText, '₽') && !str_contains($subscriberText, '2+1'), 'Для подписки показаны условия разовой оплаты');

$insert->execute(['school', 1, null, 125.5]);
checkCommercial($db->exec($migration) === 0, 'Повторный запуск затронул специальную цену');
checkCommercial(commercialPriceLabel($catalog->priceSummary()) === 'от 125,50 ₽', 'Не обновился минимум каталога');
$teachers = new CatalogListing($db, 'konkursy', ['category' => 'teacher']);
checkCommercial(commercialPriceLabel($teachers->priceSummary()) === '169 ₽', 'В подборке чужая цена');
$empty = new CatalogListing($db, 'konkursy', ['category' => 'empty']);
checkCommercial(competitionPaymentText($empty->priceSummary(), false) === '', 'Подставлена цена в пустую подборку');

$db->exec("CREATE TABLE olympiads (id INTEGER, is_active INTEGER, diploma_price NUMERIC)");
$db->exec("INSERT INTO olympiads VALUES (1, 1, 250), (2, 0, 100)");
checkCommercial(commercialPriceLabel((new CatalogListing($db, 'olimpiady'))->priceSummary()) === '250 ₽', 'Цена диплома олимпиады');
$db->exec("CREATE TABLE speakers (id INTEGER)");
$db->exec("CREATE TABLE webinars (id INTEGER, is_active INTEGER, speaker_id INTEGER, status TEXT, certificate_price NUMERIC)");
$db->exec("INSERT INTO webinars VALUES (1, 1, NULL, 'live', 300), (2, 1, NULL, 'cancelled', 150)");
checkCommercial(commercialPriceLabel((new CatalogListing($db, 'vebinary'))->priceSummary()) === '300 ₽', 'Цена сертификата вебинара');

$db->exec("CREATE TABLE courses (id INTEGER, is_active INTEGER, program_type TEXT, hours INTEGER, price NUMERIC)");
$db->exec("INSERT INTO courses VALUES (1, 1, 'kpk', 36, 2000), (2, 1, 'kpk', 72, 3000), (3, 1, 'pp', 500, 4000), (4, 0, 'kpk', 12, 800)");
$programs = (new CatalogListing($db, 'kursy', ['program_type' => 'kpk']))->courseMetadata();
checkCommercial(courseSelectionFacts($programs, 'B') === ['hours' => '36–72 ч.', 'price' => 'от 1 000 ₽'], 'Объём КПК или цена по варианту B');
checkCommercial(courseSelectionFacts([], 'A') === ['hours' => '', 'price' => ''], 'В пустой подборке указаны часы или цена');
echo "Проверки коммерческих ответов пройдены.\n";
