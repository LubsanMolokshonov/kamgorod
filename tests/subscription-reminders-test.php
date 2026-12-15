<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/../classes/SubscriptionReminders.php';

function expectReminder(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$busy = false;
$db->sqliteCreateFunction('GET_LOCK', static function () use (&$busy): int {
    if ($busy) return 0;
    $busy = true;
    return 1;
});
$db->sqliteCreateFunction('RELEASE_LOCK', static function () use (&$busy): int {
    $busy = false;
    return 1;
});
$db->exec("CREATE TABLE user_subscriptions (
    id INTEGER PRIMARY KEY, user_id INTEGER, status TEXT DEFAULT 'active', started_at TEXT, expires_at TEXT,
    auto_renew INTEGER DEFAULT 0, yookassa_payment_method_id TEXT, last_renewed_at TEXT,
    expiry_reminder_sent_at TEXT, renewal_notice_sent_at TEXT, updated_at TEXT DEFAULT '2020-01-01'
)");
$add = $db->prepare("INSERT INTO user_subscriptions(id,user_id,expires_at,auto_renew,yookassa_payment_method_id)
    VALUES(?,?,datetime('now',?),?,?)");
$add->execute([1,1,'+2 days',0,null]);
$add->execute([2,2,'+2 days',1,'saved']);
$add->execute([3,3,'+2 days',1,'']);
$add->execute([4,4,'-1 hour',0,null]);
$add->execute([5,5,'+1 day',0,null]);
$add->execute([6,5,'+32 days',0,null]);
$add->execute([7,7,'+1 day',0,null]);
$add->execute([8,8,'+90 hours',1,'saved']);
$add->execute([9,9,'+90 hours',0,null]);
$add->execute([10,10,'+12 hours',1,'saved']);
$add->execute([11,11,null,0,null]);
$db->exec("UPDATE user_subscriptions SET started_at=datetime('now','+1 day') WHERE id IN (6,7)");
$auto = new SubscriptionReminders($db, true, 3, 1);
$manual = new SubscriptionReminders($db, false, 3, 1);
$preview = $auto->run();
expectReminder($preview['auto_due'] === 2 && $preview['manual_due'] === 2 && !$busy, 'Окно предупреждения отсчитывается до дня списания');
$sent = [];
$accept = static function (bool $auto, int $userId, int $id) use (&$sent): bool {
    $sent[$id] = $auto;
    return true;
};
$busy = true;
expectReminder($auto->run($accept)['busy'] && $busy && !$sent, 'Другой процесс удерживает блокировку');
$busy = false;
$result = $auto->run($accept);
expectReminder(!$busy && $sent === [1=>false, 3=>false, 2=>true, 8=>true], 'Учитываем срок, отложенный тариф и наличие карты');
expectReminder($result['sent'] === 2 && $result['noticed'] === 2 && !$result['errors'], 'Подтверждённые отправки обоих типов');
$sent = [];
$auto->run($accept);
expectReminder(!$sent, 'Повторный запуск не дублирует письма');
$manual->run($accept);
ksort($sent);
expectReminder($sent === [2=>false,10=>false], 'При отключённых списаниях напоминание предлагает ручное продление');
$db->exec("UPDATE user_subscriptions SET expiry_reminder_sent_at='2024-01-01', last_renewed_at='2025-01-01' WHERE id=1");
$sent = [];
$manual->run($accept);
expectReminder($sent === [1=>false], 'В новом периоде можно напомнить ещё раз');

// 50 отказов сохраняют право на повторную отправку и пропускают вперёд следующего получателя.
$db->exec('DELETE FROM user_subscriptions');
for ($n=1; $n<=51; $n++) $add->execute([$n,$n,'+2 days',0,null]);
$oldLog = ini_set('error_log', '/dev/null');
try {
    $result = $manual->run(static function (bool $auto, int $userId, int $id) {
        if ($id === 1) throw new RuntimeException('Имитация ошибки почтового сервиса');
        return false;
    });
} finally {
    ini_set('error_log', (string)$oldLog);
}
expectReminder(!$busy && $result['errors'] === 50 && $result['sent'] === 0, 'Лимит, исключение и отрицательный ответ отправителя');
expectReminder(!$db->query('SELECT COUNT(expiry_reminder_sent_at) FROM user_subscriptions')->fetchColumn(), 'Неотправленные письма не помечены');
$sent = [];
$manual->run($accept);
expectReminder(array_key_first($sent) === 51 && count($sent) === 50, 'Очередь не застревает на первых 50 ошибках');
$manual->run($accept);
expectReminder(count($sent) === 51, 'Неудачные отправки доступны для повтора');

// Обновившийся во время отправки период не наследует чужую отметку.
$db->exec('DELETE FROM user_subscriptions');
$add->execute([1,1,'+1 day',0,null]);
$add->execute([2,2,'+2 days',0,null]);
$result = $manual->run(static function () use ($db): bool {
    $db->exec("UPDATE user_subscriptions SET expires_at=datetime('now','+31 days')");
    return true;
});
expectReminder($result['sent'] === 1 && !$db->query('SELECT COUNT(expiry_reminder_sent_at) FROM user_subscriptions')->fetchColumn(),
    'Изменившийся срок перепроверяется перед отправкой и при записи результата');
echo "OK — напоминания, блокировка, подтверждение и повтор без реальной отправки\n";
