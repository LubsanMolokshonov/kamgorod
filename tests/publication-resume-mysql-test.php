<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }
if (($argv[1] ?? '') !== '--mysql') {
    echo "Для запуска в изолированном MySQL publication_email_qa передайте --mysql\n";
    exit(0);
}
require __DIR__ . '/publication-email-fixture.php';
require __DIR__ . '/../classes/PublicationResumeCampaign.php';

withPublicationTestDb(function (PDO $db, Closure $add, Closure $rows) use ($client): void {
    $db->exec(file_get_contents(__DIR__ . '/../database/migrations/208_publication_conversion.sql'));
    $campaign = new PublicationResumeCampaign($db);
    $add(1);
    $add(2, null, 1);
    $add(3, 'pending');
    $add(4, 'processing');
    $add(5, 'refunded');
    $add(6, 'succeeded');
    $add(7, 'failed');
    $add(8, 'failed');
    foreach (range(9,24) as $id) $add($id);
    $add(25, null, 24);
    $add(26);
    $db->exec("UPDATE publication_certificates SET author_name='Другой автор' WHERE id=26");
    $add(1212);
    $db->exec("UPDATE orders SET created_at=NOW()-INTERVAL 8 DAY WHERE id=8;
        UPDATE publications SET created_at=NOW()-INTERVAL 10 DAY,published_at=NOW()-INTERVAL 10 DAY;
        INSERT INTO email_unsubscribes (email,user_id) VALUES ('old@example.invalid',9);
        INSERT INTO user_subscriptions VALUES (10,'active',NOW(),NOW()+INTERVAL 1 DAY);
        INSERT INTO dismissed_pending_items(user_id,item_type,item_id) VALUES (11,'publication_certificate',11);
        INSERT INTO old_base_subscribers VALUES ('u12@example.invalid','complained');
        UPDATE publications SET status='rejected' WHERE id=13;
        UPDATE publication_certificates SET user_id=1 WHERE id=14;
        UPDATE publication_certificates SET status='ready' WHERE id=15;
        UPDATE publications SET redirect_to_slug='old' WHERE id=16;
        UPDATE publications SET source='blog' WHERE id=17;
        UPDATE publication_certificates SET status='paid' WHERE id=24;
        INSERT INTO email_events (message_id,email_type,touchpoint_code,user_id,recipient_email,delivery_status,sent_at)
            VALUES ('a','publication','pub_resume_dec26',18,'u18@example.invalid','sent',NOW()-INTERVAL 10 DAY),
                   ('b','other','unrelated',19,'u19@example.invalid','failed',NOW()-INTERVAL 10 DAY),
                   ('c','publication','pub_pay_1h',20,'u20@example.invalid','sent',NOW()-INTERVAL 71 HOUR)");
    $preview = $campaign->run(1211,false,false);
    checkPublicationEmail($preview['eligible'] === 6 && $preview['deferred'] === 1, 'Подходящие авторы и пауза');
    checkPublicationEmail(!$client->calls && !$rows('SELECT COUNT(*) FROM publication_resume_outbox'), 'Предпросмотр без записи и отправки');
    $other = publicationTestDb();
    $other->query("SELECT GET_LOCK('fgos_publication_email',0)")->fetchColumn();
    checkPublicationEmail($campaign->run(1211,true,true)['busy'] === 1 && !$client->calls, 'Блокировка общей очереди');
    unset($other);
    checkPublicationEmail($campaign->run(1211,true,true)['queued'] === 6 && !$client->calls, 'Только постановка в очередь');
    checkPublicationEmail($rows('SELECT GROUP_CONCAT(publication_id ORDER BY publication_id) FROM publication_resume_outbox') === '2,8,20,21,22,23', 'Состав очереди с учётом прошлых отказов оплаты');
    checkPublicationEmail($campaign->run(1211,true,true)['queued'] === 0, 'Нет повторной постановки');
    $db->exec("UPDATE publication_certificates SET status='paid' WHERE id=21;
        UPDATE users SET email='new@example.invalid' WHERE id=22;
        INSERT INTO email_unsubscribes (email) VALUES ('u23@example.invalid')");
    $result = $campaign->run(1211,true,false);
    checkPublicationEmail($result['skipped'] === 3 && $result['sent'] === 2 && $result['deferred'] === 1 && $result['review'] === 0, 'Повторная проверка перед отправкой');
    foreach ($client->calls as $mail) {
        checkPublicationEmail(str_contains($mail['text'], '«Работа»') && str_contains($mail['html'], '«Работа»'), 'Название работы в письме');
        $id = $mail['to_email'] === 'u1@example.invalid' ? 2 : 8;
        checkPublicationEmail((bool)preg_match('~/m/([^/]+)/([^?]+)\?([^\s]+)~', $mail['text'], $m), 'Персональная ссылка');
        parse_str($m[3],$params);
        checkPublicationEmail(($params['utm_campaign'] ?? '') === 'pub_resume_dec26' && !empty($params['mid']), 'Атрибуция');
        checkPublicationEmail((emailMagicClaims($m[1])['user_id'] ?? null) === ($id===2 ? 1 : 8)
            && base64url_decode($m[2]) === '/sertifikat-publikacii/?id='.$id, 'Автор и конкретная работа');
        checkPublicationEmail(str_contains($mail['html'], $m[1]) && str_contains($mail['text'], '499 ₽')
            && str_contains($mail['text'], trim($mail['headers']['List-Unsubscribe'],'<>')), 'Цена, HTML и отписка');
    }
    checkPublicationEmail($rows("SELECT COUNT(*) FROM publication_resume_outbox o JOIN email_events e
        ON o.message_id=e.message_id AND e.chain_log_id=o.id AND e.chain_log_table='publication_resume_outbox'
        WHERE o.status='sent' AND e.delivery_status='sent'") === 2, 'Трекинг в журнале');
    $db->exec("UPDATE email_events SET sent_at=NOW()-INTERVAL 5 DAY WHERE user_id=20;
        UPDATE publication_resume_outbox SET available_at=NOW() WHERE user_id=20");
    $client->fail = true;
    checkPublicationEmail($campaign->run(1211,true,false)['review'] === 1, 'Сверка при ошибке почтового транспорта');
    $campaign->run(1211,true,false);
    checkPublicationEmail(count($client->calls) === 3, 'Не повторяем доставку и неоднозначный результат');
    echo "OK: кампания в изолированном MySQL, подменный транспорт, ссылки, очередь и повторный запуск\n";
});
