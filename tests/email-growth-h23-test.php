<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

// Настоящие очередь, шаблон, трекер, расчёт корзины и API групп. БД и транспорт локальны.
define('BASE_PATH', sys_get_temp_dir() . '/email-h23-' . bin2hex(random_bytes(8)));
define('SITE_URL', 'https://h23.example.invalid');
define('SITE_NAME', 'Тест');
define('MAGIC_LINK_SECRET', bin2hex(random_bytes(32)));
define('CHAIN_MIN_INTERVAL_MINUTES', 0);
define('CHAIN_DAILY_CAP_PER_RECIPIENT', 0);
define('PRICING_AB_ACTIVE', true);
date_default_timezone_set('Europe/Moscow');
require_once __DIR__ . '/../classes/EmailJourney.php';
require_once __DIR__ . '/../classes/EmailGrowthH23.php';
require_once __DIR__ . '/../includes/cart-quote.php';

function h23Check(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$client = new class extends UnisenderClient {
    public array $mail = [];
    public bool $reject = false;
    public function __construct() {}
    public function sendEmail(array $params): array
    {
        $this->mail = $params;
        return ['ok' => !$this->reject, 'code' => 0, 'error' => 'Тестовый отказ'];
    }
};
EmailDispatcher::setClient($client);

$db = new class('sqlite::memory:') extends PDO {
    public int $writes = 0;
    public int $selection = 0;
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (str_contains($query, 'email_growth_') || str_contains($query, 'FROM cart_items ci')
            || str_contains($query, 'FROM registrations s')) {
            ++$this->selection;
        }
        // Только синтаксис MySQL upsert заменяем эквивалентом SQLite.
        if (str_contains($query, 'INSERT INTO email_campaign_discounts')) {
            ++$this->writes;
            $query = str_replace('ON DUPLICATE KEY UPDATE', 'ON CONFLICT(campaign_code,user_id) DO UPDATE SET', $query);
            $query = preg_replace('/VALUES\((\w+)\)/', 'excluded.$1', $query);
        }
        return parent::prepare($query, $options);
    }
};
$db->sqliteCreateFunction('NOW', static fn() => date('Y-m-d H:i:s'), 0);
$db->exec("
    CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, full_name TEXT, pricing_variant TEXT DEFAULT 'A',
        has_lifetime_discount INTEGER DEFAULT 0, individual_cart_discount REAL, individual_course_discount REAL);
    CREATE TABLE registrations (id INTEGER PRIMARY KEY, user_id INTEGER, competition_id INTEGER DEFAULT 10,
        nomination TEXT, work_title TEXT, status TEXT DEFAULT 'pending', group_batch_id TEXT);
    CREATE TABLE competitions (id INTEGER PRIMARY KEY, title TEXT, price REAL, slug TEXT);
    INSERT INTO competitions VALUES (10, 'Тест <b>конкурса</b>', 500, 'test');
    CREATE TABLE competition_registration_prices (registration_id INTEGER, competition_id INTEGER, price REAL);
    CREATE TABLE cart_items (id INTEGER PRIMARY KEY, user_id INTEGER, item_type TEXT, item_id INTEGER, reserved_in_order_id INTEGER);
    CREATE TABLE orders (id INTEGER PRIMARY KEY, payment_status TEXT);
    CREATE TABLE order_items (order_id INTEGER, registration_id INTEGER);
    CREATE TABLE user_subscriptions (id INTEGER PRIMARY KEY, user_id INTEGER, plan_id INTEGER, status TEXT,
        started_at TEXT, expires_at TEXT);
    CREATE TABLE subscription_plans (id INTEGER PRIMARY KEY, slug TEXT, name TEXT, monthly_generation_tokens INTEGER,
        course_discount_percent INTEGER, includes_ai_bot INTEGER);
    INSERT INTO subscription_plans (id) VALUES (1);
    CREATE TABLE email_campaign_discounts (id INTEGER PRIMARY KEY, campaign_code TEXT, user_id INTEGER,
        email TEXT, rate REAL, expires_at TEXT, used_in_order_id INTEGER, UNIQUE(campaign_code,user_id));
    CREATE TABLE email_growth_assignments (hypothesis INTEGER, user_id INTEGER, variant TEXT, entity_id INTEGER,
        assigned_at TEXT, PRIMARY KEY(hypothesis,user_id));
    CREATE TABLE email_growth_events (hypothesis INTEGER, user_id INTEGER, event_name TEXT, entity_id INTEGER,
        occurred_at TEXT, PRIMARY KEY(hypothesis,user_id,event_name,entity_id));
    CREATE TABLE email_events (message_id TEXT, email_type TEXT, touchpoint_code TEXT, chain_log_id INTEGER,
        chain_log_table TEXT, user_id INTEGER, recipient_email TEXT, subject TEXT, sent_at TEXT, delivery_status TEXT);
    CREATE TABLE email_unsubscribes (id INTEGER PRIMARY KEY, email TEXT);
    CREATE TABLE email_journey_touchpoints (id INTEGER PRIMARY KEY, code TEXT, email_template TEXT, email_subject TEXT);
    INSERT INTO email_journey_touchpoints VALUES
        (3,'touch_3d','journey_touch_3d','Тема из очереди, {user_name}'),
        (7,'touch_7d','journey_touch_7d','Тема седьмого дня');
    CREATE TABLE email_journey_log (id INTEGER PRIMARY KEY, user_id INTEGER, registration_id INTEGER, email TEXT,
        touchpoint_id INTEGER, scheduled_at TEXT, status TEXT DEFAULT 'pending', attempts INTEGER DEFAULT 0,
        error_message TEXT, sent_at TEXT);
");
$journey = new EmailJourney($db);
$fixture = static function (int $user) use ($db): void {
    $id = 100 + $user;
    $address = "u$user@example.invalid";
    $db->prepare("INSERT INTO users (id,email,full_name) VALUES (?,?,'Тест')")->execute([$user, $address]);
    $db->prepare("INSERT INTO registrations (id,user_id,work_title) VALUES (?,?,'Тест <i>работы</i>')")->execute([$id, $user]);
    $db->prepare("INSERT INTO cart_items VALUES (?,?, 'registration',?,NULL)")->execute([$id, $user, $id]);
    $db->prepare("INSERT INTO competition_registration_prices VALUES (?,10,199.95)")->execute([$id]);
    $db->prepare("INSERT INTO email_journey_log (id,user_id,registration_id,email,touchpoint_id,scheduled_at)
                  VALUES (?,?,?,?,3,NOW())")->execute([$id, $user, $id, $address]);
};
$send = static function () use ($client, $journey): array {
    $client->mail = [];
    $result = $journey->processPendingEmails();
    h23Check($result['sent'] === 1 && $result['failed'] === 0, 'Ошибка подготовки письма');
    return $client->mail;
};
$count = static fn(string $table): int => (int)$db->query("SELECT COUNT(*) FROM $table")->fetchColumn();

mkdir(BASE_PATH, 0700);
symlink(dirname(__DIR__) . '/classes', BASE_PATH . '/classes');
symlink(dirname(__DIR__) . '/includes', BASE_PATH . '/includes');
try {
    foreach ([null, '4', '14', '4,23', '14,23', '20,23'] as $flags) {
        unset($_ENV['EMAIL_GROWTH_EXPERIMENTS']);
        if ($flags !== null) $_ENV['EMAIL_GROWTH_EXPERIMENTS'] = $flags;
        $db->beginTransaction();
        $fixture(3);
        $off = $send();
        h23Check(str_contains($off['text'], '10%') && str_contains($off['text'], 'на ближайшие 3 дня')
            && str_contains($off['text'], 'Диплом приходит в личный кабинет')
            && !str_contains($off['text'], 'Поможем разобраться') && !str_contains($off['text'], '₽')
            && $off['subject'] === 'Тема из очереди, Тест' && $db->selection === 0
            && $count('email_growth_assignments') === 0 && $count('email_growth_events') === 0,
            "Штатное письмо без подбора при флагах $flags");
        $db->rollBack();
    }
    unset($_ENV['EMAIL_GROWTH_EXPERIMENTS']);
    $db->beginTransaction();
    $fixture(3);
    $db->exec("UPDATE email_journey_touchpoints SET email_subject='Скидка 10%' WHERE id=3;
        INSERT INTO email_campaign_discounts VALUES (3,'comp_journey_winback',3,NULL,0.2,'2099-01-01',NULL)");
    $before = $db->writes;
    $old = $send();
    h23Check($before === $db->writes && $db->selection === 0 && !str_contains($old['subject'], '%')
        && !str_contains($old['text'], 'скидк') && !str_contains($old['text'], 'Поможем разобраться'),
        'Уже выданная льгота и ложное обещание вне эксперимента');
    $db->rollBack();

    $db->beginTransaction();
    $fixture(3);
    $db->exec("UPDATE email_journey_touchpoints SET email_subject='Скидка 20%' WHERE id=3");
    $obsolete = $send();
    h23Check(str_contains($obsolete['text'], '10%') && !str_contains($obsolete['subject'], '20%')
        && $db->selection === 0, 'Устаревший процент в теме при выключенной H23');
    $db->rollBack();

    $_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '23';
    $dry = EmailGrowthH23::decide($db, ['user_id' => 1, 'registration_id' => 101, 'dry_run' => true,
        'status' => 'pending', 'touchpoint_code' => 'touch_3d'], 0.1, 72);
    h23Check(!$dry['grant'] && !$db->selection && !$count('email_growth_assignments') && !$count('email_growth_events'), 'Dry-run');
    $db->beginTransaction();
    $fixture(3);
    $db->exec("CREATE TRIGGER no_assignment BEFORE INSERT ON email_growth_assignments BEGIN SELECT RAISE(IGNORE); END");
    $unassigned = $send();
    h23Check($unassigned['subject'] === 'Тема из очереди, Тест' && str_contains($unassigned['text'], '10%')
        && !str_contains($unassigned['text'], 'Поможем разобраться') && !$count('email_growth_events'), 'Нет назначения');
    $db->rollBack();
    foreach ([1 => 'A', 2 => 'B'] as $user => $variant) {
        $fixture($user);
        $before = $db->writes;
        $mail = $send();
        $id = $user + 100;
        h23Check(EmailGrowthExperiment::assigned($db, 23, $user) === $variant, "Назначение $variant");
        h23Check($db->writes - $before === (int)($variant === 'A'), "Выдача $variant");
        $quote = quoteCart($db, [['type' => 'registration', 'id' => $id, 'raw_data' => [],
            'price' => 199.95, 'is_free' => false]], $user);
        $expected = $variant === 'A' ? '179,95 ₽' : '199,95 ₽';
        h23Check(groupFormatMoney($quote['total']) . ' ₽' === $expected && str_contains($mail['text'], $expected)
            && str_contains($mail['html'], $expected), "Расхождение с корзиной $variant");
        h23Check($mail['subject'] === 'Тест, ваша заявка на конкурс ещё активна'
            && str_contains($mail['text'], 'ответьте на это письмо. Поможем разобраться.')
            && !str_contains($mail['html'], '<b>конкурса') && !str_contains($mail['html'], '<i>работы'), "Текст $variant");
        h23Check($variant === 'A' ? str_contains($mail['text'], '10%') : !str_contains($mail['text'], 'скидк'), "Обещание $variant");
        $mid = $db->query("SELECT message_id FROM email_events WHERE chain_log_id = $id")->fetchColumn();
        h23Check($mid && str_contains($mail['html'], "mid=$mid") && str_contains($mail['html'], '/m/v2_')
            && str_contains($mail['html'], base64url_encode('/pages/cart.php'))
            && str_contains($mail['html'], 'competition-touch-3d')
            && str_contains($mail['html'], trim($mail['headers']['List-Unsubscribe'], '<>')),
            "Ссылки $variant");
    }
    $expires = $db->query('SELECT expires_at FROM email_campaign_discounts WHERE user_id = 1')->fetchColumn();
    h23Check(abs(strtotime($expires) - time() - 72 * 3600) < 10, 'Срок A');
    h23Check($count('email_growth_events') === 2 && $db->query("SELECT COUNT(*) FROM email_growth_events
        WHERE hypothesis=23 AND event_name='started' AND entity_id=100+user_id")->fetchColumn() == 2, 'События подготовки');

    // Уже назначенный B при выключении и конфликте также идёт по штатному пути.
    foreach (['', '4,23', '14,23'] as $flags) {
        $_ENV['EMAIL_GROWTH_EXPERIMENTS'] = $flags;
        $db->beginTransaction();
        $db->exec("UPDATE email_journey_log SET status='pending', attempts=1 WHERE user_id=2");
        $before = $db->selection;
        $rollback = $send();
        h23Check($db->selection === $before && $rollback['subject'] === 'Тема из очереди, Тест'
            && str_contains($rollback['text'], 'на ближайшие 3 дня') && !str_contains($rollback['text'], '₽'),
            "Отключение после назначения B при флагах $flags");
        $db->rollBack();
    }
    $_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '23';

    // У B между попытками уже появилась персональная льгота. Не продлевать и не отменять.
    $prior = date('Y-m-d H:i:s', time() + 86400);
    $db->prepare("INSERT INTO email_campaign_discounts VALUES (20,'comp_journey_winback',2,NULL,0.10,?,NULL)")->execute([$prior]);
    $db->exec("UPDATE email_journey_log SET status='pending', attempts=1 WHERE user_id=2");
    $before = $db->writes;
    $again = $send();
    h23Check($db->writes === $before && !str_contains($again['text'], 'скидк') && !str_contains($again['text'], '₽')
        && $db->query('SELECT expires_at FROM email_campaign_discounts WHERE id=20')->fetchColumn() === $prior,
        'Повтор B изменил льготу');
    $db->exec("UPDATE email_journey_log SET status='pending', touchpoint_id=7 WHERE user_id=2");
    $seven = $send();
    $expires = $db->query('SELECT expires_at FROM email_campaign_discounts WHERE user_id=2')->fetchColumn();
    h23Check($db->writes === $before + 1 && abs(strtotime($expires) - time() - 48 * 3600) < 10
        && $seven['subject'] === 'Тема седьмого дня' && str_contains($seven['text'], '10%')
        && $count('email_growth_events') === 2, 'Седьмое касание изменилось');

    foreach ([
        'группа' => "UPDATE registrations SET group_batch_id='group' WHERE id=104",
        'ещё одна работа' => "INSERT INTO registrations (id,user_id) VALUES (204,4)",
        'смешанная корзина' => "INSERT INTO cart_items VALUES (204,4,'webinar_cert',22,NULL)",
        'гостевая корзина' => "DELETE FROM cart_items WHERE user_id=4",
        'старая очередь' => "UPDATE email_journey_log SET scheduled_at='2024-01-01' WHERE user_id=4",
        'повтор старого письма' => "UPDATE email_journey_log SET attempts=1 WHERE user_id=4",
        'резерв' => "UPDATE cart_items SET reserved_in_order_id=33 WHERE user_id=4",
        'открытая оплата' => "INSERT INTO orders VALUES (33,'processing'); INSERT INTO order_items VALUES (33,104)",
        'лояльность' => "UPDATE users SET has_lifetime_discount=1 WHERE id=4",
        'индивидуальная ставка' => "UPDATE users SET individual_cart_discount=0.25 WHERE id=4",
        'подписка' => "INSERT INTO user_subscriptions VALUES (1,4,1,'active',NULL,NULL)",
        'только подписка' => "UPDATE users SET pricing_variant='B' WHERE id=4",
        'другая акция' => "INSERT INTO email_campaign_discounts VALUES (40,'other',4,NULL,0.20,'2099-01-01',NULL)",
        'использована' => "INSERT INTO email_campaign_discounts VALUES (40,'comp_journey_winback',4,NULL,0.10,'2025-01-01',8)",
        'выгоднее' => "INSERT INTO email_campaign_discounts VALUES (40,'comp_journey_winback',4,NULL,0.15,'2099-01-01',NULL)",
    ] as $case => $setup) {
        $db->beginTransaction();
        $fixture(4);
        $db->exec($setup);
        $mail = $send();
        $standard = in_array($case, ['ещё одна работа', 'смешанная корзина', 'гостевая корзина',
            'старая очередь', 'повтор старого письма'], true);
        h23Check($count('email_growth_assignments') === 2 && !str_contains($mail['text'], '₽')
            && !str_contains($mail['text'], 'Поможем разобраться') && $mail['subject'] === 'Тема из очереди, Тест'
            && str_contains($mail['text'], 'скидк') === $standard, $case);
        if ($case === 'выгоднее') {
            h23Check((float)$db->query('SELECT rate FROM email_campaign_discounts WHERE id=40')->fetchColumn() === 0.15, $case);
        }
        $db->rollBack();
    }
    foreach (['UPDATE email_campaign_discounts SET used_in_order_id=9 WHERE id=NEW.id',
              'UPDATE users SET has_lifetime_discount=1 WHERE id=NEW.user_id'] as $change) {
        $db->beginTransaction();
        $fixture(7);
        $db->exec("CREATE TRIGGER change_terms AFTER INSERT ON email_campaign_discounts BEGIN $change; END");
        $consumed = $send();
        h23Check(!str_contains($consumed['text'], 'скидк') && !str_contains($consumed['text'], '₽')
            && $count('email_growth_events') === 2, 'После записи нет фактического права на скидку');
        $db->rollBack();
    }
    $fixture(7);
    $db->exec("CREATE TRIGGER reject_discount BEFORE INSERT ON email_campaign_discounts
        WHEN NEW.user_id=7 BEGIN SELECT RAISE(FAIL,'Тестовый отказ'); END");
    $failure = $send();
    h23Check(EmailGrowthExperiment::assigned($db, 23, 7) === 'A' && !str_contains($failure['text'], 'скидк')
        && !str_contains($failure['text'], '₽') && !str_contains($failure['subject'], '%'), 'Отказ выдачи');
    $fixture(5);
    $client->reject = true;
    $before = $count('email_events');
    h23Check($journey->processPendingEmails()['failed'] === 1 && $count('email_events') === $before, 'Отказ транспорта');
    $client->reject = false;
    $send();
    h23Check($count('email_events') === $before + 1 && !EmailCampaignDiscount::getActive($db, 5)
        && EmailGrowthExperiment::assigned($db, 23, 5) === 'B', 'Повтор после отказа транспорта');
    $fixture(6);
    $db->exec("INSERT INTO email_unsubscribes SELECT id,email FROM users WHERE id=6");
    h23Check($journey->processPendingEmails()['skipped'] === 1
        && EmailGrowthExperiment::assigned($db, 23, 6) === null, 'Отписка до назначения');
    echo "H23 OK\n";
} finally {
    EmailDispatcher::setClient(null);
    unlink(BASE_PATH . '/includes');
    unlink(BASE_PATH . '/classes');
    if (is_file(BASE_PATH . '/logs/email-journey.log')) unlink(BASE_PATH . '/logs/email-journey.log');
    if (is_dir(BASE_PATH . '/logs')) rmdir(BASE_PATH . '/logs');
    rmdir(BASE_PATH);
}
