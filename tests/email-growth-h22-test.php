<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

// Конфигурация проекта не загружается. База в памяти, транспорт и генератор подменены.
// Как в приложении, PHP работает по Москве. Для БД намеренно используем UTC.
date_default_timezone_set('Europe/Moscow');
define('BASE_PATH', sys_get_temp_dir() . '/fgos-h22-' . bin2hex(random_bytes(6)));
mkdir(BASE_PATH, 0700);
symlink(dirname(__DIR__) . '/includes', BASE_PATH . '/includes');
register_shutdown_function(static function (): void {
    if (is_file(BASE_PATH . '/logs/material-email-chain.log')) unlink(BASE_PATH . '/logs/material-email-chain.log');
    if (is_dir(BASE_PATH . '/logs')) rmdir(BASE_PATH . '/logs');
    unlink(BASE_PATH . '/includes');
    rmdir(BASE_PATH);
});
define('SITE_URL', 'https://test.invalid');
define('MAGIC_LINK_SECRET', bin2hex(random_bytes(32)));
define('CHAIN_MIN_INTERVAL_MINUTES', 15);
define('CHAIN_DAILY_CAP_PER_RECIPIENT', 3);
define('PRICING_AB_ACTIVE', true);
unset($_ENV['EMAIL_GROWTH_EXPERIMENTS']);

require_once __DIR__ . '/../classes/Material.php';
require_once __DIR__ . '/../classes/MaterialType.php';
require_once __DIR__ . '/../classes/UserTokens.php';
require_once __DIR__ . '/../classes/MaterialGenerator.php';
require_once __DIR__ . '/../classes/MaterialTokenEmailChain.php';

final class OpenRouterAIServiceException extends RuntimeException {}
final class OpenRouterAIService
{
    public static bool $deny = true;
    public static int $calls = 0;
    public static ?Closure $duringGeneration = null;
    public function resolveModel(string $key): string { return 'test'; }
    public function generateJson(string $key, array $messages, array $options): array
    {
        self::$calls++;
        if (self::$deny) throw new OpenRouterAIServiceException('OpenRouter HTTP 403: скрытый ответ');
        if (self::$duringGeneration) (self::$duringGeneration)();
        return ['data' => ['title' => 'Круговорот воды', 'intro' => 'Сравните <образцы> воды. '
            . str_repeat('описание опыта ', 24) . 'Конец материала.']];
    }
}

final class H22Mail extends UnisenderClient
{
    public array $messages = [];
    public bool $fail = false;
    public function __construct() {}
    public function sendEmail(array $params): array
    {
        if ($this->fail) throw new RuntimeException('Имитация отказа почты');
        $this->messages[] = $params;
        return ['ok' => true];
    }
}

// Адаптируем только интервалы общих проверок частоты писем к синтаксису SQLite.
final class H22Database extends PDO
{
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(str_replace(
            ['NOW() - INTERVAL ? MINUTE', 'NOW() - INTERVAL 24 HOUR'],
            ["datetime(NOW(), '-' || ? || ' minutes')", "datetime(NOW(), '-24 hours')"], $query
        ), $options);
    }
}

function h22Check(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$db = new H22Database('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->sqliteCreateFunction('NOW', static fn() => gmdate('Y-m-d H:i:s'), 0);
$db->sqliteCreateFunction('FROM_UNIXTIME', static fn($time) => gmdate('Y-m-d H:i:s', (int)$time), 1);
$db->sqliteCreateFunction('UNIX_TIMESTAMP', static fn($date) => strtotime($date . ' UTC'), 1);
$db->exec(<<<'SQL'
    CREATE TABLE users(id INTEGER PRIMARY KEY,email TEXT,full_name TEXT,pricing_variant TEXT DEFAULT 'A');
    CREATE TABLE user_tokens(user_id INTEGER PRIMARY KEY,balance INTEGER,lifetime_earned INTEGER,lifetime_spent INTEGER);
    CREATE TABLE token_transactions(id INTEGER PRIMARY KEY,user_id INTEGER,reason TEXT,material_id INTEGER,
        delta INTEGER,generation_id INTEGER,payment_id TEXT,package_id INTEGER,notes TEXT,amount_paid REAL,
        utm_source TEXT,utm_medium TEXT,utm_campaign TEXT,utm_content TEXT,utm_term TEXT,created_at TEXT DEFAULT (NOW()));
    CREATE TABLE subscription_plans(id INTEGER PRIMARY KEY,slug TEXT,name TEXT,monthly_generation_tokens INTEGER,
        course_discount_percent INTEGER,includes_ai_bot INTEGER);
    CREATE TABLE user_subscriptions(id INTEGER PRIMARY KEY,user_id INTEGER,plan_id INTEGER,status TEXT,started_at TEXT,expires_at TEXT);
    INSERT INTO subscription_plans VALUES (1,'pro','Про',NULL,25,1);
    CREATE TABLE material_types(id INTEGER PRIMARY KEY,slug TEXT,name TEXT,icon TEXT,output_format TEXT,token_cost_default INTEGER,
        ai_prompt_template TEXT,needs_cover INTEGER,is_active INTEGER,display_order INTEGER);
    INSERT INTO material_types VALUES (1,'lesson','Урок','','docx',23,'Составить план',0,1,1);
    CREATE TABLE material_generations(id INTEGER PRIMARY KEY,user_id INTEGER,material_type_id INTEGER,ai_model_used TEXT,
        ip_address TEXT,funnel_session_id TEXT,mode TEXT,status TEXT,tokens_charged INTEGER,input_params_json TEXT,
        created_at TEXT DEFAULT (NOW()),started_at TEXT,finished_at TEXT,error_message TEXT,output_material_id INTEGER,
        ai_tokens_in INTEGER,ai_tokens_out INTEGER);
    CREATE TABLE materials(id INTEGER PRIMARY KEY,user_id INTEGER,funnel_session_id TEXT,title TEXT,description TEXT,
        content TEXT,material_type_id INTEGER,file_path TEXT,file_original_name TEXT,file_size INTEGER,file_format TEXT,
        preview_image_url TEXT,is_generated INTEGER,ai_model_used TEXT,ai_prompt TEXT,ai_params_json TEXT,ai_output_json TEXT,
        program_compliance TEXT,token_cost INTEGER,is_unlocked INTEGER,unlock_token_cost INTEGER,slug TEXT,meta_title TEXT,
        meta_description TEXT,status TEXT,published_at TEXT);
    CREATE TABLE material_audience_categories(material_id INTEGER);
    CREATE TABLE audience_categories(id INTEGER,slug TEXT,is_active INTEGER);
    CREATE TABLE material_email_touchpoints(id INTEGER PRIMARY KEY,track TEXT,code TEXT,email_template TEXT,
        email_subject TEXT,has_discount INTEGER,delay_minutes INTEGER,is_active INTEGER,display_order INTEGER);
    INSERT INTO material_email_touchpoints VALUES
        (1,'preview_abandon','mat_pa_1h','material_pa_1h','Материал готов',0,60,1,1),
        (2,'preview_abandon','mat_pa_24h','material_pa_24h','Скидка 15%',1,1440,1,2),
        (3,'onboarding','mat_ob_2h','material_ob_2h','Начало',0,120,1,3);
    CREATE TABLE material_email_log(id INTEGER PRIMARY KEY,user_id INTEGER,track TEXT,touchpoint_id INTEGER,
        period_key TEXT,email TEXT,status TEXT,scheduled_at TEXT,sent_at TEXT,created_at TEXT DEFAULT (NOW()),
        updated_at TEXT,attempts INTEGER DEFAULT 0,error_message TEXT,UNIQUE(user_id,touchpoint_id,period_key));
    CREATE TABLE email_unsubscribes(id INTEGER PRIMARY KEY,email TEXT);
    CREATE TABLE email_events(message_id TEXT,email_type TEXT,touchpoint_code TEXT,chain_log_id INTEGER,chain_log_table TEXT,
        user_id INTEGER,recipient_email TEXT,subject TEXT,sent_at TEXT,delivery_status TEXT);
    CREATE TABLE email_growth_assignments(hypothesis INTEGER,user_id INTEGER,variant TEXT,entity_id INTEGER,
        assigned_at TEXT, UNIQUE(hypothesis,user_id));
    CREATE TABLE email_growth_events(hypothesis INTEGER,user_id INTEGER,event_name TEXT,entity_id INTEGER,
        occurred_at TEXT, UNIQUE(hypothesis,user_id,event_name,entity_id));
    SQL);
foreach (range(1, 8) as $id) {
    $db->prepare("INSERT INTO users(id,email,full_name) VALUES (?,?,'Коллега')")->execute([$id, "u$id@example.invalid"]);
    $db->prepare("INSERT INTO user_tokens VALUES (?,7,7,0)")->execute([$id]);
}
$transport = new H22Mail();
EmailDispatcher::setClient($transport);
$generator = new MaterialGenerator($db);
$guard = new MaterialPreviewH22($db);
$chain = new MaterialTokenEmailChain($db);
$count = static fn(string $from): int => (int)$db->query("SELECT COUNT(*) FROM $from")->fetchColumn();

// Переместить результат и обе точки вместе, в том числе при смене месяца.
function h22Age(PDO $db, int $userId, int $seconds): void
{
    $finished = time() - $seconds;
    $db->prepare("UPDATE material_generations SET created_at=?, finished_at=? WHERE user_id=? AND status='done'")
        ->execute([gmdate('Y-m-d H:i:s', $finished - 60), gmdate('Y-m-d H:i:s', $finished), $userId]);
    $db->prepare("UPDATE material_email_log SET scheduled_at=CASE touchpoint_id WHEN 1 THEN ? ELSE ? END,
        period_key=? || substr(period_key,8) WHERE user_id=? AND track='preview_abandon' AND period_key LIKE '%:p%'")
        ->execute([date('Y-m-d H:i:s', $finished + 3600), date('Y-m-d H:i:s', $finished + 86400),
            date('Y-m', $finished), $userId]);
}

$task = $generator->enqueue(1, 'lesson', []);
$second = $generator->enqueue(1, 'lesson', []);
h22Check(!$guard->promotionReady() && $chain->schedulePreviewAbandon(1) === 0, 'Нет удачного результата');
foreach ([$task, $second] as $pending) {
    try { $generator->runPending($pending); } catch (RuntimeException $e) {}
}
h22Check($guard->paused() && OpenRouterAIService::$calls === 1, 'Во время паузы нет повторного вызова');
h22Check($count("material_generations WHERE status='failed' AND tokens_charged=0") === 2
    && $count("material_generations WHERE error_message='OpenRouter HTTP 403'") === 1
    && $count('material_email_log') === 0 && $chain->scheduleOnboarding(2) === 0, 'Сбой без списания и писем');
$public = MaterialPreviewH22::publicFailure('OpenRouter HTTP 403: скрытый ответ', true);
h22Check($public['code'] === 'ai_error' && !str_contains($public['error'], 'скрытый')
    && str_contains($public['error'], 'не списываются'), 'Безопасная ошибка для бесплатного превью');
$db->exec("UPDATE material_generations SET created_at=datetime(NOW(),'-20 minutes'), finished_at=datetime(NOW(),'-19 minutes')");
h22Check(!$guard->paused() && !$guard->promotionReady(), 'Снятие паузы не открывает рассылку');
$expired = $generator->enqueue(1, 'lesson', []);
$db->exec("UPDATE material_generations SET created_at=datetime(NOW(),'-2 hours') WHERE id=$expired");
$generator->runPending($expired);
h22Check(OpenRouterAIService::$calls === 1 && $count("material_generations WHERE error_message='preview_expired'") === 1,
    'Архив генераций не уходит провайдеру');

OpenRouterAIService::$deny = false;
$task = $generator->enqueue(1, 'lesson', []);
h22Check($count('material_email_log') === 0, 'До done нет постановки');
$generator->runPending($task);
$preview = $guard->readyForUser(1);
h22Check($preview && $guard->promotionReady() && $count('material_email_log') === 2
    && $chain->schedulePreviewAbandon(1) === 0, 'Новый результат ставит два письма ровно один раз');
$materialId = $preview['id'];
h22Age($db, 1, 3650);
h22Check($chain->processPendingEmails()['eligible'] === 0, 'Более поздний сбой закрывает отправку');
$db->exec("UPDATE material_generations SET created_at=datetime(NOW(),'-3 days'),
    finished_at=datetime(NOW(),'-2 days') WHERE status='failed'");
$db->exec("INSERT INTO material_email_log(user_id,track,touchpoint_id,period_key,email,status,scheduled_at)
    VALUES (1,'preview_abandon',1,'2020-01','u1@example.invalid','pending',datetime(NOW(),'+3 hours')),
           (5,'onboarding',3,'once','u5@example.invalid','pending',datetime(NOW(),'+3 hours'))");
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '22';
$changes = $db->query('SELECT total_changes()')->fetchColumn();
$dry = $chain->processPendingEmails();
h22Check($dry['eligible'] === 1 && $dry['skipped'] === 2 && !$transport->messages
    && $db->query('SELECT total_changes()')->fetchColumn() === $changes, 'Пробный запуск без записей и транспорта');
$first = $chain->processPendingEmails(true);
h22Check($first['sent'] === 1 && $count("material_email_log WHERE status='skipped'") === 2, 'Архив пропущен даже после восстановления');
$html = $transport->messages[0]['html'];
h22Check(EmailGrowthExperiment::assigned($db, 22, 1) === 'B' && str_contains($html, '23 токена')
    && str_contains($html, '7 токенов') && str_contains($html, '16 токенов')
    && str_contains($html, 'Сравните &lt;образцы&gt;') && !str_contains($html, 'Конец материала')
    && str_contains($html, base64url_encode('/material/' . $preview['slug'] . '/'))
    && str_contains($html, '/pages/unsubscribe.php?') && isset($transport->messages[0]['headers']['List-Unsubscribe']),
    'B содержит образец, цену, баланс, дефицит, точную ссылку и отписку');
h22Check($count("email_growth_events WHERE event_name='sent' AND entity_id=$materialId") === 1
    && $count('email_growth_events') === 1, 'Только отправка, без показов и кликов');

h22Age($db, 1, 86500);
h22Check($chain->processPendingEmails(true)['sent'] === 0, 'Недавнее письмо удерживает вторую точку в очереди');
$db->exec("UPDATE email_events SET sent_at=datetime(NOW(),'-23 hours'); UPDATE user_tokens SET balance=40 WHERE user_id=1");
h22Check($chain->processPendingEmails(true)['sent'] === 1, 'Вторая точка B');
$html = $transport->messages[1]['html'];
h22Check(str_contains($html, '40 токенов') && str_contains($html, 'Токенов хватает') && str_contains($html, 'скидка 15%')
    && str_contains($html, 'Сравните') && $count('email_growth_assignments') === 1, 'Баланс перечитан, группа сохранена');
preg_match_all('~/m/[^/]+/([A-Za-z0-9_-]+)\?~', $html, $links);
$target = base64url_decode($links[1][1] ?? '');
parse_str((string)parse_url($target, PHP_URL_QUERY), $params);
$discount = MaterialTokenEmailChain::validateDiscountToken($params['discount'] ?? '');
h22Check(($discount['user_id'] ?? 0) === 1 && $discount['percent'] === 15 && (int)$params['unlock_material'] === $materialId,
    'Скидка действительна и ведёт обратно к тому же результату');

foreach ([2,3] as $id) {
    $generator->generate($id, 'lesson', [], 'preview');
    h22Age($db, $id, 3650);
    if ($id === 3) unset($_ENV['EMAIL_GROWTH_EXPERIMENTS']);
    h22Check($chain->processPendingEmails(true)['sent'] === 1
        && str_contains($transport->messages[$id]['html'], 'Осталось забрать чистую версию')
        && !str_contains($transport->messages[$id]['html'], 'Сравните'), 'Прежний шаблон A и выключенного режима');
}
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '22';
h22Check(EmailGrowthExperiment::assigned($db, 22, 2) === 'A' && EmailGrowthExperiment::assigned($db, 22, 3) === null,
    'Выключенный эксперимент не назначает группу');

$generator->generate(4, 'lesson', [], 'preview');
h22Age($db, 4, 3650);
foreach ([
    "UPDATE materials SET is_unlocked=1", "UPDATE materials SET status='archived'", "UPDATE materials SET user_id=5",
    "UPDATE materials SET slug=''", "UPDATE materials SET content='<p></p>'", "UPDATE materials SET ai_output_json='{}'",
    "UPDATE material_generations SET status='failed'", "UPDATE material_generations SET mode='full'",
    "UPDATE material_generations SET output_material_id=NULL", "UPDATE material_generations SET finished_at=NULL",
    "UPDATE material_generations SET created_at=datetime(NOW(),'-2 days')",
    "UPDATE material_email_log SET period_key='2026-01:p123' WHERE user_id=4", "UPDATE material_email_touchpoints SET is_active=0",
    "UPDATE users SET email='changed@example.invalid'", "INSERT INTO email_unsubscribes(email) VALUES ('u4@example.invalid')",
    "INSERT INTO user_subscriptions VALUES (1,4,1,'active',NULL,NULL)",
    "INSERT INTO token_transactions(user_id,reason) VALUES (4,'purchase')",
    "INSERT INTO material_generations(user_id,mode,status) VALUES (4,'preview','pending')",
] as $change) {
    $db->beginTransaction();
    $db->exec($change);
    h22Check($chain->processPendingEmails(true)['skipped'] === 1 && count($transport->messages) === 4,
        'Повторная проверка не сработала для ' . $change);
    $db->rollBack();
}
$transport->fail = true;
for ($n = 0; $n < 3; $n++) {
    h22Check($chain->processPendingEmails(true)['failed'] === 1, 'Ограниченный повтор');
}
h22Check($count("material_email_log WHERE status='failed' AND attempts=3") === 1
    && $count('email_growth_events WHERE user_id=4') === 0, 'Отказ транспорта не считается отправкой');
$transport->fail = false;
$sessionId = str_repeat('a', 32);
$_COOKIE['mat_fsid'] = $sessionId;
OpenRouterAIService::$duringGeneration = static fn() => claimAnonymousMaterials($db, 6);
$generator->generate(null, 'lesson', [], 'preview', $sessionId);
OpenRouterAIService::$duringGeneration = null;
h22Check($guard->readyForUser(6) !== null && $count('material_email_log WHERE user_id=6') === 2,
    'Вход во время работы привязал задачу и результат');
$generator->generate(null, 'lesson', [], 'preview', str_repeat('b', 32));
h22Check($chain->schedulePreviewAbandon(7) === 0, 'Нет писем до подтверждения входа');
$_COOKIE['mat_fsid'] = str_repeat('b', 32);
claimAnonymousMaterials($db, 7);
h22Check($chain->schedulePreviewAbandon(7) === 2, 'После входа есть две точки для готового результата');
$generator->generate(7, 'lesson', [], 'preview');
h22Check($count('material_email_log WHERE user_id=7') === 2, 'Новый материал не удваивает месячную частоту');
h22Age($db, 7, 3650);
h22Check($chain->processPendingEmails(true)['skipped'] === 1, 'Письмо по предыдущему материалу не подменяет ссылку');
h22Age($db, 6, 86500);
$db->exec("UPDATE users SET pricing_variant='B' WHERE id=6");
h22Check($chain->processPendingEmails(true)['skipped'] === 2, 'Просроченная точка и недоступная скидка исключены');
$tokens = new UserTokens($db);
$tokens->credit(1, 1, 'admin_grant');
$paid = $tokens->credit(1, 50, 'purchase', ['payment_id' => 'fixture', 'amount_paid' => 100]);
h22Check($count("email_growth_events WHERE event_name='paid' AND entity_id=$paid") === 1
    && $count("email_growth_events WHERE event_name='paid'") === 1, 'Учтено только денежное пополнение');
// Повторяем размер архива из аудита после восстановления сервиса.
$db->exec("WITH RECURSIVE seq(id) AS (SELECT 101 UNION ALL SELECT id+1 FROM seq WHERE id < 2025)
    INSERT INTO users(id,email) SELECT id, 'fixture' || id || '@example.invalid' FROM seq");
$db->exec("INSERT INTO material_email_log(user_id,track,touchpoint_id,period_key,email,status,scheduled_at)
    SELECT id,'onboarding',3,'once',email,'pending',datetime(NOW(),'+3 hours') FROM users WHERE id>=101");
$skipped = 0;
for ($batch = 0; $batch < 39; $batch++) {
    $result = $chain->processPendingEmails(true);
    h22Check($result['skipped'] <= 50 && $result['sent'] === 0, 'Лимит пачки архива');
    $skipped += $result['skipped'];
}
h22Check($skipped === 1925 && count($transport->messages) === 4 && $count('email_growth_assignments WHERE user_id>=101') === 0,
    'Архив не попал в транспорт или эксперимент');

// Сканеры работают раз в сутки. Смена даты в Москве наступает за три часа до даты БД.
$today = strtotime('today');
$db->exec("INSERT INTO material_email_touchpoints VALUES
    (4,'reactivation','mat_re_14d','material_re_14d','Пора вернуться',0,0,1,1),
    (5,'reactivation','mat_re_30d','material_re_30d','Скидка',1,0,1,2),
    (6,'balance','mat_bal_low','material_bal_low','Мало токенов',0,0,1,1),
    (7,'balance','mat_bal_zero','material_bal_zero','Токены закончились',1,0,1,2);
    INSERT INTO user_tokens SELECT id,CASE WHEN id = 108 THEN 0 ELSE 7 END,7,0 FROM users WHERE id BETWEEN 101 AND 110;
    UPDATE users SET email='FIXTURE101@example.invalid' WHERE id=102");
$addGeneration = $db->prepare("INSERT INTO material_generations(user_id,mode,status,created_at)
    VALUES (?, 'full', 'done', FROM_UNIXTIME(?))");
foreach ([
    [101, 15 * 86400], [102, 30 * 86400 + 1], [103, 90 * 86400],
    [104, 31 * 86400], [104, 300], [105, 15 * 86400 + 1], [106, 30 * 86400],
] as [$id, $seconds]) {
    $addGeneration->execute([$id, $today - $seconds]);
}
$addSpend = $db->prepare("INSERT INTO token_transactions(user_id,reason,delta,created_at)
    VALUES (?, 'generation', -1, FROM_UNIXTIME(?))");
foreach ([107 => 86400, 108 => 1, 109 => 86401, 110 => 0] as $id => $seconds) {
    $addSpend->execute([$id, $today - $seconds]);
}
h22Check($chain->planReactivation() === 2 && $chain->planBalanceCampaign() === 2
    && $count("material_email_log WHERE status='pending' AND ((user_id=101 AND touchpoint_id=4)
        OR (user_id=102 AND touchpoint_id=5) OR (user_id=107 AND touchpoint_id=6) OR (user_id=108 AND touchpoint_id=7))") === 4
    && $chain->planReactivation() === 0 && $chain->planBalanceCampaign() === 0,
    'Ровно одно суточное окно для каждого события, архив и повторный запуск не добавляют писем');
h22Check($chain->processPendingEmails()['eligible'] === 3, 'Один адрес в двух профилях занимает одно место в пачке');
$db->exec("INSERT INTO email_events(recipient_email,sent_at,delivery_status)
    VALUES ('fixture107@example.invalid',datetime(NOW(),'-239 minutes'),'sent'),
           ('fixture108@example.invalid',datetime(NOW(),'-241 minutes'),'sent')");
h22Check($chain->processPendingEmails()['eligible'] === 2, 'Порог четыре часа при меньшем общем интервале');
$db->exec("UPDATE token_transactions SET created_at=datetime(NOW(),'-3 days') WHERE user_id=108");
$sent = $chain->processPendingEmails(true);
h22Check($sent['sent'] === 1 && $sent['failed'] === 0 && count($transport->messages) === 5
    && $count("material_email_log WHERE user_id IN (101,102,107) AND status='pending' AND attempts=0") === 2
    && $count("material_email_log WHERE user_id=108 AND track='balance' AND status='skipped'") === 1,
    'Одна отправка на адрес, отложенные письма без потери попыток, перепроверка расхода перед отправкой');
$addGeneration->execute([101, time()]);
$addGeneration->execute([102, time()]);
h22Check($chain->processPendingEmails(true)['sent'] === 0
    && $count("material_email_log WHERE user_id IN (101,102) AND track='reactivation' AND status='skipped'") === 1,
    'Новая генерация отменяет отложенную реактивацию');
$db->beginTransaction();
$db->exec("INSERT INTO material_generations(mode,status,error_message,finished_at)
    VALUES ('preview','failed','OpenRouter HTTP 403',NOW())");
h22Check(!$guard->promotionReady() && $chain->sendPurchaseConfirmation(1, ['name' => 'Тест'], 50, 'fixture')
    && $count("email_events WHERE touchpoint_code='purchase_success'") === 1
    && $count("email_growth_events WHERE event_name='sent' AND user_id=1") === 1,
    'Подтверждение покупки работает при отказе ИИ и не учитывается как отправка H22');
$db->rollBack();
$db->exec("UPDATE email_events SET sent_at=datetime(NOW(),'-6 hours')");
h22Check($chain->processPendingEmails()['eligible'] === 1, 'Интервал по адресу истёк');
define('EMAIL_CAP_RECIPIENT_DAY', 1);
h22Check($chain->processPendingEmails(true)['eligible'] === 0, 'Учитывается более строгий лимит диспетчера за сутки');
$db->exec("UPDATE email_events SET sent_at=datetime(NOW(),'-26 hours');
    INSERT INTO email_events(recipient_email,sent_at,delivery_status) VALUES ('other@example.invalid',NOW(),'sent')");
define('EMAIL_CAP_GLOBAL_HOUR', 1);
h22Check($chain->processPendingEmails(true)['eligible'] === 0
    && $count("material_email_log WHERE user_id=107 AND status='pending' AND attempts=0") === 1,
    'Исчерпание общего лимита не расходует попытки');
echo "OK — H22, отказ провайдера, восстановление, очередь, A/B и выключение, ограничения, отправка и оплата\n";
