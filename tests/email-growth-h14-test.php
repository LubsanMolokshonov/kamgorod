<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/../classes/EmailJourney.php';
require_once __DIR__ . '/../classes/EmailGrowthH14.php';

function checkH14(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function denyH14(PDO $db, int $id, array $post, string $message): void
{
    try {
        EmailGrowthH14::submit($db, $id, $post);
    } catch (DomainException $e) {
        checkH14(!$db->inTransaction(), 'Не закрыта транзакция');
        return;
    }
    throw new RuntimeException($message);
}

// Подменены только зависимости окружения, лимиты и подбор курса. Транспорт не имеет ключа и сети.
function recipientRecentlyEmailed(PDO $db, string $email, int $minutes): bool { return false; }
function recipientReachedDailyCap(PDO $db, string $email, int $limit): bool { return $email === 'cap@example.invalid'; }
function getCourseRecommendationsForEmail(PDO $db, int $userId, string $type): array
{
    return ['pp' => ['hours' => 100, 'title' => 'Контрольный курс', 'price' => 700, 'url' => SITE_URL . '/course/'], 'kpk' => null];
}

define('BASE_PATH', sys_get_temp_dir() . '/email-h14-' . bin2hex(random_bytes(8)));
define('SITE_URL', 'https://example.invalid');
define('SITE_NAME', 'ФГОС-практикум');
define('MAGIC_LINK_SECRET', bin2hex(random_bytes(32)));
define('CHAIN_MIN_INTERVAL_MINUTES', 10);
define('CHAIN_DAILY_CAP_PER_RECIPIENT', 3);
$transport = new class extends UnisenderClient {
    public array $messages = [];
    public function __construct() {}
    public function sendEmail(array $params): array
    {
        $this->messages[$params['to_email']] = $params;
        return ['ok' => true];
    }
};
EmailDispatcher::setClient($transport);

try {
    $root = dirname(__DIR__);
    mkdir(BASE_PATH, 0700);
    foreach (['includes', 'config', 'pages'] as $dir) mkdir(BASE_PATH . '/' . $dir, 0700);
    symlink($root . '/classes', BASE_PATH . '/classes');
    foreach (['email-templates', 'session.php', 'asset-helpers.php'] as $file) {
        symlink($root . '/includes/' . $file, BASE_PATH . '/includes/' . $file);
    }
    foreach (['config/database.php', 'includes/email-helper.php', 'includes/email-course-recommendation.php'] as $file) {
        touch(BASE_PATH . '/' . $file);
    }
    $page = '/pages/competition-review-h14.php';
    copy($root . $page, BASE_PATH . $page);
    session_save_path(BASE_PATH);
    session_start();
    $_SESSION['account_auth_version'] = 2;
    date_default_timezone_set('Europe/Moscow');
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->sqliteCreateFunction('NOW', static fn() => gmdate('Y-m-d H:i:s'), 0);
    $db->sqliteCreateFunction('UNIX_TIMESTAMP', static fn($stamp) => strtotime($stamp . ' UTC'), 1);
    $db->exec("
        CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, full_name TEXT, organization TEXT, city TEXT,
            has_lifetime_discount INTEGER DEFAULT 0, individual_cart_discount REAL, individual_course_discount REAL);
        CREATE TABLE competitions (id INTEGER PRIMARY KEY, title TEXT, price REAL, slug TEXT);
        INSERT INTO competitions VALUES (8, 'Конкурс', 500, 'test');
        CREATE TABLE registrations (id INTEGER PRIMARY KEY, user_id INTEGER, competition_id INTEGER DEFAULT 8,
            status TEXT DEFAULT 'pending', created_at TEXT, group_batch_id TEXT, work_title TEXT, nomination TEXT DEFAULT 'Рисунок',
            participant_name TEXT DEFAULT 'Участник', participant_city TEXT, participant_organization TEXT DEFAULT 'Школа');
        CREATE TABLE competition_registration_prices (registration_id INTEGER, competition_id INTEGER, price REAL);
        INSERT INTO competition_registration_prices VALUES (10, 8, 151.50);
        CREATE TABLE cart_items (id INTEGER PRIMARY KEY, user_id INTEGER, item_type TEXT, item_id INTEGER,
            reserved_in_order_id INTEGER, UNIQUE(user_id,item_type,item_id));
        CREATE TABLE orders (id INTEGER PRIMARY KEY, user_id INTEGER, payment_status TEXT, order_number TEXT, final_amount REAL);
        CREATE TABLE order_items (order_id INTEGER, registration_id INTEGER);
        CREATE TABLE user_subscriptions (id INTEGER, user_id INTEGER, status TEXT, started_at TEXT, expires_at TEXT, plan_id INTEGER);
        CREATE TABLE subscription_plans (id INTEGER, slug TEXT, name TEXT, monthly_generation_tokens INTEGER,
            course_discount_percent INTEGER, includes_ai_bot INTEGER);
        CREATE TABLE email_campaign_discounts (id INTEGER, user_id INTEGER, campaign_code TEXT, rate REAL,
            expires_at TEXT, used_in_order_id INTEGER);
        CREATE TABLE email_journey_touchpoints (id INTEGER PRIMARY KEY, code TEXT, email_template TEXT, email_subject TEXT);
        INSERT INTO email_journey_touchpoints VALUES (1, 'touch_1h', 'journey_touch_1h', 'О заявке');
        CREATE TABLE email_journey_log (id INTEGER PRIMARY KEY, registration_id INTEGER, user_id INTEGER,
            touchpoint_id INTEGER DEFAULT 1, email TEXT, status TEXT DEFAULT 'pending', scheduled_at TEXT DEFAULT '2001-01-01',
            attempts INTEGER DEFAULT 0, sent_at TEXT, error_message TEXT);
        CREATE TABLE email_unsubscribes (id INTEGER PRIMARY KEY, email TEXT);
        CREATE TABLE email_events (message_id TEXT, email_type TEXT, touchpoint_code TEXT, chain_log_id INTEGER,
            chain_log_table TEXT, user_id INTEGER, recipient_email TEXT, subject TEXT, sent_at TEXT, delivery_status TEXT);
        CREATE TABLE email_growth_assignments (hypothesis INTEGER, user_id INTEGER, variant TEXT, entity_id INTEGER,
            assigned_at TEXT, PRIMARY KEY (hypothesis,user_id));
        CREATE TABLE email_growth_events (hypothesis INTEGER, user_id INTEGER, event_name TEXT, entity_id INTEGER,
            occurred_at TEXT, PRIMARY KEY (hypothesis,user_id,event_name,entity_id));
    ");
    $create = static function (int $user, int $id, string $name, int $age = 3700) use ($db): void {
        $email = "$name@example.invalid";
        $db->prepare("INSERT INTO users (id,email,full_name,city) VALUES (?,?,'Владелец','Город')")->execute([$user, $email]);
        $db->prepare("INSERT INTO registrations (id,user_id,created_at,work_title) VALUES (?,?,?,?)")
            ->execute([$id, $user, gmdate('Y-m-d H:i:s', time() - $age), 'Тест <img src=x> & "заголовок"']);
        $db->prepare('INSERT INTO email_journey_log (id,registration_id,user_id,email) VALUES (?,?,?,?)')
            ->execute([$id + 100, $id, $user, $email]);
    };
    $journey = new EmailJourney($db);
    $create(1, 10, 'help');
    $email = $db->query("SELECT *, 'touch_1h' AS touchpoint_code, 'journey_touch_1h' AS email_template
                         FROM email_journey_log WHERE registration_id = 10")->fetch(PDO::FETCH_ASSOC);
    foreach (['', '4,14', '14,23'] as $flags) {
        $_ENV['EMAIL_GROWTH_EXPERIMENTS'] = $flags;
        checkH14(EmailGrowthH14::forEmail($db, $email) === null, 'Выключение или конфликт');
    }
    $_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '14';
    foreach ([['dry_run' => true], ['preview' => true], ['attempts' => 1], ['touchpoint_code' => 'touch_3d']] as $override) {
        checkH14(EmailGrowthH14::forEmail($db, $override + $email) === null, 'Недопустимый вход');
    }
    foreach ([['user_id' => 2], ['email' => 'other@example.invalid']] as $override) {
        try {
            EmailGrowthH14::forEmail($db, $override + $email);
            throw new LogicException('Письмо с чужой ссылкой');
        } catch (RuntimeException $e) {
            checkH14(str_contains($e->getMessage(), 'получатель'), 'Проверка получателя');
        }
    }
    checkH14(!$db->query('SELECT COUNT(*) FROM email_growth_assignments')->fetchColumn(), 'Раннее назначение');
    $create(2, 20, 'control');
    $create(3, 30, 'order');
    $create(4, 40, 'early', 120);
    $create(5, 50, 'cap');
    $create(6, 60, 'unsub');
    $create(7, 70, 'fallback');
    $create(8, 80, 'old', 86401);
    $db->exec("INSERT INTO email_unsubscribes VALUES (1,'unsub@example.invalid');
        CREATE TRIGGER skip_variant BEFORE INSERT ON email_growth_assignments
            WHEN NEW.user_id = 7 BEGIN SELECT RAISE(IGNORE); END;
        INSERT INTO orders VALUES (9,3,'processing','TEST-9',610.75);
        INSERT INTO order_items VALUES (9,30);
        UPDATE users SET has_lifetime_discount=1 WHERE id=1;
        INSERT INTO registrations (id,user_id,work_title) VALUES (11,1,'Другая работа');
        INSERT INTO cart_items VALUES (1,1,'registration',11,NULL)");
    $result = $journey->processPendingEmails();
    checkH14($result === ['sent' => 6, 'failed' => 0, 'skipped' => 2], 'Очередь, лимит или отписка ' . json_encode($result)
        . $db->query('SELECT error_message FROM email_journey_log WHERE error_message IS NOT NULL LIMIT 1')->fetchColumn());
    checkH14($db->query('SELECT COUNT(*) FROM email_growth_assignments')->fetchColumn() === 3, 'Охват');
    checkH14($db->query('SELECT entity_id,event_name FROM email_growth_events ORDER BY entity_id')->fetchAll(PDO::FETCH_KEY_PAIR)
        === [10 => 'started', 20 => 'started', 30 => 'started'], 'Подготовка обеих групп без фиктивных показов');
    $a = $transport->messages['control@example.invalid'];
    $b = $transport->messages['help@example.invalid'];
    $open = $transport->messages['order@example.invalid'];
    checkH14(str_contains($a['html'], 'Дооформить заявку') && str_contains($a['html'], 'Контрольный курс'), 'Контроль A');
    foreach (['early', 'old', 'fallback'] as $name) {
        checkH14(str_contains($transport->messages["$name@example.invalid"]['html'], 'Контрольный курс'), "Штатное письмо $name");
    }
    checkH14(str_contains($b['html'], '113,62 ₽') && str_contains($b['html'], '&lt;img src=x&gt;')
        && !str_contains($b['html'], 'Контрольный курс') && substr_count($b['html'], '<a ') === 2, 'Цена B, экранирование и единственная цель');
    checkH14(str_contains($open['html'], '610,75 ₽') && str_contains($open['html'], 'Сумма всего заказа'), 'Сумма открытого заказа');
    checkH14($a['subject'] === $b['subject'] && $b['reply_to'] && isset($b['headers']['List-Unsubscribe'])
        && str_contains($b['html'], 'отписаться'), 'Сервисные действия');
    preg_match('~href="https://example.invalid/m/([^/]+)/([^?]+)\?([^"]+)"~', $b['html'], $matches);
    checkH14(emailMagicClaims($matches[1])['user_id'] === 1 && base64url_decode($matches[2]) === EmailGrowthH14::path(10)
        && str_contains($matches[3], 'mid=') && str_contains($b['text'], '/m/' . $matches[1] . '/'), 'Путь к заявке в обеих частях письма');

    checkH14(EmailGrowthH14::review($db, 10) === null, 'Гость получил заявку');
    $login = static function (int $user): void {
        $_SESSION['verified_account_id'] = $_SESSION['user_id'] = $user;
        $_SESSION['cart_db_loaded'] = 1;
    };
    $login(2);
    checkH14(EmailGrowthH14::review($db, 20) === null, 'Контроль получил форму');
    $login(3);
    checkH14(EmailGrowthH14::review($db, 10) === null, 'Чужая заявка');
    $order = EmailGrowthH14::review($db, 30);
    checkH14($order['amount'] === '610,75' && $order['order_number'] === 'TEST-9', 'Проверка заказа');
    $login(1);
    $_GET = ['registration_id' => '10'];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    ob_start();
    include BASE_PATH . $page;
    $html = ob_get_clean();
    checkH14(str_contains($html, 'name="work_title"') && str_contains($html, 'value="Город"')
        && str_contains($html, 'value="Тест &lt;img src=x&gt;') && str_contains($html, '113,62 ₽'), 'Заполненная форма');
    checkH14($db->query('SELECT COUNT(*) FROM cart_items')->fetchColumn() === 1, 'GET изменил корзину');
    $post = ['csrf_token' => generateCSRFToken(), 'revision' => $review['revision'], 'work_title' => ' Исправлено ',
        'nomination' => 'Эскиз', 'participant_name' => 'Участник 2', 'participant_organization' => 'Школа 2',
        'participant_city' => 'Город 2', 'status' => 'paid', 'user_id' => 3, 'price' => 0];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['participant_name' => ''] + $post;
    ob_start();
    include BASE_PATH . $page;
    $invalidHtml = ob_get_clean();
    checkH14(http_response_code() === 422 && str_contains($invalidHtml, 'Проверьте поле')
        && str_contains($invalidHtml, 'value="Эскиз"'), 'Ошибка формы стёрла исправления');
    foreach ([['csrf_token' => ''], ['revision' => ''], ['participant_name' => '  '], ['nomination' => []],
        ['work_title' => str_repeat('а', 256)]] as $override) {
        denyH14($db, 10, $override + $post, 'Приняты некорректные данные');
    }
    $login(3);
    denyH14($db, 10, $post, 'Изменение чужой заявки');
    denyH14($db, 30, ['revision' => $order['revision']] + $post, 'Изменение открытого заказа');
    $login(1);
    $db->exec("INSERT INTO registrations (id,user_id,work_title,status) VALUES (12,1,'Оплачено','diploma_ready')");
    denyH14($db, 10, ['work_title' => 'Оплачено'] + $post, 'Оплаченный дубль');
    $_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '';
    checkH14(EmailGrowthH14::review($db, 10) === null, 'Просмотр после отключения');
    denyH14($db, 10, $post, 'Запись после отключения');
    $_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '14';
    EmailGrowthH14::submit($db, 10, $post);
    denyH14($db, 10, $post, 'Устаревшая форма');
    refreshCheckoutCart(1);
    $cart = getCart();
    sort($cart);
    checkH14($cart === [10,11], 'Заявка не вернулась в корзину или потерялась другая позиция');
    $saved = EmailGrowthH14::review($db, 10);
    checkH14($saved['work_title'] === 'Исправлено' && $saved['participant_name'] === 'Участник 2'
        && $saved['amount'] === '113,62' && $saved['nomination'] === 'Эскиз', 'Сохранение в исходной заявке');
    EmailGrowthH14::submit($db, 10, ['revision' => $saved['revision']] + $post);
    checkH14($db->query('SELECT COUNT(*) FROM cart_items')->fetchColumn() === 2, 'Повторное продолжение создало дубль');
    checkH14($db->query('SELECT full_name FROM users WHERE id=1')->fetchColumn() === 'Владелец', 'Изменён профиль');
    $db->exec("INSERT INTO subscription_plans (id) VALUES (1);
        INSERT INTO user_subscriptions VALUES (1,1,'active',NULL,NULL,1)");
    SubscriptionService::clearCache();
    checkH14(EmailGrowthH14::review($db, 10)['amount'] === '0', 'Подписка');
    $db->exec("UPDATE registrations SET status='paid' WHERE id=10");
    checkH14(EmailGrowthH14::review($db, 10) === null, 'Доступ после оплаты');
    denyH14($db, 10, ['revision' => $saved['revision']] + $post, 'Изменение после оплаты');
    checkH14($db->query('SELECT event_name FROM email_growth_events WHERE user_id=1 AND hypothesis=14 AND entity_id=10
                         ORDER BY event_name')->fetchAll(PDO::FETCH_COLUMN) === ['shown','started','submitted'], 'События');
    // В общем режиме H04 и H14 работают на одном задании. H23 меняет только письмо третьего дня.
    $_ENV['EMAIL_GROWTH_EXPERIMENTS'] = 'all';
    $db->exec("UPDATE email_journey_log SET status='skipped' WHERE status='pending';
        ALTER TABLE users ADD COLUMN pricing_variant TEXT DEFAULT 'A';
        ALTER TABLE email_journey_touchpoints ADD COLUMN delay_hours INTEGER DEFAULT 1;
        ALTER TABLE email_journey_touchpoints ADD COLUMN is_active INTEGER DEFAULT 1;
        INSERT INTO email_journey_touchpoints(id,code,email_template,email_subject,delay_hours)
            VALUES (3,'touch_3d','journey_touch_3d','Скидка 10%',72)");
    $create(9, 90, 'live');
    $create(10, 100, 'early-live', 120);
    $create(11, 110, 'expired-live', 86401);
    $create(12, 120, 'group-live');
    $create(13, 130, 'old-address');
    $create(14, 140, 'already-paid');
    $db->exec("DELETE FROM email_journey_log WHERE registration_id=90;
        UPDATE registrations SET group_batch_id='group' WHERE id=120;
        UPDATE users SET email='new@example.invalid' WHERE id=13;
        INSERT INTO orders VALUES (19,14,'succeeded','TEST-19',500);
        INSERT INTO order_items VALUES (19,140)");
    checkH14($journey->scheduleForRegistration(120, 12) === false
        && $journey->scheduleForRegistration(90, 8) === false, 'Групповая или чужая заявка в персональной цепочке');
    checkH14($journey->scheduleForRegistration(90, 9) === 2 && $journey->scheduleForRegistration(90, 9) === 0,
        'В общем режиме потеряны или задвоены касания');
    $times = $db->query('SELECT touchpoint_id,scheduled_at FROM email_journey_log WHERE registration_id=90')
        ->fetchAll(PDO::FETCH_KEY_PAIR);
    $created = (int)$db->query('SELECT UNIX_TIMESTAMP(created_at) FROM registrations WHERE id=90')->fetchColumn();
    checkH14(strtotime($times[1]) === $created + 3600 && strtotime($times[3]) === $created + 72 * 3600
        && EmailGrowthExperiment::assigned($db, 4, 9) === 'B', 'Сроки H04 и H23 или часовой пояс');
    $result = $journey->processPendingEmails();
    checkH14($result === ['sent' => 1, 'failed' => 0, 'skipped' => 5]
        && str_contains($transport->messages['live@example.invalid']['html'], 'Проверить заявку и продолжить')
        && EmailGrowthExperiment::assigned($db, 14, 9) === 'B', 'Не сработали H04 и H14 ' . json_encode($result));
    checkH14(strtotime($db->query("SELECT scheduled_at FROM email_journey_log
        WHERE registration_id=100 AND status='pending'")->fetchColumn()) > time(), 'Раннее задание не перенесено');
    $login(9);
    checkH14(EmailGrowthH14::review($db, 90) !== null, 'Не работает ссылка H14');
    $db->exec("UPDATE email_journey_log SET status='pending',sent_at=NULL WHERE registration_id=90 AND touchpoint_id=1");
    checkH14($journey->processPendingEmails()['sent'] === 0 && EmailGrowthH14::review($db, 90) !== null,
        'Повтор после подтверждения транспорта дублирует письмо или закрывает форму');
    $login(3);
    checkH14(EmailGrowthH14::review($db, 30) !== null, 'Ранее отправленная ссылка перестала работать');

    $create(15, 150, 'preserve', 72 * 3600 + 100);
    $db->prepare('UPDATE registrations SET created_at=? WHERE id=90')
        ->execute([gmdate('Y-m-d H:i:s', time() - 72 * 3600 - 100)]);
    $db->exec("UPDATE email_journey_log SET touchpoint_id=3,scheduled_at='2001-01-01' WHERE status='pending'
            AND registration_id IN (90,150);
        INSERT INTO cart_items(user_id,item_type,item_id) VALUES (9,'registration',90),(15,'registration',150);
        INSERT INTO email_campaign_discounts VALUES (5,15,'comp_journey_winback',0.15,'2099-01-01',NULL)");
    $rights = $db->query('SELECT * FROM email_campaign_discounts')->fetchAll();
    checkH14($journey->processPendingEmails()['sent'] === 2 && $journey->processPendingEmails()['sent'] === 0,
        'Третье письмо не отправлено или задвоено');
    $help = $transport->messages['live@example.invalid'];
    checkH14(EmailGrowthExperiment::assigned($db, 23, 9) === 'B' && str_contains($help['html'], 'Поможем разобраться')
        && str_contains($help['html'], '500 ₽') && !str_contains($help['subject'], '%')
        && !str_contains($transport->messages['preserve@example.invalid']['html'], '500 ₽')
        && $rights === $db->query('SELECT * FROM email_campaign_discounts')->fetchAll(),
        'Не сохранились цена или права на скидку в общем режиме');
    echo "H14 OK — очередь, A/B, ссылка, права, исправления, цены, корзина и совместная работа H04/H14/H23\n";
} finally {
    EmailDispatcher::setClient(null);
    if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
    foreach (['logs/email-journey.log', 'config/database.php', 'pages/competition-review-h14.php',
        'includes/email-helper.php', 'includes/email-course-recommendation.php', 'includes/session.php',
        'includes/asset-helpers.php', 'includes/email-templates', 'classes'] as $file) {
        if (file_exists(BASE_PATH . '/' . $file)) unlink(BASE_PATH . '/' . $file);
    }
    foreach (['logs', 'config', 'pages', 'includes', ''] as $dir) {
        if (is_dir(BASE_PATH . '/' . $dir)) rmdir(BASE_PATH . '/' . $dir);
    }
}
