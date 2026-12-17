<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

// Подставной клиент Unisender. Конфигурацию сайта и MySQL не подключаем.
require __DIR__ . '/publication-email-fixture.php';

// Входная выборка уже прошла проверку прав и заказа. Очередь, назначение,
// шаблоны, лимиты и трекинг выполняются штатным кодом на SQLite в памяти.
$db = new class('sqlite::memory:') extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (str_contains($query, 'FROM publications p JOIN users u')) {
            $query = "SELECT *,id AS publication_id,id AS order_id,created_at AS created_ts,
                      created_at AS order_ts,'published' AS pub_status,'pending' AS payment_status,
                      'Тест' AS full_name,'<Тема> & класс' AS publication_title,987 AS cert_price,
                      NULL AS moderation_comment FROM publications WHERE ? > 0"
                . (str_contains($query, 'AND p.id=?') ? ' AND id=?' : '');
        }
        $query = str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $query);
        foreach (['DAY'=>86400, 'HOUR'=>3600, 'MINUTE'=>60] as $unit => $seconds) {
            $query = preg_replace("/INTERVAL ([0-9]+|\\?) $unit/", '($1 * ' . $seconds . ')', $query);
        }
        return parent::prepare($query, $options);
    }
};
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->sqliteCreateFunction('NOW', static fn() => 1800000000);
$db->sqliteCreateFunction('UNIX_TIMESTAMP', static fn($value = 1800000000) => $value);
$db->sqliteCreateFunction('FROM_UNIXTIME', static fn($value) => $value);
$db->sqliteCreateFunction('DATE_SUB', static fn($a, $b) => $a - $b);
$db->sqliteCreateFunction('IF', static fn($condition, $a, $b) => $condition ? $a : $b);
$db->sqliteCreateFunction('GET_LOCK', static fn() => 1);
$db->sqliteCreateFunction('RELEASE_LOCK', static fn() => 1);
$db->sqliteCreateFunction('DATABASE', static fn() => 'main');
$db->exec("ATTACH ':memory:' AS information_schema;
    CREATE TABLE information_schema.tables(table_schema,table_name);
    CREATE TABLE publications(id INTEGER PRIMARY KEY, user_id INTEGER, email TEXT, created_at INTEGER);
    CREATE TABLE publication_email_touchpoints(id INTEGER PRIMARY KEY,chain_type,code,email_template,delay_hours,is_active);
    INSERT INTO publication_email_touchpoints VALUES
        (1,'payment_reminder','pub_pay_24h','publication_pay_24h',24,1),
        (2,'payment_reminder','pub_pay_3d','publication_pay_3d',72,1);
    CREATE TABLE publication_email_log(id INTEGER PRIMARY KEY,publication_id INTEGER,user_id INTEGER,
        touchpoint_id INTEGER,email,status,scheduled_at INTEGER,sent_at INTEGER,updated_at INTEGER,
        attempts INTEGER DEFAULT 0,error_message,UNIQUE(publication_id,touchpoint_id));
    CREATE TABLE email_events(message_id,email_type,touchpoint_code,chain_log_id INTEGER,chain_log_table,
        user_id INTEGER,recipient_email,subject,sent_at INTEGER,delivery_status);
    CREATE TABLE email_growth_assignments(hypothesis INTEGER,user_id INTEGER,variant,entity_id INTEGER,
        assigned_at,PRIMARY KEY(hypothesis,user_id));
    CREATE TABLE email_growth_events(hypothesis INTEGER,user_id INTEGER,event_name,entity_id INTEGER,
        occurred_at,PRIMARY KEY(hypothesis,user_id,event_name,entity_id));
    INSERT INTO publications VALUES (81,8,'a@example.invalid',NOW()-73*3600),(11,1,'b@example.invalid',NOW()-73*3600)");
// В распределении v1 для H17 аккаунт 8 попадает в A, аккаунты 1, 2 и 5 в B.
$chain = new PublicationEmailChain($db);
$scalar = static fn(string $sql) => $db->query($sql)->fetchColumn();
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '17';

checkPublicationEmail($chain->processPendingEmails()['eligible'] === 2 && !$client->calls
    && !$scalar('SELECT COUNT(*) FROM publication_email_log')
    && !$scalar('SELECT COUNT(*) FROM email_growth_assignments')
    && !$scalar('SELECT COUNT(*) FROM email_growth_events'), 'Предпросмотр без записи');

$counts = $chain->processPendingEmails(true);
checkPublicationEmail($counts['skipped'] === 1 && $counts['sent'] === 1 && count($client->calls) === 1,
    'Одно письмо на двух авторов');
checkPublicationEmail($scalar("SELECT COUNT(*) FROM publication_email_log WHERE publication_id=81
    AND status='skipped' AND sent_at IS NULL AND attempts=0 AND error_message LIKE 'H17%'") === 1
    && !$scalar('SELECT COUNT(*) FROM email_events WHERE user_id=8'), 'A закрыта без отправки');
checkPublicationEmail($db->query("SELECT a.variant,a.user_id,a.entity_id,e.event_name
    FROM email_growth_assignments a JOIN email_growth_events e USING(hypothesis,user_id,entity_id)
    WHERE hypothesis=17 ORDER BY variant")->fetchAll(PDO::FETCH_NUM) === [['A',8,81,'skipped'],['B',1,11,'sent']]
    && $scalar('SELECT COUNT(*) FROM email_growth_events') === 2, 'Только фактические события H17');
$mail = $client->calls[0];
foreach (['text','html'] as $format) {
    checkPublicationEmail(str_contains($mail[$format], 'Что помешало')
        && str_contains($mail[$format], 'Поможем проверить данные')
        && str_contains($mail[$format], 'не оплачивайте заказ повторно')
        && str_contains($mail[$format], '/pages/unsubscribe.php?token=')
        && !preg_match('/₽|\d+\s*руб|2\+1/ui', $mail[$format]), "Помощь без цены и с отпиской в $format");
}
checkPublicationEmail(str_contains($mail['html'], '&lt;Тема&gt; &amp; класс') && !empty($mail['reply_to'])
    && isset($mail['headers']['List-Unsubscribe']) && preg_match('~/m/([^/]+)/([^?]+)\?~', $mail['text'], $link)
    && emailMagicClaims($link[1])['user_id'] === 1 && base64url_decode($link[2]) === '/korzina/'
    && $scalar('SELECT touchpoint_code FROM email_events') === 'pub_pay_3d', 'B сохраняет ссылки и отправителя');
checkPublicationEmail($chain->processPendingEmails(true)['eligible'] === 0 && count($client->calls) === 1,
    'Повторный запуск без писем');

$db->exec("INSERT INTO publications VALUES (21,2,'retry@example.invalid',NOW()-73*3600)");
$client->fail = true;
checkPublicationEmail($chain->processPendingEmails(true)['deferred'] === 1
    && $scalar('SELECT variant FROM email_growth_assignments WHERE user_id=2') === 'B'
    && !$scalar('SELECT COUNT(*) FROM email_growth_events WHERE user_id=2'), 'Временная ошибка без события sent');
$client->fail = false;
$db->exec('UPDATE publication_email_log SET scheduled_at=NOW() WHERE publication_id=21');
checkPublicationEmail($chain->processPendingEmails(true)['sent'] === 1
    && $scalar("SELECT COUNT(*) FROM email_growth_events WHERE user_id=2 AND event_name='sent'") === 1,
    'Повтор B после ошибки');

$db->exec("INSERT INTO publications VALUES (31,3,'other@example.invalid',NOW()-25*3600)");
checkPublicationEmail($chain->processPendingEmails(true)['sent'] === 1
    && !$scalar('SELECT COUNT(*) FROM email_growth_assignments WHERE user_id=3'), 'Второе письмо вне H17');
foreach (['', '6,17'] as $index => $setting) {
    $_ENV['EMAIL_GROWTH_EXPERIMENTS'] = $setting;
    $db->exec("INSERT INTO publications VALUES (4$index,4$index,'normal$index@example.invalid',NOW()-73*3600)");
    checkPublicationEmail($chain->processPendingEmails(true)['sent'] === 1
        && end($client->calls)['subject'] === 'Вопрос о заказе на свидетельство'
        && $scalar('SELECT COUNT(*) FROM email_growth_assignments') === 3
        && $scalar('SELECT COUNT(*) FROM email_growth_events') === 3, 'Обычный путь без H17 или при конфликте H06');
}

$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '17';
$before = count($client->calls);
$db->exec("INSERT INTO publications VALUES (51,5,'cap@example.invalid',NOW()-73*3600);
    INSERT INTO email_events(user_id,recipient_email,email_type,sent_at,delivery_status)
    VALUES (5,'cap@example.invalid','other',NOW()-5*60,'sent')");
checkPublicationEmail($chain->processPendingEmails(true)['deferred'] === 1
    && !$scalar('SELECT COUNT(*) FROM email_growth_assignments WHERE user_id=5'),
    'Недавний контакт останавливает цепочку до назначения');
$db->exec('UPDATE email_events SET sent_at=NOW()-45*60 WHERE user_id=5');
checkPublicationEmail($chain->processPendingEmails(true)['deferred'] === 1 && count($client->calls) === $before
    && $scalar("SELECT COUNT(*) FROM publication_email_log WHERE publication_id=51 AND status='pending'
        AND attempts=0 AND scheduled_at=NOW()+1800") === 1
    && !$scalar('SELECT COUNT(*) FROM email_growth_events WHERE user_id=5'),
    'Часовой лимит диспетчера откладывает B без расхода попытки и события sent');
echo "OK: H17, предпросмотр, A, B, повтор, второе письмо, отключение, конфликт H06 и лимиты\n";
