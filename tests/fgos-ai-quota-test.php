<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }
require_once __DIR__ . '/../classes/FgosQuota.php';

// Без аргументов достаточно SQLite. Для проверки реальной миграции нужна отдельная
// пустая БД fgos_ai_qa и сокет одноразового сервера, без конфигурации портала.
$socket = getenv('FGOS_AI_QA_SOCKET');
if ($socket && (!preg_match('~^/private/tmp/[a-zA-Z0-9._-]+/qa\.sock$~D', $socket)
    || !is_file(dirname($socket) . '/qa.pid') || realpath($socket) !== $socket)) {
    throw new RuntimeException('Нужен локальный сокет одноразового MySQL.');
}
$connect = static fn() => new PDO($socket ? 'mysql:unix_socket=' . $socket . ';dbname=fgos_ai_qa' : 'sqlite::memory:',
    'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$db = $connect();
function quotaCheck(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException($test);
}

if ($socket) {
    $sql = file_get_contents(__DIR__ . '/../database/migrations/209_fgos_ai_usage.sql');
    foreach (explode(';', trim($sql, ";\n")) as $ddl) $db->exec($ddl);
    quotaCheck((int)$db->query('SELECT COUNT(*) FROM fgos_ai_usage')->fetchColumn() === 1, 'Нужна пустая тестовая таблица.');
} else {
    $db->exec("CREATE TABLE fgos_ai_usage (id INTEGER PRIMARY KEY, reserved_at INTEGER, actor_hash BLOB, network_hash BLOB)");
    $db->exec("INSERT INTO fgos_ai_usage VALUES (1,0,'','')");
}
$key = bin2hex(random_bytes(32));
$quota = new FgosQuota($db, $key);
$ip = '192.0.2.1';
for ($i = 1; $i <= 3; $i++) {
    $result = $quota->reserve(null, 'browser', $ip);
    quotaCheck($result['allowed'] && $result['remaining'] === 3 - $i, 'Гостевой остаток');
}
$result = $quota->reserve(null, 'browser', '192.0.2.2');
quotaCheck(!$result['allowed'] && $result['login'], 'Изменение IP не сбрасывает лимит');
if ($socket) {
    foreach (explode(';', trim($sql, ";\n")) as $ddl) $db->exec($ddl);
    quotaCheck(!$quota->reserve(null, 'browser', $ip)['allowed'], 'Повторная миграция не сбрасывает лимиты');
}
for ($i = 1; $i <= 5; $i++) quotaCheck($quota->reserve(null, 'browser' . $i, $ip)['allowed'], 'Общая сеть');
quotaCheck(!$quota->reserve(null, 'browser6', $ip)['allowed'], 'Защита IP');
for ($i = 1; $i <= 15; $i++) {
    $result = $quota->reserve(1, 'user' . $i, $ip);
    quotaCheck($result['allowed'] && $result['remaining'] === 15 - $i, 'Остаток после входа');
}
quotaCheck(!$quota->reserve(1, 'new', '192.0.2.3')['allowed'], 'Смена сессии не обходит лимит пользователя');
$db->exec('UPDATE fgos_ai_usage SET reserved_at=1 WHERE id>1');
quotaCheck($quota->reserve(1, 'new', $ip)['allowed'], 'Прошло 24 часа');
quotaCheck((int)$db->query('SELECT COUNT(*) FROM fgos_ai_usage')->fetchColumn() === 2, 'Очистка старых записей');

for ($i = 2; $i <= 199; $i++) {
    quotaCheck($quota->reserve($i, 'a', '192.0.2.' . $i)['allowed'], 'До исчерпания общего бюджета');
}
if ($socket) {
    quotaCheck(function_exists('pcntl_fork'), 'Для параллельной проверки требуется pcntl');
    unset($quota, $db);
    $pids = [];
    for ($i = 0; $i < 10; $i++) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            $quota = new FgosQuota($connect(), $key);
            exit($quota->reserve(500 + $i, 'last', $ip)['allowed'] ? 0 : 1);
        }
        quotaCheck($pid > 0, 'Ошибка создания процесса');
        $pids[] = $pid;
    }
    $accepted = 0;
    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
        quotaCheck(pcntl_wifexited($status) && pcntl_wexitstatus($status) <= 1, 'Сбой конкурентной проверки');
        if (pcntl_wexitstatus($status) === 0) $accepted++;
    }
    quotaCheck($accepted === 1, 'Ровно один конкурентный запрос из десяти');
    $db = $connect();
    $quota = new FgosQuota($db, $key);
} else {
    quotaCheck($quota->reserve(500, 'last', $ip)['allowed'], 'Последний слот');
}
quotaCheck(!$quota->reserve(900, 'new', $ip)['allowed'], 'Суточный предел');
quotaCheck((int)$db->query('SELECT COUNT(*) FROM fgos_ai_usage WHERE id>1')->fetchColumn() === 200, 'Всего 200 резервов');
$db->exec('DELETE FROM fgos_ai_usage WHERE id>1');
echo 'OK. Квоты 3/15/200, защита IP, очистка' . ($socket ? ', повтор миграции и одновременные обращения MySQL' : ' (SQLite)') . ".\n";
