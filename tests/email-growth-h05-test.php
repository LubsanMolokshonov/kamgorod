<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

// Только SQLite в памяти, без конфигурации сайта. Вместо транспорта передаём замыкание.
const SITE_URL = 'https://example.invalid';
const EMAIL_SENDING_ENABLED = true;
const CHAIN_MIN_INTERVAL_MINUTES = 5;
const CHAIN_DAILY_CAP_PER_RECIPIENT = 2;
const EMAIL_CAP_RECIPIENT_HOUR = 1;
const EMAIL_CAP_RECIPIENT_DAY = 3;
const EMAIL_CAP_GLOBAL_HOUR = 4;
require_once __DIR__ . '/../classes/EmailGrowthH05Mail.php';
require_once __DIR__ . '/../includes/email-helper.php';
session_start();

function h05Check(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new RuntimeException($reason);
    }
}

function h05Fixture(): PDO
{
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec(<<<'SQL'
        CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, institution_type_id INTEGER);
        INSERT INTO users VALUES (1,'a@example.invalid',NULL),(4,'b@example.invalid',NULL);
        CREATE TABLE email_growth_assignments (hypothesis INTEGER, user_id INTEGER, variant, entity_id INTEGER, assigned_at,
            PRIMARY KEY(hypothesis,user_id));
        CREATE TABLE email_growth_events (hypothesis INTEGER, user_id INTEGER, event_name, entity_id INTEGER, occurred_at,
            PRIMARY KEY(hypothesis,user_id,event_name,entity_id));
        CREATE TABLE email_growth_h05_offers (user_id INTEGER PRIMARY KEY, order_id INTEGER, item_id INTEGER,
            course_id INTEGER, match_key, shown_at, request_hash, mail_status DEFAULT 'pending', attempted_at);
        CREATE TABLE orders (id INTEGER PRIMARY KEY, user_id INTEGER, final_amount, payment_status, paid_at, yookassa_payment_id);
        CREATE TABLE yookassa_refund_totals (payment_id, refunded_amount);
        INSERT INTO orders VALUES (41,4,169,'succeeded',CURRENT_TIMESTAMP,'p41'), (11,1,169,'succeeded',CURRENT_TIMESTAMP,'p11');
        CREATE TABLE order_items (id INTEGER PRIMARY KEY, order_id INTEGER, registration_id INTEGER, olympiad_registration_id INTEGER,
            webinar_certificate_id INTEGER, certificate_id INTEGER, course_enrollment_id INTEGER, price, is_free_promotion, covered_by_subscription);
        INSERT INTO order_items VALUES (101,41,40,NULL,NULL,NULL,NULL,169,0,0), (102,11,10,NULL,NULL,NULL,NULL,169,0,0);
        CREATE TABLE registrations (id INTEGER PRIMARY KEY, user_id, competition_id, work_title, status);
        INSERT INTO registrations VALUES (40,4,3,'Название личной работы','diploma_ready'), (10,1,3,'Задачи','paid');
        CREATE TABLE competitions (id INTEGER PRIMARY KEY, title);
        INSERT INTO competitions VALUES (3,'Конкурс');
        CREATE TABLE diplomas (registration_id, recipient_type, pdf_path);
        INSERT INTO diplomas VALUES (40,'participant','40.pdf'), (10,'participant','10.pdf');
        CREATE TABLE olympiad_registrations (id INTEGER PRIMARY KEY, user_id, olympiad_id, status);
        CREATE TABLE olympiads (id INTEGER PRIMARY KEY, title, subject);
        CREATE TABLE olympiad_diplomas (olympiad_registration_id, recipient_type, pdf_path);
        CREATE TABLE webinar_certificates (id INTEGER PRIMARY KEY, user_id, webinar_id, status, pdf_path);
        CREATE TABLE webinars (id INTEGER PRIMARY KEY, title);
        CREATE TABLE publication_certificates (id INTEGER PRIMARY KEY, user_id, publication_id, status, pdf_path);
        CREATE TABLE publications (id INTEGER PRIMARY KEY, title, user_id, status);
        CREATE TABLE audience_types (id INTEGER PRIMARY KEY, is_active, slug);
        CREATE TABLE audience_specializations (id INTEGER PRIMARY KEY, name, specialization_type, is_active);
        INSERT INTO audience_specializations VALUES (2,'Математика','subject',1),(3,'Учитель','role',1),(4,'История','subject',1);
        CREATE TABLE courses (id INTEGER PRIMARY KEY, title, slug, hours, price, program_type, is_active, display_order, created_at);
        INSERT INTO courses VALUES
            (1,'ПП','pp',300,10000,'pp',1,1,0),
            (2,'Архив','old',72,900,'kpk',0,2,0),
            (3,'Курс без часов','empty',0,900,'kpk',1,3,0),
            (4,'Другой предмет','history',72,900,'kpk',1,4,0),
            (5,'Математика <тест>','math',36,1200,'kpk',1,5,0),
            (6,'Ещё математика','math-2',144,2500,'kpk',1,6,0),
            (7,'Формирование функциональной грамотности','functional',72,2000,'kpk',1,7,0);
        CREATE TABLE course_enrollments (id INTEGER PRIMARY KEY, user_id, email, course_id, status);
        CREATE TABLE email_unsubscribes (user_id, email);
        CREATE TABLE email_events (user_id, recipient_email, touchpoint_code, sent_at, delivery_status);
        SQL);
    foreach (['competition', 'olympiad', 'webinar', 'publication', 'course'] as $kind) {
        $pdo->exec("CREATE TABLE {$kind}_specializations ({$kind}_id INTEGER, specialization_id INTEGER);
            CREATE TABLE {$kind}_audience_types ({$kind}_id INTEGER, audience_type_id INTEGER)");
    }
    $pdo->exec("INSERT INTO competition_specializations VALUES (3,2),(3,3);
        INSERT INTO course_specializations VALUES (1,2),(2,2),(3,2),(4,4),(4,3),(5,2),(6,2),(7,3);
        INSERT INTO competition_audience_types VALUES (3,8);
        INSERT INTO course_audience_types VALUES (7,8)");
    return $pdo;
}

function h05Request(PDO $pdo, int $userId = 4, int $orderId = 41, string $token = 'sample'): bool
{
    $_SESSION = ['account_auth_version' => 2, 'verified_account_id' => $userId, 'user_id' => $userId,
        'cart_db_loaded' => 1, 'csrf_token' => 'sample'];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['order_id' => (string)$orderId, 'csrf_token' => $token];
    $accepted = EmailGrowthH05Mail::request($pdo);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    return $accepted;
}

function h05Due(bool $requested = true): PDO
{
    $pdo = h05Fixture();
    EmailGrowthH05::onPaid($pdo, 4, 41);
    $html = EmailGrowthH05::render($pdo, 4, 'cabinet', null);
    h05Check(str_contains($html, 'Прислать ссылку') && str_contains($html, 'вторые сутки'), 'Кнопка и срок');
    if ($requested) {
        h05Check(h05Request($pdo), 'Ожидался запрос пользователя');
    }
    $pdo->exec("UPDATE email_growth_assignments SET assigned_at=datetime('now','-25 hours');
        UPDATE orders SET paid_at=datetime('now','-22 hours')");
    h05Check((int)$pdo->query('SELECT COUNT(*) FROM email_growth_h05_offers')->fetchColumn() === 1, 'Нужна запись B');
    return $pdo;
}

$outbox = [];
$fake = static function (array $message) use (&$outbox): array {
    $outbox[] = $message;
    return ['ok' => true];
};
$pdo = h05Fixture();
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '';
EmailGrowthH05::onPaid($pdo, 4, 41);
h05Check(!$pdo->query('SELECT COUNT(*) FROM email_growth_assignments')->fetchColumn(), 'По умолчанию выключено');
h05Check(!empty(paymentCourseRecommendations($pdo, 4, ['id' => 41])['pp']), 'Без H05 сохраняется подборка');
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '5';
EmailGrowthH05::onPaid($pdo, 1, 41);
EmailGrowthH05::onPaid($pdo, 4, 11);
h05Check(!$pdo->query('SELECT COUNT(*) FROM email_growth_assignments')->fetchColumn(), 'Чужой заказ');
h05Check(EmailGrowthH05::render($pdo, 4, 'cabinet', null) === '', 'Нет назначения из посещения');
foreach ([[1, 11, 'A'], [4, 41, 'B']] as [$user, $order, $arm]) {
    EmailGrowthH05::onPaid($pdo, $user, $order);
    EmailGrowthH05::onPaid($pdo, $user, $order);
    h05Check(EmailGrowthExperiment::assigned($pdo, 5, $user) === $arm, 'Реальное назначение A/B');
    $reco = paymentCourseRecommendations($pdo, $user, ['id' => $order]);
    $cabinet = SITE_URL . '/kabinet/';
    foreach ([buildSuccessEmailBody([], [], $cabinet, $reco),
              buildLifetimeDiscountEmailBody([], [], $cabinet, 'unsubscribe', 10, 5, $reco)] as $body) {
        h05Check(str_contains($body, $cabinet), 'Сохранён сервисный путь');
        h05Check(substr_count($body, 'Подробнее о курсе') === ($arm === 'A' ? 2 : 0), 'Обе подборки A, без них B');
    }
}
h05Check(!empty(paymentCourseRecommendations($pdo, 4, ['id' => 42])['kpk']), 'Другая покупка сохраняет рекомендации');
h05Check(EmailGrowthH05::render($pdo, 1, 'cabinet', null) === '', 'A без новой карточки');
h05Check(EmailGrowthH05::render($pdo, 4, 'success', 41) === '', 'Нет дубля на подтверждении');
h05Check(EmailGrowthH05::render($pdo, 4, 'cabinet', 41) === '', 'Неверное сочетание параметров');
$html = EmailGrowthH05::render($pdo, 4, 'cabinet', null);
h05Check(substr_count($html, 'href=') === 1 && str_contains($html, '/kursy/math/')
    && str_contains($html, '36 ч.') && str_contains($html, '&lt;тест&gt;') && !str_contains($html, 'личной'), 'Точная карточка');
h05Check(EmailGrowthH05::render($pdo, 4, 'cabinet', null) === '', 'Повторный показ');
h05Check(EmailGrowthH05Mail::run($pdo, ['--send'], $fake)['eligible'] === 0, 'Ранее суток письмо не планируется');
h05Check($pdo->query('SELECT event_name FROM email_growth_events WHERE entity_id=41')->fetchColumn() === 'shown', 'Учёт показа');
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SESSION = ['verified_account_id' => 1];
EmailGrowthH05::onDownload($pdo, 'registration', 40, 100);
EmailGrowthH05::onDownload($pdo, 'registration', 10, false);
EmailGrowthH05::onDownload($pdo, 'registration', 10, 0);
$_SERVER['REQUEST_METHOD'] = 'HEAD';
EmailGrowthH05::onDownload($pdo, 'registration', 10, 100);
h05Check(!$pdo->query("SELECT COUNT(*) FROM email_growth_events WHERE event_name='downloaded'")->fetchColumn(), 'Чужой или пустой ответ');
$_SERVER['REQUEST_METHOD'] = 'GET';
EmailGrowthH05::onDownload($pdo, 'registration', 10, 100);
EmailGrowthH05::onDownload($pdo, 'registration', 10, 100);
$_SESSION = ['guest_resources' => ['registration' => [40 => 4]]];
EmailGrowthH05::onDownload($pdo, 'registration', 40, 100);
h05Check($pdo->query("SELECT entity_id FROM email_growth_events WHERE event_name='downloaded' ORDER BY entity_id")
    ->fetchAll(PDO::FETCH_COLUMN) === [11, 41], 'Выдачи A/B учитываются однократно по исходным заказам');

foreach ([
    "UPDATE orders SET payment_status='pending'",
    'UPDATE orders SET final_amount=0',
    "UPDATE registrations SET status='pending'",
    'UPDATE registrations SET user_id=1',
    'UPDATE order_items SET covered_by_subscription=1',
    'UPDATE order_items SET is_free_promotion=1',
    'UPDATE order_items SET price=0',
    "INSERT INTO yookassa_refund_totals VALUES ('p41',169)",
    "UPDATE orders SET payment_status='refunded'",
    "INSERT INTO orders VALUES (30,4,169,'succeeded','2020-01-01','p30');
     INSERT INTO order_items VALUES (91,30,40,NULL,NULL,NULL,NULL,169,0,0)",
] as $mutation) {
    $pdo = h05Fixture();
    $pdo->exec($mutation);
    EmailGrowthH05::onPaid($pdo, 4, 41);
    h05Check(EmailGrowthExperiment::assigned($pdo, 5, 4) === null, 'Отбор первой оплаты: ' . $mutation);
}
$pdo = h05Fixture();
$pdo->exec("INSERT INTO orders VALUES (30,4,169,'succeeded','2020-01-01','p30');
    INSERT INTO order_items VALUES (91,30,40,NULL,NULL,NULL,NULL,169,0,0);
    INSERT INTO yookassa_refund_totals VALUES ('p30',169), ('p41',100)");
EmailGrowthH05::onPaid($pdo, 4, 41);
h05Check(EmailGrowthH05::render($pdo, 4, 'cabinet', null) !== '', 'Прошлый полный и текущий частичный возвраты');

foreach ([
    "UPDATE order_items SET registration_id=NULL, olympiad_registration_id=1;
     INSERT INTO olympiad_registrations VALUES(1,4,7,'paid'); INSERT INTO olympiads VALUES(7,'Тест','Математика');
     INSERT INTO olympiad_diplomas VALUES(1,'participant','o.pdf'); INSERT INTO olympiad_specializations VALUES(7,2)",
    "UPDATE order_items SET registration_id=NULL, webinar_certificate_id=1;
     INSERT INTO webinar_certificates VALUES(1,4,7,'ready','w.pdf'); INSERT INTO webinars VALUES(7,'Разбор задач');
     INSERT INTO webinar_specializations VALUES(7,2)",
    "UPDATE order_items SET registration_id=NULL, certificate_id=1;
     INSERT INTO publication_certificates VALUES(1,4,7,'ready','p.pdf'); INSERT INTO publications VALUES(7,'Задачи',4,'published');
     INSERT INTO publication_specializations VALUES(7,2)",
] as $mutation) {
    $pdo = h05Fixture();
    $pdo->exec($mutation);
    EmailGrowthH05::onPaid($pdo, 4, 41);
    h05Check(str_contains(EmailGrowthH05::render($pdo, 4, 'cabinet', null), '/kursy/math/'), 'Связь по документу');
}
foreach (['', "UPDATE registrations SET work_title='Функциональная грамотность на уроке'",
          "UPDATE registrations SET work_title='Функциональная грамотность'; DELETE FROM competition_audience_types"] as $i => $change) {
    $pdo = h05Fixture();
    $pdo->exec('DELETE FROM competition_specializations WHERE specialization_id=2;' . $change);
    EmailGrowthH05::onPaid($pdo, 4, 41);
    $html = EmailGrowthH05::render($pdo, 4, 'cabinet', null);
    h05Check($i === 1 ? str_contains($html, '/kursy/functional/') : $html === '', 'Точная тема и общий уровень');
    h05Check(paymentCourseRecommendations($pdo, 4, ['id' => 41]) === [], 'Нет случайной замены');
    h05Check((int)$pdo->query('SELECT COUNT(*) FROM email_growth_h05_offers')->fetchColumn() === (int)($i === 1), 'Очередь только при совпадении');
}

foreach ([
    "UPDATE courses SET is_active=0 WHERE id=5",
    "UPDATE courses SET slug='bad/slug' WHERE id=5",
    'DELETE FROM course_specializations WHERE course_id=5',
    'DELETE FROM diplomas',
    "INSERT INTO yookassa_refund_totals VALUES ('p41',169)",
    "INSERT INTO course_enrollments VALUES (1,4,'',6,'paid')",
    "INSERT INTO course_enrollments VALUES (1,4,'',6,'cancelled');
     INSERT INTO orders VALUES (42,4,1500,'succeeded',CURRENT_TIMESTAMP,'p42');
     INSERT INTO order_items VALUES (120,42,NULL,NULL,NULL,NULL,1,1500,0,0)",
    "INSERT INTO course_enrollments VALUES (1,NULL,'b@example.invalid',5,'contacted')",
    "INSERT INTO email_unsubscribes VALUES (4,'old@example.invalid')",
    "INSERT INTO email_unsubscribes VALUES (NULL,'b@example.invalid')",
    "INSERT INTO email_events VALUES (4,'b@example.invalid','h05_document_kpk',CURRENT_TIMESTAMP,'sent')",
] as $mutation) {
    $pdo = h05Due();
    $pdo->exec($mutation);
    $before = $pdo->query('SELECT total_changes()')->fetchColumn();
    h05Check(EmailGrowthH05Mail::run($pdo, [], $fake)['suppressed'] === 1, 'Проверка перед отправкой: ' . $mutation);
    h05Check($pdo->query('SELECT total_changes()')->fetchColumn() === $before, 'Пропуск в dry-run без записи');
    h05Check(EmailGrowthH05Mail::run($pdo, ['--send'], $fake)['suppressed'] === 1, 'Защита при отправке');
    h05Check($pdo->query('SELECT mail_status FROM email_growth_h05_offers')->fetchColumn() === 'suppressed', 'Закрытие пропуска');
}
foreach (["UPDATE email_growth_assignments SET assigned_at=datetime('now','-49 hours')",
          "UPDATE email_growth_assignments SET entity_id=99", "UPDATE email_growth_assignments SET variant='A'"] as $mutation) {
    $pdo = h05Due();
    $pdo->exec($mutation);
    h05Check(!EmailGrowthH05Mail::run($pdo, ['--send'], $fake)['eligible'], 'Срок и привязка назначения');
}
$pdo = h05Due();
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '5,18';
h05Check(!EmailGrowthH05Mail::run($pdo, ['--send'], $fake)['enabled'], 'Конфликт флагов');
h05Check(!EmailGrowthH05::replacesCollections($pdo, 4, 41), 'Остановка сохраняет обычные письма');
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '5';
foreach (['b@example.invalid' => 1, 'else@example.invalid' => 4] as $address => $count) {
    for ($i = 0; $i < $count; $i++) {
        $pdo->prepare("INSERT INTO email_events VALUES (NULL,?,'other',CURRENT_TIMESTAMP,'sent')")->execute([$address]);
    }
    h05Check(EmailGrowthH05Mail::run($pdo, ['--send'], $fake)['limited'] === 1, 'Лимит, заявка отложена');
    $pdo->exec('DELETE FROM email_events');
}
$before = $pdo->query('SELECT total_changes()')->fetchColumn();
h05Check(EmailGrowthH05Mail::run($pdo, [], $fake)['eligible'] === 1, 'Dry-run по умолчанию');
h05Check(EmailGrowthH05Mail::run($pdo, ['--dry-run'], $fake)['eligible'] === 1, 'Явный dry-run');
h05Check($pdo->query('SELECT total_changes()')->fetchColumn() === $before && !$outbox, 'Без записи и вызовов транспорта');
try {
    EmailGrowthH05Mail::run($pdo, ['--dry-run','--send'], $fake);
    throw new RuntimeException('Приняты несовместимые флаги');
} catch (InvalidArgumentException $expected) {
}
$reentrant = static function (array $payload) use ($pdo, $fake): array {
    h05Check(!EmailGrowthH05Mail::run($pdo, ['--send'], $fake)['eligible'], 'Повторный процесс без права отправки');
    return $fake($payload);
};
h05Check(EmailGrowthH05Mail::run($pdo, ['--send'], $reentrant)['sent'] === 1, 'Принятие макетом');
EmailGrowthH05Mail::run($pdo, ['--send'], $fake);
h05Check(count($outbox) === 1 && str_contains($outbox[0]['text'], '/kursy/math/')
    && str_contains($outbox[0]['text'], $outbox[0]['unsubscribe_url']) && isset($outbox[0]['from_name'])
    && !isset($outbox[0]['bypass_cap']), 'Одно письмо с отпиской и ротацией');
$tracked = EmailTracker::prepareTextBody($outbox[0]['text'], 'test-h05', $outbox[0]['unsubscribe_url']);
h05Check(substr_count($tracked, '/api/email-track/click.php') === 1 && str_contains($tracked, $outbox[0]['unsubscribe_url']),
    'Трекер меняет только ссылку на программу');
h05Check($pdo->query('SELECT event_name FROM email_growth_events WHERE entity_id=41 ORDER BY event_name')
    ->fetchAll(PDO::FETCH_COLUMN) === ['requested','sent','shown'], 'Карточка, один запрос и отправка без ложного клика');
$pdo = h05Due();
$error = static function (): never { throw new RuntimeException('Имитация обрыва'); };
h05Check(EmailGrowthH05Mail::run($pdo, ['--send'], $error)['failed'] === 1, 'Неоднозначный ответ');
h05Check(!EmailGrowthH05Mail::run($pdo, ['--send'], $fake)['eligible'], 'Нет повтора после обрыва');
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = 'all';
$pdo = h05Fixture();
EmailGrowthH05::onPaid($pdo, 4, 41);
h05Check(!h05Request($pdo), 'Запрос до первого показа');
EmailGrowthH05::render($pdo, 4, 'cabinet', null);
h05Check(!h05Request($pdo, 4, 41, 'wrong') && !h05Request($pdo, 1) && !h05Request($pdo, 4, 11),
    'Чужой аккаунт, заказ и CSRF');
h05Check(h05Request($pdo) && h05Request($pdo), 'Повторное подтверждение одного запроса');
h05Check((int)$pdo->query("SELECT COUNT(*) FROM email_growth_events WHERE event_name='requested'")->fetchColumn() === 1,
    'Нет повторной заявки');
$pdo = h05Due(false);
h05Check(!h05Request($pdo) && !EmailGrowthH05Mail::run($pdo, ['--send'], $fake)['eligible'], 'Нет запроса в первые сутки');
foreach (["UPDATE users SET email='new@example.invalid' WHERE id=4",
    "INSERT INTO email_unsubscribes VALUES (4,'b@example.invalid')",
    "UPDATE orders SET paid_at=datetime('now','-1 year')",
    "UPDATE email_growth_h05_offers SET request_hash=NULL"] as $change) {
    $pdo = h05Due();
    $pdo->exec($change);
    h05Check(!EmailGrowthH05Mail::run($pdo, ['--send'], $fake)['eligible'], 'Недопустимый получатель или старый заказ');
}
$pdo = h05Due();
h05Check(count($outbox) === 1 && EmailGrowthH05Mail::run($pdo, ['--send'], $fake)['sent'] === 1
    && !EmailGrowthH05Mail::run($pdo, ['--send'], $fake)['eligible'] && count($outbox) === 2, 'Разовое письмо в all');

// Настоящие модули в одном кабинете. До выдачи место занимает КПК,
// после выдачи — одна олимпиада, запись о запросе письма сохраняется.
require_once __DIR__ . '/../classes/EmailGrowthDocuments.php';
$pdo = h05Fixture();
$pdo->exec("ALTER TABLE orders ADD COLUMN subscription_plan_id INTEGER;
    CREATE TABLE user_subscriptions (user_id INTEGER, status TEXT, expires_at TEXT);
    CREATE TABLE subscription_plans (slug TEXT, is_active INTEGER, name TEXT, price_monthly INTEGER);
    ALTER TABLE competitions ADD COLUMN display_order INTEGER;
    ALTER TABLE competitions ADD COLUMN slug TEXT;
    ALTER TABLE competitions ADD COLUMN is_active INTEGER;
    ALTER TABLE competitions ADD COLUMN redirect_to_slug TEXT;
    ALTER TABLE olympiads ADD COLUMN display_order INTEGER;
    ALTER TABLE olympiads ADD COLUMN slug TEXT;
    ALTER TABLE olympiads ADD COLUMN is_active INTEGER;
    INSERT INTO audience_types VALUES(8,1,'school');
    INSERT INTO olympiads VALUES (50,'Олимпиада','Математика',1,'math',1);
    INSERT INTO olympiad_specializations VALUES (50,2);
    INSERT INTO olympiad_audience_types VALUES (50,8)");
$receipt = ['id'=>41, 'user_id'=>4, 'payment_status'=>'succeeded', 'final_amount'=>169,
    'items'=>[['price'=>169, 'registration_id'=>40]]];
EmailGrowthDocuments::onPaid($pdo, $receipt, $receipt['items']);
EmailGrowthDocuments::onPaid($pdo, $receipt, $receipt['items']);
h05Check($pdo->query('SELECT hypothesis FROM email_growth_assignments ORDER BY hypothesis')
    ->fetchAll(PDO::FETCH_COLUMN) === [5,7], 'Ровно два назначения после повтора');
$success = EmailGrowthDocuments::success($pdo, 4, $receipt);
h05Check(str_contains($success, 'email-growth-h07.js') && !str_contains($success, '<aside'), 'На чеке ожидаем выдачи');
$cabinet = EmailGrowthDocuments::cabinet($pdo, 4);
h05Check(str_contains($cabinet, 'h05-course') && !str_contains($cabinet, 'email-growth-h07.js') && h05Request($pdo),
    'Отложенный обработчик не добавит вторую карточку при скачивании');
EmailGrowthH07::onDownload($pdo, 'registration', 40, 100);
$cabinet = EmailGrowthDocuments::cabinet($pdo, 4);
h05Check(str_contains($cabinet, '/olimpiady/math/') && !str_contains($cabinet, 'h05-course')
    && $pdo->query('SELECT request_hash FROM email_growth_h05_offers')->fetchColumn(), 'После скачивания работает H07');
session_destroy();
echo "H05: проверки пройдены, реальных отправок нет.\n";
