<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

// Только SQLite в памяти, без конфигурации сайта, платежей и отправок.
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/WebinarQuiz.php';
require_once __DIR__ . '/../classes/EmailGrowthH09.php';

function checkH09(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

session_start();
$_SESSION = ['account_auth_version' => 2, 'cart_db_loaded' => 1];
unset($_ENV['EMAIL_GROWTH_EXPERIMENTS']);
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->sqliteCreateFunction('NOW', static fn() => '2026-12-17 00:00:00');
$db->exec(<<<'SQL'
CREATE TABLE email_growth_assignments(hypothesis INTEGER, user_id INTEGER, variant, entity_id INTEGER, assigned_at, PRIMARY KEY(hypothesis,user_id));
CREATE TABLE email_growth_events(hypothesis INTEGER, user_id INTEGER, event_name, entity_id INTEGER, occurred_at, PRIMARY KEY(hypothesis,user_id,event_name,entity_id));
CREATE TABLE users(id INTEGER PRIMARY KEY, full_name, has_lifetime_discount, individual_cart_discount, individual_course_discount);
CREATE TABLE webinars(id INTEGER PRIMARY KEY, status, title, slug, scheduled_at, duration_minutes, speaker_id);
CREATE TABLE speakers(id, full_name, position, organization);
CREATE TABLE webinar_registrations(id INTEGER PRIMARY KEY, user_id INTEGER, webinar_id INTEGER, status);
CREATE TABLE webinar_quiz_questions(id INTEGER PRIMARY KEY, webinar_id INTEGER, question_text, options, correct_option_index, display_order);
CREATE TABLE webinar_quiz_results(id INTEGER PRIMARY KEY, webinar_id INTEGER, user_id INTEGER, registration_id INTEGER, score,
    total_questions, passed INTEGER, answers, completed_at DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE webinar_certificates(id INTEGER PRIMARY KEY, registration_id INTEGER, user_id INTEGER, webinar_id INTEGER,
    status, issued_at, price, hours, full_name);
CREATE TABLE orders(id INTEGER PRIMARY KEY, user_id INTEGER, order_number, final_amount, payment_status, subscription_plan_id);
CREATE TABLE order_items(order_id, webinar_certificate_id INTEGER, registration_id, certificate_id, olympiad_registration_id, course_enrollment_id);
CREATE TABLE cart_items(user_id INTEGER, item_type, item_id, reserved_in_order_id);
CREATE TABLE registrations(id, user_id, status);
CREATE TABLE publication_certificates(id, user_id, status, publication_id);
CREATE TABLE publications(id, user_id, status);
CREATE TABLE olympiad_registrations(id, user_id, status);
CREATE TABLE email_campaign_discounts(id, user_id INTEGER, campaign_code, rate, expires_at, used_in_order_id);
CREATE TABLE user_subscriptions(id, user_id INTEGER, status, plan_id, started_at, expires_at);
CREATE TABLE subscription_plans(id, slug, name, monthly_generation_tokens, course_discount_percent, includes_ai_bot);
INSERT INTO users VALUES (1,'Профиль A',0,NULL,NULL),(2,'Профиль Б',0,NULL,NULL);
INSERT INTO webinars(id,status,title) VALUES(10,'videolecture','Тема'),(11,'live','Эфир');
INSERT INTO webinar_registrations VALUES(101,1,10,'registered'),(102,2,10,'registered'),
    (103,2,11,'registered'),(104,2,10,'cancelled'),(105,2,10,'registered'),(106,2,10,'registered');
INSERT INTO webinar_quiz_questions(id,webinar_id,correct_option_index) VALUES (1,10,1),(2,10,1),(3,10,1),(4,10,1),(5,10,1);
INSERT INTO webinar_quiz_results(webinar_id,user_id,registration_id,passed,answers)
    VALUES(11,2,103,1,'{}'),(10,2,104,1,'{}'),(10,2,105,1,'{}'),(10,2,106,1,'{}');
SQL);

$quiz = new WebinarQuiz($db);
$submit = static fn(int $id, int $correct) => $quiz->submitQuiz([
    'webinar_id' => 10, 'registration_id' => $id, 'user_id' => $id - 100,
    'answers' => array_fill(1, $correct, 1) + array_fill(1, 5, 0)
]);
$registration = ['id' => 102, 'user_id' => 2, 'full_name' => 'Тест <b> & "имя"', 'certificate_price' => '287.50', 'certificate_hours' => 4];
checkH09(EmailGrowthH09::afterPass($db, 105, 2, 3) === null, 'Включено по умолчанию');
checkH09(!$db->query('SELECT COUNT(*) FROM email_growth_assignments')->fetchColumn(), 'Назначение при выключенном H09');
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '9';
checkH09(EmailGrowthH09::afterPass($db, 103, 2, 1) === null, 'Живой вебинар');
checkH09(EmailGrowthH09::afterPass($db, 104, 2, 2) === null, 'Отменённая регистрация');
$fail = $submit(102, 3);
checkH09(!$fail['passed'] && EmailGrowthH09::afterPass($db, 102, 2, $fail['result_id']) === null, 'Неуспешный тест');

// Эти два синтетических пользователя получают разные группы по хешу общего API.
foreach ([1 => 'A', 2 => 'B'] as $user => $variant) {
    $id = 100 + $user;
    $_SESSION['user_id'] = $_SESSION['verified_account_id'] = $user;
    $result = $submit($id, 4);
    checkH09($result['passed'] && EmailGrowthH09::afterPass($db, $id, $user, $result['result_id']) === $variant, "Назначение $variant");
    $view = EmailGrowthH09::screen($db, ['id' => $id, 'user_id' => $user] + $registration, false);
    checkH09($view['variant'] === $variant && ($variant === 'B') === isset($view['offer']), "Показ $variant");
    checkH09(EmailGrowthH09::afterPass($db, $id, $user, $submit($id, 5)['result_id']) === null, 'Повторный вход в когорту');
    checkH09(EmailGrowthH09::record($db, $id, 'shown') && EmailGrowthH09::record($db, $id, 'shown'), 'Показ');
}
checkH09($db->query('SELECT entity_id FROM email_growth_assignments WHERE hypothesis=9 ORDER BY user_id')
    ->fetchAll(PDO::FETCH_COLUMN) === [101, 102], 'Объект первого входа');
checkH09($db->query('SELECT COUNT(*) FROM email_growth_events')->fetchColumn() === 4, 'Дубли или вымышленные клики');
checkH09(!EmailGrowthH09::record($db, 101, 'clicked') && !EmailGrowthH09::record($db, 102, 'paid'), 'Чужое или запрещённое событие');
checkH09(EmailGrowthH09::screen($db, ['id' => 105] + $registration, false) === null, 'Старая лекция или автозачёт');
foreach (['clicked','failed','submitted'] as $event) checkH09(EmailGrowthH09::record($db, 102, $event), $event);

$h09 = $view;
$registrationId = 102;
$webinar = ['title' => 'Тема <script>'];
$quizResult = $quiz->getResultByRegistration($registrationId);
ob_start();
include __DIR__ . '/../includes/email-growth-h09-result.php';
$html = ob_get_clean();
checkH09(substr_count($html, '<a ') === 1 && str_contains($html, 'webinar-certificate.php?registration_id=102')
    && str_contains($html, '287,50 ₽') && str_contains($html, '4 ч.') && str_contains($html, '&lt;b&gt;')
    && !str_contains($html, '<script>'), 'Данные, цена, экранирование и единственный переход');

$screen = static fn($cert = false) => EmailGrowthH09::screen($db, $registration, $cert);
$db->exec("UPDATE users SET has_lifetime_discount=1 WHERE id=2");
checkH09(str_ends_with($screen()['offer'], '215,62 ₽'), 'Скидка и округление');
$db->exec("UPDATE users SET has_lifetime_discount=0 WHERE id=2;
    INSERT INTO email_campaign_discounts VALUES(1,2,'test',0.10,'2027-01-01',NULL)");
checkH09(str_ends_with($screen()['offer'], '258,75 ₽'), 'Скидка рассылки');
$db->exec("DELETE FROM email_campaign_discounts;
    INSERT INTO webinar_certificates VALUES(7,102,2,10,'pending',NULL,180,3,'Черновик');
    INSERT INTO cart_items VALUES(2,'webinar_cert',7,NULL)");
$draft = $db->query('SELECT * FROM webinar_certificates WHERE id=7')->fetch(PDO::FETCH_ASSOC);
checkH09(EmailGrowthH09::existingAction($db, $registration, $draft) === null, 'Черновик можно продолжить');
$view = $screen($draft);
checkH09($view['hours'] === 3 && $view['full_name'] === 'Черновик' && str_ends_with($view['offer'], '180 ₽'), 'Цена и данные черновика');
$db->exec("INSERT INTO webinar_certificates VALUES(8,108,2,10,'pending',NULL,200,2,'А'),(9,109,2,10,'pending',NULL,300,2,'Б');
    INSERT INTO cart_items VALUES(2,'webinar_cert',8,NULL),(2,'webinar_cert',9,NULL)");
checkH09(str_ends_with($screen($draft)['offer'], '· 0 ₽'), 'Третий документ по акции');
checkH09($db->query('SELECT COUNT(*) FROM cart_items')->fetchColumn() === 3, 'Показ изменил корзину');
$db->exec("INSERT INTO subscription_plans(id) VALUES(1);
    INSERT INTO user_subscriptions VALUES(1,2,'active',1,NULL,'2027-01-01')");
SubscriptionService::clearCache();
checkH09($screen($draft)['offer'] === 'Входит в вашу подписку · 0 ₽', 'Подписка');
unset($_SESSION['user_id'], $_SESSION['verified_account_id']);
grantGuestResource('webinar_registration', 102, 2);
$view = $screen($draft);
checkH09(str_ends_with($view['offer'], '180 ₽') && $view['full_name'] === $registration['full_name'], 'Гость получил подписку или данные черновика');
define('PRICING_AB_ACTIVE', true);
$_GET['pm'] = 'B';
checkH09($screen($draft)['offer'] === 'Сертификат доступен только по подписке', 'Только подписка');

$db->exec("INSERT INTO orders(id,user_id,payment_status) VALUES(20,2,'processing');
    INSERT INTO order_items(order_id,webinar_certificate_id) VALUES(20,7)");
checkH09($screen($draft) === null, 'Незавершённый платёж');
checkH09(str_starts_with(EmailGrowthH09::existingAction($db, $registration, $draft)['url'], '/vhod/'), 'Заказ другого браузера');
grantGuestOrder(20, 2);
checkH09(EmailGrowthH09::existingAction($db, $registration, $draft)['url'] === '/pages/cart.php', 'Продолжение заказа');
$db->exec("UPDATE orders SET payment_status='succeeded'");
checkH09(EmailGrowthH09::existingAction($db, $registration, $draft)['url'] === '/kabinet?tab=events', 'Заказ уже оплачен');
$db->exec("UPDATE orders SET payment_status='failed'");
foreach (['ready', 'paid'] as $status) {
    $db->prepare('UPDATE webinar_certificates SET status=? WHERE id=7')->execute([$status]);
    $db->exec("UPDATE webinar_certificates SET registration_id=106 WHERE id=7");
    checkH09(EmailGrowthH09::afterPass($db, 106, 2, 4) === null, "Назначение для $status");
    $db->exec("UPDATE webinar_certificates SET registration_id=102 WHERE id=7");
    checkH09($screen($draft) === null && !EmailGrowthH09::record($db, 102, 'clicked'), "Выдача в другой вкладке ($status)");
    $document = ['status' => $status] + $draft;
    checkH09(str_starts_with(EmailGrowthH09::existingAction($db, $registration, $document)['url'], '/vhod/'), 'Нет прав на PDF');
    grantGuestResource('webinar_cert', 7, 2);
    checkH09(EmailGrowthH09::existingAction($db, $registration, $document)['url'] === '/ajax/download-webinar-certificate.php?id=7',
        "Скачивание $status");
    unset($_SESSION['guest_resources']['webinar_cert']);
}
$db->exec("UPDATE webinar_certificates SET status='pending', issued_at=CURRENT_TIMESTAMP WHERE id=7");
checkH09($screen($draft) === null, 'Документ с отметкой о выдаче');
checkH09(EmailGrowthH09::existingAction($db, $registration, ['issued_at' => '2026-12-17'] + $draft)['url'] === '/kabinet?tab=events',
    'Ранее выданный документ без текущего права на скачивание');
$db->exec('UPDATE webinar_certificates SET issued_at=NULL WHERE id=7');
unset($_ENV['EMAIL_GROWTH_EXPERIMENTS']);
checkH09($screen($draft) === null && !EmailGrowthH09::record($db, 102, 'shown'), 'Откат');
session_abort();
echo "H09 OK\n";
