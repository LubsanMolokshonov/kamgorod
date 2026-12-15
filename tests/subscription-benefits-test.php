<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/../classes/SubscriptionService.php';
require_once __DIR__ . '/../classes/UserTokens.php';
require_once __DIR__ . '/../classes/Material.php';
require_once __DIR__ . '/../classes/MaterialType.php';
require_once __DIR__ . '/../classes/MaterialAdapter.php';
require_once __DIR__ . '/../classes/MaterialGenerator.php';
require_once __DIR__ . '/../classes/MaterialTokenEmailChain.php';

// Вместо внешнего API адаптер получает ответ, а очередь генератора — воспроизводимый отказ.
final class OpenRouterAIService
{
    public function resolveModel(string $key): string { return 'test'; }
    public function chat(string $key, array $messages, array $options): array { return ['content'=>'Тестовый ответ']; }
    public function generateJson(string $key, array $messages, array $options): array { throw new RuntimeException('Сбой ИИ'); }
}

function expectBenefit(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$now = '2024-02-29 12:00:00';
$pdo->sqliteCreateFunction('NOW', static function () use (&$now) { return $now; }, 0);
$pdo->exec(<<<'SQL'
    CREATE TABLE users (id INTEGER PRIMARY KEY);
    CREATE TABLE subscription_plans (id INTEGER PRIMARY KEY,slug TEXT,name TEXT,monthly_generation_tokens INTEGER,
        course_discount_percent INTEGER,includes_ai_bot INTEGER);
    CREATE TABLE user_subscriptions (id INTEGER PRIMARY KEY,user_id INTEGER,plan_id INTEGER,status TEXT,started_at TEXT,expires_at TEXT);
    CREATE TABLE subscription_periods (subscription_id INTEGER,status TEXT,starts_at TEXT,ends_at TEXT);
    CREATE TABLE user_tokens (user_id INTEGER PRIMARY KEY,balance INTEGER,lifetime_earned INTEGER,lifetime_spent INTEGER);
    CREATE TABLE token_transactions (id INTEGER PRIMARY KEY,user_id INTEGER,delta INTEGER,reason TEXT,material_id INTEGER,
        generation_id INTEGER,payment_id TEXT,package_id INTEGER,notes TEXT,amount_paid REAL,utm_source TEXT,utm_medium TEXT,
        utm_campaign TEXT,utm_content TEXT,utm_term TEXT,created_at TEXT DEFAULT (NOW()));
    CREATE TABLE material_types (id INTEGER PRIMARY KEY,slug TEXT,token_cost_default INTEGER,ai_prompt_template TEXT,is_active INTEGER);
    INSERT INTO material_types VALUES (1,'test',15,'Проверка',1);
    CREATE TABLE material_generations (id INTEGER PRIMARY KEY,user_id INTEGER,funnel_session_id TEXT,ip_address TEXT,
        material_type_id INTEGER,ai_model_used TEXT,status TEXT,mode TEXT,tokens_charged INTEGER,input_params_json TEXT,
        started_at TEXT,finished_at TEXT,error_message TEXT);
    CREATE TABLE material_adaptations (id INTEGER PRIMARY KEY,user_id INTEGER,source_text TEXT,instructions TEXT,
        ai_model_used TEXT,tokens_charged INTEGER,status TEXT,result_text TEXT,ai_tokens_in INTEGER,ai_tokens_out INTEGER,finished_at TEXT);
    INSERT INTO users VALUES (1),(2),(3),(4);
    INSERT INTO subscription_plans VALUES (1,'basic','Базовый',450,0,0),(2,'pro','Про',NULL,25,0);
    INSERT INTO user_subscriptions VALUES
        (1,1,1,'active','2024-01-31 12:00:00','2025-01-31 12:00:00'),
        (2,1,2,'active','2025-01-31 12:00:00','2026-01-31 12:00:00'),
        (3,2,2,'active','2024-01-01 10:00:00',NULL),
        (4,3,1,'active','2024-01-01 10:00:00','2024-02-29 12:00:00'),
        (5,4,1,'active','2024-01-31 12:00:00','2024-04-29 12:00:00');
    INSERT INTO subscription_periods VALUES (5,'active','2024-03-29 12:00:00','2024-04-29 12:00:00');
    INSERT INTO token_transactions(user_id,delta,reason,created_at) VALUES
        (1,450,'subscription','2024-01-31 12:00:00'),(4,450,'subscription','2024-02-29 12:00:00');
    SQL);

$service = new SubscriptionService($pdo);
$tokens = new UserTokens($pdo);
expectBenefit($service->getActiveSubscription(1)['plan_slug'] === 'basic', 'Будущий Про не подменяет текущий тариф');
expectBenefit(!$service->isSubscribed(3), 'Окончание в точности сейчас закрывает доступ');
$first = $tokens->charge(1, 15, 'download', ['material_id'=>12]);
expectBenefit($tokens->getBalance(1) === 435, 'Прямое скачивание с нулевым остатком начисляет пакет за февраль');
expectBenefit(!$service->grantMonthlyTokensIfDue(1), 'Повторное начисление за один месяц исключено');
expectBenefit($tokens->charge(1, 15, 'download', ['material_id'=>12]) === $first, 'Повторное скачивание сохраняет платёж');
expectBenefit($tokens->getBalance(1) === 435, 'За файл списано один раз');
expectBenefit(isUnlimitedMaterialUser($pdo, 2), 'Бессрочный Про даёт безлимит');
$chain = new MaterialTokenEmailChain($pdo);
$eligible = new ReflectionMethod($chain, 'recheckEligibility');
foreach (['mat_bal_zero','mat_bal_low','mat_pa_1h','mat_pa_24h','mat_re_30d','mat_re_14d','mat_ob_2h'] as $code) {
    expectBenefit(!$eligible->invoke($chain, ['user_id'=>2, 'touchpoint_code'=>$code]), 'Лишнее письмо на Про ' . $code);
}
$free = $tokens->charge(2, 15, 'adaptation');
expectBenefit($tokens->getBalance(2) === 0 && $tokens->refund(2, 15, $free) === 0, 'Нет списания и фиктивного возврата');
expectBenefit(!$service->grantMonthlyTokensIfDue(2), 'Для Про нет ежемесячных токенов');
$adapter = new MaterialAdapter($pdo);
$adapted = $adapter->adapt(2, 'Текст', 'Задание');
expectBenefit($adapted['tokens_charged'] === 0 && $adapter->getById((int)$adapted['adaptation_id'])['tokens_charged'] === 0,
    'Адаптация по Про показывает реальное списание в ответе и журнале');
$generator = new MaterialGenerator($pdo);
$freeTask = $generator->enqueue(2, 'test', [], 'full');
expectBenefit($pdo->query("SELECT tokens_charged FROM material_generations WHERE id=$freeTask")->fetchColumn() === 0,
    'В очереди Про нет фиктивного списания');
$paidTask = $generator->enqueue(1, 'test', [], 'full');
expectBenefit($tokens->getBalance(1) === 420, 'В очереди Базового списано 15 токенов');
$paidTxn = (int)$pdo->query("SELECT id FROM token_transactions WHERE user_id=1 AND reason='generation'")->fetchColumn();
$pdo->exec("UPDATE user_subscriptions SET status='cancelled' WHERE id=3");
$pdo->exec("UPDATE user_subscriptions SET plan_id=2 WHERE id=1");
SubscriptionService::clearCache();
expectBenefit(!isUnlimitedMaterialUser($pdo, 2), 'После отзыва Про безлимит сбрасывается сразу');
expectBenefit($eligible->invoke($chain, ['user_id'=>2, 'touchpoint_code'=>'mat_bal_zero']), 'При нулевом балансе после отзыва Про проверка снова работает');
foreach ([$paidTask,$freeTask] as $task) {
    try {
        $generator->runPending($task);
        throw new RuntimeException('Не воспроизведён сбой очереди');
    } catch (RuntimeException $e) {
        expectBenefit($e->getMessage() === 'Сбой ИИ', 'Ошибка в очереди до вызова заглушки');
    }
}
expectBenefit($tokens->getBalance(2) === 0, 'После окончания Про сбой генератора не начисляет лишние токены');
expectBenefit($tokens->getBalance(1) === 435, 'Даже после перехода на Про списание за неудачную генерацию возвращается');
expectBenefit($tokens->refund(1, 15, $paidTxn) === 0 && $tokens->getBalance(1) === 435, 'Повторный возврат не начисляет токены');
$pdo->exec("UPDATE user_subscriptions SET plan_id=1 WHERE id=1");
SubscriptionService::clearCache();
try {
    $tokens->charge(2, 15, 'download', ['material_id'=>13]);
    throw new RuntimeException('Выдан бесплатный файл после отзыва доступа');
} catch (NotEnoughTokensException $expected) {
    expectBenefit(!$pdo->inTransaction(), 'После отказа транзакция закрыта');
}

$now = '2024-03-29 12:00:00';
expectBenefit(!$service->grantMonthlyTokensIfDue(1), 'В марте годовой тариф возвращается к 31 числу');
expectBenefit($service->grantMonthlyTokensIfDue(4), 'При помесячном продлении считаем от нового оплаченного периода');
$now = '2024-03-31 12:00:00';
$pdo->exec("CREATE TRIGGER broken_history BEFORE INSERT ON token_transactions BEGIN SELECT RAISE(ABORT, 'ошибка записи'); END");
try {
    $service->grantMonthlyTokensIfDue(1);
    throw new RuntimeException('Не замечен отказ журнала');
} catch (PDOException $expected) {
    expectBenefit(!$pdo->inTransaction() && $tokens->getBalance(1) === 435, 'Сбой журнала откатывает баланс');
}
$pdo->exec('DROP TRIGGER broken_history');
expectBenefit($service->grantMonthlyTokensIfDue(1) && $tokens->getBalance(1) === 885, 'Начисление после отката');
$now = '2025-01-31 12:00:00';
expectBenefit($service->getActiveSubscription(1, true)['plan_slug'] === 'pro', 'Будущий период активируется точно в срок');
$pdo->exec('DROP TABLE subscription_plans');
try {
    $service->getActiveSubscription(1, true);
    throw new RuntimeException('Сбой проверки перед оплатой не должен означать отсутствие подписки');
} catch (PDOException $expected) {
    echo "OK — доступ в срок, начисление токенов, прямое скачивание, возврат, проверка перед оплатой\n";
}
