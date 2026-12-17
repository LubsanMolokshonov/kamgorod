<?php
declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die('CLI only');
}

// Без конфигурации сайта. Штатные шаблоны, трекер, диспетчер и API H15,
// временный каталог для лога, только SQLite в памяти и подменённый транспорт.
define('BASE_PATH', sys_get_temp_dir() . '/fgos-h15-' . bin2hex(random_bytes(6)));
define('SITE_URL', 'https://example.test');
define('MAGIC_LINK_SECRET', bin2hex(random_bytes(32)));
define('CHAIN_MIN_INTERVAL_MINUTES', 10);
define('CHAIN_DAILY_CAP_PER_RECIPIENT', 4);
define('EMAIL_CAP_RECIPIENT_DAY', 5);
define('EMAIL_CAP_RECIPIENT_HOUR', 2);
define('EMAIL_CAP_GLOBAL_HOUR', 180);
define('EMAIL_SENDING_ENABLED', true);
date_default_timezone_set('Europe/Moscow');
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '';
mkdir(BASE_PATH, 0700);
register_shutdown_function(static function (): void {
    $log = BASE_PATH . '/logs/olympiad-email-chain.log';
    if (is_file($log)) unlink($log);
    if (is_dir(BASE_PATH . '/logs')) rmdir(BASE_PATH . '/logs');
    if (is_link(BASE_PATH . '/includes')) unlink(BASE_PATH . '/includes');
    rmdir(BASE_PATH);
});
symlink(dirname(__DIR__) . '/includes', BASE_PATH . '/includes');
require_once __DIR__ . '/../classes/OlympiadEmailChain.php';

function checkH15(bool $ok, string $test): void {
    if (!$ok) throw new RuntimeException("H15: $test");
    echo "OK $test\n";
}

final class H15Transport extends UnisenderClient {
    public array $messages = [];
    public bool $fail = false;
    public function __construct() {}
    public function sendEmail(array $params): array {
        if ($this->fail) throw new RuntimeException('Имитация ошибки транспорта');
        $this->messages[] = $params;
        return ['ok' => true, 'email_id' => 'fake'];
    }
}

final class H15Database extends PDO {
    // Только различия в синтаксисе интервалов MySQL и SQLite.
    private function withIntervals(string $query): string {
        return str_replace(
            ['NOW() - INTERVAL 1 HOUR', 'NOW() - INTERVAL 1 DAY', 'NOW() - INTERVAL 24 HOUR', 'NOW() - INTERVAL ? MINUTE'],
            ["datetime(NOW(), '-1 hour')", "datetime(NOW(), '-1 day')", "datetime(NOW(), '-1 day')", "datetime(NOW(), '-' || ? || ' minutes')"],
            $query
        );
    }

    public function prepare(string $query, array $options = []): PDOStatement|false {
        return parent::prepare($this->withIntervals($query), $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false {
        return parent::query($this->withIntervals($query), $fetchMode, ...$args);
    }
}

$db = new H15Database('sqlite::memory:', null, null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->sqliteCreateFunction('NOW', static fn() => date('Y-m-d H:i:s'));
$db->exec("
    CREATE TABLE users(id INTEGER PRIMARY KEY, email TEXT, full_name TEXT);
    CREATE TABLE olympiads(id INTEGER PRIMARY KEY, title TEXT, slug TEXT, diploma_price INTEGER, is_active INTEGER DEFAULT 1);
    CREATE TABLE olympiad_results(id INTEGER PRIMARY KEY, user_id INTEGER, olympiad_id INTEGER, placement TEXT,
        score INTEGER, total_questions INTEGER, completed_at TEXT);
    CREATE TABLE olympiad_registrations(id INTEGER PRIMARY KEY, user_id INTEGER, olympiad_id INTEGER,
        olympiad_result_id INTEGER, status TEXT, created_at TEXT, placement TEXT, score INTEGER, has_supervisor INTEGER, supervisor_name TEXT);
    CREATE TABLE olympiad_email_touchpoints(id INTEGER PRIMARY KEY, email_subject TEXT, email_template TEXT,
        code TEXT, delay_hours INTEGER, is_active INTEGER);
    INSERT INTO olympiad_email_touchpoints VALUES(1,'Диплом','olympiad_pay_1h','olymp_pay_1h',1,1);
    CREATE TABLE orders(id INTEGER PRIMARY KEY, payment_status TEXT);
    CREATE TABLE order_items(order_id INTEGER, olympiad_registration_id INTEGER);
    CREATE TABLE dismissed_pending_items(user_id INTEGER, item_type TEXT, item_id INTEGER);
    CREATE TABLE email_unsubscribes(id INTEGER PRIMARY KEY, email TEXT, unsubscribe_token TEXT);
    CREATE TABLE email_events(message_id TEXT, email_type TEXT, touchpoint_code TEXT, chain_log_id INTEGER,
        chain_log_table TEXT, user_id INTEGER, recipient_email TEXT COLLATE NOCASE, subject TEXT, sent_at TEXT, delivery_status TEXT);
    CREATE TABLE email_growth_assignments(hypothesis INTEGER, user_id INTEGER, variant TEXT, entity_id INTEGER, assigned_at TEXT,
        PRIMARY KEY(hypothesis,user_id));
    CREATE TABLE email_growth_events(hypothesis INTEGER, user_id INTEGER, event_name TEXT, entity_id INTEGER, occurred_at TEXT,
        PRIMARY KEY(hypothesis,user_id,event_name,entity_id));
");
$logFields = "id INTEGER PRIMARY KEY, user_id INTEGER, email TEXT, scheduled_at TEXT, created_at TEXT,
    sent_at TEXT, status TEXT DEFAULT 'pending', attempts INTEGER DEFAULT 0, error_message TEXT";
$db->exec("CREATE TABLE olympiad_email_log($logFields, olympiad_registration_id INTEGER, touchpoint_id INTEGER);
    CREATE TABLE olympiad_quiz_email_log($logFields, olympiad_id INTEGER, olympiad_result_id INTEGER, email_type TEXT,
        UNIQUE(user_id, olympiad_id, email_type))");
$transport = new H15Transport();
EmailDispatcher::setClient($transport);
$chain = new OlympiadEmailChain($db);
$value = static fn(string $sql) => $db->query($sql)->fetchColumn();
$reset = static function () use ($db, $transport): void {
    foreach (['email_growth_assignments', 'email_growth_events', 'email_events', 'email_unsubscribes', 'olympiads',
              'olympiad_results', 'olympiad_registrations', 'olympiad_email_log', 'olympiad_quiz_email_log', 'users',
              'orders', 'order_items', 'dismissed_pending_items'] as $table) {
        $db->exec("DELETE FROM $table");
    }
    $transport->messages = [];
};
$add = static function(int $id, int $user, bool $quiz = true) use ($db): void {
    $db->exec("INSERT OR IGNORE INTO users VALUES($user,'u$user@example.test','<Иван>');
        INSERT INTO olympiads VALUES($id,'<Задачи>','test',329,1);
        INSERT INTO olympiad_results VALUES($id,$user,$id,'2',8,12,datetime(NOW(), '-24 hours', '-1 minute'))");
    if ($quiz) {
        $db->exec("INSERT INTO olympiad_quiz_email_log(id,user_id,email,scheduled_at,created_at,olympiad_id,olympiad_result_id,email_type)
            VALUES($id,$user,'u$user@example.test',datetime(NOW(),'-1 minute'),datetime(NOW(),'-24 hours'),$id,$id,'quiz_success_reminder_24h')");
    } else {
        $db->exec("INSERT INTO olympiad_registrations VALUES($id,$user,$id,$id,'pending',datetime(NOW(),'-61 minutes'),'2',8,0,'');
            INSERT INTO olympiad_email_log(id,user_id,email,scheduled_at,olympiad_registration_id,touchpoint_id)
            VALUES($id,$user,'u$user@example.test',datetime(NOW(),'-1 minute'),$id,1)");
    }
};

// Старый планировщик мог прочитать время UTC как московское и вернуть заявку раньше часа.
$add(1, 1, false);
$db->exec("UPDATE olympiad_registrations SET created_at=datetime(NOW(),'-10 minutes')");
checkH15($chain->processQueues(true)['diplomas']['deferred'] === 1 && !$transport->messages,
    'До часа с оформления диплома напоминание не готово');

// Воспроизведение среза. У всех строк одинаковое время, первые 50 принадлежат одному адресу.
foreach ([true, false] as $quiz) {
    $reset();
    $table = $quiz ? 'olympiad_quiz_email_log' : 'olympiad_email_log';
    $key = $quiz ? 'quizzes' : 'diplomas';
    for ($i = 1; $i <= 531; $i++) $add($i, $i <= 50 ? 1 : 2 + ($i - 51) % 144, $quiz);
    $db->exec("UPDATE $table SET scheduled_at=datetime(NOW(),'-1 minute');
        INSERT INTO email_events(recipient_email,sent_at) VALUES('u1@example.test',NOW())");
    $stats = $chain->processQueues(false)[$key];
    checkH15($stats['sent'] === 50 && $stats['deferred'] === 50 && count($transport->messages) === 50
        && $value("SELECT count(*) FROM $table WHERE status='pending' AND attempts=0 AND user_id=1") === 50
        && $value("SELECT count(DISTINCT user_id) FROM $table WHERE status='sent'") === 50,
        "$key — из 531 задания для 145 аккаунтов обработаны 50 доступных адресов за заблокированной страницей");
    checkH15($value('SELECT COUNT(*) FROM email_growth_assignments') === 0, "$key — по умолчанию нет назначения");
}

// Сначала пропускаем целую страницу разных адресов на лимите.
$reset();
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '15';
for ($i = 1; $i <= 51; $i++) $add($i, $i);
$db->exec("INSERT INTO email_events(recipient_email,sent_at) SELECT email, NOW() FROM users WHERE id < 51");
$before = $value('SELECT total_changes()');
$preview = $chain->processQueues();
checkH15($preview['quizzes']['ready'] === 1 && $preview['quizzes']['deferred'] === 50
    && !$transport->messages && $value('SELECT total_changes()') === $before,
    'Пробный проход не пишет в БД, не отправляет и находит доступный адрес за 50 разными адресами на лимите');
$chain->processQueues(false);
checkH15(count($transport->messages) === 1 && $value('SELECT user_id FROM email_growth_assignments') === 51
    && $value('SELECT COUNT(*) FROM email_growth_assignments') === 1, 'Назначение только для доступного адреса');

$reset();
$add(17, 1);
$add(28, 2);
$add(29, 2);
$db->exec("INSERT INTO email_growth_assignments VALUES(15,1,'A',17,NOW()),(15,2,'B',28,NOW())");
$stats = $chain->processQueues(false)['quizzes'];
checkH15($stats['sent'] === 2 && $stats['deferred'] === 1, 'Одно письмо на адрес за проход');
[$a, $b] = $transport->messages;
preg_match('~click\.php\?mid=[0-9a-f]+&amp;u=([\w-]+)~', $a['html'], $cta);
checkH15(str_starts_with(base64url_decode($cta[1] ?? ''), SITE_URL . '/olimpiada-diplom/17?')
    && str_contains($a['html'], 'Оформить диплом за 329') && str_contains($a['subject'], 'ждёт оформления'),
    'A сохраняет тему, цену и ссылку на оформление диплома');
preg_match('~href="https://example\.test/m/([\w-]+)/([\w-]+)\?([^"]+)"~', $b['html'], $cta);
parse_str(html_entity_decode($cta[3] ?? ''), $query);
checkH15(base64url_decode($cta[2] ?? '') === '/olimpiada-rezultat/28'
    && (emailMagicClaims($cta[1] ?? '')['user_id'] ?? 0) === 2
    && ($query['utm_campaign'] ?? '') === 'olympiad-quiz-24h'
    && ($query['mid'] ?? '') === $value('SELECT message_id FROM email_events WHERE user_id=2')
    && str_contains($b['html'], '8 из 12') && str_contains($b['html'], '&lt;Задачи&gt;')
    && str_contains($b['html'], '&lt;Иван&gt;') && str_contains($b['subject'], '2 место')
    && !str_contains($b['html'], '/olimpiada-test/'), 'B открывает свой сохранённый результат через штатный вход с UTM и mid');
foreach ([$a, $b] as $letter) {
    $url = trim($letter['headers']['List-Unsubscribe'], '<>');
    checkH15(str_contains($letter['html'], $url) && str_contains($url, '/pages/unsubscribe.php?token=')
        && $letter['headers']['List-Unsubscribe-Post'] === 'List-Unsubscribe=One-Click'
        && $letter['from_name'] && $letter['reply_to'], 'Отписка и персональный отправитель сохранены');
}
checkH15($value("SELECT group_concat(entity_id) FROM (SELECT entity_id FROM email_growth_events WHERE event_name='sent' ORDER BY entity_id)") === '17,28'
    && $value('SELECT count(*) FROM email_growth_events') === 2, 'Записаны только реальные отправки по ID результата');

$reset();
for ($i = 1; $i <= 15; $i++) $add($i, $i);
$db->exec("UPDATE olympiad_quiz_email_log SET scheduled_at=datetime(NOW(),'-7 hours') WHERE id=1;
    UPDATE olympiad_results SET completed_at=datetime(NOW(),'-10 days') WHERE id=2;
    UPDATE olympiad_results SET user_id=3 WHERE id=4;
    UPDATE olympiad_results SET placement=NULL WHERE id=5;
    INSERT INTO email_unsubscribes VALUES(1,'u6@example.test','test');
    UPDATE users SET email='new@example.test' WHERE id=7;
    INSERT INTO olympiad_registrations(id,user_id,olympiad_id,status) VALUES(8,8,8,'pending'),(9,9,9,'paid'),(10,10,10,'diploma_ready');
    INSERT INTO olympiad_results VALUES(100,3,3,'1',9,10,NOW());
    DELETE FROM olympiad_results WHERE id=11;
    UPDATE olympiads SET is_active=0 WHERE id=12;
    UPDATE olympiad_results SET completed_at=datetime(NOW(),'-23 hours') WHERE id=13;
    UPDATE olympiad_quiz_email_log SET scheduled_at=datetime(NOW(),'+1 day') WHERE id=14;
    INSERT INTO email_events(user_id,chain_log_table,chain_log_id,delivery_status) VALUES(15,'olympiad_quiz_email_log',15,'sent')");
$stats = $chain->processQueues(false)['quizzes'];
checkH15(!$transport->messages && $stats['expired'] === 1 && $stats['skipped'] === 12
    && $value("SELECT count(*) FROM olympiad_quiz_email_log WHERE status='pending' AND id IN (13,14)") === 2
    && $value('SELECT count(*) FROM email_growth_assignments') === 0,
    'Старые, перенесённые, оплаченные, оформленные, чужие, заменённые и уже отправленные закрыты. Ранние остаются в очереди');

$reset();
for ($i = 1; $i <= 5; $i++) $add($i, $i, false);
$add(6,5);
$add(7,7,false);
$add(8,8,false);
$db->exec("UPDATE olympiad_registrations SET status='paid' WHERE id=1;
    INSERT INTO olympiad_registrations(id,user_id,olympiad_result_id,status) VALUES(12,2,2,'diploma_ready');
    INSERT INTO orders VALUES(1,'succeeded');
    INSERT INTO order_items VALUES(1,3);
    INSERT INTO dismissed_pending_items VALUES(7,'olympiad_registration',7);
    INSERT INTO orders VALUES(2,'processing');
    INSERT INTO order_items VALUES(2,8);
    DELETE FROM olympiad_registrations WHERE id=4");
$stats = $chain->processQueues(false);
checkH15($stats['diplomas']['sent'] === 1 && $stats['diplomas']['skipped'] === 6 && $stats['quizzes']['deferred'] === 1
    && count($transport->messages) === 1, 'Оплата, дубль, завершённый заказ, удаление и единый лимит двух очередей');

$reset();
$add(1, 1);
$add(2, 2);
for ($i = 1; $i <= 4; $i++) {
    $db->exec("INSERT INTO email_events(recipient_email,sent_at) VALUES('u1@example.test',datetime(NOW(),'-3 hours'))");
}
$db->exec("INSERT INTO email_events(recipient_email,sent_at) VALUES
    ('u2@example.test',datetime(NOW(),'-30 minutes')),('u2@example.test',datetime(NOW(),'-35 minutes'))");
checkH15($chain->processQueues(false)['quizzes']['deferred'] === 2 && !$transport->messages
    && !$value('SELECT SUM(attempts) FROM olympiad_quiz_email_log'), 'Суточный и часовой лимиты не расходуют попытки');
$db->exec('DELETE FROM email_events');
for ($i = 0; $i < EMAIL_CAP_GLOBAL_HOUR; $i++) {
    $db->exec("INSERT INTO email_events(sent_at,delivery_status) VALUES(NOW(),'sent')");
}
checkH15($chain->processQueues(false)['quizzes']['deferred'] === 2 && !$transport->messages
    && !$value('SELECT COUNT(*) FROM email_growth_assignments'), 'Общий лимит до назначения варианта');

$reset();
$add(1,1);
$add(2,2);
$db->exec("CREATE TRIGGER paid_during_render AFTER INSERT ON email_growth_assignments WHEN NEW.user_id=1
    BEGIN INSERT INTO olympiad_registrations(id,user_id,olympiad_id,status) VALUES(1,1,1,'paid'); END;
    CREATE TRIGGER cancel_during_render AFTER INSERT ON email_growth_assignments WHEN NEW.user_id=2
    BEGIN UPDATE olympiad_quiz_email_log SET status='skipped',error_message='cancel' WHERE id=2; END;");
$chain->processQueues(false);
checkH15(!$transport->messages && !$value("SELECT COUNT(*) FROM email_growth_events WHERE event_name='sent'")
    && $value('SELECT error_message FROM olympiad_quiz_email_log WHERE id=2') === 'cancel',
    'Последняя проверка ловит оплату и сохраняет параллельную отмену');
$db->exec('DROP TRIGGER paid_during_render; DROP TRIGGER cancel_during_render');

$reset();
$add(1,1);
$db->exec("CREATE TRIGGER throttle_during_render AFTER INSERT ON email_growth_assignments
    BEGIN INSERT INTO email_events(recipient_email,sent_at) VALUES('u1@example.test',NOW()); END");
$stats = $chain->processQueues(false)['quizzes'];
checkH15($stats['deferred'] === 1 && !$transport->messages && !$value('SELECT COUNT(*) FROM email_growth_events')
    && !$value('SELECT attempts FROM olympiad_quiz_email_log'), 'Новое письмо во время подготовки откладывает отправку');
$db->exec("DROP TRIGGER throttle_during_render; UPDATE email_events SET sent_at=datetime(NOW(),'-2 hours')");
$chain->processQueues(false);
$chain->processQueues(false);
checkH15(count($transport->messages) === 1 && $value('SELECT COUNT(*) FROM email_growth_assignments') === 1
    && $value("SELECT COUNT(*) FROM email_growth_events WHERE event_name='sent'") === 1,
    'После снятия лимита отправка ровно одна, группа сохранилась');

$reset();
for ($i = 1; $i <= 4; $i++) $add($i,$i);
$db->exec("UPDATE olympiad_quiz_email_log SET email_type='quiz_success' WHERE id IN (1,2);
    UPDATE olympiad_quiz_email_log SET email_type='reg_reminder_1h',olympiad_result_id=NULL,created_at=datetime(NOW(),'-61 minutes') WHERE id=3;
    UPDATE olympiad_quiz_email_log SET email_type='quiz_fail' WHERE id=4;
    UPDATE olympiad_results SET completed_at=datetime(NOW(),'-1 minute');
    UPDATE olympiad_results SET score=5,placement=NULL WHERE id=4;
    INSERT INTO olympiad_registrations(id,user_id,olympiad_id,status) VALUES(2,2,2,'pending');
    INSERT INTO order_items VALUES(12,2);
    INSERT INTO orders VALUES(12,'succeeded')");
$stats = $chain->processQueues(false)['quizzes'];
checkH15($stats['sent'] === 2 && $stats['skipped'] === 2 && !$value('SELECT COUNT(*) FROM email_growth_assignments')
    && $value("SELECT count(*) FROM olympiad_quiz_email_log WHERE status='sent' AND id IN (1,4)") === 2,
    'Соседние письма вне H15. Завершившему тест не напоминаем о старте, оплатившему не предлагаем диплом');

$reset();
$add(1,1);
$transport->fail = true;
for ($i = 1; $i <= 3; $i++) {
    $chain->processQueues(false);
    checkH15($value('SELECT attempts FROM olympiad_quiz_email_log') === $i
        && $value('SELECT status FROM olympiad_quiz_email_log') === ($i < 3 ? 'pending' : 'failed'),
        "Сбой транспорта, попытка $i");
}
$transport->fail = false;
$chain->processQueues(false);
checkH15(!$transport->messages && $value("SELECT COUNT(*) FROM email_growth_events WHERE event_name='failed'") === 1
    && $value("SELECT COUNT(*) FROM email_growth_events") === 1, 'Три ошибки, один окончательный отказ без повтора');

$reset();
$add(39, 3);
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '';
$chain->processQueues(false);
checkH15(count($transport->messages) === 1 && str_contains($transport->messages[0]['subject'], 'ждёт оформления')
    && !$value('SELECT COUNT(*) FROM email_growth_events'), 'Выключение H15 возвращает прежнее письмо без событий');
