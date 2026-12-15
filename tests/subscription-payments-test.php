<?php
declare(strict_types=1);

if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

define('SITE_URL', 'https://example.test');
define('EMAIL_SENDING_ENABLED', false);
define('SUBSCRIPTION_AUTORENEW_ENABLED', !in_array('--renew-off', $argv, true));
require_once __DIR__ . '/../classes/SubscriptionPayments.php';
require_once __DIR__ . '/../classes/SubscriptionPeriodBackfill.php';

function same($expected, $actual, string $label): void {
    if ($expected !== $actual) { throw new RuntimeException($label . ': ' . json_encode([$expected, $actual], JSON_UNESCAPED_UNICODE)); }
}
function blockedPurchase(callable $purchase, string $reason): void {
    try { $purchase(); }
    catch (DomainException $e) {
        same(true, str_contains($e->getMessage(), $reason), 'Причина запрета оплаты: ' . $e->getMessage());
        return;
    }
    throw new RuntimeException('Ожидался запрет оплаты: ' . $reason);
}
final class SubscriptionTestPayment {
    public string $status = 'pending';
    public bool $saved = false;
    public function __construct(public string $id, public array $payload) {}
    public function getId() { return $this->id; }
    public function getStatus() { return $this->status; }
    public function getPaymentMethod() {
        if (!$this->saved) { return null; }
        return new class {
            public function getSaved() { return true; }
            public function getId() { return 'qa-saved-method'; }
            public function getLast4() { return '1234'; }
            public function getCardType() { return 'test'; }
        };
    }
    public function getAmount() {
        return new class($this->payload['amount']) {
            public function __construct(private array $amount) {}
            public function getValue() { return $this->amount['value']; }
            public function getCurrency() { return $this->amount['currency']; }
        };
    }
    public function getMetadata() {
        return new class($this->payload['metadata']) {
            public function __construct(private array $meta) {}
            public function toArray() { return $this->meta; }
        };
    }
    public function getConfirmation() {
        if ($this->status !== 'pending' || empty($this->payload['confirmation'])) { return null; }
        return new class { public function getConfirmationUrl() { return 'https://payment.example.test/checkout'; } };
    }
    public function getRefundedAmount() { return null; }
}
final class SubscriptionTestShop {
    public array $payments = [];
    public bool $timeout = false;
    public bool $refuseSaving = false;
    public bool $paginate = false;
    public array $queries = [];
    public function createPayment($payload, $key) {
        if ($this->refuseSaving && !empty($payload['save_payment_method'])) {
            throw new \YooKassa\Common\Exceptions\ForbiddenException([], '{}');
        }
        $payment = $this->payments[$key] ??= new SubscriptionTestPayment('pay-' . $key, $payload);
        same($payment->payload, $payload, 'При повторе тело платежа стабильно');
        if ($this->timeout) { $this->timeout = false; throw new RuntimeException('Результат неизвестен'); }
        return $payment;
    }
    public function getPaymentInfo($id) { return $this->payments[substr($id, 4)]; }
    public function getPayments($filter) {
        $this->queries[] = $filter;
        $firstPage = $this->paginate && !isset($filter['cursor']);
        return new class($firstPage ? [] : array_values($this->payments), $firstPage) {
            public function __construct(private array $items, private bool $first) {}
            public function getItems() { return $this->items; }
            public function getNextCursor() { return $this->first ? 'page-2' : null; }
        };
    }
}
if (!SUBSCRIPTION_AUTORENEW_ENABLED) {
    require_once __DIR__ . '/../classes/SubscriptionRenewal.php';
    $disabled = new SubscriptionRenewal(new PDO('sqlite::memory:'),null,new SubscriptionTestShop());
    same(0, $disabled->run()['checked'], 'Глобальное отключение исключает фоновые списания до выборки карт');
}
if (($argv[1] ?? null) === '--mysql-settle') {
    [$script, $mode, $schema, $orderId] = $argv;
    if (!preg_match('/^subscription_qa_[a-f0-9]{12}$/D', $schema)) { throw new RuntimeException('Нужна одноразовая схема'); }
    $socket = getenv('FGOS_SUBSCRIPTION_QA_SOCKET');
    if (!$socket || !str_starts_with($socket, '/private/tmp/')) { throw new RuntimeException('Нужен локальный тестовый сокет'); }
    $workerDb = new PDO('mysql:unix_socket=' . $socket . ';dbname=' . $schema, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    echo "ready\n";
    flush();
    $result = (new SubscriptionPeriods($workerDb))->grant(1, 1, 'monthly', (int)$orderId, ['id'=>null,'last4'=>null,'type'=>null]);
    echo $result['applied'] ? '1' : '0';
    exit;
}
$mysql = SUBSCRIPTION_AUTORENEW_ENABLED && in_array('--mysql', $argv, true);
if ($mysql) {
    $socket = getenv('FGOS_SUBSCRIPTION_QA_SOCKET');
    if (!$socket || !str_starts_with($socket, '/private/tmp/') || !is_file(dirname($socket) . '/mysqld.pid')) {
        throw new RuntimeException('Требуется сокет локального тестового MySQL в /private/tmp');
    }
    $schema = 'subscription_qa_' . bin2hex(random_bytes(6));
    $pdo = new PDO('mysql:unix_socket=' . $socket . ';charset=utf8mb4', 'root', '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("CREATE DATABASE `{$schema}` CHARACTER SET utf8mb4");
    $pdo->exec("USE `{$schema}`");
    register_shutdown_function(static function () use ($pdo, $schema) {
        $pdo->exec("DROP DATABASE `{$schema}`");
    });
    foreach (['users','orders','subscription_plans','user_subscriptions','yookassa_refund_totals','user_tokens','token_transactions'] as $table) {
        $pdo->exec("CREATE TABLE `{$table}` LIKE `catalog_qa`.`{$table}`");
    }
    $pdo->exec("INSERT INTO users(id,email,full_name,pricing_variant) VALUES
        (1,'u@example.test','Тест 1','A'),(2,'v@example.test','Тест 2','A'),(3,'w@example.test','Тест 3','B'),(9,'history@example.test','История','A')");
    $pdo->exec("INSERT INTO subscription_plans(id,name,slug,price_monthly,price_yearly) VALUES(1,'Про','pro',500,5000),(2,'Плюс','plus',600,6000)");
    $pdo->exec("INSERT INTO orders(id,user_id,order_number,total_amount,final_amount,subscription_plan_id,subscription_period,payment_status,paid_at) VALUES
        (101,9,'qa-101',500,500,1,'monthly','succeeded','2024-01-15 12:00:00'),
        (102,9,'qa-102',500,500,1,'monthly','succeeded','2024-02-10 12:00:00')");
    $pdo->exec("INSERT INTO user_subscriptions(id,user_id,plan_id,order_id,status,period,started_at,expires_at)
        VALUES(20,9,1,102,'expired','monthly','2024-01-15 12:00:00','2024-03-15 12:00:00'),
        (21,9,2,NULL,'active','yearly','2024-01-01 00:00:00',NULL)");
    $migration = file_get_contents(__DIR__ . '/../database/migrations/202_subscription_payment_periods.sql');
    // Для миграционного файла отключаем server-side prepare: он содержит SQL PREPARE/DDL и несколько statements.
    $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
    $pdo->exec($migration);
    $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
} else {
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->sqliteCreateFunction('NOW', static fn() => gmdate('Y-m-d H:i:s'));
$pdo->sqliteCreateFunction('UTC_TIMESTAMP', static fn() => gmdate('Y-m-d H:i:s'));
$pdo->exec("CREATE TABLE users(id INTEGER PRIMARY KEY,email TEXT,pricing_variant TEXT);
CREATE TABLE subscription_plans(id INTEGER PRIMARY KEY,name TEXT,slug TEXT,price_monthly NUMERIC,price_yearly NUMERIC,monthly_generation_tokens INT,course_discount_percent INT,includes_ai_bot INT);
CREATE TABLE orders(id INTEGER PRIMARY KEY,user_id INT,order_number TEXT,total_amount NUMERIC,final_amount NUMERIC,discount_amount NUMERIC,payment_status TEXT,subscription_plan_id INT,subscription_period TEXT,pricing_variant TEXT,yookassa_payment_id TEXT,yookassa_confirmation_url TEXT,paid_at TEXT,created_at TEXT DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE user_subscriptions(id INTEGER PRIMARY KEY, user_id INT, plan_id INT, order_id INT, status TEXT,period TEXT,started_at TEXT,expires_at TEXT,auto_renew INT DEFAULT 0,yookassa_payment_method_id TEXT,card_last4 TEXT,card_type TEXT,cancelled_at TEXT,last_renewed_at TEXT,last_renewal_attempt_at TEXT,renewal_attempt_count INT DEFAULT 0);
CREATE TABLE subscription_periods(order_id INTEGER PRIMARY KEY,subscription_id INT,previous_subscription_id INT,period TEXT,status TEXT,applied_at TEXT,starts_at TEXT,ends_at TEXT);
CREATE TABLE subscription_opening_balances(subscription_id INTEGER PRIMARY KEY,user_id INT,plan_id INT,started_at TEXT,expires_at TEXT,last_order_id INT,status TEXT,auto_renew INT DEFAULT 0,reconstructed INT DEFAULT 0);
CREATE TABLE yookassa_refund_totals(payment_id TEXT PRIMARY KEY,payment_amount NUMERIC,refunded_amount NUMERIC,currency TEXT,checked_at TEXT DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE subscription_recheck_schedule(task TEXT,entity_id INT,next_check_at TEXT,PRIMARY KEY(task,entity_id));
CREATE TABLE subscription_cutover(id INTEGER PRIMARY KEY,max_order_id INT);
CREATE TABLE subscription_payment_attempts(order_id INTEGER PRIMARY KEY,scope_key TEXT UNIQUE,attempt_key TEXT UNIQUE,subscription_id INT,cycle_ends_at TEXT,payload TEXT,started_at TEXT,next_check_at TEXT,scan_cursor TEXT,scan_until TEXT);
CREATE TABLE subscription_payment_requests(user_id INT,request_key TEXT,order_id INT,PRIMARY KEY(user_id,request_key));
INSERT INTO subscription_cutover VALUES(1,0);
INSERT INTO users VALUES(1,'u@example.test','A'),(2,'v@example.test','A'),(3,'w@example.test','B');
INSERT INTO subscription_plans VALUES(1,'Про','pro',500,5000,NULL,0,1),(2,'Плюс','plus',600,6000,NULL,0,1)");
}

$db = new Database($pdo);
$shop = new SubscriptionTestShop();
$sent = 0;
$failedNotices = 0;
$payments = new SubscriptionPayments($pdo, $shop, function() use (&$sent) { $sent++; },
    function() use (&$failedNotices) { $failedNotices++; });
$plan = $db->queryOne('SELECT * FROM subscription_plans WHERE id=1');
$secondPlan = $db->queryOne('SELECT * FROM subscription_plans WHERE id=2');
$service = new SubscriptionService($pdo);
$ledger = new SubscriptionPeriods($pdo);
$intent = str_repeat('a', 32);
if (!SUBSCRIPTION_AUTORENEW_ENABLED) {
    $payments->manual(1,$plan,'monthly',true,$intent);
    $payment = end($shop->payments);
    same(false,$payment->payload['save_payment_method'],'При выключенном флаге не запрашиваем сохранение карты');
    // Подтверждение после выключения автоплатежей, запрос ушёл при включённом флаге.
    $payment->payload['save_payment_method'] = true;
    $payment->payload['metadata']['auto_renew'] = '1';
    $db->update('subscription_payment_attempts',['payload'=>json_encode($payment->payload)],'order_id=?',[$payment->payload['metadata']['order_id']]);
    $payment->saved = true;
    $payment->status = 'succeeded';
    $payments->accept($payment);
    $result = $service->getActiveSubscription(1);
    same(0,$result['auto_renew'],'Поздняя оплата не обходит общую настройку');
    same(null,$result['yookassa_payment_method_id'],'При выключенном флаге карту не привязываем');
    echo "OK — автосписания отключены\n";
    exit;
}
blockedPurchase(fn() => $payments->manual(1,$plan,'yearly',false,$intent,'100.00'), 'Стоимость подписки изменилась');
same(0,count($shop->payments),'Устаревшая цена на странице не создаёт платёж');
$shop->timeout = true;
try {
    $payments->manual(1, $plan, 'yearly', false, $intent);
    throw new RuntimeException('Должен быть таймаут');
} catch (RuntimeException $e) { same('Результат неизвестен', $e->getMessage(), 'Неопределённый результат'); }
blockedPurchase(fn() => $payments->manual(1,$plan,'yearly',true,$intent),'условия автопродления');
blockedPurchase(fn() => $payments->manual(1,$secondPlan,'monthly',false,null),'другими условиями');
$result = $payments->manual(1, $plan, 'yearly', false, $intent, '5000.00');
same(1, count($shop->payments), 'Одна попытка после таймаута');
same('pending', $result['status'], 'Продолжаем неоплаченный заказ');
$year = reset($shop->payments);
$returnUrl = '/kabinet/?subscription=success&subscription_order=' . $pdo->query('SELECT order_number FROM orders WHERE user_id=1')->fetchColumn();
same(SITE_URL . $returnUrl, $year->payload['confirmation']['return_url'], 'В кабинете проверяется конкретный заказ');
blockedPurchase(fn() => $payments->manual(1,$plan,'monthly',false,null),'другими условиями');
blockedPurchase(fn() => $payments->manual(1,$secondPlan,'yearly',false,null),'другими условиями');
blockedPurchase(fn() => $payments->manual(1,array_replace($plan,['price_yearly'=>100]),'yearly',false,null),'другая цена');
blockedPurchase(fn() => $payments->manual(1,$plan,'yearly',true,null),'условия автопродления');
same(1,count($shop->payments),'Нет второй попытки с другой ценой, сроком или автопродлением');
$year->status = 'succeeded';
$year->saved = true;
unset($year->payload['metadata']['auto_renew']);
$payments->accept($year);
$sub = $db->queryOne('SELECT * FROM user_subscriptions WHERE user_id=1');
same(0,$sub['auto_renew'],'Без явного согласия в метаданных сохранённый способ не включает автопродление');
same(null,$sub['yookassa_payment_method_id'],'Карта без согласия не привязывается');
$payments->accept($year);
same(1, $sent, 'Дубль подтверждения не начисляет второй период и не повторяет письмо');
same($sub['expires_at'], $db->queryOne('SELECT expires_at FROM user_subscriptions WHERE id=?', [$sub['id']])['expires_at'], 'Срок после повтора');
same('succeeded', $payments->manual(1, $plan, 'yearly', false, $intent)['status'], 'Повтор покупки с тем же ключом после подтверждения');
same($returnUrl, $payments->manual(1, $plan, 'yearly', false, $intent)['confirmation_url'], 'Повтор возвращает на тот же заказ');
blockedPurchase(fn() => $payments->manual(1,$secondPlan,'monthly',false,null),'Сменить тариф');
same(1,count($shop->payments),'Действующий год не заменяется другим тарифом');
$payments->manual(1, $plan, 'monthly', true, str_repeat('b',32));
$month = end($shop->payments);
$month->saved = true;
$month->status = 'succeeded';
$payments->accept($month);
same(1,$service->getActiveSubscription(1)['auto_renew'],'Для месячного продления есть явное согласие');
same('qa-saved-method',$service->getActiveSubscription(1)['yookassa_payment_method_id'],'Способ сохранён для месяца');
same(SubscriptionPeriods::endOfPeriod($sub['expires_at'],'monthly'),$service->getActiveSubscription(1)['expires_at'],'Досрочный месяц идёт после оплаченного года');
$ledger->refund((int)$month->payload['metadata']['order_id'], 1);
$restored = $service->getActiveSubscription(1);
same($sub['expires_at'], $restored['expires_at'], 'Возврат месяца сохраняет оплаченный год');
same('yearly',$restored['period'],'Восстановлен предыдущий годовой заказ');
same($sub['order_id'],$restored['order_id'],'Восстановлена ссылка на исходный заказ');
same(0,$restored['auto_renew'],'Согласие на месяц не переносится на год');
foreach (['yookassa_payment_method_id','card_last4','card_type'] as $field) {
    same(null,$restored[$field],'Реквизиты возвращённого периода удалены: ' . $field);
}
$before = count($shop->payments);
same('skipped',$payments->renew($restored,3,400)['status'],'Повторная проверка не запрашивает годовой платёж по карте месяца');
same($before,count($shop->payments),'По возвращённой карте нет новых обращений в магазин');
$ledger->refund((int)$month->payload['metadata']['order_id'], 1);
same('active', $db->queryOne('SELECT status FROM user_subscriptions WHERE id=?', [$sub['id']])['status'], 'Повтор возврата безопасен');
same('refunded', $payments->accept($month)['status'], 'Запоздалое событие не возвращает отменённый период');
// Вторая оплата могла уже уйти в магазин до появления запрета параллельной покупки.
$lateOrder = static function (int $userId, int $planId) use ($db, $ledger) {
    $order = (int)$db->insert('orders',['user_id'=>$userId,'order_number'=>bin2hex(random_bytes(6)),
        'total_amount'=>600,'final_amount'=>600,'subscription_plan_id'=>$planId,
        'subscription_period'=>'monthly','payment_status'=>'pending']);
    $card = ['id'=>'late-method','last4'=>'1234','type'=>'test'];
    $ledger->grant($userId,$planId,'monthly',$order,$card);
    same(false,$ledger->grant($userId,$planId,'monthly',$order,$card)['applied'],'Дубль не удлиняет будущий период');
    return $order;
};
$otherId = $lateOrder(1,2);
$future = $db->queryOne('SELECT * FROM user_subscriptions WHERE order_id=?',[$otherId]);
same($sub['id'],$service->getActiveSubscription(1)['id'],'Запоздалый платёж не меняет текущий тариф');
same($sub['expires_at'],$future['started_at'],'Поздняя оплата отложена без потери дней');
same(SubscriptionPeriods::endOfPeriod($sub['expires_at'],'monthly'),$future['expires_at'],'Сохранён полный оплаченный месяц');
same(0,$future['auto_renew'],'Позднее подтверждение второго тарифа не включает автоплатёж');
blockedPurchase(fn()=> $payments->manual(1,$plan,'monthly',false,null),'Сменить тариф');
$ledger->refund($otherId, 1);
same($sub['expires_at'],$service->getActiveSubscription(1)['expires_at'],'Возврат будущего тарифа сохраняет предыдущий срок');

$db->insert('user_subscriptions', ['user_id' => 2, 'plan_id' => 1, 'status' => 'active', 'period' => 'monthly',
    'started_at' => gmdate('Y-m-d H:i:s', time()-86400*28), 'expires_at' => gmdate('Y-m-d H:i:s', time()+43200),
    'auto_renew' => 1, 'yookassa_payment_method_id' => 'test-method']);
$auto = $db->queryOne("SELECT * FROM user_subscriptions WHERE user_id=2");
$shop->timeout = true;
try { $payments->renew($auto, 3, 1); throw new RuntimeException('Должен быть таймаут рекуррента'); }
catch (RuntimeException $e) { same('Результат неизвестен', $e->getMessage(), 'Карта после таймаута'); }
$count = count($shop->payments);
same('pending', $payments->renew($auto, 3, 1)['status'], 'У рекуррента сохраняется ключ после таймаута');
same($count, count($shop->payments), 'Повторное автосписание исключено');
$autoPayment = end($shop->payments);
$autoPayment->status = 'succeeded';
(new SubscriptionService($pdo))->cancelAutoRenew(2);
$payments->accept($autoPayment);
same(0, $db->queryOne('SELECT auto_renew FROM user_subscriptions WHERE user_id=2')['auto_renew'], 'Запоздалое подтверждение учитывает отвязку карты');

foreach ([4,5,6,7,8,10,11,12,13,14] as $userId) {
    $values = ['id'=>$userId,'email'=>"qa{$userId}@example.test",'pricing_variant'=>'A'];
    if ($mysql) { $values['full_name']='Синтетический слушатель'; }
    $db->insert('users',$values);
}
$db->insert('user_subscriptions',['user_id'=>4,'plan_id'=>1,'period'=>'monthly','status'=>'active',
    'started_at'=>'2024-01-01','expires_at'=>'2024-02-01','auto_renew'=>1,'yookassa_payment_method_id'=>'stale']);
$expired = $db->queryOne('SELECT * FROM user_subscriptions WHERE user_id=4');
$before = count($shop->payments);
same('skipped',$payments->renew($expired,3,1)['status'],'Истёкшая карта не участвует в списании');
same($before,count($shop->payments),'Для истёкшей подписки магазин не вызывается');
$payments->manual(4,$secondPlan,'yearly',false,null);
$newYear = end($shop->payments);
$newYear->saved = true;
$newYear->payload['metadata']['auto_renew'] = '1';
$newYear->status='succeeded';
$payments->accept($newYear);
same(0,$service->getActiveSubscription(4)['auto_renew'],'Метаданные магазина не заменяют отсутствующее в заявке согласие');
same('skipped',$payments->renew($expired,3,1)['status'],'Старое задание из очереди не списывает после ручной покупки');
same(null,$db->queryOne('SELECT yookassa_payment_method_id FROM user_subscriptions WHERE id=?',[$expired['id']])['yookassa_payment_method_id'],'Старая карта отвязана');
same(2,$service->getActiveSubscription(4)['plan_id'],'Оплачен новый тариф');

$db->insert('user_subscriptions',['user_id'=>5,'plan_id'=>2,'period'=>'yearly','status'=>'active',
    'started_at'=>'2024-01-01','expires_at'=>null]);
blockedPurchase(fn()=> $payments->manual(5,$plan,'monthly',false,null),'бессрочная подписка');
blockedPurchase(fn()=> $payments->manual(5,$secondPlan,'yearly',false,null),'бессрочная подписка');
$unlimitedOrder = $lateOrder(5,1);
same('legacy_review',$db->queryOne('SELECT status FROM subscription_periods WHERE order_id=?',[$unlimitedOrder])['status'],'Оплата при бессрочном доступе отмечена для сверки');
same(null,$service->getActiveSubscription(5)['expires_at'],'Бессрочный срок сохранён');

$payments->manual(6,$plan,'monthly',true,null);
$canceled = end($shop->payments);
blockedPurchase(fn()=> $payments->manual(6,$plan,'monthly',false,null),'условия автопродления');
$canceled->status='canceled';
same('pending',$payments->manual(6,$secondPlan,'yearly',false,null)['status'],'Подтверждённая отмена разрешает другой тариф');
$first = end($shop->payments);
$first->status='succeeded';
$payments->accept($first);
$later = $lateOrder(6,1);
$ledger->refund((int)$first->payload['metadata']['order_id'],6);
$remaining = $service->getActiveSubscription(6);
same($later,$remaining['order_id'],'Возврат текущего срока открывает следующий тариф без ожидания');
same(SubscriptionPeriods::endOfPeriod($remaining['started_at'],'monthly'),$remaining['expires_at'],'После переноса осталось ровно оплаченное время');
same($remaining['started_at'],$db->queryOne('SELECT starts_at FROM subscription_periods WHERE order_id=?',[$later])['starts_at'],'Даты доступа и журнала совпадают');

$db->insert('user_subscriptions',['user_id'=>7,'plan_id'=>1,'period'=>'monthly','status'=>'active','started_at'=>'2024-01-01',
    'expires_at'=>gmdate('Y-m-d H:i:s',time()+43200),'auto_renew'=>1,'yookassa_payment_method_id'=>'stale']);
$duplicate = $db->queryOne('SELECT * FROM user_subscriptions WHERE user_id=7');
$db->insert('user_subscriptions',['user_id'=>7,'plan_id'=>2,'period'=>'yearly','status'=>'active','started_at'=>'2024-01-01',
    'expires_at'=>gmdate('Y-m-d H:i:s',time()+86400*120)]);
same('skipped',$payments->renew($duplicate,3,1)['status'],'Старый тариф не продлевается при действии нового');

require_once __DIR__ . '/../vendor/autoload.php';
$shop->refuseSaving = true;
$before = count($shop->payments);
blockedPurchase(fn()=> $payments->manual(8,$plan,'monthly',true,$intent),'Автопродление недоступно');
same($before,count($shop->payments),'При отказе магазина снять галочку должен сам пользователь');
same('pending',$payments->manual(8,$plan,'monthly',false,$intent)['status'],'Повторная попытка разовой оплаты после отказа');
$shop->refuseSaving = false;

$db->insert('user_subscriptions',['user_id'=>10,'plan_id'=>1,'period'=>'monthly','status'=>'active',
    'started_at'=>'2024-01-01','expires_at'=>gmdate('Y-m-d H:i:s',time()+21600),
    'auto_renew'=>1,'renewal_attempt_count'=>2,'yookassa_payment_method_id'=>'declined']);
$lastTry = $db->queryOne('SELECT * FROM user_subscriptions WHERE user_id=10');
same('pending',$payments->renew($lastTry,3,1)['status'],'Банк ещё не подтвердил последнее списание');
$failedPayment = end($shop->payments);
same(0,$failedNotices,'Ожидание не вызывает уведомления об отказе');
$failedPayment->status='canceled';
$payments->accept($failedPayment);
$payments->accept($failedPayment);
same(1,$failedNotices,'Запоздалый отказ отправляет уведомление один раз');

$payments->manual(3, $plan, 'monthly', false, str_repeat('d',32));
$missing = end($shop->payments);
$missing->status = 'succeeded';
$orderId = $missing->payload['metadata']['order_id'];
$pdo->exec("UPDATE orders SET yookassa_payment_id=NULL WHERE id=" . (int)$orderId);
$pdo->exec("UPDATE subscription_payment_attempts SET next_check_at='2000-01-01' WHERE order_id=" . (int)$orderId);
$stats = array_fill_keys(['checked','still_pending','recovered','failed_marked','errors'], 0);
$shop->paginate = true;
$payments->reconcile($stats);
same(0,$stats['recovered'],'Платёж не был на первой странице');
$firstPage = end($shop->queries);
$db->update('subscription_payment_attempts',['next_check_at'=>'2000-01-01'], 'order_id=?', [$orderId]);
$payments->reconcile($stats);
same($firstPage+['cursor'=>'page-2'], end($shop->queries),'Курсор подписки использует прежние границы времени');
$shop->paginate = false;
same(1, $stats['recovered'], 'Сверка восстанавливает потерянный ID и доступ');
same('succeeded', $db->queryOne('SELECT payment_status FROM orders WHERE id=?', [$orderId])['payment_status'], 'Заказ восстановлен');

$db->insert('yookassa_refund_totals', ['payment_id'=>$missing->id,'currency'=>'RUB','payment_amount'=>500,'refunded_amount'=>100]);
$payments->reconcile($stats);
same('succeeded', $db->queryOne('SELECT payment_status FROM orders WHERE id=?', [$orderId])['payment_status'], 'Частичный возврат не прекращает доступ');
$db->update('yookassa_refund_totals', ['refunded_amount'=>500], 'payment_id=?', [$missing->id]);
$payments->reconcile($stats);
same('refunded', $db->queryOne('SELECT payment_status FROM orders WHERE id=?', [$orderId])['payment_status'], 'Сверка полного возврата без webhook');
$unresolvedId = (int)$db->insert('orders',['user_id'=>3,'order_number'=>'qa-unresolved','total_amount'=>500,'final_amount'=>500,
    'subscription_plan_id'=>1,'subscription_period'=>'monthly','payment_status'=>'pending']);
$db->insert('subscription_payment_attempts',['order_id'=>$unresolvedId,'started_at'=>'2020-01-01 00:00:00','next_check_at'=>'2000-01-01']);
$payments->reconcile($stats);
same(null,$db->queryOne('SELECT next_check_at FROM subscription_payment_attempts WHERE order_id=?',[$unresolvedId])['next_check_at'],
    'После полного обхода прошедших суток попытка ждёт ручной проверки');
$queryCount = count($shop->queries);
$payments->reconcile($stats);
same($queryCount,count($shop->queries),'Закрытое окно поиска не перепроверяется');
same('2024-02-29 03:40:00', SubscriptionPeriods::endOfPeriod('2024-01-31 03:40:00', 'monthly'), 'Календарный месяц');
$balance = ['started_at'=>'2025-01-31 12:00:00','expires_at'=>'2025-03-28 12:00:00','last_order_id'=>12];
$history = [['id'=>11,'paid_at'=>'2025-01-31 12:00:01','ledger_status'=>'legacy_review','payment_status'=>'succeeded','subscription_period'=>'monthly'],
    ['id'=>12,'paid_at'=>'2025-02-12 12:00:00','ledger_status'=>'legacy_review','payment_status'=>'succeeded','subscription_period'=>'monthly']];
same(2,count(SubscriptionPeriodBackfill::intervals($balance,$history)),'Восстановление досрочного продления');
$balance['expires_at'] = '2025-04-28 12:00:00';
same(null, SubscriptionPeriodBackfill::intervals($balance,$history), 'Нестандартный срок сохраняется на сверку');
if (!$mysql) {
$pdo->exec("INSERT INTO subscription_opening_balances(subscription_id,user_id,plan_id,started_at,expires_at,last_order_id)
            VALUES(20,9,1,'2024-01-15 12:00:00','2024-03-15 12:00:00',102),(21,2,2,'2024-01-01 00:00:00',NULL,NULL)");
$pdo->exec("INSERT INTO orders(id,user_id,subscription_plan_id,subscription_period,payment_status,paid_at) VALUES
    (101,9,1,'monthly','succeeded','2024-01-15 12:00:00'),(102,9,1,'monthly','succeeded','2024-02-10 12:00:00');
    INSERT INTO subscription_periods(order_id,period,status) VALUES
    (101,'monthly','legacy_review'),(102,'monthly','legacy_review')");
}
$rebuild = new SubscriptionPeriodBackfill($pdo);
same(0, $rebuild->run(false)['written'], 'Историческая сверка по умолчанию не меняет заказы');
same(1, $rebuild->run(true)['written'], 'Записана одна однозначная историческая цепочка');
same(0, $rebuild->run(true)['written'], 'Повтор backfill не меняет сроки и бессрочный баланс');
same('2024-03-15 12:00:00', $db->queryOne('SELECT ends_at FROM subscription_periods WHERE order_id=102')['ends_at'], 'Срок совпал со снимком');
if ($mysql) {
    $parallelOrder = $db->insert('orders', ['user_id'=>1,'order_number'=>'parallel','total_amount'=>500,'final_amount'=>500,
        'subscription_plan_id'=>1,'subscription_period'=>'monthly','payment_status'=>'pending']);
    $pdo->beginTransaction();
    $db->queryOne('SELECT id FROM users WHERE id=1 FOR UPDATE');
    $workers = [];
    foreach ([1,2] as $index) {
        $process = proc_open([PHP_BINARY, __FILE__, '--mysql-settle', $schema, (string)$parallelOrder],
            [0=>['pipe','r'], 1=>['pipe','w'], 2=>['pipe','w']], $pipes);
        if (!is_resource($process)) { throw new RuntimeException('Не удалось запустить параллельную проверку'); }
        fclose($pipes[0]);
        same("ready\n", fgets($pipes[1]), 'Параллельный обработчик подключился к MySQL');
        $workers[] = [$process,$pipes];
    }
    $pdo->commit();
    $applied = 0;
    foreach ($workers as [$process,$pipes]) {
        $applied += (int)stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        same(0, proc_close($process), 'Завершение конкурентной транзакции ' . $errors);
    }
    same(1, $applied, 'Два конкурентных подтверждения применили только один период');
    // Первые 50 слушателей ожидают результат ручного платежа; 51-й должен попасть во второй пакет.
    require_once __DIR__ . '/../classes/SubscriptionRenewal.php';
    $cron = new SubscriptionRenewal($pdo,null,$shop);
    for ($i=1; $i<=51; $i++) {
        $userId = 1000+$i;
        $db->insert('users',['id'=>$userId,'email'=>"qa{$userId}@example.test",'full_name'=>'Синтетический слушатель']);
        $expiry = $pdo->query($i===51 ? 'SELECT NOW()+INTERVAL 30 MINUTE' : 'SELECT NOW()+INTERVAL 15 MINUTE')->fetchColumn();
        $db->insert('user_subscriptions',['user_id'=>$userId,'plan_id'=>1,'period'=>'monthly','status'=>'active','auto_renew'=>1,
            'started_at'=>'2024-01-01','expires_at'=>$expiry,'yookassa_payment_method_id'=>'test-method']);
        if ($i<=50) {
            $pending = $db->insert('orders',['user_id'=>$userId,'order_number'=>"manual-wait-{$i}",'subscription_plan_id'=>1,
                'subscription_period'=>'monthly','total_amount'=>500,'final_amount'=>500,'payment_status'=>'pending']);
            $db->insert('subscription_payment_attempts',['order_id'=>$pending,'scope_key'=>"manual:{$userId}:1:monthly",
                'started_at'=>'2024-01-01','next_check_at'=>null]);
        }
    }
    $before = count($shop->payments);
    same(50,$cron->run()['checked'],'Первый пакет пропущенных рекуррентов');
    same($before,count($shop->payments),'Для спорных попыток нет списания');
    $db->execute("UPDATE subscription_recheck_schedule SET next_check_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE task='renewal'");
    same(50,$cron->run()['checked'],'Второй пакет включает уже готовые к повтору попытки');
    same($before+1,count($shop->payments),'Не заблокирована очередь допустимых продлений');
    // Повтор миграции после новых платежей не захватывает их в исторический остаток.
    $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
    $pdo->exec($migration);
    $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
    same(2,(int)$pdo->query('SELECT COUNT(*) FROM subscription_opening_balances')->fetchColumn(),'Миграционный снимок стабилен');

    // Проверяем права и блокировки на таблицах с типами MySQL и настоящими индексами.
    require_once __DIR__ . '/../classes/UserTokens.php';
    require_once __DIR__ . '/../classes/SubscriptionReminders.php';
    $db->insert('users',['id'=>2000,'email'=>'qa2000@example.test','full_name'=>'Тест начислений']);
    $db->insert('subscription_plans',['id'=>3,'name'=>'Базовый','slug'=>'basic','price_monthly'=>390,
        'price_yearly'=>2990,'monthly_generation_tokens'=>450]);
    $payments->manual(2000,$db->queryOne('SELECT * FROM subscription_plans WHERE id=3'),'monthly',false,null,'390.00');
    $basic = end($shop->payments);
    $basic->status = 'succeeded';
    $payments->accept($basic);
    $payments->accept($basic);
    $tokens = new UserTokens($pdo);
    same(450,$tokens->getBalance(2000),'Подтверждённая покупка даёт один пакет');
    $txn = $tokens->charge(2000,15,'generation');
    same(435,$tokens->getBalance(2000),'Списание из пакета подписки');
    $tokens->refund(2000,15,$txn);
    same(0,$tokens->refund(2000,15,$txn),'Повтор возврата токенов');
    same(450,$tokens->getBalance(2000),'Баланс восстановлен ровно один раз');
    $db->execute("UPDATE user_subscriptions SET expires_at=NOW()+INTERVAL 2 DAY WHERE user_id=2000");
    $reminders = new SubscriptionReminders($pdo,true,3,1);
    $notified = [];
    $fakeSend = static function (bool $automatic, int $userId) use (&$notified): bool {
        $notified[] = [$automatic, $userId];
        return true;
    };
    $reminders->run($fakeSend);
    $reminders->run($fakeSend);
    same([[false,2000]],array_values(array_filter($notified, static fn($r) => $r[1]===2000)),
        'Два запуска обработчика напоминают о ручном продлении один раз');
}
// Снимок остатка без заказа и периода. После возврата года нельзя оставить его карту и годовую цену.
$expiry = gmdate('Y-m-d H:i:s',time()+43200);
$oldId = (int)$db->insert('user_subscriptions',['user_id'=>11,'plan_id'=>1,'period'=>'monthly','status'=>'active',
    'started_at'=>'2024-01-01','expires_at'=>$expiry]);
$db->insert('subscription_opening_balances',['subscription_id'=>$oldId,'user_id'=>11,'plan_id'=>1,'status'=>'active',
    'started_at'=>'2024-01-01','expires_at'=>$expiry,'last_order_id'=>null,'auto_renew'=>0]);
$payments->manual(11,$plan,'yearly',true,null);
$annual = end($shop->payments);
$annual->saved = true;
$annual->status = 'succeeded';
$payments->accept($annual);
same(1,$service->getActiveSubscription(11)['auto_renew'],'Получено согласие на годовое продление');
$ledger->refund((int)$annual->payload['metadata']['order_id'],11);
$restored = $service->getActiveSubscription(11);
same($expiry,$restored['expires_at'],'Возвращается исходная дата снимка');
same('monthly',$restored['period'],'Остаток без срока не наследует годовой период');
same(0,$restored['auto_renew'],'На прежний остаток согласие не переносится');
same(null,$restored['yookassa_payment_method_id'],'Карта года удалена даже при наличии остатка');
same('skipped',$payments->renew($restored,3,1)['status'],'Остаток без заказа не списывает с возвращённой карты');

foreach ([12,13] as $userId) {
    $db->insert('user_subscriptions',['user_id'=>$userId,'plan_id'=>1,'period'=>'monthly','status'=>'active',
        'started_at'=>'2024-01-01','expires_at'=>$expiry,'auto_renew'=>1,'yookassa_payment_method_id'=>'previous']);
    $payments->manual($userId,$plan,'monthly',true,null);
    $delayed = end($shop->payments);
    same(true,$service->cancelAutoRenew($userId),'Отказ от автопродления пока банк ещё не ответил');
    $cancelledAt = $service->getActiveSubscription($userId)['cancelled_at'];
    if ($userId===13) {
        $db->update('user_subscriptions',['expires_at'=>'2024-02-01'],'user_id=?',[$userId]);
    }
    $delayed->saved = true;
    $delayed->status = 'succeeded';
    $payments->accept($delayed);
    $renewed = $service->getActiveSubscription($userId);
    same($delayed->payload['metadata']['order_id'],$renewed['order_id'],'Запоздавшая ручная оплата даёт доступ');
    same(0,$renewed['auto_renew'],'Отказ не отменяется после запоздалой ручной оплаты');
    same(null,$renewed['yookassa_payment_method_id'],'Карта остаётся отвязанной даже при смене периода');
    same($cancelledAt,$renewed['cancelled_at'],'Сохранена дата отказа');
}

$db->insert('user_subscriptions',['user_id'=>14,'plan_id'=>1,'period'=>'monthly','status'=>'active',
    'started_at'=>'2024-01-01','expires_at'=>$expiry,'auto_renew'=>1,'yookassa_payment_method_id'=>'qa-method']);
$candidate = $service->getActiveSubscription(14);
$legacyId = (int)$db->insert('orders',['user_id'=>14,'order_number'=>'qa-before-cutover','total_amount'=>500,'final_amount'=>500,
    'subscription_plan_id'=>1,'subscription_period'=>'monthly','payment_status'=>'pending','yookassa_payment_id'=>'qa-legacy']);
$db->update('subscription_cutover',['max_order_id'=>$legacyId],'id=1',[]);
$before = count($shop->payments);
same('skipped',$payments->renew($candidate,3,1)['status'],'Старый платёж без строки попытки исключает списание');
$db->update('orders',['yookassa_payment_id'=>null],'id=?',[$legacyId]);
$db->insert('subscription_payment_attempts',['order_id'=>$legacyId,'started_at'=>'2024-01-01','next_check_at'=>'2024-01-01']);
same('skipped',$payments->renew($candidate,3,1)['status'],'У старого платежа нет идентификатора, сверка работает');
blockedPurchase(fn()=> $payments->manual(14,$plan,'yearly',false,null),'другими условиями');
$db->update('subscription_payment_attempts',['next_check_at'=>null],'order_id=?',[$legacyId]);
same('skipped',$payments->renew($candidate,3,1)['status'],'Неизвестный результат не разрешает фоновое списание');
same($before,count($shop->payments),'Автоплатежи не созданы');
same('pending',$payments->manual(14,$plan,'yearly',false,null)['status'],'После сверки неизвестная старая оплата не блокирует другой срок вручную');
echo "OK — оплата подписок, автопродление, возвраты и переход со старых периодов\n";
