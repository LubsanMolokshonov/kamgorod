<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/../classes/EmailGrowthH18.php';

// Используем штатные EmailGrowthExperiment и CartRecommendation без конфигурации сайта.
final class H18TestPdo extends PDO
{
    public int $queries = 0;
    public ?Closure $beforeTransaction = null;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        ++$this->queries;
        return parent::prepare($query, $options);
    }

    public function beginTransaction(): bool
    {
        if ($this->beforeTransaction) {
            $callback = $this->beforeTransaction;
            $this->beforeTransaction = null;
            $callback();
        }
        return parent::beginTransaction();
    }
}

function h18Check(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new RuntimeException($reason);
    }
}

function h18Fixture(int $userId = 3, int $seconds = 90000, string $dsn = 'sqlite::memory:'): H18TestPdo
{
    $db = new H18TestPdo($dsn, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec(<<<'SQL'
        CREATE TABLE email_growth_assignments(hypothesis INTEGER, user_id INTEGER, variant, entity_id INTEGER, assigned_at,
            PRIMARY KEY(hypothesis, user_id));
        CREATE TABLE email_growth_events(hypothesis INTEGER, user_id INTEGER, event_name, entity_id INTEGER,
            occurred_at, PRIMARY KEY(hypothesis,user_id,event_name,entity_id));
        CREATE TABLE orders(id INTEGER PRIMARY KEY, user_id INTEGER, payment_status, final_amount REAL,
            paid_at TEXT, yookassa_payment_id, subscription_plan_id);
        CREATE TABLE yookassa_refund_totals(payment_id, refunded_amount REAL);
        CREATE TABLE user_subscriptions(user_id INTEGER, status, started_at, expires_at);
        CREATE TABLE max_course_recommendations(order_id, user_id, status, send_started_at);
        CREATE TABLE order_items(order_id INTEGER, registration_id, olympiad_registration_id,
            webinar_certificate_id, certificate_id, price REAL, is_free_promotion, covered_by_subscription);
        CREATE TABLE registrations(id INTEGER PRIMARY KEY, user_id INTEGER, competition_id, status);
        CREATE TABLE olympiad_registrations(id INTEGER PRIMARY KEY, user_id INTEGER, olympiad_id, status);
        CREATE TABLE publication_certificates(id INTEGER PRIMARY KEY, user_id INTEGER, publication_id, status);
        CREATE TABLE webinar_certificates(id INTEGER PRIMARY KEY, user_id INTEGER, webinar_id, status, registration_id);
        CREATE TABLE webinar_registrations(id, user_id, webinar_id, status, full_name, organization, position, city);
        CREATE TABLE webinars(id, title, slug, certificate_price, status, certificate_hours, is_active, scheduled_at);
        CREATE TABLE olympiad_questions(olympiad_id);
        CREATE TABLE olympiad_results(user_id INTEGER, olympiad_id);
        CREATE TABLE olympiad_quiz_email_log(user_id INTEGER, olympiad_id, status);
        CREATE TABLE silent_reengagement_log(user_id INTEGER, campaign_code, segment, status, UNIQUE(campaign_code,user_id));
        CREATE TABLE email_events(user_id INTEGER, message_id);
        CREATE TABLE email_click_events(message_id, url);
        CREATE TABLE visits(user_id INTEGER, first_page_url, is_bot);
        CREATE TABLE audience_types(id INTEGER PRIMARY KEY, slug, is_active);
        CREATE TABLE audience_specializations(id INTEGER PRIMARY KEY, slug, specialization_type, is_active);
        CREATE TABLE user_specializations(user_id INTEGER, specialization_id);
        CREATE TABLE audience_type_specializations(audience_type_id, specialization_id);
        CREATE TABLE competitions(id INTEGER PRIMARY KEY, title, slug, display_order, price, category, is_active, redirect_to_slug);
        CREATE TABLE olympiads(id INTEGER PRIMARY KEY, title, slug, display_order, diploma_price, target_audience, is_active);
        INSERT INTO audience_types VALUES(1,'dou',1),(2,'spo',1);
        INSERT INTO audience_specializations VALUES(1,'matematika','subject',1),(2,'matematika','subject',1),
            (3,'istoriya','subject',1),(4,'pedagog','role',1);
        INSERT INTO audience_type_specializations VALUES(1,1),(1,2),(1,3),(1,4),(2,2);
        INSERT INTO order_items VALUES(81,11,NULL,NULL,NULL,200,0,0);
        INSERT INTO competitions VALUES
            (10,'Куплено','first',0,200,'creative',1,NULL),
            (12,'Предложение корзины','cart',1,220,'creative',1,NULL),
            (14,'Математика <script> & "Логика"','logic',3,210,'creative',1,NULL);
        INSERT INTO olympiads VALUES (12,'Из корзины','from-cart',1,190,'pedagogues_dou',1),
            (14,'Математика для дошкольников','math',4,190,'pedagogues_dou',1);
        INSERT INTO olympiad_questions VALUES(12),(14);
        SQL);
    foreach (['competition', 'olympiad', 'webinar', 'publication'] as $kind) {
        $db->exec("CREATE TABLE {$kind}_specializations({$kind}_id INTEGER, specialization_id INTEGER);
                   CREATE TABLE {$kind}_audience_types({$kind}_id INTEGER, audience_type_id INTEGER);
                   INSERT INTO {$kind}_specializations VALUES(10,1),(12,1),(14,2);
                   INSERT INTO {$kind}_audience_types VALUES(10,1),(12,1),(14,1)");
    }
    $paid = new DateTimeImmutable('@' . (time() - $seconds));
    $db->prepare("INSERT INTO orders VALUES(81,?,'succeeded',200,?,'payment',NULL)")
        ->execute([$userId, $paid->setTimezone(new DateTimeZone('Europe/Moscow'))->format('Y-m-d H:i:s')]);
    $db->prepare("INSERT INTO registrations VALUES(11,?,10,'diploma_ready')")->execute([$userId]);
    return $db;
}

function h18Show(PDO $db, int $userId = 3): string
{
    ob_start();
    $html = EmailGrowthH18::render($db, $userId, 'cabinet', null);
    h18Check(ob_get_clean() === '', 'Вывод в обход render');
    return $html;
}

function h18NoAssignment(PDO $db, string $reason): void
{
    h18Check(h18Show($db) === '', $reason);
    h18Check(!$db->query('SELECT 1 FROM email_growth_assignments WHERE hypothesis=18')->fetchColumn(), $reason . ' — назначение');
    h18Check(!$db->query('SELECT 1 FROM email_growth_events WHERE hypothesis=18')->fetchColumn(), $reason . ' — событие');
}

date_default_timezone_set('Asia/Tomsk');
$db = h18Fixture();
unset($_ENV['EMAIL_GROWTH_EXPERIMENTS']);
$before = $db->queries;
h18Check(h18Show($db) === '', 'По умолчанию выключено');
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '18,5';
h18Check(h18Show($db) === '', 'Одновременный запуск с H05');
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '18';
foreach ([[3,'success',81], [3,'cabinet',81], [0,'cabinet',null], [3,'other',null]] as $args) {
    h18Check(EmailGrowthH18::render($db, ...$args) === '', 'Чужая площадка или гость');
}
$_SERVER['HTTP_SEC_PURPOSE'] = 'prefetch';
h18Check(h18Show($db) === '', 'Предзагрузка');
unset($_SERVER['HTTP_SEC_PURPOSE']);
$_SERVER['REQUEST_METHOD'] = 'HEAD';
h18Check(h18Show($db) === '', 'HEAD');
$_SERVER['REQUEST_METHOD'] = 'GET';
$db->beginTransaction();
h18Check(h18Show($db) === '' && $db->inTransaction(), 'Затронута внешняя транзакция');
$db->rollBack();
h18Check($before === $db->queries, 'Лишние запросы до входа');

// Для текущей версии общего распределения 1 попадает в A, 3 в B.
$a = h18Fixture(1);
h18Check(h18Show($a, 1) === '' && h18Show($a, 1) === '' && EmailGrowthExperiment::assigned($a, 18, 1) === 'A'
    && !$a->query('SELECT 1 FROM email_growth_events')->fetchColumn(), 'Контроль A');
$html = h18Show($db);
h18Check(EmailGrowthExperiment::assigned($db, 18, 3) === 'B'
    && (int)$db->query('SELECT entity_id FROM email_growth_assignments')->fetchColumn() === 81, 'Вариант B');
h18Check(substr_count($html, 'href=') === 1 && str_contains($html, 'href="/konkursy/logic/"')
    && str_contains($html, '&lt;script&gt; &amp; &quot;Логика&quot;'), 'Безопасная тематическая карточка');
h18Check(h18Show($db) === '' && $db->query('SELECT hypothesis,user_id,event_name,entity_id FROM email_growth_events')
    ->fetchAll(PDO::FETCH_NUM) === [[18,3,'shown',81]], 'Повтор или неверное событие');
foreach ([86400 - 60, 86400, 172800 - 60, 172800, -60] as $seconds) {
    h18Check((h18Show(h18Fixture(3, $seconds)) !== '') === ($seconds >= 86400 && $seconds < 172800),
        "Ошибка окна $seconds секунд");
}

foreach ([
    'нет даты' => 'UPDATE orders SET paid_at=NULL',
    'чужая оплата' => 'UPDATE orders SET user_id=4',
    'чужая заявка' => 'UPDATE registrations SET user_id=4',
    'нет выдачи' => "UPDATE registrations SET status='pending'",
    'не оплачено' => "UPDATE orders SET payment_status='pending'",
    'бесплатно' => 'UPDATE orders SET final_amount=0',
    'подписка' => 'UPDATE orders SET subscription_plan_id=1',
    'активный подписчик' => "INSERT INTO user_subscriptions VALUES(3,'active',NULL,NULL)",
    'возврат' => "INSERT INTO yookassa_refund_totals VALUES('payment',200)",
    'частичный возврат' => "INSERT INTO yookassa_refund_totals VALUES('payment',100)",
    'бесплатная позиция' => 'UPDATE order_items SET is_free_promotion=1',
    'по подписке' => 'UPDATE order_items SET covered_by_subscription=1',
    'нет цены' => 'UPDATE order_items SET price=0',
    'повтор в первые сутки' => "INSERT INTO orders SELECT 77,3,'succeeded',1,datetime(paid_at,'+4 hours'),'two',NULL FROM orders",
    'повтор с частичным возвратом' => "INSERT INTO orders SELECT 88,3,'refunded',100,paid_at,'two',NULL FROM orders;
        INSERT INTO yookassa_refund_totals VALUES('two',50)",
    'старая покупка' => "INSERT INTO orders SELECT 90,3,'succeeded',1,datetime(paid_at,'-90 days'),'old',NULL FROM orders",
    'уже предлагали КПК' => "INSERT INTO email_growth_events VALUES(5,3,'sent',81,'')",
    'уже показано H07' => "INSERT INTO email_growth_events VALUES(7,3,'shown',81,'')",
    'предыдущая карточка H07' => "INSERT INTO email_growth_events VALUES(7,3,'clicked',40,'')",
    'очередь MAX' => "INSERT INTO max_course_recommendations VALUES(81,3,'processing',NULL)",
    'неактивная аудитория' => 'UPDATE audience_types SET is_active=0',
    'другая аудитория' => 'UPDATE competition_audience_types SET audience_type_id=2 WHERE competition_id=10',
    'только роль' => "UPDATE audience_specializations SET specialization_type='role'",
    'нет предмета' => "UPDATE audience_specializations SET is_active=0 WHERE id=1",
    'другая тема' => 'UPDATE competition_specializations SET specialization_id=3 WHERE competition_id=10',
    'предмет и аудитория двух разных документов' => "UPDATE competition_specializations SET specialization_id=3 WHERE competition_id=10;
        INSERT INTO webinar_certificates VALUES(22,3,10,'ready',1);
        INSERT INTO order_items VALUES(81,NULL,NULL,22,NULL,100,0,0);
        UPDATE webinar_audience_types SET audience_type_id=2 WHERE webinar_id=10",
    'всё куплено или оформлено' => "INSERT INTO registrations VALUES(22,3,14,'paid');
        INSERT INTO olympiad_registrations VALUES(24,3,14,'pending')",
    'скрыты и нет вопросов' => 'UPDATE competitions SET is_active=0 WHERE id=14; DELETE FROM olympiad_questions',
    'нельзя переходить' => "UPDATE competitions SET slug='bad/../path' WHERE id=14;
        UPDATE olympiads SET diploma_price=0 WHERE id=14",
    'реактивация' => "INSERT INTO silent_reengagement_log VALUES(3,'silent_reengagement_10','D','sent');
        INSERT INTO registrations VALUES(22,3,14,'pending')",
    'уже предложены' => "INSERT INTO visits VALUES(3,'/konkursy/logic/?from=mail',0);
        INSERT INTO olympiad_quiz_email_log VALUES(3,14,'sent')",
    'история прохождения' => "UPDATE competitions SET redirect_to_slug='new' WHERE id=14;
        INSERT INTO olympiad_results VALUES(3,14)",
    'нет назначения' => 'CREATE TRIGGER ignore_assignment BEFORE INSERT ON email_growth_assignments BEGIN SELECT RAISE(IGNORE); END',
    'нет записи показа' => 'CREATE TRIGGER ignore_shown BEFORE INSERT ON email_growth_events BEGIN SELECT RAISE(IGNORE); END',
] as $reason => $sql) {
    $db = h18Fixture();
    $db->exec($sql);
    h18NoAssignment($db, $reason);
}

$db = h18Fixture();
$db->exec("INSERT INTO email_growth_assignments VALUES(18,3,'B',79,'2026-01-01 00:00:00')");
h18Check(h18Show($db) === '' && !$db->query('SELECT 1 FROM email_growth_events')->fetchColumn(),
    'Нельзя менять опорный заказ при повторном входе');

foreach ([
    "INSERT INTO olympiad_registrations VALUES(22,3,10,'paid'); UPDATE order_items SET registration_id=NULL,olympiad_registration_id=22",
    "INSERT INTO webinar_certificates VALUES(22,3,10,'ready',1); UPDATE order_items SET registration_id=NULL,webinar_certificate_id=22",
    "INSERT INTO publication_certificates VALUES(22,3,10,'ready'); UPDATE order_items SET registration_id=NULL,certificate_id=22",
] as $sql) {
    $db = h18Fixture();
    $db->exec($sql);
    $db->exec("INSERT INTO email_events VALUES(3,'one'),(4,'two');
        INSERT INTO email_click_events VALUES('one','https://fgos.pro/konkursy/logic/'), ('two','/olimpiady/math/');
        INSERT INTO visits VALUES(3,'/konkursy/cart/',0);
        INSERT INTO orders SELECT 99,3,'succeeded',0,paid_at,NULL,NULL FROM orders WHERE id=81;
        INSERT INTO orders SELECT 98,3,'failed',200,paid_at,NULL,NULL FROM orders WHERE id=81");
    h18Check(str_contains(h18Show($db), 'href="/olimpiady/math/"'), 'История переходов и тип документа');
}

// Две вкладки уже выполнили подбор. Вторая успевает завершить показ до записи первой.
$file = tmpfile();
$dsn = 'sqlite:' . stream_get_meta_data($file)['uri'];
$db = h18Fixture(3, 90000, $dsn);
$second = new PDO($dsn);
$other = '';
$db->beforeTransaction = static function () use ($second, &$other): void {
    $other = h18Show($second);
};
h18Check(h18Show($db) === '' && $other !== '' && (int)$second->query('SELECT COUNT(*) FROM email_growth_events')->fetchColumn() === 1,
    'Одновременные открытия кабинета');
unset($second, $db);
fclose($file);

foreach ([1, 3] as $userId) {
    $db = h18Fixture($userId);
    $db->beforeTransaction = static function () use ($db): void {
        $db->exec("INSERT INTO orders SELECT 82,user_id,'succeeded',50,datetime(paid_at,'+25 hours'),'new',NULL FROM orders");
    };
    h18Check(h18Show($db, $userId) === '' && !$db->query('SELECT 1 FROM email_growth_assignments')->fetchColumn(),
        'Оплата во время подбора');
}
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = 'all';
$db = h18Fixture(1);
$db->exec("INSERT INTO email_growth_assignments VALUES(7,1,'B',81,'2026-01-01 00:00:00'),
    (5,1,'B',81,'2026-01-01 00:00:00');
    INSERT INTO email_growth_events VALUES(7,1,'started',81,''),(5,1,'skipped',81,'')");
h18Check(h18Show($db, 1) !== '' && h18Show($db, 1) === '', 'Само назначение H05 и H07 не блокирует H18');
echo "H18 OK\n";
