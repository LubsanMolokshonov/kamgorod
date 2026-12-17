<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

// Конфигурация портала и транспорт не запускаются. Все ссылки и таблицы одноразовые.
define('BASE_PATH', dirname(__DIR__));
define('SITE_URL', 'https://courses.example.test');
define('MAGIC_LINK_SECRET', bin2hex(random_bytes(32)));
require_once BASE_PATH . '/classes/EmailGrowthH12.php';
require_once BASE_PATH . '/classes/CourseEmailChain.php';
require_once BASE_PATH . '/classes/CourseGrowthMessages.php';

function h12Check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$chain = new CourseEmailChain($pdo);
$render = (new ReflectionMethod($chain, 'renderTemplate'))->getClosure($chain);
$email = [
    'id' => 81, 'course_id' => 19, 'user_id' => '34', 'enrollment_id' => '72', 'email' => 'teacher@example.test',
    'touchpoint_code' => 'course_enroll_24h', 'email_template' => 'course_enroll_24h',
    'status' => 'pending', 'delay_minutes' => '1440', 'bitrix_only' => 0,
];
$utm = ['utm_source' => 'email', 'utm_medium' => 'trigger', 'utm_campaign' => 'course_chain'];
$target = '/kabinet/?tab=courses';
$discountTarget = $target . '&discount_token=' . CourseEmailChain::generateDiscountToken(72);
$data = [
    'site_url' => SITE_URL, 'user_id' => 34, 'user_email' => $email['email'],
    'user_name' => 'Имя <b>тест</b>', '_sender_name' => 'Родион',
    'course_title' => 'Язык & речь <i>тест</i>', 'course_hours' => 72,
    'document_label' => 'Удостоверение', 'course_price' => 2500, 'discount_price' => 2250,
    'discount_url' => generateMagicUrl(34, $discountTarget, 7, $utm + ['utm_content' => 'discount_1440']),
    'payment_url' => generateMagicUrl(34, $target, 7, $utm + ['utm_content' => 'delay_1440']),
    'unsubscribe_url' => SITE_URL . '/pages/unsubscribe.php?token=test',
    'footer_reason' => 'Вы получили это письмо, потому что подали заявку на курс на портале fgos.pro',
];
$subject = 'Тема контрольного письма';
$prepare = static fn(array $mail = [], array $fields = []) =>
    EmailGrowthH12::prepare($pdo, $mail + $email, $fields + $data, $subject);

unset($_ENV['EMAIL_GROWTH_EXPERIMENTS']);
h12Check($prepare() === [], 'H12 включена по умолчанию');
foreach (['11', '12,1'] as $flags) {
    $_ENV['EMAIL_GROWTH_EXPERIMENTS'] = $flags;
    h12Check($prepare() === [], 'Неверное включение H12');
}
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '12';
foreach ([
    ['dry_run' => true], ['preview' => true], ['user_id' => 0], ['enrollment_id' => 0], ['status' => 'sent'],
    ['bitrix_only' => 1], ['touchpoint_code' => 'course_enroll_2d'], ['delay_minutes' => 2880],
    ['email_template' => 'course_enroll_1h'],
] as $invalid) {
    h12Check($prepare($invalid) === [], 'Лишнее включение в эксперимент');
}
foreach ([
    ['user_id' => 35], ['course_title' => ' '], ['unsubscribe_url' => ''],
    ['discount_url' => null, 'payment_url' => ''], ['discount_url' => 'https://other.example.test/'],
] as $invalid) {
    h12Check($prepare([], $invalid) === [], 'Ошибочные данные шаблона');
}

$pdo->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT);
    CREATE TABLE course_email_log (id INTEGER PRIMARY KEY, enrollment_id INTEGER, user_id INTEGER, email TEXT, status TEXT);
    CREATE TABLE course_enrollments (id INTEGER PRIMARY KEY, course_id INTEGER, user_id INTEGER, email TEXT, status TEXT);
    CREATE TABLE orders (id INTEGER PRIMARY KEY, payment_status TEXT);
    CREATE TABLE order_items (order_id INTEGER, course_enrollment_id INTEGER);
    CREATE TABLE email_growth_assignments (hypothesis INTEGER, user_id INTEGER, variant TEXT,
        entity_id INTEGER, assigned_at TEXT, PRIMARY KEY (hypothesis, user_id));
    CREATE TABLE email_growth_events (hypothesis INTEGER, user_id INTEGER, event_name TEXT,
        entity_id INTEGER, occurred_at TEXT);
    INSERT INTO users VALUES (34, 'teacher@example.test');
    INSERT INTO course_email_log VALUES (81, 72, 34, 'teacher@example.test', 'pending');
    INSERT INTO course_enrollments VALUES (72, 19, 34, 'teacher@example.test', 'new');
    INSERT INTO order_items VALUES (99, 72);
    INSERT INTO orders VALUES (99, 'failed')");
$skip = ['skip' => true];
h12Check($prepare(['email' => 'old@example.test']) === $skip, 'Устаревший адрес очереди');
foreach ([
    "UPDATE users SET email = 'other@example.test'", "UPDATE course_enrollments SET user_id = 35",
    "UPDATE course_email_log SET user_id = 35", "UPDATE course_enrollments SET course_id = 20",
    "UPDATE course_enrollments SET status = 'paid'", "UPDATE course_enrollments SET status = 'cancelled'",
    "UPDATE course_enrollments SET status = 'installment_requested'",
    "UPDATE orders SET payment_status = 'succeeded'", "UPDATE orders SET payment_status = 'processing'",
    "UPDATE orders SET payment_status = 'refunded'",
] as $change) {
    $pdo->beginTransaction();
    $pdo->exec($change);
    h12Check($prepare() === $skip, 'Не остановлено письмо после изменения заявки или оплаты');
    $pdo->rollBack();
}
h12Check(!$pdo->query('SELECT COUNT(*) FROM email_growth_assignments')->fetchColumn(), 'Раннее назначение');

// Назначение не сохранилось. Реальный variant вернёт null.
$pdo->exec('CREATE TRIGGER no_assignment BEFORE INSERT ON email_growth_assignments BEGIN SELECT RAISE(IGNORE); END');
h12Check($prepare() === [], 'Письмо изменилось при null');
$pdo->exec('DROP TRIGGER no_assignment');
$prepare();
$assignment = $pdo->query('SELECT hypothesis, user_id, entity_id FROM email_growth_assignments')->fetch(PDO::FETCH_NUM);
h12Check($assignment === [12, 34, 72], 'Неверные ключи назначения');

$pdo->exec("UPDATE email_growth_assignments SET variant = 'A'");
h12Check($prepare() === [], 'Изменён контроль');
$control = CourseGrowthMessages::prepare($pdo, $email, $data, $subject, $render);
h12Check($control === ['hypothesis' => 12], 'Подменены тема или шаблон контроля');
$htmlA = $render($email['email_template'], $data);
h12Check(str_contains($htmlA, '2 250 ₽'), 'Контроль потерял предложение');

$pdo->exec("UPDATE email_growth_assignments SET variant = 'B'");
$changes = $prepare();
h12Check($changes['template'] === 'course_growth_h12' && str_contains($changes['subject'], 'График')
    && !preg_match('/[{}\r\n]/', $changes['subject']), 'Неверные шаблон или тема B');
$html = $render($changes['template'], array_replace($data, $changes['data']));
$message = CourseGrowthMessages::prepare($pdo, $email, $data, $subject, $render);
h12Check($message['html'] === $html && $message['subject'] === $changes['subject'], 'Ошибка общего вызова H12');
h12Check(str_contains($html, 'Имя &lt;b&gt;тест&lt;/b&gt;') && str_contains($html, 'Язык &amp; речь &lt;i&gt;')
    && str_contains($html, 'Родион, ФГОС-практикум'), 'Экранирование или подпись');
$text = strip_tags($html);
h12Check(substr_count($text, '?') === 1 && str_contains($text, 'ответьте на это письмо')
    && str_contains($text, 'к какой дате') && str_contains($text, 'список документов'), 'Вопрос и ответ');
h12Check(!preg_match('/скидк|часов|48|%|₽/ui', strip_tags(preg_replace('~<head>.*?</head>~s', '', $html))),
    'Необоснованное обещание цены или срока');

// Обычный и упрощённый HTML проходят только чистое преобразование ссылок.
foreach ([$html, emailSimplifyForYandex($html)] as $body) {
    $tracked = EmailTracker::prepareHtmlBody($body, 'test-mid', $data['unsubscribe_url']);
    $dom = new DOMDocument();
    $dom->loadHTML($tracked, LIBXML_NONET);
    $links = $dom->getElementsByTagName('a');
    h12Check($links->length === 2 && $links[1]->getAttribute('href') === $data['unsubscribe_url'], 'Отписка');
    $link = $links[0]->getAttribute('href');
    h12Check(parse_url($link, PHP_URL_PATH) === parse_url($data['discount_url'], PHP_URL_PATH), 'Ссылка на заявку');
    parse_str(parse_url($link, PHP_URL_QUERY), $params);
    h12Check($params == ['utm_source' => 'email', 'utm_medium' => 'chain', 'utm_campaign' => 'course-enroll-24h',
        'utm_content' => 'discount_1440', 'mid' => 'test-mid'], 'Метки перехода');
}
$fallback = $prepare([], ['discount_url' => null, 'discount_price' => null]);
h12Check(parse_url($fallback['data']['application_url'], PHP_URL_PATH) === parse_url($data['payment_url'], PHP_URL_PATH),
    'Без скидки нужна ссылка на кабинет');
define('EMAIL_SENDING_ENABLED', false);
h12Check($prepare() === [], 'Выключатель отправки проигнорирован');
h12Check(!$pdo->query('SELECT COUNT(*) FROM email_growth_events')->fetchColumn(), 'Рендер записал событие');
echo "OK H12 — контроль, вариант B, пропуски, ссылки и отписка\n";
