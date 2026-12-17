<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }
require_once __DIR__ . '/../classes/AiTrafficAnalytics.php';

$count = 0;
function aiCheck(bool $ok, string $label): void
{
    global $count;
    if (!$ok) throw new RuntimeException($label);
    ++$count;
}

$hosts = [
    'chatgpt.com' => 'chatgpt', 'chat.openai.com' => 'chatgpt', 'alice.yandex.ru' => 'alice',
    'chat.deepseek.com' => 'deepseek', 'www.perplexity.ai' => 'perplexity', 'gemini.google.com' => 'gemini',
    'claude.ai' => 'claude', 'copilot.microsoft.com' => 'copilot', 'giga.chat' => 'gigachat',
    'grok.com' => 'grok', 'chat.qwen.ai' => 'qwen',
];
foreach ($hosts as $host => $service) {
    aiCheck(AiTrafficAnalytics::service('/?utm_campaign=x', 'https://' . strtoupper($host) . '/?q=x') === $service, $host);
    aiCheck(AiTrafficAnalytics::service('/?utm_source=' . $service, '') === $service, $service);
}
foreach (['https://chatgpt.com.evil.test', 'https://google.com/?q=chatgpt.com', 'https://ya.ru/', 'https://yandex.ru/',
    'https://fgos.pro/', 'https://chatgpt.com@example.test/', 'https://example.test@chatgpt.com/', 'ftp://chatgpt.com/', ''] as $ref) {
    aiCheck(AiTrafficAnalytics::service('/', $ref) === null, 'Ложный домен ' . $ref);
}
aiCheck(AiTrafficAnalytics::service('/?x=3&UTM_SOURCE=ChatGPT%2Ecom#abc', 'https://claude.ai/') === 'chatgpt', 'Явная метка');
aiCheck(AiTrafficAnalytics::service('/?utm_source=direct', 'https://chatgpt.com/') === null, 'Другой явный источник');
aiCheck(AiTrafficAnalytics::service('/?utm_source=alice&utm_source=claude', '') === null, 'Спорная метка');
aiCheck(AiTrafficAnalytics::service('/?next=utm_source=chatgpt', '') === null, 'Вложенный URL');

foreach ([
    ['service' => ['x']], ['product_type' => 'x'], ['service' => 'x'], ['date_from' => '2026-02-29'],
    ['date_to' => '2026-12-01', 'date_from' => '2026-12-02'],
    ['date_from' => '2024-01-01', 'date_to' => '2025-01-01'],
] as $input) {
    try {
        AiTrafficAnalytics::filters($input);
        throw new RuntimeException('Принят недопустимый фильтр');
    } catch (InvalidArgumentException $expected) {
        aiCheck(true, 'Проверка фильтра');
    }
}

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE visits(id INTEGER PRIMARY KEY, started_at TEXT, first_page_url TEXT, referrer TEXT, utm_source TEXT, user_agent TEXT, is_bot INTEGER);
    CREATE TABLE orders(id INTEGER PRIMARY KEY, visit_id INTEGER, payment_status TEXT, paid_at TEXT, final_amount NUMERIC,
        yookassa_payment_id TEXT, subscription_plan_id INTEGER);
    CREATE TABLE order_items(order_id INTEGER, registration_id INTEGER, olympiad_registration_id INTEGER,
        certificate_id INTEGER, webinar_certificate_id INTEGER, course_enrollment_id INTEGER, price NUMERIC,
        is_free_promotion INTEGER DEFAULT 0, covered_by_subscription INTEGER DEFAULT 0);
    CREATE TABLE yookassa_refund_totals(payment_id TEXT PRIMARY KEY, refunded_amount NUMERIC);
    INSERT INTO visits VALUES
        (1,'2026-11-30 21:00:00','/blog/post/?utm_source=chatgpt.com&token=secret','https://chatgpt.com/','different','browser',0),
        (2,'2026-12-01 20:59:59','/blog/post/#secret','https://alice.yandex.ru/','chatgpt','browser',0),
        (3,'2026-12-02 20:59:59','/m/secret/a','https://chatgpt.com/',NULL,'browser',0),
        (4,'2026-12-01 21:00:00','/direct/','','chatgpt','browser',0),
        (5,'2026-12-02 21:00:00','/outside/','https://chatgpt.com/',NULL,'browser',0),
        (6,'2026-11-30 20:59:59','/outside/','https://chatgpt.com/',NULL,'browser',0),
        (7,'2026-12-01 12:00:00','/','https://chatgpt.com/',NULL,'GPTBot',0),
        (8,'2026-12-01 12:00:00','/','https://chatgpt.com/',NULL,'ChatGPT-User',0),
        (9,'2026-12-01 12:00:00','/','https://chatgpt.com/',NULL,'browser',1),
        (10,'2026-12-01 21:00:00','/kursy/','https://chat.deepseek.com/',NULL,'browser',0);
    INSERT INTO orders VALUES
        (10,1,'succeeded','2026-12-03',500.05,'a',NULL),
        (11,1,'succeeded','2026-12-04',99.90,'b',NULL),
        (12,1,'pending',NULL,90,'c',NULL),
        (13,2,'refunded','2026-12-01',100,'d',NULL),
        (14,2,'refunded','2026-12-01',99,'e',NULL),
        (15,2,'succeeded','2026-12-01',149,'f',NULL),
        (16,3,'succeeded',NULL,500,'g',NULL),
        (17,3,'succeeded','2026-12-01',0,'h',NULL),
        (18,3,'succeeded','2026-12-02',499,'i',1),
        (19,4,'succeeded','2026-12-02',200,'j',NULL),
        (20,NULL,'succeeded','2026-12-02',350,'k',NULL),
        (21,5,'succeeded','2026-12-03',150,'l',NULL),
        (22,7,'succeeded','2026-12-01',500,'m',NULL),
        (23,10,'succeeded','2026-12-10',2000,'offline',NULL);
    INSERT INTO order_items (order_id, registration_id, olympiad_registration_id, certificate_id, webinar_certificate_id,
        course_enrollment_id, price, is_free_promotion, covered_by_subscription) VALUES
        (10,1,NULL,NULL,NULL,NULL,100,0,0),
        (10,2,NULL,NULL,NULL,NULL,100,0,0),
        (10,NULL,1,NULL,NULL,NULL,400,0,0),
        (10,NULL,NULL,1,NULL,NULL,75,1,0),
        (10,NULL,NULL,NULL,1,NULL,75,0,1),
        (11,NULL,NULL,2,NULL,NULL,99.90,0,0),
        (13,NULL,NULL,NULL,2,NULL,100,0,0),
        (23,NULL,NULL,NULL,NULL,1,2000,0,0);
    INSERT INTO yookassa_refund_totals VALUES ('a',50.01),('d',10.50),('f',149);");

$filters = ['date_from' => '2026-12-01', 'date_to' => '2026-12-02'];
$analytics = new AiTrafficAnalytics($db);
$db->exec('PRAGMA query_only=ON');
$report = $analytics->report($filters);
aiCheck($report['all_visits'] === 5 && $report['totals']['visits'] === 4, 'Границы по Москве, боты и сохранённая UTM');
aiCheck($report['totals']['orders'] === 10 && $report['totals']['paid'] === 5, 'Число заказов без дублей и полных возвратов');
aiCheck($report['totals']['revenue'] === 313844 && $report['totals']['converted'] === 4, 'Выручка после возвратов и визиты с оплатами');
aiCheck($report['days']['2026-12-01']['visits'] === 2 && $report['days']['2026-12-01']['paid'] === 3, 'Поздние оплаты в первом дне');
aiCheck($report['pages']['/blog/post/']['visits'] === 2 && !str_contains(json_encode($report), 'secret'), 'Удалены метки, фрагменты и токены');
aiCheck($report['services']['alice']['revenue'] === 8950 && $report['services']['alice']['paid'] === 1, 'Полный и частичный возвраты');
aiCheck($report['services']['chatgpt']['converted'] === 2 && $report['services']['chatgpt']['paid'] === 3, 'Несколько оплат в визите');
aiCheck($report['services']['deepseek']['revenue'] === 200000, 'Учитываем отражённый в заказах курс');
foreach (['services', 'days', 'pages'] as $section) {
    foreach ($report['totals'] as $key => $value) {
        aiCheck(array_sum(array_column($report[$section], $key)) === $value, 'Сверка итогов ' . $section . ' ' . $key);
    }
}
foreach (['competitions' => 15001, 'olympiads' => 30003, 'publications' => 9990, 'webinars' => 8950,
    'subscriptions' => 49900, 'courses' => 200000, 'other' => 0] as $type => $cents) {
    $part = $analytics->report($filters + ['product_type' => $type]);
    aiCheck($part['totals']['visits'] === 4 && $part['totals']['revenue'] === $cents, 'Разбивка на направления ' . $type);
}
$selected = $analytics->report($filters + ['service' => 'chatgpt', 'product_type' => 'competitions']);
aiCheck($selected['totals']['visits'] === 2 && $selected['totals']['orders'] === 1 && $selected['all_visits'] === 5, 'Два фильтра вместе');
$empty = $analytics->report($filters + ['service' => 'copilot']);
aiCheck($empty['totals']['visits'] === 0 && count($empty['days']) === 2 && !$empty['pages'], 'Пустая выборка');
$db->exec("PRAGMA query_only=OFF;
    WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM n WHERE i < 2042)
    INSERT INTO visits SELECT i+10, '2026-12-01 20:59:59', '/', 'https://claude.ai/', NULL, NULL, 0 FROM n;");
$report = $analytics->report($filters);
aiCheck($report['totals']['visits'] === 2046 && $report['totals']['revenue'] === 313844, 'Пакетная выборка визитов с совпадающими датами');
echo "Переходы из ИИ — пройдено проверок: $count\n";
