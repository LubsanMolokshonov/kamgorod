<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

// Реальный распределитель, сессия и проверка CSRF. База только в памяти, без конфигурации сайта.
require_once __DIR__ . '/../classes/EmailGrowthH13.php';
require_once __DIR__ . '/../classes/EmailGrowthDocuments.php';

function checkH13(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function accountH13(int $id): void
{
    $_SESSION = ['account_auth_version' => 2, 'verified_account_id' => $id,
        'user_id' => $id, 'cart_db_loaded' => 1, 'csrf_token' => 'sample"<>&'];
}

function cabinetH13(PDO $pdo, int $id = 2): string
{
    $_SERVER['REQUEST_METHOD'] = 'GET';
    accountH13($id);
    ob_start();
    $html = EmailGrowthH13::render($pdo, $id, 'cabinet', null);
    checkH13(ob_get_clean() === '', 'render вывел текст вместо возврата строки');
    return $html;
}

function postH13(PDO $pdo, string $event, array $override = []): ?array
{
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = $override + ['event' => $event, 'order_id' => '22', 'csrf_token' => 'sample"<>&'];
    return EmailGrowthH13::respond($pdo);
}

session_start();
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec(<<<'SQL'
CREATE TABLE email_growth_assignments(hypothesis INTEGER, user_id INTEGER, variant TEXT, entity_id INTEGER,
    assigned_at TEXT, PRIMARY KEY(hypothesis,user_id));
CREATE TABLE email_growth_events(hypothesis INTEGER, user_id INTEGER, event_name TEXT, entity_id INTEGER,
    occurred_at TEXT, PRIMARY KEY(hypothesis,user_id,event_name,entity_id));
CREATE TABLE orders(id INTEGER PRIMARY KEY, user_id INTEGER, payment_status TEXT DEFAULT 'succeeded',
    final_amount INTEGER DEFAULT 100, paid_at TEXT, yookassa_payment_id TEXT, subscription_plan_id INTEGER);
CREATE TABLE order_items(order_id INTEGER, price INTEGER DEFAULT 100, is_free_promotion INTEGER DEFAULT 0,
    covered_by_subscription INTEGER DEFAULT 0, registration_id INTEGER, olympiad_registration_id INTEGER,
    webinar_certificate_id INTEGER, certificate_id INTEGER);
CREATE TABLE yookassa_refund_totals(payment_id TEXT PRIMARY KEY, refunded_amount INTEGER);
CREATE TABLE registrations(id INTEGER PRIMARY KEY, user_id INTEGER, status TEXT);
CREATE TABLE olympiad_registrations(id INTEGER PRIMARY KEY, user_id INTEGER, status TEXT);
CREATE TABLE webinar_certificates(id INTEGER PRIMARY KEY, user_id INTEGER, status TEXT);
CREATE TABLE publication_certificates(id INTEGER PRIMARY KEY, user_id INTEGER, status TEXT);
CREATE TABLE courses(id INTEGER PRIMARY KEY, program_type TEXT);
CREATE TABLE course_enrollments(course_id INTEGER, user_id INTEGER, status TEXT);
INSERT INTO courses VALUES(1,'pp'),(2,'kpk');
INSERT INTO registrations VALUES(101,1,'diploma_ready'),(102,2,'diploma_ready');
INSERT INTO olympiad_registrations VALUES(202,2,'diploma_ready');
INSERT INTO webinar_certificates VALUES(302,2,'ready');
INSERT INTO publication_certificates VALUES(402,2,'ready');
INSERT INTO orders(id,user_id,paid_at,yookassa_payment_id) VALUES
    (11,1,datetime('now','-1 day'),'pay11'), (22,2,datetime('now','-1 day'),'pay22');
INSERT INTO order_items(order_id,registration_id) VALUES(11,101),(22,102);
SQL);
$assigned = static fn() => (int)$pdo->query('SELECT COUNT(*) FROM email_growth_assignments')->fetchColumn();
$events = static fn() => $pdo->query('SELECT event_name FROM email_growth_events ORDER BY rowid')->fetchAll(PDO::FETCH_COLUMN);

unset($_ENV['EMAIL_GROWTH_EXPERIMENTS']);
checkH13(cabinetH13($pdo) === '', 'По умолчанию блок должен быть выключен');
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '13,7';
checkH13(cabinetH13($pdo) === '', 'Конфликт экспериментов');
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '13';
foreach ([[2,'success',22], [2,'cabinet',22], [2,'other',null], [0,'cabinet',null], [3,'cabinet',null]] as $args) {
    checkH13(EmailGrowthH13::render($pdo, ...$args) === '', 'Недопустимый вход');
}
checkH13(postH13($pdo, 'started') === null, 'POST до входа в эксперимент');
checkH13(EmailGrowthH13::render($pdo, 2, 'cabinet', null) === '', 'Назначение на POST');
checkH13(!$assigned() && !$events(), 'Появилось раннее назначение или событие');

foreach ([
    "UPDATE orders SET payment_status='pending'", "UPDATE orders SET payment_status='refunded'",
    'UPDATE orders SET final_amount=0', 'UPDATE orders SET subscription_plan_id=1',
    'UPDATE orders SET yookassa_payment_id=NULL', "UPDATE orders SET paid_at=datetime('now','-31 days')",
    "UPDATE orders SET paid_at=datetime('now','+1 day')", 'UPDATE orders SET user_id=1',
    "INSERT INTO yookassa_refund_totals VALUES('pay22',1)",
    'UPDATE order_items SET price=0', 'UPDATE order_items SET is_free_promotion=1',
    'UPDATE order_items SET covered_by_subscription=1', 'UPDATE order_items SET registration_id=NULL',
    "UPDATE registrations SET status='paid'", 'UPDATE registrations SET user_id=1',
    "INSERT INTO course_enrollments VALUES(1,2,'paid')", "INSERT INTO course_enrollments VALUES(1,2,'new')",
] as $change) {
    $pdo->beginTransaction();
    $pdo->exec($change);
    checkH13(cabinetH13($pdo) === '' && !$assigned(), "Лишнее назначение после $change");
    $pdo->rollBack();
}

// Не удалось сохранить первое назначение — никаких показов.
$pdo->exec('CREATE TRIGGER ignore_h13 BEFORE INSERT ON email_growth_assignments BEGIN SELECT RAISE(IGNORE); END');
checkH13(cabinetH13($pdo) === '' && !$assigned() && !$events(), 'Показ без сохранённого варианта');
$pdo->exec('DROP TRIGGER ignore_h13');

// Для H13 штатное распределение v1 даёт аккаунту 1 вариант A, аккаунту 2 вариант B.
checkH13(cabinetH13($pdo, 1) === '' && EmailGrowthExperiment::assigned($pdo, 13, 1) === 'A', 'Контроль');
checkH13(postH13($pdo, 'started', ['order_id'=>'11']) === null && !$events(), 'Контроль получил консультацию');
$pdo->exec("INSERT INTO course_enrollments VALUES(1,2,'cancelled'),(2,2,'paid'),(1,3,'new')");
foreach (['olympiad_registration_id'=>202, 'webinar_certificate_id'=>302, 'certificate_id'=>402] as $key => $value) {
    $pdo->beginTransaction();
    $pdo->exec("UPDATE order_items SET registration_id=NULL, $key=$value WHERE order_id=22");
    checkH13(cabinetH13($pdo) !== '', "Пропущен документ $key");
    $pdo->rollBack();
}
$html = cabinetH13($pdo);
checkH13(EmailGrowthExperiment::assigned($pdo, 13, 2) === 'B' && $assigned() === 2, 'Вариант B');
checkH13(str_contains($html, 'Хочу освоить новую специальность') && !str_contains(mb_strtolower($html), 'консультаци')
    && !str_contains($html, '/kursy/') && str_contains($html, 'sample&quot;&lt;&gt;&amp;'), 'Первый экран или экранирование');
checkH13(EmailGrowthDocuments::cabinet($pdo, 2) === $html && !$events(), 'Рендер ошибочно засчитан показом');

$_SESSION = [];
checkH13(postH13($pdo, 'started') === null, 'Гость');
accountH13(2);
foreach ([['order_id'=>'11'], ['csrf_token'=>'wrong'], ['csrf_token'=>[]], ['event'=>'submitted'], ['event'=>'clicked']] as $bad) {
    checkH13(postH13($pdo, 'started', $bad) === null, 'Недопустимое действие или клик до интереса');
}
$_SERVER['REQUEST_METHOD'] = 'GET';
checkH13(EmailGrowthH13::respond($pdo) === null && !$events(), 'Недопустимый запрос записал событие');

$pdo->exec("INSERT INTO orders(id,user_id,paid_at,yookassa_payment_id) VALUES(23,2,datetime('now'),'pay23');
            INSERT INTO order_items(order_id,certificate_id) VALUES(23,402)");
checkH13(str_contains(cabinetH13($pdo), 'data-order="22"') && postH13($pdo, 'shown', ['order_id'=>'23']) === null,
    'Новый заказ сменил опорный');
$pdo->beginTransaction();
postH13($pdo, 'started');
checkH13($events() === ['shown','started'], 'Быстрое нажатие до ответа наблюдателя');
$pdo->rollBack();
checkH13(postH13($pdo, 'shown') === ['success'=>true] && $events() === ['shown'], 'Показ');
$offer = postH13($pdo, 'started');
checkH13(($offer['url'] ?? '') === '/kursy/perepodgotovka/' && str_contains($offer['label'], 'консультаци')
    && str_contains($offer['message'], 'Получить консультацию')
    && $events() === ['shown','started'], 'Отметка интереса должна открыть только подсказку');
postH13($pdo, 'clicked');
postH13($pdo, 'clicked');
postH13($pdo, 'started');
checkH13($events() === ['shown','started','clicked'], 'Дубли событий или фиктивная заявка');
checkH13((int)$pdo->query('SELECT COUNT(*) FROM email_growth_events WHERE user_id=2 AND hypothesis=13 AND entity_id=22')
    ->fetchColumn() === 3, 'Неверный объект события');
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '';
checkH13(postH13($pdo, 'started') === null && cabinetH13($pdo) === '', 'Остановка эксперимента');
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = 'all';
$pdo->beginTransaction();
$pdo->exec("DELETE FROM email_growth_events;
            UPDATE orders SET paid_at=datetime('now','-24 hours') WHERE id=22");
checkH13(cabinetH13($pdo) === '' && postH13($pdo, 'started') === null, 'До конца вторых суток приоритет у H18');
$pdo->exec("UPDATE orders SET paid_at=datetime('now','-48 hours') WHERE id=22");
checkH13(cabinetH13($pdo) !== '' && postH13($pdo, 'shown') && cabinetH13($pdo) === ''
    && postH13($pdo, 'started'), 'Однократный показ в all не мешает интересу на открытой странице');
$pdo->rollBack();
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '13';
$pdo->beginTransaction();
$pdo->exec("INSERT INTO course_enrollments VALUES(1,2,'new')");
checkH13(postH13($pdo, 'started') === null && cabinetH13($pdo) === '', 'Появилась заявка на ПП');
$pdo->rollBack();
$pdo->exec("UPDATE orders SET payment_status='refunded' WHERE id=22");
checkH13(postH13($pdo, 'started') === null && cabinetH13($pdo) === '', 'Возврат после назначения');
session_destroy();
echo "OK — H13, аудитория, контроль, интерес и переход в раздел ПП\n";
