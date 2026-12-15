<?php
declare(strict_types=1);

if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/../classes/SubscriptionStatus.php';
require_once __DIR__ . '/../classes/SubscriptionPeriodBackfill.php';
require_once __DIR__ . '/../includes/email-helper.php';

function checkStatus(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException($test);
}

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE user_subscriptions(id INTEGER PRIMARY KEY,user_id INT,plan_id INT,status TEXT,started_at TEXT,expires_at TEXT);
    INSERT INTO user_subscriptions VALUES (1,5,1,'active','2020-01-01','2020-02-01'),
      (2,5,1,'active','2021-01-01','2080-02-01'),(3,5,2,'active','2080-02-01','2081-02-01'),
      (4,6,2,'active',NULL,NULL),(5,7,1,'cancelled','2020-01-01','2020-02-01'),
      (6,8,2,'active','2021-01-01',CURRENT_TIMESTAMP);
    CREATE TABLE subscription_plans(id INT,name TEXT);
    INSERT INTO subscription_plans VALUES (1,'Базовый'), (2,'Про');
    CREATE TABLE orders(id INT,user_id INT,order_number TEXT,subscription_plan_id INT,payment_status TEXT,
        subscription_period TEXT,paid_at TEXT,yookassa_payment_id TEXT);
    INSERT INTO orders VALUES (1,5,'QA-1',1,'succeeded','monthly','2020-01-01 03:00:00','test1'),
        (2,5,'QA-2',NULL,'succeeded',NULL,NULL,NULL),(3,5,'QA-3',1,'pending','yearly',NULL,NULL);
    CREATE TABLE users(id INT);
    INSERT INTO users VALUES (5);
    CREATE TABLE subscription_opening_balances(subscription_id INT,user_id INT,plan_id INT,started_at TEXT,
        expires_at TEXT,last_order_id INT,reconstructed INT);
    INSERT INTO subscription_opening_balances VALUES(1,5,1,'2020-01-01 00:00:00','2020-02-01 00:00:00',1,0);
    CREATE TABLE subscription_periods(order_id INT,subscription_id INT,status TEXT,applied_at TEXT,starts_at TEXT,ends_at TEXT);
    INSERT INTO subscription_periods(order_id,status) VALUES (1,'legacy_review');
    CREATE TABLE yookassa_refund_totals(payment_id TEXT,refunded_amount NUMERIC)");

$sql = SubscriptionStatus::STATUS_SQL;
$counts = $db->query("SELECT ($sql) AS display_status, COUNT(*) FROM user_subscriptions us GROUP BY display_status ORDER BY 1")
    ->fetchAll(PDO::FETCH_KEY_PAIR);
checkStatus($counts === ['active'=>2,'cancelled'=>1,'expired'=>2,'pending'=>1], 'Сводка с учётом срока и бессрочных подписок');
$q = $db->prepare("SELECT id FROM user_subscriptions us WHERE ($sql)=? ORDER BY id");
$q->execute(['active']);
checkStatus($q->fetchAll(PDO::FETCH_COLUMN) === [2,4], 'Фильтр и сводка совпадают');
checkStatus(SubscriptionStatus::upcoming($db,5)['plan_name'] === 'Про', 'Оплаченный будущий тариф');
checkStatus(SubscriptionStatus::upcoming($db,6) === null, 'Чужой тариф скрыт');
checkStatus(SubscriptionStatus::returnedOrder($db,5,'QA-3')['payment_status'] === 'pending', 'Возврат из банка до подтверждения');
checkStatus(SubscriptionStatus::returnedOrder($db,5,'QA-1')['payment_status'] === 'succeeded', 'Подтверждённый заказ');
checkStatus(SubscriptionStatus::returnedOrder($db,5,'QA-2') === null, 'Разовый заказ не выдаётся за подписку');
checkStatus(SubscriptionStatus::returnedOrder($db,6,'QA-1') === null, 'Чужой заказ скрыт');
checkStatus(SubscriptionStatus::returnedOrder($db,5,['QA-1']) === null, 'Неверный тип параметра');

$backfill = new SubscriptionPeriodBackfill($db);
checkStatus($backfill->run(false) === ['matched'=>0,'review'=>1,'written'=>0], 'В обычном режиме смещение не допускается');
$db->exec("UPDATE orders SET paid_at='2020-01-01 03:00:01' WHERE id=1");
checkStatus($backfill->run(false,true)['review'] === 1, 'Неполное совпадение не принимается');
$db->exec("UPDATE orders SET paid_at='2020-01-01 03:00:00' WHERE id=1;
           INSERT INTO yookassa_refund_totals VALUES ('test1',100)");
checkStatus($backfill->run(false,true)['review'] === 1, 'Возвраты проверяются вручную');
$db->exec("DELETE FROM yookassa_refund_totals");
checkStatus($backfill->run(false,true) === ['matched'=>1,'review'=>0,'written'=>0], 'Часовой пояс старого платежа');
checkStatus($backfill->run(true,true)['written'] === 1 && $backfill->run(true,true)['written'] === 0, 'Один период при повторном применении');
checkStatus($db->query('SELECT paid_at FROM orders WHERE id=1')->fetchColumn() === '2020-01-01 03:00:00', 'Банковская дата сохранена');
checkStatus($db->query('SELECT ends_at FROM subscription_periods')->fetchColumn() === '2020-02-01 00:00:00', 'Срок не изменился');

define('SUBSCRIPTION_RENEW_LEAD_DAYS', 1);
$sub = ['plan_name'=>'Про','monthly_generation_tokens'=>null,'course_discount_percent'=>25,'expires_at'=>null,
    'period'=>'yearly','price_yearly'=>'5990.50'];
$html = buildSubscriptionActivatedEmailBody([], $sub, '/kabinet/');
checkStatus(str_contains($html, 'бессрочно') && !str_contains($html, '1970'), 'Бессрочный доступ в письме');
$sub['expires_at'] = '2027-01-31 22:30:00';
$sub['started_at'] = '2026-01-31 22:30:00';
$sub['scheduled'] = true;
$html = buildSubscriptionActivatedEmailBody([], $sub, '/kabinet/');
checkStatus(str_contains($html, 'начнёт действовать 01.02.2026 01:30 мск'), 'Письмо о будущем периоде');
$html = buildSubscriptionAutoRenewNoticeEmailBody([], $sub, '/kabinet/');
checkStatus(str_contains($html, '31.01.2027 01:30 мск') && str_contains($html, '01.02.2027 01:30 мск')
    && str_contains($html, '5 990,50 ₽'), 'Начало списаний и окончание доступа различаются');
echo "OK — статусы подписок, принадлежность заказа, старые периоды и письма\n";
