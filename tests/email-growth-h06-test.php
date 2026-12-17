<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

// Подставной почтовый клиент и SQLite в памяти. Без конфигурации сайта и внешних вызовов.
require __DIR__ . '/publication-email-fixture.php';
require_once __DIR__ . '/../includes/account-auth.php';
require_once __DIR__ . '/../classes/CertificatePreview.php';

// Выполняем настоящую выборку цепочки, адаптируя синтаксис MySQL и часы.
$db = new class('sqlite::memory:') extends PDO {
    public bool $issueBeforeSend = false;
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->issueBeforeSend && str_contains($query, 'AND p.id=?')) {
            $this->exec("UPDATE publication_certificates SET status='ready' WHERE user_id=7");
            $this->issueBeforeSend = false;
        }
        $query = str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $query);
        foreach (['DAY'=>86400, 'HOUR'=>3600, 'MINUTE'=>60] as $unit=>$scale) {
            $query = preg_replace("/INTERVAL ([0-9]+|\\?) $unit/", '($1 * ' . $scale . ')', $query);
        }
        return parent::prepare($query, $options);
    }
};
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->sqliteCreateFunction('NOW', static fn() => 1800000000);
$db->sqliteCreateFunction('UNIX_TIMESTAMP', static fn($time = 1800000000) => $time);
$db->sqliteCreateFunction('FROM_UNIXTIME', static fn($time) => $time);
$db->sqliteCreateFunction('DATE_SUB', static fn($time, $delta) => $time - $delta);
$db->sqliteCreateFunction('LEAST', 'min');
$db->sqliteCreateFunction('IF', static fn($cond, $yes, $no) => $cond ? $yes : $no);
$db->sqliteCreateFunction('GET_LOCK', static fn() => 1);
$db->sqliteCreateFunction('RELEASE_LOCK', static fn() => 1);
$db->sqliteCreateFunction('DATABASE', static fn() => 'main');
$db->exec(<<<'SQL'
    ATTACH ':memory:' AS information_schema;
    CREATE TABLE information_schema.tables(table_schema,table_name);
    CREATE TABLE users(id INTEGER PRIMARY KEY,email,full_name);
    CREATE TABLE publications(id INTEGER PRIMARY KEY,user_id INTEGER,title,status DEFAULT 'published',
        certificate_status DEFAULT 'pending',source DEFAULT 'upload',created_at,published_at,moderated_at,
        moderation_comment,redirect_to_slug);
    CREATE TABLE publication_certificates(id INTEGER PRIMARY KEY,user_id INTEGER,publication_id INTEGER,
        author_name DEFAULT 'Автор',status DEFAULT 'pending',price NUMERIC);
    CREATE TABLE orders(id INTEGER PRIMARY KEY,user_id INTEGER,payment_status DEFAULT 'pending',
        final_amount DEFAULT 1980,subscription_plan_id,created_at);
    CREATE TABLE order_items(order_id INTEGER,certificate_id INTEGER,course_enrollment_id,price NUMERIC,
        is_free_promotion DEFAULT 0,covered_by_subscription DEFAULT 0);
    CREATE TABLE publication_email_touchpoints(id INTEGER PRIMARY KEY,chain_type,code,email_template,delay_hours,is_active,email_subject);
    INSERT INTO publication_email_touchpoints VALUES
        (1,'payment_reminder','pub_pay_1h','publication_pay_1h',1,1,'Старая тема — 149 ₽');
    CREATE TABLE publication_email_log(id INTEGER PRIMARY KEY,publication_id INTEGER,user_id INTEGER,touchpoint_id INTEGER,
        email,status,scheduled_at INTEGER,sent_at INTEGER,updated_at INTEGER,attempts INTEGER DEFAULT 0,error_message,
        UNIQUE(publication_id,touchpoint_id));
    CREATE TABLE email_events(message_id,email_type,touchpoint_code,chain_log_id INTEGER,chain_log_table,
        user_id INTEGER,recipient_email,subject,sent_at,delivery_status);
    CREATE TABLE dismissed_pending_items(user_id,item_type,item_id);
    CREATE TABLE old_base_subscribers(email,status);
    CREATE TABLE email_unsubscribes(email,user_id);
    CREATE TABLE user_subscriptions(user_id,status,started_at,expires_at);
    CREATE TABLE email_growth_assignments(hypothesis INTEGER,user_id INTEGER,variant,entity_id INTEGER,
        assigned_at,PRIMARY KEY(hypothesis,user_id));
    CREATE TABLE email_growth_events(hypothesis INTEGER,user_id INTEGER,event_name,entity_id INTEGER,
        occurred_at,PRIMARY KEY(hypothesis,user_id,event_name,entity_id));
    SQL);
$add = static function (int $id, float $price = 499) use ($db): void {
    $db->prepare("INSERT INTO users VALUES (?,?,'Автор')")->execute([$id,"u$id@example.invalid"]);
    $db->prepare("INSERT INTO publications(id,user_id,title,created_at) VALUES (?,?,'<Урок> & класс',NOW()-10800)")
        ->execute([100+$id,$id]);
    $db->prepare("INSERT INTO publication_certificates(id,user_id,publication_id,price) VALUES (?,?,?,?)")
        ->execute([200+$id,$id,100+$id,$price]);
    $db->prepare('INSERT INTO orders(id,user_id,created_at) VALUES (?,?,NOW()-7200)')->execute([300+$id,$id]);
    $db->prepare('INSERT INTO order_items(order_id,certificate_id,price) VALUES (?,?,?)')
        ->execute([300+$id,200+$id,$price]);
};
$count = static fn(string $table) => $db->query("SELECT COUNT(*) FROM $table")->fetchColumn();
$chain = new PublicationEmailChain($db);
$add(1);
$add(5, 360.50);
foreach (range(6,16) as $id) $add($id);
$db->exec("INSERT INTO order_items(order_id,price) VALUES (301,1481);
    UPDATE publication_certificates SET status='paid' WHERE user_id=6;
    UPDATE publications SET certificate_status='ready' WHERE user_id=8;
    UPDATE publications SET status='rejected' WHERE user_id=9;
    UPDATE order_items SET is_free_promotion=1 WHERE certificate_id=210;
    UPDATE order_items SET price=299 WHERE certificate_id=211;
    UPDATE orders SET payment_status='succeeded' WHERE user_id=12;
    UPDATE orders SET payment_status='processing' WHERE user_id=13;
    UPDATE publication_certificates SET user_id=1 WHERE user_id=14;
    INSERT INTO email_unsubscribes(user_id) VALUES (15);
    INSERT INTO user_subscriptions(user_id,status) VALUES (16,'active')");
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '6';
checkPublicationEmail($chain->processPendingEmails()['eligible'] === 5 && !$client->calls
    && !$count('publication_email_log') && !$count('email_growth_assignments') && !$count('email_growth_events'),
    'Проверка очереди без отправок и записей');
$db->issueBeforeSend = true;
$result = $chain->processPendingEmails(true);
checkPublicationEmail($result['sent'] === 4 && $result['skipped'] === 1 && count($client->calls) === 4,
    'Документ, выданный между отбором и отправкой, исключён');
checkPublicationEmail($db->query('SELECT hypothesis,user_id,entity_id,variant FROM email_growth_assignments ORDER BY user_id')
    ->fetchAll(PDO::FETCH_NUM) === [[6,1,101,'A'],[6,5,105,'B']], 'Назначения только подходящим авторам');
checkPublicationEmail(!$count('email_growth_events') && $count('email_events') === 4, 'Отправка без мнимых показов');

$messages = array_column($client->calls, null, 'to_email');
foreach ([1=>'499',5=>'360,50',10=>'0',11=>'299'] as $id=>$price) {
    $mail = $messages["u$id@example.invalid"];
    $target = $id === 5 ? '/sertifikat-publikacii/?id=105' : '/korzina/';
    foreach (['html','text'] as $format) {
        $body = $mail[$format];
        checkPublicationEmail(str_contains($body, " $price ₽") && !str_contains($mail['subject'].$body,'149 ₽')
            && str_contains($body, 'опубликована бесплатно') && str_contains($body, 'не платите повторно')
            && str_contains($body, '/pages/unsubscribe.php?token='), "Цена и сервисные действия $id / $format");
        checkPublicationEmail(str_contains($body, $id === 5 ? "Посмотреть за $price ₽" : 'Проверить заказ в корзине')
            && preg_match('~/m/([^/]+)/([^?]+)\?~', $body, $match)
            && emailMagicClaims($match[1])['user_id'] === $id && base64url_decode($match[2]) === $target
            && str_contains($body,'utm_content=pub_pay_1h') && str_contains($body,'mid='), "Переход $id / $format");
    }
    checkPublicationEmail(str_contains($mail['html'],'&lt;Урок&gt; &amp; класс') && !empty($mail['reply_to'])
        && isset($mail['headers']['List-Unsubscribe']), 'Экранирование, ответ и отписка');
}
checkPublicationEmail($chain->processPendingEmails(true)['sent'] === 0, 'Повторный запуск');

session_start();
$_SESSION = ['account_auth_version'=>2, 'verified_account_id'=>5, 'user_id'=>5];
$publication = $db->query('SELECT * FROM publications WHERE id=105')->fetch();
$cert = $db->query('SELECT * FROM publication_certificates WHERE id=205')->fetch();
$query = ['utm_campaign'=>'publication_chain','utm_content'=>'pub_pay_1h'];
$visit = static fn(?int $account, array $p, array $c, array $q) => EmailGrowthH06::isPreviewVisit($db,$account,$p,$c,$q);
checkPublicationEmail(canAccessPurchaseResource($db,'publication',105,5) && !canAccessPurchaseResource($db,'publication',101,1)
    && $visit(verifiedAccountId($db),$publication,$cert,$query), 'Подтверждённый автор и своя работа');
checkPublicationEmail(!$visit(null,$publication,$cert,$query) && !$visit(1,$publication,$cert,$query)
    && !$visit(5,$publication,$cert,[]) && !$visit(5,$publication,['user_id'=>1]+$cert,$query)
    && !$visit(5,['status'=>'pending']+$publication,$cert,$query)
    && !$visit(5,['certificate_status'=>'ready']+$publication,$cert,$query)
    && !$visit(5,$publication,['status'=>'paid']+$cert,$query)
    && !$visit(5,['id'=>555]+$publication,['publication_id'=>555]+$cert,$query), 'Защита входа и статусов');
foreach (['Автор', 'Исправленное имя'] as $author) {
    $svg = (new CertificatePreview(1, ['author_name'=>$author,'publication_title'=>$publication['title']]))->generate();
    checkPublicationEmail(str_contains($svg,$author) && str_contains($svg,'&lt;Урок&gt;'), 'Именной образец с исправлением');
}
unset($_ENV['EMAIL_GROWTH_EXPERIMENTS']);
$add(17, 427);
checkPublicationEmail(!$visit(5,$publication,$cert,$query) && $chain->processPendingEmails(true)['sent'] === 1
    && $count('email_growth_assignments') === 2 && str_contains(end($client->calls)['text'],'427 ₽')
    && str_contains(end($client->calls)['text'],'Проверить заказ в корзине'), 'После выключения сохраняется корректная цена');
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '6,17';
$add(18);
checkPublicationEmail($chain->processPendingEmails(true)['sent'] === 1 && $count('email_growth_assignments') === 2
    && str_contains(end($client->calls)['text'],'Проверить заказ в корзине'), 'Конфликт с H17 не включает опыт');
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '6';
$add(19);
$db->exec('INSERT INTO order_items(order_id,certificate_id,price) VALUES (319,219,299)');
checkPublicationEmail($chain->processPendingEmails(true)['sent'] === 1 && $count('email_growth_assignments') === 2
    && str_contains(end($client->calls)['text'],'499 ₽'), 'При дубле позиции даём базовую цену и обычную корзину');
define('PRICING_AB_ACTIVE', true);
$add(20);
checkPublicationEmail($chain->processPendingEmails(true)['sent'] === 1 && $count('email_growth_assignments') === 2
    && !$visit(5,$publication,$cert,$query), 'Подписочный эксперимент исключает H06');
echo "OK — H06, выбор получателей, статус перед отправкой, цены, ссылки, права и образец\n";
