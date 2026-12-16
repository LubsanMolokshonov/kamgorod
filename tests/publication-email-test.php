<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require __DIR__ . '/publication-email-fixture.php';

checkPublicationEmail(PublicationEmailChain::recipientRejected(
    new RuntimeException('Unisender: No valid recipients (HTTP 400, code 204)'))
    && !PublicationEmailChain::recipientRejected(new RuntimeException('Unisender: temporary (HTTP 500, code 150)')),
    'Отклонение адреса без повтора');
$reflection = new ReflectionClass(PublicationEmailChain::class);
$chain = $reflection->newInstanceWithoutConstructor();
$publication = [
    'publication_id'=>42, 'user_id'=>10, 'email'=>'author@example.invalid', 'full_name'=>'Тест',
    'publication_title'=>'<Тест> & класс', 'cert_price'=>499, 'moderation_comment'=>'<Примечание>',
    'pub_status'=>'published', 'order_id'=>null, 'payment_status'=>null, 'prior_payment_mail'=>0,
];
$classify = $reflection->getMethod('chain');
checkPublicationEmail($classify->invoke($chain, $publication) === 'cert_reminder', 'Автовыбор шаблона');
checkPublicationEmail($classify->invoke($chain, ['prior_payment_mail'=>1] + $publication) === null, 'Старая ошибочная серия');
foreach ([
    ['cert_reminder','cert_2h','/sertifikat-publikacii/?id=42'],
    ['cert_reminder','cert_24h','/sertifikat-publikacii/?id=42'],
    ['cert_reminder','cert_3d','/sertifikat-publikacii/?id=42'],
    ['cert_reminder','cert_7d','/sertifikat-publikacii/?id=42'],
    ['payment_reminder','pay_1h','/korzina/'],
    ['payment_reminder','pay_24h','/korzina/'],
    ['payment_reminder','pay_3d','/korzina/'],
    ['rejected_retry','rejected_24h','/opublikovat/'],
] as [$type,$code,$target]) {
    $tp = ['chain_type'=>$type, 'code'=>'pub_'.$code, 'email_template'=>'publication_'.$code];
    $mail = $reflection->getMethod('message')->invoke($chain, $publication, $tp, 15);
    checkPublicationEmail(str_contains($mail['html'], '&lt;Тест&gt; &amp; класс') && !str_contains($mail['html'], '<Примечание>'), "HTML $code");
    checkPublicationEmail(str_contains($mail['text'], $mail['unsubscribe_url']) && str_contains($mail['html'], $mail['unsubscribe_url']), "Отписка $code");
    checkPublicationEmail(!preg_match('/149 ₽|последний шанс|2\+1/ui', $mail['subject'].$mail['text']), "Условия $code");
    checkPublicationEmail((bool)preg_match('~/m/([^/]+)/([^?]+)\?~', $mail['text'], $parts), "Ссылка $code");
    checkPublicationEmail((emailMagicClaims($parts[1])['user_id'] ?? null) === 10 && base64url_decode($parts[2]) === $target, "Переход $code");
    checkPublicationEmail(!empty($mail['reply_to']) && $mail['meta']['chain_log_id'] === 15, "Отправитель и метаданные $code");
}
echo "OK: выбор цепочки и восемь шаблонов\n";
if (($argv[1] ?? '') !== '--mysql') exit(0);

withPublicationTestDb(function (PDO $db, Closure $add, Closure $rows) use ($client): void {
    $chain = new PublicationEmailChain($db);
    $add(1);
    $add(2, 'pending');
    $add(3, 'processing');
    $add(4, 'succeeded');
    $add(5, 'refunded');
    $add(6, 'failed');
    foreach (range(7,14) as $id) $add($id);
    $add(15, null, 1);
    $db->exec("INSERT INTO email_unsubscribes (email) SELECT email FROM users WHERE id=7;
        INSERT INTO user_subscriptions VALUES (8,'active',NOW(),NOW()+INTERVAL 1 DAY);
        INSERT INTO email_events (message_id,email_type,touchpoint_code,user_id,recipient_email,delivery_status,sent_at)
            VALUES ('a','publication','pub_resume_dec26',9,'u9@example.invalid','sent',NOW()-INTERVAL 3 DAY),
                   ('b','publication','pub_pay_1h',10,'u10@example.invalid','sent',NOW()-INTERVAL 23 HOUR);
        INSERT INTO publication_email_log (publication_id,user_id,touchpoint_id,email,status,scheduled_at,sent_at)
            SELECT 11,11,id,'u11@example.invalid','sent',NOW(),NOW()+INTERVAL 3 HOUR
            FROM publication_email_touchpoints WHERE code='pub_pay_1h';
        UPDATE publications SET certificate_status='paid' WHERE id=12;
        UPDATE publications SET source='blog' WHERE id=13;
        UPDATE publications SET created_at=NOW()-INTERVAL 10 DAY,published_at=NULL WHERE id=14");
    foreach (range(21,25) as $id) $add($id);
    $db->exec("INSERT INTO dismissed_pending_items (user_id,item_type,item_id) VALUES (21,'publication_certificate',21);
        INSERT INTO old_base_subscribers VALUES ('u22@example.invalid','suppressed'),('u23@example.invalid','bounced'),
            ('u24@example.invalid','complained'),('u25@example.invalid','unsubscribed')");
    $before = $rows('SELECT COUNT(*) FROM publication_email_log');
    $preview = $chain->processPendingEmails();
    checkPublicationEmail($preview['eligible'] === 2 && !$client->calls && $before === $rows('SELECT COUNT(*) FROM publication_email_log'), 'Предпросмотр без записи и отправки');
    $other = publicationTestDb();
    $other->query("SELECT GET_LOCK('fgos_publication_email',0)")->fetchColumn();
    checkPublicationEmail($chain->processPendingEmails(true)['busy'] === 1 && !$client->calls, 'Общая блокировка');
    unset($other);
    checkPublicationEmail($chain->processPendingEmails(true)['sent'] === 2, 'Два подходящих автора');
    checkPublicationEmail($rows("SELECT GROUP_CONCAT(CONCAT(publication_id,':',touchpoint_code) ORDER BY publication_id)
        FROM email_events JOIN publication_email_log ON chain_log_id=publication_email_log.id") === '2:pub_pay_1h,15:pub_cert_2h', 'Тип письма и новая работа');
    checkPublicationEmail(isset($client->calls[0]['headers']['List-Unsubscribe']) && $chain->processPendingEmails(true)['sent'] === 0, 'Отписка и повторный запуск');
    // Переход из самого письма после входа, даже когда гость не оставил записей cart_items.
    require_once __DIR__ . '/../classes/CartPaymentRetry.php';
    $db->exec("ALTER TABLE orders ADD order_number VARCHAR(50);
        ALTER TABLE order_items ADD registration_id INT, ADD webinar_certificate_id INT, ADD olympiad_registration_id INT;
        CREATE TABLE cart_items(id INT PRIMARY KEY,user_id INT);
        CREATE TABLE registrations(id INT,user_id INT,status VARCHAR(25),competition_id INT,nomination TEXT,work_title TEXT);
        CREATE TABLE competitions(id INT,title TEXT,category TEXT);
        CREATE TABLE webinar_certificates(id INT,user_id INT,status VARCHAR(25),webinar_id INT,full_name TEXT,certificate_number TEXT,hours INT,price INT);
        CREATE TABLE webinars(id INT,title TEXT);
        CREATE TABLE olympiad_registrations(id INT,user_id INT,status VARCHAR(25),olympiad_id INT,placement INT,score INT);
        CREATE TABLE olympiads(id INT,title TEXT);
        CREATE TABLE course_enrollments(id INT,course_id INT,full_name TEXT,course_title_snapshot TEXT);
        CREATE TABLE courses(id INT,title TEXT,program_type TEXT)");
    $messages = array_column($client->calls,null,'to_email');
    $pay = $messages['u2@example.invalid']['text'];
    checkPublicationEmail(str_contains($pay,'«Работа»') && preg_match('~/m/([^/]+)/([^?]+)\?~',$pay,$m)
        && base64url_decode($m[2]) === '/korzina/', 'Персональное письмо на корзину');
    $owner = emailMagicClaims($m[1])['user_id'] ?? null;
    $open = CartPaymentRetry::openOrders($db,$owner);
    checkPublicationEmail($owner === 2 && !$rows('SELECT COUNT(*) FROM cart_items') && count($open) === 1
        && $open[0]['id'] === 2 && $open[0]['items'][0]['publication_id'] === 2, 'Открытый заказ при пустой корзине');
    $db->exec("UPDATE orders SET payment_status='succeeded' WHERE id=2");
    $chain->processPendingEmails(true);
    checkPublicationEmail(!$rows("SELECT COUNT(*) FROM publication_email_log WHERE publication_id=2 AND status='pending'"), 'После оплаты напоминания отменены');
    $add(16);
    $client->fail = true;
    $chain->processPendingEmails(true);
    checkPublicationEmail($rows("SELECT COUNT(*) FROM publication_email_log WHERE publication_id=16 AND status='pending' AND attempts=1 AND scheduled_at>NOW()") === 1, 'Задержка при временной ошибке');
    $client->fail = false;
    $db->exec("UPDATE publication_email_log SET scheduled_at=NOW() WHERE publication_id=16 AND attempts=1");
    checkPublicationEmail($chain->processPendingEmails(true)['sent'] === 1 && count($client->calls) === 4, 'Успешная повторная попытка');
    $db->exec(file_get_contents(__DIR__ . '/../database/migrations/208_publication_conversion.sql'));
    $add(17);
    $add(18);
    $add(19);
    $add(20);
    $db->exec("INSERT INTO publication_resume_outbox(campaign,user_id,recipient_hash,publication_id,status,available_at)
        VALUES ('pub_resume_dec26',17,UNHEX(SHA2('u17@example.invalid',256)),17,'sent',NOW());
        INSERT INTO email_events (message_id,email_type,touchpoint_code,user_id,recipient_email,delivery_status,sent_at)
            VALUES ('d','other','unrelated',18,'u18@example.invalid','sent',NOW()-INTERVAL 40 MINUTE);
        INSERT INTO publication_email_log(publication_id,user_id,touchpoint_id,email,status,scheduled_at,attempts,error_message)
            SELECT users.id,users.id,t.id,users.email,'pending',NOW(),1,'sending'
            FROM users JOIN publication_email_touchpoints t ON t.code='pub_cert_2h' WHERE users.id IN (19,20);
        INSERT INTO email_events (message_id,email_type,touchpoint_code,user_id,recipient_email,delivery_status,chain_log_table,chain_log_id)
            SELECT 'e','publication','pub_cert_2h',20,email,'sent','publication_email_log',id
            FROM publication_email_log WHERE publication_id=20");
    $stats = $chain->processPendingEmails(true);
    checkPublicationEmail($stats['sent'] === 0 && $stats['failed'] === 1 && count($client->calls) === 4, 'Разовый контакт и прерванный процесс');
    checkPublicationEmail($rows("SELECT status FROM publication_email_log WHERE publication_id=20 AND attempts=1") === 'sent', 'Восстановление по трекингу');
    checkPublicationEmail($rows("SELECT COUNT(*) FROM publication_email_log WHERE publication_id=18 AND attempts=0 AND error_message='Отложено по лимиту'") === 1, 'Лимит не расходует попытку');
    echo "OK: MySQL, авторы, оплаты, отписки, рассылка, блокировка, интервалы и повторные попытки\n";
});
