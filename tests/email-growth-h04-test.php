<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/../classes/EmailJourney.php';

function checkH04(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

// Останавливаем каждое дошедшее до лимита письмо до рендера и транспорта.
function recipientRecentlyEmailed(PDO $pdo, string $email, int $minutes): bool
{
    $GLOBALS['checkedH04'][] = $email;
    return true;
}

define('EMAIL_SENDING_ENABLED', false);
define('CHAIN_MIN_INTERVAL_MINUTES', 10);
define('BASE_PATH', sys_get_temp_dir() . '/email-h04-' . bin2hex(random_bytes(8)));
mkdir(BASE_PATH . '/includes', 0700, true);
touch(BASE_PATH . '/includes/email-helper.php');

try {
    date_default_timezone_set('Europe/Moscow');
    unset($_ENV['EMAIL_GROWTH_EXPERIMENTS']);
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $dbZone = new DateTimeZone('UTC');
    $pdo->sqliteCreateFunction('UNIX_TIMESTAMP', static function (string $stamp) use (&$dbZone): int {
        return (new DateTimeImmutable($stamp, $dbZone))->getTimestamp();
    }, 1);
    $pdo->sqliteCreateFunction('NOW', static fn() => gmdate('Y-m-d H:i:s'), 0);
    $pdo->exec("
        CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, full_name TEXT);
        CREATE TABLE competitions (id INTEGER PRIMARY KEY, title TEXT, price INTEGER, slug TEXT);
        INSERT INTO competitions VALUES (1, 'Тест', 100, 'test');
        CREATE TABLE registrations (id INTEGER PRIMARY KEY, user_id INTEGER, competition_id INTEGER,
            created_at TEXT, status TEXT, nomination TEXT, work_title TEXT, group_batch_id TEXT);
        CREATE TABLE email_unsubscribes (id INTEGER PRIMARY KEY, email TEXT);
        CREATE TABLE email_journey_touchpoints (id INTEGER PRIMARY KEY, code TEXT, delay_hours INTEGER,
            is_active INTEGER, email_subject TEXT, email_template TEXT);
        INSERT INTO email_journey_touchpoints VALUES
            (7, 'touch_1h', 1, 1, 'Тема', 'first'), (8, 'touch_24h', 24, 1, 'Тема', 'next');
        CREATE TABLE email_journey_log (id INTEGER PRIMARY KEY, registration_id INTEGER, user_id INTEGER,
            touchpoint_id INTEGER, email TEXT, status TEXT, scheduled_at TEXT, updated_at TEXT,
            attempts INTEGER DEFAULT 0, error_message TEXT, UNIQUE (registration_id, touchpoint_id));
        CREATE TABLE email_growth_assignments (hypothesis INTEGER, user_id INTEGER, variant TEXT,
            entity_id INTEGER, assigned_at TEXT, PRIMARY KEY (hypothesis, user_id));
        CREATE TABLE email_growth_events (hypothesis INTEGER, user_id INTEGER, event_name TEXT,
            entity_id INTEGER, occurred_at TEXT, PRIMARY KEY (hypothesis, user_id, event_name, entity_id));
    ");
    $journey = new EmailJourney($pdo);
    $register = static function (int $id, int $user, int $created, ?string $batch = null) use ($pdo, $journey, &$dbZone) {
        $stamp = (new DateTimeImmutable("@$created"))->setTimezone($dbZone)->format('Y-m-d H:i:s');
        $pdo->prepare("INSERT OR IGNORE INTO users VALUES (?, ?, 'Тест')")->execute([$user, "u$user@example.invalid"]);
        $pdo->prepare("INSERT INTO registrations VALUES (?, ?, 1, ?, 'pending', 'Тест', ?, ?)")
            ->execute([$id, $user, $stamp, "work-$id", $batch]);
        return $journey->scheduleForRegistration($id, $user);
    };
    $times = static function (int $id) use ($pdo): array {
        $stmt = $pdo->prepare('SELECT scheduled_at FROM email_journey_log WHERE registration_id = ? ORDER BY touchpoint_id');
        $stmt->execute([$id]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    };
    $created = time() - 120;
    $control = [gmdate('Y-m-d H:i:s', $created + 3600), gmdate('Y-m-d H:i:s', $created + 86400)];
    $delayed = [date('Y-m-d H:i:s', $created + 3600), $control[1]];

    checkH04($register(10, 10, $created) === 2 && $times(10) === $control, 'Выключенная H04');
    $_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '4';
    checkH04($journey->scheduleForRegistration(10, 10) === 0 && $times(10) === $control, 'Перепланирован архив');
    checkH04(!$pdo->query('SELECT COUNT(*) FROM email_growth_assignments')->fetchColumn(), 'Назначение задним числом');
    $journey->cancelForRegistration(10);

    // Используем настоящий API. Заявка существует и до первой отправки уже есть назначение.
    $groups = [];
    foreach ([1, 2] as $user) {
        checkH04($register($user, $user, $created) === 2, 'Постановка цепочки');
        $variant = EmailGrowthExperiment::assigned($pdo, 4, $user);
        checkH04(in_array($variant, ['A', 'B'], true), 'Нет назначения');
        $groups[$variant] = $user;
        checkH04($times($user) === ($variant === 'B' ? $delayed : $control), "Сроки $variant, MySQL UTC и PHP МСК");
    }
    checkH04(isset($groups['A'], $groups['B']), 'Нужны обе группы');
    $a = $groups['A'];
    $b = $groups['B'];
    $checkedH04 = [];
    $journey->processPendingEmails();
    checkH04($checkedH04 === ["u$a@example.invalid"], 'До часа к проверке лимитов допускается только A');
    $pdo->prepare("UPDATE registrations SET status = 'paid' WHERE id = ?")->execute([$b]);
    checkH04($journey->cancelForRegistration($b) === 2, 'Отмена после быстрой оплаты');
    checkH04(EmailGrowthExperiment::assigned($pdo, 4, $b) === 'B', 'Потерян оплативший сразу');
    $journey->cancelForRegistration($a);

    $hourAgo = time() - 3600;
    $register(11, $b, $hourAgo);
    checkH04($times(11)[0] === date('Y-m-d H:i:s', $hourAgo + 3600), 'Отсчёт от регистрации');
    checkH04($journey->scheduleForRegistration(11, $b) === 0, 'Двойная постановка');
    $register(12, $b, $hourAgo);
    $pdo->exec("UPDATE registrations SET status = 'diploma_ready' WHERE id = 12");
    unset($_ENV['EMAIL_GROWTH_EXPERIMENTS']);
    $checkedH04 = [];
    $journey->processPendingEmails();
    checkH04($checkedH04 === ["u$b@example.invalid"], 'После часа только неоплаченная, даже если отмена не сработала');
    checkH04($times(11)[0] === date('Y-m-d H:i:s', $hourAgo + 3600), 'Отключение изменило прежний срок');
    checkH04($register(13, $b, $created) === 2 && $times(13) === $control, 'Откат для новых заявок');

    $_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '4,14';
    checkH04($register(15, $b, $created) === 2 && $times(15) === $control, 'Совмещение с H14');
    $_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '4';
    $pdo->exec("CREATE TRIGGER no_assignment BEFORE INSERT ON email_growth_assignments
                WHEN NEW.user_id = 21 BEGIN SELECT RAISE(IGNORE); END");
    checkH04($register(21, 21, $created) === 2 && $times(21) === $control, 'Нет назначения при активной H04');
    $pdo->exec("INSERT INTO email_unsubscribes (email) VALUES ('u20@example.invalid')");
    checkH04($register(20, 20, $created) === false && !$times(20), 'Отписка');
    $dbZone = new DateTimeZone('Asia/Kolkata');
    $late = strtotime('2026-12-31 23:40:00 Europe/Moscow');
    $register(14, $b, $late);
    checkH04($times(14)[0] === '2027-01-01 00:40:00', 'Дробное смещение БД и смена даты');
    $cohort = $pdo->query('SELECT user_id, entity_id FROM email_growth_assignments WHERE hypothesis = 4')
        ->fetchAll(PDO::FETCH_KEY_PAIR);
    checkH04(count($cohort) === 2 && $cohort[$b] === $b && $cohort[$a] === $a, 'Изменена первая заявка');
    $events = $pdo->query('SELECT entity_id, event_name FROM email_growth_events ORDER BY entity_id')->fetchAll(PDO::FETCH_KEY_PAIR);
    checkH04($events === array_fill_keys([1, 2, 11, 12, 14], 'submitted'), 'Неверные события или фиктивная отправка');

    // У H14 группа определяется перед отправкой. Проверяем первый вход и оба повторных.
    $dbZone = new DateTimeZone('UTC');
    $_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '14';
    $pdo->exec("INSERT INTO email_growth_assignments (hypothesis, user_id, variant, entity_id)
                VALUES (14, 31, 'A', 301), (14, 32, 'B', 302)");
    $growthRows = static fn() => [
        $pdo->query('SELECT * FROM email_growth_assignments ORDER BY hypothesis, user_id')->fetchAll(PDO::FETCH_ASSOC),
        $pdo->query('SELECT * FROM email_growth_events ORDER BY hypothesis, entity_id')->fetchAll(PDO::FETCH_ASSOC),
    ];
    $before = $growthRows();
    foreach ([30 => 'новая заявка', 31 => 'A', 32 => 'B'] as $user => $case) {
        checkH04($register($user, $user, $created) === 2 && $times($user) === $delayed, "H14 — $case");
    }
    checkH04($register(33, 32, $created, 'batch') === 2 && $times(33) === $control, 'H14 — групповая заявка');
    checkH04($journey->scheduleForRegistration(13, $b) === 0 && $times(13) === $control, 'H14 изменила архив');
    $_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '14,23';
    checkH04($register(34, 31, $created) === 2 && $times(34) === $control, 'Конфликт H14 и H23');
    $_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '14';
    $pdo->sqliteCreateFunction('UNIX_TIMESTAMP', static fn() => null, 1);
    checkH04($register(35, 32, $created) === 2 && $times(35) === $control, 'H14 — неизвестное время');
    checkH04($growthRows() === $before, 'Таймер H14 изменил назначения или события');
    echo "OK H04/H14 — A/B времени, общий час H14, часовые пояса, оплата, отписка, архив и отключение\n";
} finally {
    unlink(BASE_PATH . '/includes/email-helper.php');
    rmdir(BASE_PATH . '/includes');
    if (is_file(BASE_PATH . '/logs/email-journey.log')) {
        unlink(BASE_PATH . '/logs/email-journey.log');
        rmdir(BASE_PATH . '/logs');
    }
    rmdir(BASE_PATH);
}
