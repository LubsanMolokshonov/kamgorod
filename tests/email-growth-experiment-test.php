<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/../classes/EmailGrowthExperiment.php';

function checkGrowth(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

// С выключенными флагами ни один метод не должен обращаться к БД.
$offline = new class extends PDO {
    public int $calls = 0;
    public function __construct() {}
    public function getAttribute(int $attribute): mixed { return 'mysql'; }
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        ++$this->calls;
        throw new RuntimeException('Обращение к БД запрещено');
    }
};
unset($_ENV['EMAIL_GROWTH_EXPERIMENTS']);
foreach (range(1, 23) as $h) {
    checkGrowth(!EmailGrowthExperiment::enabled($h), 'Включено по умолчанию');
    checkGrowth(EmailGrowthExperiment::variant($offline, $h, 1) === null, 'Группа без запуска');
    checkGrowth(EmailGrowthExperiment::assigned($offline, $h, 1) === null, 'Чтение без запуска');
    EmailGrowthExperiment::event($offline, $h, 1, 'shown');
    $_ENV['EMAIL_GROWTH_EXPERIMENTS'] = (string) $h;
    checkGrowth(EmailGrowthExperiment::enabled($h), "Не распознана гипотеза $h");
    unset($_ENV['EMAIL_GROWTH_EXPERIMENTS']);
}
foreach (['', '0', '3,', '3,24', '03', '3.0', '3,abc', '3,-1', 'true', 'all,3', 'alll'] as $raw) {
    $_ENV['EMAIL_GROWTH_EXPERIMENTS'] = $raw;
    checkGrowth(!EmailGrowthExperiment::enabled(3), 'Неверный формат');
}
foreach ([[1,2,8,11,12], [3,15,21], [4,14,20,23], [5,7,13,16,18], [6,17], [10,19]] as $group) {
    foreach ($group as $i) {
        foreach ($group as $j) {
            if ($i === $j) {
                continue;
            }
            $_ENV['EMAIL_GROWTH_EXPERIMENTS'] = "$i, $j, 9";
            checkGrowth(!EmailGrowthExperiment::enabled($i) && !EmailGrowthExperiment::enabled($j)
                && EmailGrowthExperiment::enabled(9), "Конфликт $i и $j");
        }
    }
}
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '3, 3, 9';
checkGrowth(EmailGrowthExperiment::variant($offline, 3, 0) === null, 'Гость');
checkGrowth(EmailGrowthExperiment::variant($offline, 3, 1, -3) === null, 'Неверный объект');
checkGrowth(EmailGrowthExperiment::assigned($offline, 3, -1) === null, 'Неверный аккаунт');
EmailGrowthExperiment::event($offline, 3, 1, 'произвольный текст');
checkGrowth($offline->calls === 0, 'Лишние SQL-запросы');

// Только отдельная одноразовая БД с выделенным сокетом. Конфигурация проекта не загружается.
if (in_array('--qa-mysql', $argv, true)) {
    $pdo = new PDO('mysql:unix_socket=/qa-growth/mysql.sock;dbname=email_growth_qa', 'growth_qa', 'only-for-test', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec('CREATE TABLE users (id INT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
    $migration = file_get_contents(__DIR__ . '/../database/migrations/212_email_growth_experiments.sql');
    for ($i = 0; $i < 2; ++$i) {
        foreach (array_filter(array_map('trim', explode(';', $migration))) as $statement) {
            $pdo->exec($statement);
        }
    }
} else {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY)');
    $pdo->exec('CREATE TABLE email_growth_assignments (
        hypothesis INTEGER, user_id INTEGER REFERENCES users(id) ON DELETE CASCADE,
        variant TEXT, entity_id INTEGER, assigned_at TEXT, PRIMARY KEY (hypothesis, user_id))');
    $pdo->exec('CREATE TABLE email_growth_events (
        hypothesis INTEGER, user_id INTEGER, event_name TEXT, entity_id INTEGER, occurred_at TEXT,
        PRIMARY KEY (hypothesis, user_id, event_name, entity_id),
        FOREIGN KEY (hypothesis, user_id) REFERENCES email_growth_assignments ON DELETE CASCADE)');
}
date_default_timezone_set('Asia/Tomsk');
$pdo->exec('INSERT INTO users (id) VALUES (1), (2)');
checkGrowth(EmailGrowthExperiment::assigned($pdo, 3, 1) === null, 'Создано без назначения');
EmailGrowthExperiment::event($pdo, 3, 1, 'shown', 8);
checkGrowth(!$pdo->query('SELECT COUNT(*) FROM email_growth_events')->fetchColumn(), 'Событие до назначения');

$before = gmdate('Y-m-d H:i:s');
$first = EmailGrowthExperiment::variant($pdo, 3, 1, 8);
checkGrowth(in_array($first, ['A', 'B'], true), 'Группа не назначена');
$stored = $pdo->query('SELECT * FROM email_growth_assignments')->fetch(PDO::FETCH_ASSOC);
checkGrowth($stored['assigned_at'] >= $before && $stored['assigned_at'] <= gmdate('Y-m-d H:i:s'), 'Время не UTC');
checkGrowth(EmailGrowthExperiment::variant($pdo, 3, 1, 9) === $first, 'Повтор на другой заявке');
checkGrowth($pdo->query('SELECT * FROM email_growth_assignments')->fetchAll(PDO::FETCH_ASSOC) === [$stored],
    'Изменены данные первого входа');
$other = $first === 'A' ? 'B' : 'A';
$pdo->prepare('UPDATE email_growth_assignments SET variant = ?')->execute([$other]);
checkGrowth(EmailGrowthExperiment::variant($pdo, 3, 1) === $other, 'Сохранённая группа не учтена');
EmailGrowthExperiment::event($pdo, 3, 1, 'shown', 8);
$pdo->exec("UPDATE email_growth_events SET occurred_at = '2020-01-01 01:00:00'");
EmailGrowthExperiment::event($pdo, 3, 1, 'shown', 8);
EmailGrowthExperiment::event($pdo, 3, 1, 'shown', 9);
EmailGrowthExperiment::event($pdo, 3, 1, 'clicked', 8);
EmailGrowthExperiment::event($pdo, 3, 1, 'not_allowed');
EmailGrowthExperiment::event($pdo, 9, 1, 'shown', 8);
EmailGrowthExperiment::event($pdo, 3, 2, 'shown', 8);
checkGrowth((int) $pdo->query('SELECT COUNT(*) FROM email_growth_events')->fetchColumn() === 3, 'Дубли или чужие события');
checkGrowth($pdo->query('SELECT MIN(occurred_at) FROM email_growth_events')->fetchColumn() === '2020-01-01 01:00:00',
    'Перезаписано время первого показа');
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '';
checkGrowth(EmailGrowthExperiment::assigned($pdo, 3, 1) === null, 'После остановки возвращена группа');
EmailGrowthExperiment::event($pdo, 3, 1, 'sent', 8);
checkGrowth((int) $pdo->query('SELECT COUNT(*) FROM email_growth_events')->fetchColumn() === 3, 'Запись после остановки');
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '3';
checkGrowth(EmailGrowthExperiment::assigned($pdo, 3, 1) === $other, 'Повторное включение');
$pdo->beginTransaction();
EmailGrowthExperiment::variant($pdo, 3, 2);
EmailGrowthExperiment::event($pdo, 3, 2, 'shown');
$pdo->rollBack();
checkGrowth(EmailGrowthExperiment::assigned($pdo, 3, 2) === null, 'Нарушена внешняя транзакция');
$pdo->exec('DELETE FROM users WHERE id = 1');
checkGrowth(!$pdo->query('SELECT COUNT(*) FROM email_growth_events')->fetchColumn(), 'Остались события после удаления');

$pdo->beginTransaction();
$countB = 0;
$addUser = $pdo->prepare('INSERT INTO users (id) VALUES (?)');
foreach (range(100, 1099) as $user) {
    $addUser->execute([$user]);
    $group = EmailGrowthExperiment::variant($pdo, 3, $user);
    checkGrowth(in_array($group, ['A', 'B'], true), 'Пропущено назначение');
    $countB += (int) ($group === 'B');
}
checkGrowth($countB >= 430 && $countB <= 570, 'Грубое смещение распределения групп');
$pdo->rollBack();

$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = 'all';
checkGrowth(EmailGrowthExperiment::live() && !EmailGrowthExperiment::enabled(0)
    && !EmailGrowthExperiment::enabled(24), 'Диапазон рабочих сценариев');
$pdo->beginTransaction();
foreach (range(1, 23) as $h) {
    checkGrowth(EmailGrowthExperiment::assigned($pdo, $h, 2) === null, 'Вход без события');
    checkGrowth(EmailGrowthExperiment::variant($pdo, $h, 2, 31) === 'B'
        && EmailGrowthExperiment::assigned($pdo, $h, 2) === 'B', "Не включён сценарий $h");
}
checkGrowth((int)$pdo->query("SELECT COUNT(*) FROM email_growth_assignments WHERE variant='B'")->fetchColumn() === 23,
    'В штатном режиме есть контрольная группа');
$pdo->rollBack();
unset($_ENV['EMAIL_GROWTH_EXPERIMENTS']);
checkGrowth(!EmailGrowthExperiment::enabled(3), 'Выключение общего режима');
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '3';
// Имитация отсутствующей миграции. В журнале ожидаются три обезличенных предупреждения.
checkGrowth(EmailGrowthExperiment::variant($offline, 3, 1) === null, 'Ошибка при назначении');
checkGrowth(EmailGrowthExperiment::assigned($offline, 3, 1) === null, 'Ошибка при чтении');
EmailGrowthExperiment::event($offline, 3, 1, 'clicked');
checkGrowth($offline->calls === 3, 'Обход защиты при сбое');
echo 'OK ', $pdo->getAttribute(PDO::ATTR_DRIVER_NAME), ", B = $countB / 1000\n";
