<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

// Настоящие цепочка, шаблоны, трекер и назначение. Транспорт заменён до первого вызова.
define('BASE_PATH', sys_get_temp_dir() . '/fgos-h10-' . bin2hex(random_bytes(8)));
define('SITE_URL', 'https://example.invalid');
define('MAGIC_LINK_SECRET', bin2hex(random_bytes(32)));
define('CHAIN_MIN_INTERVAL_MINUTES', 30);
define('CHAIN_DAILY_CAP_PER_RECIPIENT', 2);
define('EMAIL_SENDING_ENABLED', true);
date_default_timezone_set('Asia/Tomsk');
require_once __DIR__ . '/../classes/PaymentRecoveryChain.php';
require_once __DIR__ . '/../classes/PaymentRecoveryH10.php';

function h10check(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException($test);
}

h10check(mkdir(BASE_PATH, 0700), 'Временная папка');
register_shutdown_function(static function (): void {
    if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
    if (is_file(BASE_PATH . '/logs/payment-recovery.log')) unlink(BASE_PATH . '/logs/payment-recovery.log');
    if (is_dir(BASE_PATH . '/logs')) rmdir(BASE_PATH . '/logs');
    if (is_link(BASE_PATH . '/includes')) unlink(BASE_PATH . '/includes');
    rmdir(BASE_PATH);
});
h10check(symlink(dirname(__DIR__) . '/includes', BASE_PATH . '/includes'), 'Шаблоны');
session_save_path(BASE_PATH);
session_start();

$transport = new class extends UnisenderClient {
    public array $messages = [];
    public bool $fail = false;
    public function __construct() {}
    public function sendEmail(array $params): array
    {
        $this->messages[] = $params;
        return ['ok' => !$this->fail, 'error' => 'Тестовый отказ', 'code' => 503, 'http_code' => 503];
    }
};
EmailDispatcher::setClient($transport);

function h10fixture(): PDO
{
    global $transport;
    $transport->messages = [];
    $transport->fail = false;
    $_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '10';
    $_SESSION = ['account_auth_version' => 2];
    $pdo = new class('sqlite::memory:') extends PDO {
        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            // Синтаксис интервалов MySQL и фиксированные часы БД независимо от времени PHP.
            $query = str_replace(
                ['NOW() - INTERVAL 30 MINUTE', 'NOW() - INTERVAL 24 HOUR', 'NOW() - INTERVAL 7 DAY', 'NOW() - INTERVAL ? MINUTE'],
                ["datetime(NOW(),'-30 minutes')", "datetime(NOW(),'-24 hours')", "datetime(NOW(),'-7 days')", "datetime(NOW(),'-' || ? || ' minutes')"],
                $query
            );
            return parent::prepare($query, $options);
        }
    };
    $pdo->sqliteCreateFunction('NOW', static fn() => '2026-12-17 13:15:00');
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec(<<<'SQL'
        CREATE TABLE users(id INTEGER PRIMARY KEY,email,full_name);
        CREATE TABLE orders(id INTEGER PRIMARY KEY,user_id INTEGER,order_number,payment_status,paid_at,created_at,
            updated_at,final_amount NUMERIC,total_amount NUMERIC,group_discount_amount NUMERIC DEFAULT 0,subscription_plan_id);
        CREATE TABLE order_items(order_id INTEGER,registration_id INTEGER,certificate_id INTEGER,webinar_certificate_id INTEGER,
            olympiad_registration_id INTEGER,course_enrollment_id,covered_by_subscription DEFAULT 0,price NUMERIC DEFAULT 100,is_free_promotion DEFAULT 0);
        CREATE TABLE cart_items(id INTEGER PRIMARY KEY,user_id INTEGER,item_type,item_id INTEGER,reserved_in_order_id,
            UNIQUE(user_id,item_type,item_id));
        CREATE TABLE competitions(id INTEGER PRIMARY KEY,title,is_active,category);
        CREATE TABLE registrations(id INTEGER PRIMARY KEY,user_id INTEGER,competition_id,status,nomination,work_title);
        CREATE TABLE publications(id INTEGER PRIMARY KEY,user_id INTEGER,title,status,certificate_status);
        CREATE TABLE publication_certificates(id INTEGER PRIMARY KEY,user_id INTEGER,publication_id,status,author_name);
        CREATE TABLE webinars(id INTEGER PRIMARY KEY,title,is_active,status);
        CREATE TABLE webinar_certificates(id INTEGER PRIMARY KEY,user_id INTEGER,webinar_id,status,full_name,certificate_number,hours,price);
        CREATE TABLE olympiads(id INTEGER PRIMARY KEY,title,is_active);
        CREATE TABLE olympiad_registrations(id INTEGER PRIMARY KEY,user_id INTEGER,olympiad_id,status,placement,score);
        CREATE TABLE courses(id INTEGER PRIMARY KEY,title,program_type);
        CREATE TABLE course_enrollments(id INTEGER PRIMARY KEY,course_id,full_name,course_title_snapshot);
        CREATE TABLE payment_recovery_email_log(order_id INTEGER PRIMARY KEY,user_id INTEGER,email,status,created_at,
            sent_at,attempts INTEGER DEFAULT 0,message_id,error_message);
        CREATE TABLE email_unsubscribes(id INTEGER PRIMARY KEY,email);
        CREATE TABLE email_events(message_id,email_type,touchpoint_code,chain_log_id INTEGER,chain_log_table,
            user_id INTEGER,recipient_email,subject,sent_at,delivery_status);
        CREATE TABLE email_growth_assignments(hypothesis INTEGER,user_id INTEGER,variant,entity_id INTEGER,
            assigned_at,PRIMARY KEY(hypothesis,user_id));
        CREATE TABLE email_growth_events(hypothesis INTEGER,user_id INTEGER,event_name,entity_id INTEGER,
            occurred_at,PRIMARY KEY(hypothesis,user_id,event_name,entity_id));

        INSERT INTO users VALUES (3,'test@example.invalid','Тест');
        INSERT INTO orders VALUES (12,3,'ORD-<TEST>','failed',NULL,datetime(NOW(),'-3 hours'),
            datetime(NOW(),'-30 minutes'),299.50,400,0,NULL);
        INSERT INTO payment_recovery_email_log(order_id,user_id,email,status,created_at)
            VALUES (12,3,'test@example.invalid','pending',NOW());
        INSERT INTO competitions VALUES (1,'Рисунок <тест>',1,'test');
        INSERT INTO registrations VALUES (8,3,1,'pending','Номинация','Работа'),(9,3,1,'pending','','');
        INSERT INTO publications VALUES (1,3,'Статья','published','pending');
        INSERT INTO publication_certificates VALUES (8,3,1,'pending','Автор');
        INSERT INTO webinars VALUES (1,'Урок',1,'completed');
        INSERT INTO webinar_certificates VALUES (8,3,1,'pending','Участник','N',2,100);
        INSERT INTO olympiads VALUES (1,'Математика',1);
        INSERT INTO olympiad_registrations VALUES (8,3,1,'pending',1,10);
        INSERT INTO order_items(order_id,registration_id) VALUES (12,8);
        INSERT INTO order_items(order_id,certificate_id) VALUES (12,8);
        INSERT INTO order_items(order_id,webinar_certificate_id) VALUES (12,8);
        INSERT INTO order_items(order_id,olympiad_registration_id,is_free_promotion) VALUES (12,8,1);
        SQL);
    return $pdo;
}

function h10claims(array $message): array
{
    preg_match_all('~<a [^>]*href="([^"]+)"~', $message['html'], $links);
    $target = html_entity_decode($links[1][0]);
    parse_str(parse_url($target, PHP_URL_QUERY), $params);
    $url = base64url_decode($params['u']);
    h10check(str_starts_with($url, SITE_URL . '/r/') && str_contains($url, 'utm_campaign=payment_recovery'), 'Цель после трекера');
    $token = basename(parse_url($url, PHP_URL_PATH));
    $claims = validateRecoveryToken($token);
    h10check($claims && $claims['user_id'] === 3 && $claims['order_id'] === 12, 'Привязка ссылки');
    $withoutScope = str_replace(':' . $claims['cart_scope'], '', base64url_decode($token));
    h10check(!validateRecoveryToken(base64url_encode($withoutScope)), 'Нельзя убрать отпечаток');
    return $claims;
}

foreach (['off', 'A', 'B', 'conflict'] as $group) {
    $db = h10fixture();
    if ($group === 'off') unset($_ENV['EMAIL_GROWTH_EXPERIMENTS']);
    if ($group === 'conflict') $_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '10,19';
    if ($group === 'A') $db->exec("INSERT INTO email_growth_assignments VALUES (10,3,'A',12,NOW())");
    $chain = new PaymentRecoveryChain($db);
    h10check($chain->processPending()['sent'] === 1 && !$chain->processPending()['sent'], "Одна отправка $group");
    $mail = $transport->messages[0];
    $claims = h10claims($mail);
    $b = $group === 'B';
    h10check(str_starts_with($claims['cart_scope'], $b ? 'review-' : 'restore-'), "Режим $group");
    h10check($mail['subject'] === ($b ? 'Оплату не удалось завершить. Проверьте статус заказа'
        : 'Ваш заказ не был оплачен — давайте завершим'), "Тема $group");
    h10check(str_contains($mail['html'], $b ? 'Проверить заказ' : 'Оплатить в один клик')
        && str_contains($mail['html'], 'Рисунок &lt;тест&gt;') && str_contains($mail['html'], 'ORD-&lt;TEST&gt;')
        && str_contains($mail['html'], '/pages/unsubscribe.php?') && isset($mail['headers']['List-Unsubscribe']), "Письмо $group");
    h10check($db->query("SELECT COUNT(*) FROM email_events e JOIN payment_recovery_email_log l ON e.message_id=l.message_id
        WHERE e.touchpoint_code='payment_recovery' AND e.chain_log_id=12 AND l.status='sent'")->fetchColumn() === 1, 'Учёт отправки');
    $events = $db->query('SELECT event_name FROM email_growth_events WHERE hypothesis=10 AND user_id=3 AND entity_id=12')->fetchAll(PDO::FETCH_COLUMN);
    h10check($events === (in_array($group, ['A','B'], true) ? ['sent'] : []), "События $group");
    if (!$b) {
        h10check(PaymentRecoveryH10::open($db, $claims, null, null)['state'] === 'restored', 'Прежний переход');
        continue;
    }
    h10check(substr_count($mail['html'], '<a ') === 2 && str_contains($mail['html'], '299,50 ₽')
        && !str_contains($mail['html'], 'create-payment'), 'Одна кнопка и отписка');
    $reviewClaims = $claims;
}

$db = h10fixture();
unset($_ENV['EMAIL_GROWTH_EXPERIMENTS']);
$review = PaymentRecoveryH10::open($db, $reviewClaims, null, null);
h10check($review['state'] === 'ready' && count($review['lines']) === 4 && empty($_SESSION['guest_resources']), 'GET после отключения');
ob_start();
include __DIR__ . '/../includes/payment-recovery-h10.php';
$page = ob_get_clean();
h10check(str_contains($page, 'method="post"') && str_contains($page, 'csrf_token') && !str_contains($page, 'create-payment')
    && str_contains($page, 'Рисунок &lt;тест&gt;'), 'Безопасная страница проверки');
h10check(PaymentRecoveryH10::open($db, $reviewClaims, null, 'bad')['state'] === 'denied', 'CSRF');
h10check(PaymentRecoveryH10::open($db, $reviewClaims, 7, null)['state'] === 'denied', 'Другой аккаунт');
foreach ([1, 2] as $attempt) {
    h10check(PaymentRecoveryH10::open($db, $reviewClaims, null, generateCSRFToken())['state'] === 'restored', 'Гость');
    foreach (CART_TYPES as $type => $key) {
        h10check($_SESSION[$key] === [8] && guestOwnsCartItem($type, 8, 3), "Гостевой доступ $type");
    }
}
h10check(guestOwnsOrder(12, 3) && !guestOwnsOrder(13, 3) && !$db->query('SELECT COUNT(*) FROM cart_items')->fetchColumn()
    && $db->query('SELECT COUNT(*) FROM orders')->fetchColumn() === 1, 'Нет нового заказа и входа в аккаунт');

$db = h10fixture();
$_SESSION += ['user_id'=>3, 'verified_account_id'=>3, 'cart_db_loaded'=>1];
$db->exec("INSERT INTO cart_items(user_id,item_type,item_id) VALUES (3,'registration',8)");
foreach ([1, 2] as $attempt) {
    h10check(PaymentRecoveryH10::open($db, $reviewClaims, 3, generateCSRFToken())['state'] === 'restored'
        && $db->query('SELECT COUNT(*) FROM cart_items')->fetchColumn() === 4, 'Восстановление аккаунта без дублей');
}
$db = h10fixture();
$_SESSION += ['user_id'=>3, 'verified_account_id'=>3, 'cart_db_loaded'=>1];
$db->exec("CREATE TRIGGER stop_cart BEFORE INSERT ON cart_items WHEN (SELECT COUNT(*) FROM cart_items)=1
           BEGIN SELECT RAISE(ABORT,'Проверка отката'); END");
try {
    PaymentRecoveryH10::open($db, $reviewClaims, 3, generateCSRFToken());
    throw new RuntimeException('Ожидался отказ вставки');
} catch (PDOException $e) {
    h10check(str_contains($e->getMessage(), 'Проверка отката') && !$db->inTransaction()
        && !$db->query('SELECT COUNT(*) FROM cart_items')->fetchColumn(), 'Не оставляем часть корзины');
}

$newOrder = "INSERT INTO orders(id,user_id,payment_status,created_at) VALUES (15,3,'succeeded',NOW());";
$oldOrder = "INSERT INTO orders(id,user_id,payment_status,created_at) VALUES (15,3,'succeeded',datetime(NOW(),'-5 days'));";
$other = "INSERT INTO order_items(order_id,registration_id) VALUES (15,8);";
$expired = "UPDATE orders SET created_at=datetime(NOW(),'-7 days','-1 second')";
$invalid = [
    $expired, 'UPDATE orders SET user_id=4', "UPDATE users SET email='new@example.invalid'",
    'UPDATE orders SET paid_at=NOW()', 'UPDATE orders SET final_amount=0', 'UPDATE orders SET subscription_plan_id=1',
    "UPDATE orders SET payment_status='processing'", "UPDATE orders SET payment_status='succeeded'",
    "UPDATE orders SET payment_status='refunded'", 'DELETE FROM order_items WHERE registration_id=8',
    'UPDATE order_items SET covered_by_subscription=1', 'UPDATE order_items SET course_enrollment_id=7',
    'UPDATE order_items SET registration_id=8 WHERE certificate_id=8', 'UPDATE publications SET user_id=5',
    "UPDATE publications SET status='draft'", "UPDATE publications SET certificate_status='paid'",
    'UPDATE competitions SET is_active=0', 'UPDATE olympiads SET is_active=0', 'DELETE FROM webinars',
    "INSERT INTO cart_items(user_id,item_type,item_id,reserved_in_order_id) VALUES (3,'registration',8,15)",
    $newOrder . $other, $oldOrder . $other, $oldOrder . $other . "UPDATE orders SET payment_status='pending' WHERE id=15",
    $oldOrder . $other . "UPDATE orders SET user_id=4, payment_status='processing' WHERE id=15",
];
foreach (['registrations','webinar_certificates','publication_certificates','olympiad_registrations'] as $table) {
    $invalid[] = "UPDATE $table SET user_id=4";
    $invalid[] = "UPDATE $table SET status='paid'";
}
foreach ($invalid as $sql) {
    $db = h10fixture();
    $db->exec($sql);
    h10check((new PaymentRecoveryChain($db))->processPending()['skipped'] === 1 && !$transport->messages
        && !$db->query('SELECT COUNT(*) FROM email_growth_assignments')->fetchColumn(), "Блокировка отправки $sql");
    $response = PaymentRecoveryH10::open($db, $reviewClaims, null, generateCSRFToken());
    h10check(!in_array($response['state'], ['ready','restored'], true) && empty($_SESSION['guest_resources'])
        && !$db->inTransaction(), "Блокировка восстановления $sql");
}

// На границе семи суток часы PHP намеренно отличаются от часов БД.
$db = h10fixture();
$db->exec("UPDATE orders SET created_at=datetime(NOW(),'-7 days')");
h10check((new PaymentRecoveryChain($db))->processPending()['sent'] === 1, 'Ровно 7 суток, отправка');
$boundary = h10claims($transport->messages[0]);
h10check(PaymentRecoveryH10::open($db, $boundary, null, null)['state'] === 'ready', 'Ровно 7 суток, открытие');
$db->exec($expired);
h10check(PaymentRecoveryH10::open($db, $boundary, null, generateCSRFToken())['state'] === 'unavailable', 'Просрочка после GET');
h10check(!validateRecoveryToken(generateRecoveryToken(12, 3, -1, $boundary['cart_scope'])), 'Истечение токена');
h10check(validateRecoveryToken(generateRecoveryToken(12, 3)) === ['order_id'=>12, 'user_id'=>3], 'Совместимость без отпечатка');

foreach ([
    $newOrder . $other => 'paid_elsewhere',
    "UPDATE orders SET payment_status='processing'" => 'processing',
    "UPDATE orders SET payment_status='succeeded'" => 'paid',
    "UPDATE order_items SET registration_id=9 WHERE registration_id=8" => 'unavailable',
    "UPDATE orders SET final_amount=310" => 'unavailable',
] as $sql => $expected) {
    $db = h10fixture();
    h10check(PaymentRecoveryH10::open($db, $reviewClaims, null, null)['state'] === 'ready', 'Проверка перед изменением');
    $db->exec($sql);
    h10check(PaymentRecoveryH10::open($db, $reviewClaims, null, generateCSRFToken())['state'] === $expected
        && empty($_SESSION['guest_resources']), "Изменение перед POST $expected");
}
$db = h10fixture();
$_SESSION['cart'] = [9];
h10check(PaymentRecoveryH10::open($db, $reviewClaims, null, generateCSRFToken())['state'] === 'other_cart'
    && $_SESSION['cart'] === [9] && empty($_SESSION['guest_resources']), 'Чужой состав в сессии');
$db = h10fixture();
$db->exec("INSERT INTO cart_items(user_id,item_type,item_id) VALUES (3,'registration',9)");
h10check(PaymentRecoveryH10::open($db, $reviewClaims, 3, generateCSRFToken())['state'] === 'other_cart'
    && $db->query('SELECT COUNT(*) FROM cart_items')->fetchColumn() === 1, 'Другая корзина в БД');

$recent = "INSERT INTO email_events(recipient_email,sent_at) VALUES ('test@example.invalid',NOW())";
$cap = "INSERT INTO email_events(recipient_email,sent_at) VALUES ('test@example.invalid',datetime(NOW(),'-2 hours'))";
foreach ([
    "UPDATE orders SET updated_at=datetime(NOW(),'-29 minutes')" => 'pending',
    $recent => 'pending', "$cap; $cap" => 'pending',
    "INSERT INTO email_unsubscribes(email) VALUES ('test@example.invalid')" => 'skipped',
    "UPDATE payment_recovery_email_log SET user_id=4" => 'skipped',
    $newOrder => 'skipped',
    $oldOrder . "UPDATE orders SET paid_at=NOW() WHERE id=15" => 'skipped',
    $expired => 'skipped',
] as $sql => $expected) {
    $db = h10fixture();
    $db->exec($sql);
    (new PaymentRecoveryChain($db))->processPending();
    h10check(!$transport->messages && !$db->query('SELECT COUNT(*) FROM email_growth_assignments')->fetchColumn()
        && $db->query('SELECT status FROM payment_recovery_email_log')->fetchColumn() === $expected, "Очередь $sql");
}
$db = h10fixture();
$chain = new PaymentRecoveryChain($db);
$_SERVER['argv'][] = '--dry-run';
$chain->processPending();
array_pop($_SERVER['argv']);
h10check(!$transport->messages && !$db->query('SELECT COUNT(*) FROM email_growth_assignments')->fetchColumn()
    && !$db->query('SELECT COUNT(*) FROM email_growth_events')->fetchColumn(), 'Нет записей в dry-run');
$transport->fail = true;
h10check($chain->processPending()['failed'] === 1 && $db->query('SELECT attempts FROM payment_recovery_email_log')->fetchColumn() === 1
    && $db->query('SELECT event_name FROM email_growth_events')->fetchColumn() === 'failed', 'Отказ транспорта');
$transport->fail = false;
h10check($chain->processPending()['sent'] === 1 && $db->query('SELECT COUNT(*) FROM email_growth_assignments')->fetchColumn() === 1,
    'Повтор с той же группой');

$db = h10fixture();
$db->exec("CREATE TRIGGER paid_during_assignment AFTER INSERT ON email_growth_assignments BEGIN $newOrder $other END");
h10check((new PaymentRecoveryChain($db))->processPending()['skipped'] === 1 && !$transport->messages
    && $db->query('SELECT event_name FROM email_growth_events')->fetchColumn() === 'skipped', 'Оплата во время назначения');

echo "H10 OK\n";
