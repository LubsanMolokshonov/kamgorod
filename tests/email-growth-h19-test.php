<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

// Только SQLite в памяти и подменённый транспорт. Не загружаем конфигурацию сайта.
date_default_timezone_set('UTC');
define('BASE_PATH', sys_get_temp_dir() . '/fgos-h19-' . bin2hex(random_bytes(8)));
define('SITE_URL', 'https://example.invalid');
define('MAGIC_LINK_SECRET', bin2hex(random_bytes(32)));
define('CHAIN_MIN_INTERVAL_MINUTES', 30);
define('CHAIN_DAILY_CAP_PER_RECIPIENT', 2);
define('EMAIL_SENDING_ENABLED', true);
require_once __DIR__ . '/../classes/PaymentRecoveryChain.php';

function checkH19(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException($test);
    }
}

checkH19(mkdir(BASE_PATH, 0700), 'Временная папка');
register_shutdown_function(static function (): void {
    if (is_file(BASE_PATH . '/logs/payment-recovery.log')) unlink(BASE_PATH . '/logs/payment-recovery.log');
    if (is_dir(BASE_PATH . '/logs')) rmdir(BASE_PATH . '/logs');
    if (is_link(BASE_PATH . '/includes')) unlink(BASE_PATH . '/includes');
    rmdir(BASE_PATH);
});
checkH19(symlink(dirname(__DIR__) . '/includes', BASE_PATH . '/includes'), 'Доступ к шаблонам');

$client = new class extends UnisenderClient {
    public array $calls = [];
    public bool $fail = false;
    public function __construct() {}
    public function sendEmail(array $params): array
    {
        $this->calls[] = $params;
        return ['ok' => !$this->fail, 'error' => 'Тестовый отказ', 'code' => 503, 'http_code' => 503];
    }
};
EmailDispatcher::setClient($client);

$db = new class('sqlite::memory:') extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        // Меняется только синтаксис интервалов MySQL.
        $query = str_replace(
            ['NOW() - INTERVAL 48 HOUR', 'NOW() - INTERVAL 24 HOUR', 'NOW() - INTERVAL ? MINUTE', 'NOW()'],
            ["datetime('now','-48 hours')", "datetime('now','-24 hours')", "datetime('now','-' || ? || ' minutes')", 'CURRENT_TIMESTAMP'],
            $query
        );
        return parent::prepare($query, $options);
    }
};
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec("
    CREATE TABLE users(id INTEGER PRIMARY KEY,email,full_name);
    CREATE TABLE orders(id INTEGER PRIMARY KEY,user_id INTEGER,order_number,payment_status,paid_at,created_at,
        final_amount NUMERIC,subscription_plan_id,total_amount NUMERIC,group_discount_amount NUMERIC);
    CREATE TABLE order_items(order_id INTEGER,registration_id,certificate_id,webinar_certificate_id,
        olympiad_registration_id,course_enrollment_id,covered_by_subscription DEFAULT 0,price NUMERIC DEFAULT 300);
    CREATE TABLE cart_items(user_id,item_type,item_id,reserved_in_order_id);
    CREATE TABLE competitions(id INTEGER PRIMARY KEY,is_active DEFAULT 1);
    CREATE TABLE registrations(id INTEGER PRIMARY KEY,user_id,competition_id,status);
    CREATE TABLE publications(id INTEGER PRIMARY KEY,user_id,status,certificate_status);
    CREATE TABLE publication_certificates(id INTEGER PRIMARY KEY,user_id,publication_id,status);
    CREATE TABLE webinars(id INTEGER PRIMARY KEY,is_active DEFAULT 1,status DEFAULT 'completed');
    CREATE TABLE webinar_certificates(id INTEGER PRIMARY KEY,user_id,webinar_id,status);
    CREATE TABLE olympiads(id INTEGER PRIMARY KEY,is_active DEFAULT 1);
    CREATE TABLE olympiad_registrations(id INTEGER PRIMARY KEY,user_id,olympiad_id,status);
    CREATE TABLE payment_recovery_email_log(order_id INTEGER PRIMARY KEY,user_id INTEGER,email,status,sent_at,
        touch2_status,touch2_attempts INTEGER DEFAULT 0,touch2_sent_at,touch2_message_id,touch2_error_message);
    CREATE TABLE email_unsubscribes(id INTEGER PRIMARY KEY,email);
    CREATE TABLE email_events(message_id,email_type,touchpoint_code,chain_log_id INTEGER,chain_log_table,
        user_id INTEGER,recipient_email,subject,sent_at,delivery_status);
    CREATE TABLE email_growth_assignments(hypothesis INTEGER,user_id INTEGER,variant,entity_id INTEGER,
        assigned_at,PRIMARY KEY(hypothesis,user_id));
    CREATE TABLE email_growth_events(hypothesis INTEGER,user_id INTEGER,event_name,entity_id INTEGER,
        occurred_at,PRIMARY KEY(hypothesis,user_id,event_name,entity_id));

    INSERT INTO users VALUES (7,'u@example.invalid','Тест');
    INSERT INTO orders VALUES (12,7,'ORD-<TEST>','failed',NULL,datetime('now','-3 days'),1200.50,NULL,1300,99.50);
    INSERT INTO payment_recovery_email_log(order_id,user_id,email,status,sent_at)
        VALUES (12,7,'u@example.invalid','sent',datetime('now','-49 hours'));
    INSERT INTO competitions(id) VALUES (1);
    INSERT INTO registrations VALUES (8,7,1,'pending');
    INSERT INTO publications VALUES (1,7,'published','pending');
    INSERT INTO publication_certificates VALUES (8,7,1,'pending');
    INSERT INTO webinars(id) VALUES (1);
    INSERT INTO webinar_certificates VALUES (8,7,1,'pending');
    INSERT INTO olympiads(id) VALUES (1);
    INSERT INTO olympiad_registrations VALUES (8,7,1,'pending');
    INSERT INTO order_items(order_id,registration_id,price) VALUES (12,8,300.50);
    INSERT INTO order_items(order_id,certificate_id) VALUES (12,8);
    INSERT INTO order_items(order_id,webinar_certificate_id) VALUES (12,8);
    INSERT INTO order_items(order_id,olympiad_registration_id) VALUES (12,8);
");
$chain = new PaymentRecoveryChain($db);
$scalar = static fn(string $sql) => $db->query($sql)->fetchColumn();
$run = static function (string $sql = '', string $flag = '19') use ($db, $chain, $client): array {
    if ($db->inTransaction()) $db->rollBack();
    $db->beginTransaction();
    $client->calls = [];
    $_ENV['EMAIL_GROWTH_EXPERIMENTS'] = $flag;
    if ($sql !== '') $db->exec($sql);
    return $chain->processSecondTouch();
};

foreach (['off', 'null', 'A', 'B'] as $group) {
    $sql = match ($group) {
        'off' => '',
        'null' => 'CREATE TRIGGER no_group BEFORE INSERT ON email_growth_assignments BEGIN SELECT RAISE(IGNORE); END',
        default => "INSERT INTO email_growth_assignments VALUES (19,7,'$group',12,CURRENT_TIMESTAMP)",
    };
    $result = $run($sql, $group === 'off' ? '' : '19');
    checkH19($result === ['sent'=>1, 'failed'=>0, 'skipped'=>0] && count($client->calls) === 1, "Отправка $group");
    $mail = $client->calls[0];
    if ($group === 'B') {
        checkH19(str_contains($mail['subject'], 'Нужна помощь') && str_contains($mail['html'], 'не платите повторно')
            && str_contains($mail['html'], 'Ответьте на это письмо') && str_contains($mail['html'], 'mailto:info@fgos.pro')
            && str_contains($mail['html'], '1 200,50 ₽'), 'Помощь и сумма B');
    } else {
        checkH19($mail['subject'] === 'Напоминаю про неоплаченный заказ на fgos.pro'
            && str_contains($mail['html'], 'Вернуться к оплате заказа'), "Контроль $group");
    }
    checkH19($mail['reply_to'] === 'info@fgos.pro' && str_contains($mail['html'], 'ORD-&lt;TEST&gt;')
        && str_contains($mail['html'], trim($mail['headers']['List-Unsubscribe'], '<>'))
        && str_contains($mail['html'], '/pages/unsubscribe.php?token='), "Отписка и экранирование $group");
    checkH19(preg_match('~click\.php\?mid=\w+&amp;u=([\w-]+)~', $mail['html'], $match) === 1, "Трекинг $group");
    $url = base64url_decode($match[1]);
    checkH19(str_contains($url, 'utm_campaign=payment_recovery_2') && str_starts_with($url, SITE_URL . '/r/')
        && validateRecoveryToken(basename(parse_url($url, PHP_URL_PATH))) === ['order_id'=>12,'user_id'=>7],
        "Подписанная ссылка $group");
    checkH19($scalar("SELECT COUNT(*) FROM email_events e JOIN payment_recovery_email_log l ON e.message_id=l.touch2_message_id
        WHERE e.touchpoint_code='payment_recovery_2' AND e.chain_log_id=12 AND l.touch2_status='sent'") === 1, "Учёт $group");
    $events = $db->query('SELECT hypothesis,user_id,event_name,entity_id FROM email_growth_events')->fetchAll(PDO::FETCH_NUM);
    checkH19($events === (in_array($group, ['A','B'], true) ? [[19,7,'sent',12]] : []), "События $group");
    checkH19(!$chain->processSecondTouch()['sent'] && count($client->calls) === 1, "Нет дубля $group");
}

$older = "INSERT INTO orders VALUES (11,7,'OLD','succeeded',NULL,datetime('now','-5 days'),99,NULL,99,NULL);";
$invalid = [
    "UPDATE orders SET payment_status='succeeded'",
    'UPDATE orders SET paid_at=CURRENT_TIMESTAMP',
    'UPDATE orders SET user_id=9',
    "UPDATE users SET email='changed@example.invalid'",
    "UPDATE orders SET created_at=datetime('now','-8 days')",
    'UPDATE orders SET final_amount=0',
    'DELETE FROM order_items',
    'DELETE FROM order_items WHERE registration_id=8',
    'UPDATE order_items SET covered_by_subscription=1 WHERE certificate_id=8',
    'UPDATE competitions SET is_active=0',
    'UPDATE olympiads SET is_active=0',
    "UPDATE webinars SET status='draft'",
    "INSERT INTO cart_items VALUES (7,'webinar_cert',8,44)",
    'DELETE FROM webinars',
    'UPDATE publications SET user_id=2',
    "UPDATE publications SET status='rejected'",
    "UPDATE publications SET certificate_status='ready'",
    'INSERT INTO order_items(order_id,course_enrollment_id) VALUES (12,1)',
    'UPDATE order_items SET registration_id=8 WHERE certificate_id=8',
    'INSERT INTO order_items(order_id,registration_id) VALUES (12,8)',
    "INSERT INTO email_unsubscribes VALUES (1,'u@example.invalid')",
    $older . 'UPDATE orders SET created_at=CURRENT_TIMESTAMP WHERE id=11',
    $older . 'UPDATE orders SET paid_at=CURRENT_TIMESTAMP WHERE id=11',
    $older . "UPDATE orders SET payment_status='processing' WHERE id=11;
              INSERT INTO order_items(order_id,registration_id) VALUES (11,8)",
];
foreach (['registration_id'=>'registrations', 'certificate_id'=>'publication_certificates',
          'webinar_certificate_id'=>'webinar_certificates', 'olympiad_registration_id'=>'olympiad_registrations'] as $key => $table) {
    $invalid[] = "UPDATE $table SET user_id=8";
    $invalid[] = "UPDATE $table SET status='paid'";
    $invalid[] = "DELETE FROM $table";
    $invalid[] = $older . "INSERT INTO order_items(order_id,$key) VALUES (11,8)";
}
foreach ($invalid as $sql) {
    checkH19($run($sql)['skipped'] === 1 && !$client->calls
        && $scalar('SELECT touch2_status FROM payment_recovery_email_log') === 'skipped'
        && !$scalar('SELECT COUNT(*) FROM email_growth_assignments'), "Пропуск до назначения — $sql");
}

$paid = $older . 'INSERT INTO order_items(order_id,certificate_id) VALUES (11,8);';
checkH19($run($paid, '')['skipped'] === 1 && !$client->calls, 'Защита без эксперимента');
checkH19($run("CREATE TRIGGER late AFTER INSERT ON email_growth_assignments BEGIN $paid END")['skipped'] === 1
    && !$client->calls && $scalar('SELECT event_name FROM email_growth_events') === 'skipped',
    'Оплата другой попытки между назначением и отправкой');
checkH19($run($older . 'INSERT INTO order_items(order_id,certificate_id) VALUES (11,99)')['sent'] === 1,
    'Давняя оплата другого документа не мешает');

foreach ([
    "UPDATE payment_recovery_email_log SET sent_at=datetime('now','-47 hours')",
    "INSERT INTO email_events(recipient_email,sent_at) VALUES ('u@example.invalid',CURRENT_TIMESTAMP)",
    "INSERT INTO email_events(recipient_email,sent_at) VALUES ('u@example.invalid',datetime('now','-2 hours')),
        ('u@example.invalid',datetime('now','-3 hours'))",
] as $sql) {
    $run($sql);
    checkH19(!$client->calls && !$scalar('SELECT COUNT(*) FROM email_growth_assignments')
        && $scalar('SELECT touch2_status FROM payment_recovery_email_log') === null, "Ожидание — $sql");
}
$_SERVER['argv'][] = '--dry-run';
$run();
array_pop($_SERVER['argv']);
checkH19(!$client->calls && !$scalar('SELECT COUNT(*) FROM email_growth_assignments')
    && !$scalar('SELECT COUNT(*) FROM email_growth_events'), 'Проверка без отправки');

$client->fail = true;
checkH19($run()['failed'] === 1 && $scalar('SELECT touch2_attempts FROM payment_recovery_email_log') === 1
    && $scalar('SELECT event_name FROM email_growth_events') === 'failed', 'Отказ без ложной отправки');
$client->fail = false;
checkH19($chain->processSecondTouch()['sent'] === 1 && count($client->calls) === 2
    && $client->calls[0]['subject'] === $client->calls[1]['subject']
    && $scalar('SELECT COUNT(*) FROM email_growth_assignments') === 1, 'Повтор в той же группе');
$db->rollBack();
echo "H19 OK\n";
