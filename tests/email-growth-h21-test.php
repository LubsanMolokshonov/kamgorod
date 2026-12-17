<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/../classes/EmailGrowthH21.php';
require_once __DIR__ . '/../includes/group-pricing.php';

function h21Check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
}

function h21Html(array $h21View, array $result): string
{
    $csrfToken = 'test';
    $placementLabel = '1 место';
    ob_start();
    require __DIR__ . '/../includes/olympiad-diploma-h21.php';
    return ob_get_clean();
}

session_start(['use_cookies' => 0, 'cache_limiter' => '']);
$_SESSION = [
    'user_id' => 7, 'verified_account_id' => 7, 'account_auth_version' => 2,
    'csrf_token' => 'test', 'cart_db_loaded' => 1,
];
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->sqliteCreateFunction('NOW', static fn() => gmdate('Y-m-d H:i:s'));
$db->exec(<<<'SQL'
    CREATE TABLE email_growth_assignments (
        hypothesis INTEGER, user_id INTEGER, variant TEXT, entity_id INTEGER, assigned_at TEXT,
        PRIMARY KEY(hypothesis, user_id));
    CREATE TABLE email_growth_events (
        hypothesis INTEGER, user_id INTEGER, event_name TEXT, entity_id INTEGER, occurred_at TEXT,
        PRIMARY KEY(hypothesis, user_id, event_name, entity_id));
    CREATE TABLE subscription_plans (id INTEGER, slug TEXT, name TEXT, monthly_generation_tokens INTEGER,
        course_discount_percent INTEGER, includes_ai_bot INTEGER);
    INSERT INTO subscription_plans(id) VALUES (1);
    CREATE TABLE user_subscriptions (id INTEGER, user_id INTEGER, plan_id INTEGER, status TEXT, started_at TEXT, expires_at TEXT);
    CREATE TABLE olympiad_registrations (id INTEGER PRIMARY KEY, user_id INTEGER, olympiad_result_id INTEGER,
        olympiad_id INTEGER, group_batch_id INTEGER, status TEXT, participant_name TEXT, organization TEXT,
        city TEXT, participation_date TEXT, competition_type TEXT, diploma_template_id INTEGER,
        has_supervisor INTEGER, supervisor_name TEXT, placement TEXT DEFAULT '1');
    CREATE TABLE cart_items (item_id INTEGER, user_id INTEGER, item_type TEXT, reserved_in_order_id INTEGER);
    CREATE TABLE dismissed_pending_items (user_id INTEGER, item_type TEXT, item_id INTEGER);
    CREATE TABLE orders (id INTEGER, user_id INTEGER, order_number TEXT, payment_status TEXT,
        final_amount NUMERIC, subscription_plan_id INTEGER, yookassa_payment_id TEXT);
    CREATE TABLE order_items (order_id INTEGER, olympiad_registration_id INTEGER, price NUMERIC,
        is_free_promotion INTEGER DEFAULT 0, covered_by_subscription INTEGER DEFAULT 0);
    SQL);

$result = ['id' => 44, 'user_id' => 7, 'olympiad_id' => 9, 'placement' => '1', 'olympiad_title' => 'Тест <1>'];
$view = static fn(float $price = 199, bool $subscriptionOnly = false) =>
    EmailGrowthH21::view($db, $result, $price, $subscriptionOnly, true);
$record = static fn(array $post) => EmailGrowthH21::record($db, $result, 199, false, $post);
$count = static fn() => (int)$db->query('SELECT COUNT(*) FROM email_growth_assignments')->fetchColumn();
$events = static fn() => $db->query('SELECT event_name FROM email_growth_events ORDER BY event_name')->fetchAll(PDO::FETCH_COLUMN);

unset($_ENV['EMAIL_GROWTH_EXPERIMENTS']);
h21Check(!EmailGrowthH21::enabled() && $view() === null, 'По умолчанию выключено');
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '3,21';
h21Check(!EmailGrowthH21::enabled(), 'Группа олимпиады конфликтует с H03');
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '21';
h21Check($view() === null && !$count(), 'До сохранения остаётся исходная форма');
$db->exec(<<<'SQL'
    INSERT INTO olympiad_registrations VALUES
        (15, 7, 44, 9, NULL, 'pending', 'Участник <script>', 'Школа', 'Город', '2026-10-28', 'международная', 6, 1, 'Руководитель','1'),
        (16, 8, 44, 9, NULL, 'paid', 'Чужой', NULL, NULL, NULL, NULL, 1, 0, NULL,'1'),
        (17, 7, 45, 9, NULL, 'paid', 'Другой результат', NULL, NULL, NULL, NULL, 1, 0, NULL,'1');
    SQL);
h21Check($view() === null && !$count(), 'Убранную из корзины заявку не возвращаем');
$db->exec("INSERT INTO cart_items VALUES (15,7,'olympiad_reg',NULL);
           INSERT INTO dismissed_pending_items VALUES (7,'olympiad_registration',15)");
h21Check($view() === null && !$count(), 'Скрытую заявку не предлагаем');
$db->exec("DELETE FROM dismissed_pending_items;
           INSERT INTO user_subscriptions VALUES (1,7,1,'active',NULL,NULL)");
h21Check($view() === null && !$count(), 'Активная подписка исключена');
$db->exec('DELETE FROM user_subscriptions');
h21Check($view(0) === null && $view(199, true) === null && !$count(), 'Бесплатный диплом и продажа только по подписке исключены');
$assign = ['h21_action' => 'assign', 'csrf_token' => 'test', 'registration_id' => '15'];
$record(['registration_id' => '16'] + $assign);
h21Check(!$count(), 'Назначение не принимает другую заявку');
$record($assign);
$record($assign);
h21Check($count() === 1 && (int)$db->query('SELECT entity_id FROM email_growth_assignments')->fetchColumn() === 44,
    'Назначение один раз на пользователя по исходному результату');
h21Check($events() === ['submitted'], 'Сохранение не засчитывается как показ');

// Принудительно пройдём обе хранимые группы, независимо от распределения хеша.
$db->exec("UPDATE email_growth_assignments SET variant='A'");
h21Check($view() === null, 'Группа A сохраняет форму');
$db->exec("UPDATE email_growth_assignments SET variant='B'");
$cart = $view();
$html = h21Html($cart, $result);
h21Check($cart['mode'] === 'cart' && str_contains($html, '/korzina/') && !str_contains($html, 'create-payment'),
    'B без заказа открывает корзину, не запускает оплату');
h21Check(str_contains($html, 'Участник &lt;script&gt;') && str_contains($html, '28.10.2026')
    && str_contains($html, 'Шаблон № 6') && !str_contains($html, 'Чужой'), 'Данные исходной заявки экранированы');
$db->exec(<<<'SQL'
    INSERT INTO orders VALUES (31,7,'TEST-31','pending',149.50,NULL,'00000000-0000-4000-8000-000000000001');
    INSERT INTO order_items(order_id,olympiad_registration_id,price) VALUES (31,15,199);
    DELETE FROM cart_items;
    SQL);
$resume = $view();
$html = h21Html($resume, $result);
h21Check($resume['mode'] === 'resume' && str_contains($html, "resume_order_id: '31'")
    && str_contains($html, '149,50 ₽') && str_contains($html, 'order_number=TEST-31')
    && !str_contains($html, 'save-olympiad-registration') && !str_contains($html, '00000000-0000'),
    'B без сессионной корзины продолжает только старый заказ с исходной суммой');
$post = ['csrf_token' => 'test', 'registration_id' => '15', 'order_id' => '31', 'mode' => 'resume',
    'amount' => '149.5', 'h21_action' => 'shown'];
foreach (['csrf_token' => 'wrong', 'order_id' => '32', 'registration_id' => '16', 'mode' => 'cart', 'h21_action' => 'paid'] as $name => $value) {
    h21Check(!$record([$name => $value] + $post), "Отклонена подмена $name");
}
$db->exec("UPDATE email_growth_assignments SET variant='A'");
h21Check(!$record($post) && $view() === null && $events() === ['submitted'], 'Нельзя имитировать карточку B для A');
$db->exec("UPDATE email_growth_assignments SET variant='B'");
foreach (['shown', 'shown', 'clicked', 'dismissed'] as $event) {
    h21Check($record(['h21_action' => $event] + $post), "Событие $event");
}
h21Check($events() === ['clicked', 'dismissed', 'shown', 'submitted']
    && !$db->query('SELECT COUNT(*) FROM email_growth_events WHERE user_id<>7 OR entity_id<>44 OR hypothesis<>21')->fetchColumn(),
    'События уникальны и привязаны к результату');
h21Check((int)$db->query('SELECT COUNT(*) FROM orders')->fetchColumn() === 1
    && (int)$db->query('SELECT COUNT(*) FROM olympiad_registrations')->fetchColumn() === 3
    && !$db->query('SELECT COUNT(*) FROM cart_items')->fetchColumn(), 'Клики и отказ не меняют покупку');

$account = $_SESSION;
$_SESSION = ['account_auth_version' => 2, 'csrf_token' => 'test'];
h21Check($view() === null, 'Нет доступа к результату');
grantGuestResource('olympiad_result', 44, 7);
h21Check($view() === null, 'Право на результат не даёт права на заявку');
grantGuestResource('olympiad_reg', 15, 7);
h21Check($view() === null && !$record($post), 'Право на заявку не даёт права на заказ');
grantGuestOrder(31, 7);
h21Check($view()['mode'] === 'resume', 'Гость из исходного браузера');
$db->beginTransaction();
$db->exec("INSERT INTO orders VALUES (30,7,'TEST-30','pending',199,NULL,'other');
           INSERT INTO order_items VALUES (30,15,199,0,0)");
h21Check($view()['mode'] === 'order' && !str_contains(h21Html($view(), $result), 'TEST-30'),
    'Второй заказ другого браузера скрыт, прямое продолжение недоступно');
$db->rollBack();
$db->beginTransaction();
$db->exec(<<<'SQL'
    DELETE FROM order_items;
    DELETE FROM orders;
    CREATE TABLE users(id INTEGER, full_name TEXT, email TEXT);
    INSERT INTO users VALUES (7,'Тест',NULL),(8,'Другой',NULL);
    CREATE TABLE olympiads(id INTEGER, title TEXT, slug TEXT, diploma_price NUMERIC, target_audience TEXT);
    INSERT INTO olympiads VALUES (9,'Тест','test',199,NULL);
    INSERT INTO olympiad_registrations (id,user_id,olympiad_result_id,olympiad_id,status)
        VALUES (11,8,49,9,'pending'),(12,7,48,9,'pending');
    SQL);
unset($_SESSION['guest_resources']['order']);
$_SESSION['cart_olympiad_registrations'] = ['11', '12', '15'];
grantGuestResource('olympiad_reg', 11, 8);
grantGuestResource('olympiad_reg', 12, 7);
h21Check($view()['cart_url'] === '/korzina/?for=olympiad_registration-12', 'Выбрана нужная группа гостевой корзины');
$db->rollBack();
$_SESSION = $account;
h21Check(!$record(['amount' => '199'] + $post), 'Сумма на экране изменилась');

foreach ([
    "UPDATE orders SET payment_status='processing'" => 'status',
    "UPDATE orders SET payment_status='succeeded'" => 'status',
    "UPDATE orders SET payment_status='refunded'" => null,
    "UPDATE orders SET payment_status='failed'" => null,
    'UPDATE orders SET user_id=8' => null,
    'UPDATE orders SET yookassa_payment_id=NULL' => 'order',
    'UPDATE orders SET final_amount=0' => 'order',
    'UPDATE order_items SET covered_by_subscription=1, price=0' => 'order',
    'UPDATE order_items SET is_free_promotion=1' => 'order',
    "INSERT INTO user_subscriptions VALUES (1,7,1,'active',NULL,NULL)" => 'covered',
    'INSERT INTO order_items VALUES (31,NULL,100,0,0)' => 'order',
    "INSERT INTO orders VALUES (32,7,'TEST-32','pending',199,NULL,'other');
     INSERT INTO order_items VALUES (32,15,199,0,0)" => 'review',
    "UPDATE olympiad_registrations SET status='diploma_ready' WHERE id=15" => 'ready',
    "INSERT INTO olympiad_registrations (id,user_id,olympiad_result_id,olympiad_id,status) VALUES (10,7,44,9,'paid')" => 'ready',
] as $change => $expected) {
    $db->beginTransaction();
    $db->exec($change);
    $updated = $view();
    h21Check(($updated['mode'] ?? null) === $expected && !$record(['h21_action' => 'clicked'] + $post),
        "Устаревший заказ не продолжается после $change");
    if ($updated) {
        $html = h21Html($updated, $result);
        h21Check(!str_contains($html, 'create-payment.php'), 'Нет прямого продолжения при изменении условий');
        if ($expected === 'ready') h21Check(str_contains($html, 'download-olympiad-diploma.php'), 'Есть ссылка на диплом');
    }
    $db->rollBack();
}
$db->exec("DELETE FROM email_growth_assignments; UPDATE orders SET final_amount=0;
           UPDATE order_items SET covered_by_subscription=1, price=0");
h21Check($view() === null && !$count(), 'Заказ за 0 ₽ не создаёт назначения');
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '';
h21Check($view() === null && !$record($post), 'При отключении события не принимаются');
session_abort();
echo "OK H21 — контроль, возврат к заявке и заказу, права, статусы и события (SQLite)\n";
