<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/../classes/EmailGrowthH07.php';
require_once __DIR__ . '/../includes/session.php';

function h07Check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function h07Account(int $id): void
{
    $_SESSION = ['verified_account_id' => $id, 'user_id' => $id, 'account_auth_version' => 2, 'cart_db_loaded' => 1];
}

function h07Fixture(): PDO
{
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec(<<<'SQL'
        CREATE TABLE email_growth_assignments(hypothesis INTEGER, user_id INTEGER, variant TEXT, entity_id INTEGER,
            assigned_at TEXT, PRIMARY KEY(hypothesis, user_id));
        CREATE TABLE email_growth_events(hypothesis INTEGER, user_id INTEGER, event_name TEXT, entity_id INTEGER,
            occurred_at TEXT, PRIMARY KEY(hypothesis, user_id, event_name, entity_id));
        CREATE TABLE orders(id INTEGER PRIMARY KEY, user_id INTEGER, payment_status TEXT,
            final_amount INTEGER, paid_at TEXT, yookassa_payment_id TEXT);
        CREATE TABLE order_items(id INTEGER PRIMARY KEY, order_id INTEGER, registration_id INTEGER,
            olympiad_registration_id INTEGER, webinar_certificate_id INTEGER, certificate_id INTEGER,
            price INTEGER DEFAULT 100, is_free_promotion INTEGER DEFAULT 0, covered_by_subscription INTEGER DEFAULT 0);
        CREATE TABLE yookassa_refund_totals(payment_id TEXT PRIMARY KEY, refunded_amount INTEGER);
        CREATE TABLE registrations(id INTEGER PRIMARY KEY, user_id INTEGER, status TEXT, competition_id INTEGER);
        CREATE TABLE olympiad_registrations(id INTEGER PRIMARY KEY, user_id INTEGER, status TEXT, olympiad_id INTEGER);
        CREATE TABLE webinar_certificates(id INTEGER PRIMARY KEY, user_id INTEGER, status TEXT, webinar_id INTEGER);
        CREATE TABLE publication_certificates(id INTEGER PRIMARY KEY, user_id INTEGER, status TEXT, publication_id INTEGER);
        CREATE TABLE competitions(id INTEGER PRIMARY KEY, title TEXT, slug TEXT, display_order INTEGER, is_active INTEGER, redirect_to_slug TEXT);
        CREATE TABLE olympiads(id INTEGER PRIMARY KEY, title TEXT, slug TEXT, display_order INTEGER, is_active INTEGER);
        CREATE TABLE audience_specializations(id INTEGER PRIMARY KEY, is_active INTEGER);
        CREATE TABLE audience_types(id INTEGER PRIMARY KEY, is_active INTEGER);
        INSERT INTO audience_specializations VALUES (1,1),(2,1);
        INSERT INTO audience_types VALUES (1,1),(2,1);
        INSERT INTO orders VALUES
            (10,1,'succeeded',0,'2026-01-01',NULL), (11,1,'succeeded',100,'2026-01-02','full'),
            (12,1,'refunded',100,'2026-01-03','legacy'), (13,1,'succeeded',100,'2026-01-03','promo'),
            (14,1,'succeeded',100,'2026-01-04','course'), (15,1,'succeeded',100,'2026-01-04','foreign'),
            (16,1,'succeeded',100,'2026-01-04','sub'), (17,1,'pending',100,NULL,'pending'),
            (20,1,'succeeded',100,'2026-01-05','partial'), (21,1,'succeeded',100,'2026-01-05','later'),
            (22,2,'succeeded',100,'2026-01-06','control'), (25,5,'succeeded',100,'2026-01-07','web'),
            (26,6,'succeeded',100,'2026-01-08','pub'), (30,10,'succeeded',100,'2026-01-09','multi');
        INSERT INTO yookassa_refund_totals VALUES ('full',100), ('partial',10);
        INSERT INTO registrations VALUES (100,1,'paid',1),(101,1,'diploma_ready',1),(102,2,'paid',1),
            (103,1,'pending',2),(104,1,'paid',4),(105,10,'paid',1);
        INSERT INTO olympiad_registrations VALUES (200,2,'diploma_ready',1),(201,10,'paid',2);
        INSERT INTO webinar_certificates VALUES (300,5,'ready',1);
        INSERT INTO publication_certificates VALUES (400,6,'paid',1);
        INSERT INTO order_items(id,order_id,registration_id) VALUES (10,10,101),(11,11,101),(12,12,101),
            (13,13,101),(14,14,NULL),(15,15,102),(16,16,101),(17,17,101),(20,20,100),(21,21,101),
            (31,20,103),(32,20,104),(33,30,105);
        UPDATE order_items SET is_free_promotion=1 WHERE id IN (13,32);
        UPDATE order_items SET covered_by_subscription=1 WHERE id=16;
        INSERT INTO order_items(id,order_id,olympiad_registration_id) VALUES (22,22,200),(34,30,201);
        INSERT INTO order_items(id,order_id,webinar_certificate_id) VALUES (25,25,300);
        INSERT INTO order_items(id,order_id,certificate_id) VALUES (26,26,400);
        INSERT INTO competitions VALUES (1,'Уже куплен','source',0,1,NULL),(2,'В заявках','pending',0,1,NULL),
            (3,'Другой возраст','age',0,1,NULL),(4,'Ещё одна работа','other',0,1,NULL),
            (5,'Другая тема','subject',0,1,NULL),(6,'Архив','closed',0,0,NULL),(7,'Дубль','duplicate',0,1,'source'),
            (8,'Краеведение','region',3,1,NULL);
        INSERT INTO olympiads VALUES (8,'История <script> & "Город"','history',2,1);
        SQL);
    foreach (['competition', 'olympiad', 'webinar', 'publication'] as $kind) {
        $pdo->exec("CREATE TABLE {$kind}_specializations({$kind}_id INTEGER, specialization_id INTEGER);
            CREATE TABLE {$kind}_audience_types({$kind}_id INTEGER, audience_type_id INTEGER);
            INSERT INTO {$kind}_specializations VALUES(1,1);
            INSERT INTO {$kind}_audience_types VALUES(1,1);");
    }
    $pdo->exec('INSERT INTO competition_specializations VALUES (2,1),(3,1),(4,1),(5,2),(6,1),(7,1),(8,1);
        INSERT INTO competition_audience_types VALUES (2,1),(3,2),(4,1),(5,1),(6,1),(7,1),(8,1);
        INSERT INTO olympiad_specializations VALUES (8,1),(2,2);
        INSERT INTO olympiad_audience_types VALUES (8,1),(2,1)');
    return $pdo;
}

session_start(['save_path' => sys_get_temp_dir(), 'use_cookies' => 0]);
ob_start();
$_SERVER['REQUEST_METHOD'] = 'GET';
h07Account(1);
$pdo = h07Fixture();
$events = static function (int $id) use ($pdo): array {
    $stmt = $pdo->prepare('SELECT event_name, entity_id FROM email_growth_events WHERE user_id = ? AND hypothesis = 7 ORDER BY event_name');
    $stmt->execute([$id]);
    return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
};
unset($_ENV['EMAIL_GROWTH_EXPERIMENTS']);
EmailGrowthH07::onPaid($pdo, 1, 20);
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '7';
foreach ([10,11,12,13,14,15,16,17,21,22] as $order) {
    EmailGrowthH07::onPaid($pdo, 1, $order);
}
EmailGrowthH07::onDownload($pdo, 'registration', 100, 10);
h07Check(EmailGrowthH07::render($pdo, 1, 'cabinet', null) === ''
    && !$pdo->query('SELECT COUNT(*) FROM email_growth_assignments')->fetchColumn(), 'Назначение вне первой оплаты');
$pdo->beginTransaction();
EmailGrowthH07::onPaid($pdo, 1, 20);
$pdo->commit();
h07Check(EmailGrowthExperiment::assigned($pdo, 7, 1) === null, 'Назначение до коммита');
foreach ([1 => 20, 2 => 22, 5 => 25, 6 => 26, 10 => 30] as $user => $order) {
    EmailGrowthH07::onPaid($pdo, $user, $order);
    h07Check(EmailGrowthExperiment::assigned($pdo, 7, $user) === ($user === 2 ? 'A' : 'B'), 'Группа входа');
}
foreach ([['success', null],['cabinet',20],['success',21],['success',22],['other',null]] as [$surface,$id]) {
    h07Check(EmailGrowthH07::render($pdo, 1, $surface, $id) === '', 'Чужой заказ или площадка');
}
foreach (['cabinet','success'] as $surface) {
    $html = EmailGrowthH07::render($pdo, 1, $surface, $surface === 'success' ? 20 : null);
    h07Check(str_contains($html, ' hidden') && !str_contains($html, '<a ') && !str_contains($html, 'Хотите'), 'Блок виден до выдачи');
}
foreach (['started','downloaded','shown','clicked'] as $action) {
    h07Check(!EmailGrowthH07::interaction($pdo, 1, 20, $action)['success'], 'Подделка события до выдачи');
}
foreach ([101,102,103,104] as $id) {
    EmailGrowthH07::onDownload($pdo, 'registration', $id, 10);
}
EmailGrowthH07::onDownload($pdo, 'registration', 100, false);
EmailGrowthH07::onDownload($pdo, 'registration', 100, 0);
$_SERVER['REQUEST_METHOD'] = 'HEAD';
EmailGrowthH07::onDownload($pdo, 'registration', 100, 10);
$_SERVER['REQUEST_METHOD'] = 'GET';
h07Check(!$events(1) && !EmailGrowthH07::interaction($pdo, 1, 20, 'check')['started'], 'Ложный старт');

// Гостевое право действует только на конкретную пару документа и заказа.
$_SESSION = [];
grantGuestResource('webinar_cert', 300, 5);
grantGuestOrder(26, 6);
EmailGrowthH07::onDownload($pdo, 'webinar_cert', 300, 123);
h07Check(!$events(5), 'Старт без гостевого права на исходный заказ');
grantGuestOrder(25, 5);
EmailGrowthH07::onDownload($pdo, 'webinar_cert', 300, 123);
h07Check($events(5) === ['started' => 25], 'Упущен гостевой старт');

foreach ([1 => ['registration',100,20], 2 => ['olympiad_reg',200,22], 5 => ['webinar_cert',300,25],
          6 => ['publication_cert',400,26], 10 => ['olympiad_reg',201,30]] as $user => [$type,$id,$order]) {
    h07Account($user);
    EmailGrowthH07::onDownload($pdo, $type, $id, 123);
    EmailGrowthH07::onDownload($pdo, $type, $id, 123);
    h07Check($events($user) === ['started' => $order], 'Не записан старт или задвоение');
    $html = EmailGrowthH07::render($pdo, $user, 'success', $order);
    if ($user === 2) {
        h07Check($html === '' && EmailGrowthH07::render($pdo, 2, 'cabinet', null) === ''
            && !EmailGrowthH07::interaction($pdo, 2, 22, 'check')['success'], 'Изменён контроль');
    } else {
        h07Check(substr_count($html, '<a ') === 1 && str_contains($html, 'Хотите добавить ещё одну работу по этой теме?')
            && !str_contains($html, '<script>'), 'Нет одной безопасной ссылки');
        h07Check(str_contains($html, $user === 10 ? '/konkursy/subject/' : ($user === 1 ? '/olimpiady/history/' : '/konkursy/source/')),
            'Неподходящая тема или аудитория');
    }
}
h07Account(10);
h07Check(EmailGrowthH07::render($pdo, 10, 'cabinet', null) === '', 'Неоднозначная тема в новой сессии');
h07Account(1);
$card = EmailGrowthH07::interaction($pdo, 1, 20, 'check')['card'];
h07Check(str_contains($card, '&lt;script&gt; &amp; &quot;Город&quot;')
    && str_contains(EmailGrowthH07::render($pdo, 1, 'cabinet', null), $card), 'Кабинет и обновление');
h07Check($events(1) === ['started' => 20], 'Серверный HTML засчитан за показ');
foreach (['shown','clicked','clicked'] as $action) {
    EmailGrowthH07::interaction($pdo, 1, 20, $action);
}
h07Check($events(1) === ['clicked' => 20,'shown' => 20,'started' => 20], 'События блока');
$pdo->exec('UPDATE olympiads SET is_active=0');
h07Check(str_contains(EmailGrowthH07::render($pdo, 1, 'cabinet', null), '/konkursy/region/'), 'Запасной конкурс');
$pdo->exec("UPDATE competitions SET slug='bad/slug' WHERE id=8");
h07Check(EmailGrowthH07::render($pdo, 1, 'cabinet', null) === '', 'Неверный URL');
$pdo->exec("UPDATE competitions SET slug='region' WHERE id=8; UPDATE audience_specializations SET is_active=0");
h07Check(EmailGrowthH07::render($pdo, 1, 'cabinet', null) === '', 'Нет активной темы');
$pdo->exec('UPDATE audience_specializations SET is_active=1');
$pdo->exec("UPDATE registrations SET status='pending' WHERE id=100");
h07Check(EmailGrowthH07::render($pdo, 1, 'cabinet', null) === '', 'Доступ к документу отозван');
$pdo->exec("UPDATE registrations SET status='paid' WHERE id=100");
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '5,7';
h07Check(EmailGrowthH07::render($pdo, 1, 'cabinet', null) === '', 'Конфликт флагов');
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '7';
$pdo->exec("UPDATE yookassa_refund_totals SET refunded_amount=100 WHERE payment_id='partial'");
EmailGrowthH07::onPaid($pdo, 1, 21);
h07Check(EmailGrowthH07::render($pdo, 1, 'cabinet', null) === ''
    && !EmailGrowthH07::interaction($pdo, 1, 20, 'check')['success'], 'Подмена заказа после полного возврата');
$pdo->exec("UPDATE email_growth_assignments SET assigned_at='2020-01-01 00:00:00' WHERE user_id=5");
h07Check(EmailGrowthH07::render($pdo, 5, 'success', 25) === '', 'Истекли 30 суток');
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = 'all';
$pdo = h07Fixture();
h07Account(1);
EmailGrowthH07::onPaid($pdo, 1, 20);
$waiting = false;
h07Check(EmailGrowthH07::render($pdo, 1, 'cabinet', null, $waiting) !== '' && $waiting, 'Ожидание выдачи');
EmailGrowthH07::onDownload($pdo, 'registration', 100, 10);
h07Check(EmailGrowthH07::render($pdo, 1, 'cabinet', null, $waiting) !== '' && !$waiting, 'Карточка после выдачи');
$pdo->beginTransaction();
$pdo->exec("INSERT INTO email_growth_events VALUES(18,1,'shown',20,'')");
h07Check(EmailGrowthH07::render($pdo, 1, 'cabinet', null) === ''
    && !EmailGrowthH07::interaction($pdo, 1, 20, 'check')['success'], 'После H18 не выдаём вторую рекомендацию');
$pdo->rollBack();
h07Check(EmailGrowthH07::interaction($pdo, 1, 20, 'shown')['success']
    && EmailGrowthH07::render($pdo, 1, 'cabinet', null) === ''
    && EmailGrowthH07::interaction($pdo, 1, 20, 'clicked')['success'], 'После просмотра учитываем только взаимодействие');
session_destroy();
h07Check(ob_get_clean() === '', 'Вывод в документ или страницу в обход render');
echo "H07 OK\n";
