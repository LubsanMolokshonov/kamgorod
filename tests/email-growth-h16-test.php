<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/../classes/EmailGrowthH16.php';

function checkH16(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new RuntimeException($reason);
    }
}

function renderH16(PDO $pdo, int $user = 2, string $surface = 'cabinet', ?int $order = null): string
{
    ob_start();
    $html = EmailGrowthH16::render($pdo, $user, $surface, $order);
    checkH16(ob_get_clean() === '', 'Модуль напечатал текст вне возвращаемого HTML');
    return $html;
}

$offline = new class extends PDO {
    public int $calls = 0;
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->calls++;
        throw new RuntimeException('Обращение к БД');
    }
};
unset($_ENV['EMAIL_GROWTH_EXPERIMENTS']);
checkH16(renderH16($offline) === '', 'Включено по умолчанию');
foreach (['5', '7,16', '13,16', '16,18'] as $flags) {
    $_ENV['EMAIL_GROWTH_EXPERIMENTS'] = $flags;
    checkH16(renderH16($offline) === '', 'Чужой или конфликтующий эксперимент');
}
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '16';
foreach ([[0,'cabinet',null], [-1,'success',1], [2,'cabinet',1], [2,'success',null],
          [2,'success',0], [2,'success',-5], [2,'dry-run',null], [2,'cart',1]] as $args) {
    checkH16(renderH16($offline, ...$args) === '', 'Недопустимый вызов');
}
$_SERVER['REQUEST_METHOD'] = 'HEAD';
checkH16(renderH16($offline) === '', 'Показ без тела ответа');
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_SEC_PURPOSE'] = 'prefetch';
checkH16(renderH16($offline) === '', 'Предзагрузка');
unset($_SERVER['HTTP_SEC_PURPOSE']);
checkH16($offline->calls === 0, 'Лишний запрос до проверки флага и площадки');

// Только фикстуры в памяти. Реальные назначения общего API v1 для H16 — 1 в A, 2 в B.
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec(<<<'SQL'
    CREATE TABLE subscription_plans (slug TEXT PRIMARY KEY, name TEXT, price_monthly NUMERIC, is_active INTEGER);
    CREATE TABLE user_subscriptions (user_id INTEGER, status TEXT, started_at TEXT, expires_at TEXT);
    CREATE TABLE orders (id INTEGER PRIMARY KEY, user_id INTEGER, payment_status TEXT, paid_at TEXT,
        yookassa_payment_id TEXT, final_amount NUMERIC, subscription_plan_id INTEGER);
    CREATE TABLE order_items (id INTEGER PRIMARY KEY, order_id INTEGER, price NUMERIC,
        registration_id INTEGER, olympiad_registration_id INTEGER, webinar_certificate_id INTEGER,
        certificate_id INTEGER, course_enrollment_id INTEGER, is_free_promotion INTEGER DEFAULT 0,
        covered_by_subscription INTEGER DEFAULT 0);
    CREATE TABLE registrations (id INTEGER PRIMARY KEY, user_id INTEGER, status TEXT);
    CREATE TABLE olympiad_registrations (id INTEGER PRIMARY KEY, user_id INTEGER, status TEXT);
    CREATE TABLE webinar_certificates (id INTEGER PRIMARY KEY, user_id INTEGER, status TEXT);
    CREATE TABLE publication_certificates (id INTEGER PRIMARY KEY, user_id INTEGER, status TEXT);
    CREATE TABLE yookassa_refund_totals (payment_id TEXT PRIMARY KEY, payment_amount NUMERIC,
        refunded_amount NUMERIC, currency TEXT DEFAULT 'RUB');
    CREATE TABLE email_growth_assignments (hypothesis INTEGER, user_id INTEGER, variant TEXT,
        entity_id INTEGER, assigned_at TEXT, PRIMARY KEY (hypothesis, user_id));
    CREATE TABLE email_growth_events (hypothesis INTEGER, user_id INTEGER, event_name TEXT,
        entity_id INTEGER, occurred_at TEXT, PRIMARY KEY (hypothesis, user_id, event_name, entity_id));
    INSERT INTO subscription_plans VALUES ('basic','Базовый',390,1), ('pro','Про',790,1), ('other','Прочий',1,1);
    INSERT INTO registrations VALUES (1,1,'paid'),(2,1,'diploma_ready'),(3,2,'diploma_ready'),
        (4,2,'paid'),(5,2,'paid'),(6,2,'paid'),(7,2,'paid'),(8,2,'paid'),
        (9,2,'paid'),(10,2,'paid'),(11,2,'paid'),(12,2,'paid');
    INSERT INTO olympiad_registrations VALUES (3,2,'paid');
    INSERT INTO webinar_certificates VALUES (3,2,'ready');
    INSERT INTO publication_certificates VALUES (1,2,'ready'),(2,2,'ready'),(3,2,'paid'),(50,2,'ready');
    INSERT INTO orders VALUES
        (10,1,'succeeded','2025-01-31 10:00:00','p10',600,NULL),
        (20,2,'succeeded','2025-01-31 11:00:00','p20',450,NULL),
        (21,2,'pending','2025-01-30 11:00:00','p21',500,NULL),
        (22,2,'succeeded','2025-01-30 11:00:00','p22',0,NULL),
        (23,2,'succeeded','2025-01-30 11:00:00','p23',500,1),
        (24,2,'refunded','2025-01-30 11:00:00','p24',500,NULL),
        (25,2,'succeeded','2025-01-30 11:00:00','p25',500,NULL),
        (26,2,'succeeded','2025-01-30 11:00:00',NULL,500,NULL),
        (27,2,'succeeded',NULL,'p27',500,NULL),
        (28,2,'succeeded','2025-01-30 11:00:00','p28',500,NULL),
        (29,2,'succeeded','2025-01-30 11:00:00','p29',500,NULL),
        (30,2,'succeeded','2025-01-30 11:00:00','p20',450,NULL);
    INSERT INTO order_items (order_id,price,registration_id) VALUES
        (10,300,1),(10,300,2),(20,300,3),(20,0,4),(21,500,5),(22,500,6),(23,500,7),
        (24,500,8),(25,500,9),(26,500,10),(27,500,11),(28,500,3),(30,450,12);
    INSERT INTO order_items (order_id,price,course_enrollment_id) VALUES (29,500,9);
    INSERT INTO order_items (order_id,price,certificate_id,is_free_promotion,covered_by_subscription)
        VALUES (20,100,1,1,0),(20,200,2,0,1);
    INSERT INTO yookassa_refund_totals (payment_id,payment_amount,refunded_amount)
        VALUES ('p25',500,500),('p20',450,59.99);
    SQL);

checkH16(renderH16($pdo) === '' && renderH16($pdo, 2, 'success', 20) === '', 'Вместо двух документов засчитан один');
// Второй документ в одной корзине. Совпадающий ID другого вида — отдельный документ.
$pdo->exec('INSERT INTO order_items (order_id,price,olympiad_registration_id) VALUES (20,200,3)');
foreach ([10, 21, 22, 23, 24, 25, 26, 27, 28, 29, 30, 999] as $order) {
    checkH16(renderH16($pdo, 2, 'success', $order) === '', "Неверная опора $order");
}
foreach ([
    "UPDATE olympiad_registrations SET user_id=1",
    "UPDATE olympiad_registrations SET status='pending'",
    "UPDATE yookassa_refund_totals SET currency='USD' WHERE payment_id='p20'",
    "UPDATE subscription_plans SET is_active=0 WHERE slug='basic'",
    "UPDATE subscription_plans SET price_monthly=0",
    "INSERT INTO user_subscriptions VALUES (2,'active',NULL,NULL)",
    "INSERT INTO user_subscriptions VALUES (2,'active','2025-01-01','2099-01-01')",
    "INSERT INTO user_subscriptions VALUES (2,'active','2098-01-01','2099-01-01')",
    "UPDATE orders SET payment_status='pending' WHERE id=23",
    "UPDATE orders SET payment_status='processing' WHERE id=23",
] as $change) {
    $pdo->beginTransaction();
    $pdo->exec("UPDATE subscription_plans SET is_active=0 WHERE slug='pro'");
    $pdo->exec($change);
    checkH16(renderH16($pdo) === '' && EmailGrowthExperiment::assigned($pdo, 16, 2) === null,
        "Назначение при недоступном предложении или документе ($change)");
    $pdo->rollBack();
}
checkH16(!$pdo->query('SELECT COUNT(*) FROM email_growth_assignments')->fetchColumn(), 'Раннее назначение');
checkH16(renderH16($pdo, 1) === '' && EmailGrowthExperiment::assigned($pdo, 16, 1) === 'A', 'Контроль изменён');
checkH16(!$pdo->query('SELECT COUNT(*) FROM email_growth_events')->fetchColumn(), 'Лишнее событие в контроле');

$pdo->exec("INSERT INTO user_subscriptions VALUES (2,'active',NULL,'2024-01-01'),(8,'active',NULL,NULL)");
$html = renderH16($pdo, 2, 'success', 20);
checkH16(EmailGrowthExperiment::assigned($pdo, 16, 2) === 'B', 'Нет назначения B');
foreach (['02.01.2025 по 31.01.2025', 'за 2 документа', '390,01 ₽', 'Базовый', '390 ₽ за месяц',
          'подписка обойдётся на 0,01 ₽ дешевле', 'href="/podpiska/"'] as $part) {
    checkH16(str_contains($html, $part), "В сравнении отсутствует $part");
}
checkH16(renderH16($pdo) === $html, 'Кабинет расходится с подтверждением оплаты');
if (is_file(__DIR__ . '/../classes/EmailGrowthDocuments.php')) {
    require_once __DIR__ . '/../classes/EmailGrowthDocuments.php';
    $receipt = ['id'=>20, 'user_id'=>2, 'payment_status'=>'succeeded', 'final_amount'=>450,
        'items'=>[['registration_id'=>3, 'price'=>300], ['olympiad_registration_id'=>3, 'price'=>200]]];
    checkH16(EmailGrowthDocuments::success($pdo, null, $receipt) === ''
        && EmailGrowthDocuments::success($pdo, 1, $receipt) === '', 'Доступ к чужому расчёту');
    checkH16(EmailGrowthDocuments::success($pdo, 2, $receipt) === $html
        && EmailGrowthDocuments::cabinet($pdo, 2) === $html, 'Встраивание в общий слой');
}
checkH16($pdo->query('SELECT hypothesis,user_id,event_name,entity_id FROM email_growth_events')->fetchAll(PDO::FETCH_NUM)
    === [[16,2,'shown',20]], 'Неверное событие, дубль или вымышленный клик');
checkH16((int)$pdo->query('SELECT entity_id FROM email_growth_assignments WHERE user_id=2')->fetchColumn() === 20,
    'Назначение не привязано к заказу');
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = 'all';
$pdo->beginTransaction();
checkH16(renderH16($pdo) === '', 'Нет повтора в кабинете после страницы оплаты');
$pdo->exec('DELETE FROM email_growth_events');
checkH16(renderH16($pdo) === $html && renderH16($pdo, 2, 'success', 20) === '', 'Один расчёт по последней покупке');
$pdo->rollBack();
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '16';

$pdo->exec("UPDATE yookassa_refund_totals SET refunded_amount=60 WHERE payment_id='p20'");
$same = renderH16($pdo);
checkH16(str_contains($same, 'Столько же') && !str_contains($same, 'дешевле'), 'Выгода при равенстве');
$pdo->exec("UPDATE yookassa_refund_totals SET refunded_amount=60.01 WHERE payment_id='p20'");
$less = renderH16($pdo);
checkH16(str_contains($less, '389,99 ₽') && str_contains($less, 'Разовая оплата этих документов обошлась на 0,01 ₽ дешевле')
    && !str_contains($less, 'подписка обойдётся'), 'Разовые платежи дешевле');

$pdo->exec("UPDATE subscription_plans SET is_active=0 WHERE slug='basic'");
$pdo->exec("UPDATE subscription_plans SET name='<img src=x onerror=alert(1)>', price_monthly=799.50 WHERE slug='pro'");
$pdo->exec("INSERT INTO orders VALUES (31,2,'succeeded','2025-02-01 10:00:00','p31',1000,NULL),
    (32,2,'succeeded','2025-01-02 23:59:59','p32',5000,NULL)");
$pdo->exec("INSERT INTO order_items(order_id,price,certificate_id) VALUES (31,300,3),(32,5000,50)");
$pdo->exec('INSERT INTO order_items(order_id,price,webinar_certificate_id) VALUES (31,200,3)');
$pdo->exec('INSERT INTO order_items(order_id,price,course_enrollment_id) VALUES (31,500,9)');
$pdo->exec("INSERT INTO yookassa_refund_totals VALUES ('p31',1000,100,'RUB')");
$mixed = renderH16($pdo);
checkH16(str_contains($mixed, 'за 4 документа') && str_contains($mixed, 'примерно <strong>839,99 ₽') && str_contains($mixed, '40,49 ₽'),
    'Смешанный заказ, период или доля возврата');
checkH16(str_contains($mixed, '799,50 ₽') && str_contains($mixed, '&lt;img') && !str_contains($mixed, '<img'),
    'Действующий тариф или экранирование');
checkH16(renderH16($pdo, 2, 'success', 20) === '' && renderH16($pdo, 2, 'success', 31) === $mixed, 'Старый заказ');
$pdo->exec("UPDATE yookassa_refund_totals SET refunded_amount=450 WHERE payment_id='p20'");
$pdo->exec('DELETE FROM order_items WHERE order_id=31 AND certificate_id IS NOT NULL');
checkH16(str_contains(renderH16($pdo), 'за 2 документа '), 'Осталась другая оплата документа из заказа 20');
$pdo->exec("UPDATE orders SET payment_status='refunded' WHERE id=28");
checkH16(str_contains(renderH16($pdo), 'за 1 документ '), 'Давняя покупка должна влиять только на порог');
$pdo->exec("UPDATE orders SET payment_status='refunded' WHERE id=32");
checkH16(renderH16($pdo) === '', 'После возврата остался один документ');
$pdo->exec("INSERT INTO yookassa_refund_totals VALUES ('p32',5000,200,'RUB')");
checkH16(renderH16($pdo) !== '', 'Уточнённый частичный возврат старого заказа');
$pdo->exec("INSERT INTO user_subscriptions VALUES (2,'active',NULL,NULL)");
checkH16(renderH16($pdo) === '', 'Действующая подписка после назначения');
$pdo->exec('DELETE FROM user_subscriptions WHERE user_id=2');

// Две ожидаемые ошибки без доступа к конфигурации сайта и внешним сервисам.
$pdo->exec('DROP TABLE email_growth_assignments');
checkH16(renderH16($pdo) === '', 'Нет возврата к штатному пути при null');
checkH16(renderH16($offline) === '' && $offline->calls === 1, 'Ошибка SQL вышла наружу');
define('PRICING_AB_ACTIVE', true);
$_GET['pm'] = 'B';
checkH16(renderH16($offline) === '' && $offline->calls === 1, 'Включено при запрете разовых покупок');
echo "OK H16 (SQLite)\n";
