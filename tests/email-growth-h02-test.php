<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

// Только SQLite и локальный рендер. Не подключаем настройки сайта и почтовый транспорт.
define('BASE_PATH', dirname(__DIR__));
define('SITE_URL', 'https://example.test');
define('MAGIC_LINK_SECRET', bin2hex(random_bytes(32)));
require_once BASE_PATH . '/classes/EmailGrowthH02.php';
require_once BASE_PATH . '/classes/EmailTracker.php';
require_once BASE_PATH . '/includes/email-simplify.php';
require_once BASE_PATH . '/includes/magic-link-helper.php';
require_once BASE_PATH . '/includes/account-auth.php';

function checkH02(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException($test);
    }
}

$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->sqliteCreateFunction('NOW', static fn() => gmdate('Y-m-d H:i:s'), 0);
$pdo->exec(<<<'SQL'
    CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, has_lifetime_discount INTEGER,
        individual_cart_discount REAL, individual_course_discount REAL, utm_source, utm_medium, utm_campaign, funnel_session_id);
    CREATE TABLE account_used_magic_links (token_hash TEXT PRIMARY KEY, expires_at TEXT);
    CREATE TABLE account_remember_tokens (token_hash TEXT PRIMARY KEY, user_id INTEGER, expires_at TEXT);
    CREATE TABLE materials (user_id INTEGER, funnel_session_id TEXT);
    CREATE TABLE material_generations (user_id INTEGER, funnel_session_id TEXT);
    CREATE TABLE user_subscriptions (id INTEGER PRIMARY KEY, user_id, plan_id, status, started_at, expires_at);
    CREATE TABLE subscription_plans (id INTEGER PRIMARY KEY, slug, name, monthly_generation_tokens,
        course_discount_percent, includes_ai_bot);
    CREATE TABLE email_campaign_discounts (id, user_id, campaign_code, rate, expires_at, used_in_order_id);
    CREATE TABLE courses (id INTEGER PRIMARY KEY, title TEXT, price REAL, hours INTEGER, program_type TEXT);
    CREATE TABLE course_enrollments (id INTEGER PRIMARY KEY, user_id INTEGER, course_id INTEGER, email TEXT,
        course_title_snapshot TEXT, status TEXT, created_at TEXT, ab_variant TEXT, payment_method TEXT, bitrix_stage TEXT);
    CREATE TABLE orders (id INTEGER PRIMARY KEY, user_id INTEGER, final_amount REAL, payment_status TEXT, yookassa_payment_id TEXT);
    CREATE TABLE order_items (order_id INTEGER, course_enrollment_id INTEGER, registration_id, certificate_id,
        webinar_certificate_id, olympiad_registration_id);
    CREATE TABLE course_checkout_payments (enrollment_id INTEGER PRIMARY KEY, order_id INTEGER);
    CREATE TABLE email_growth_assignments (hypothesis INTEGER, user_id INTEGER, variant TEXT,
        entity_id INTEGER, assigned_at TEXT, PRIMARY KEY (hypothesis, user_id));
    INSERT INTO users (id, email) VALUES (1,'one@example.test'),(2,'two@example.test');
    INSERT INTO courses VALUES (7,'Новое название',5000,72,'kpk'),(8,'Второй курс',20001,36,'kpk'),(9,'ПП',15000,256,'pp');
    INSERT INTO course_enrollments VALUES
        (11,1,7,'one@example.test','Методика <А> & Б','new',NOW(),'A',NULL,NULL),
        (12,1,8,'one@example.test',NULL,'new',NOW(),'A',NULL,NULL),
        (13,1,9,'one@example.test',NULL,'new',NOW(),'A',NULL,NULL),
        (21,2,7,'two@example.test',NULL,'new',NOW(),'A',NULL,NULL);
    SQL);

$email = [
    'user_id' => 1, 'enrollment_id' => 11, 'email' => 'one@example.test', 'course_program_type' => 'kpk',
    'touchpoint_code' => 'course_enroll_welcome', 'email_template' => 'course_enroll_welcome', 'delay_minutes' => 0,
];
$data = [
    'user_name' => '<Тест>', 'user_id' => 1, 'user_email' => $email['email'], 'site_url' => SITE_URL,
    'program_label' => 'Повышение квалификации', 'document_label' => 'Удостоверение о повышении квалификации',
    'course_hours' => 72, 'course_title' => 'Методика <А> & Б', 'course_price' => 5000,
    'payment_url' => generateMagicUrl(1, '/kabinet/?tab=courses'), 'unsubscribe_url' => SITE_URL . '/unsubscribe/?t=test',
];
$prepare = static fn(array $change = []) => EmailGrowthH02::prepare($pdo, $change + $email, $data, 'Контроль');
$render = static function (string $template, array $fields): string {
    extract($fields, EXTR_SKIP);
    ob_start();
    include BASE_PATH . '/includes/email-templates/' . $template . '.php';
    return ob_get_clean();
};

unset($_ENV['EMAIL_GROWTH_EXPERIMENTS']);
checkH02($prepare() === [], 'По умолчанию выключено');
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '1';
checkH02($prepare() === [], 'Чужой номер не включает H02');
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '2';
foreach ([['dry_run' => true], ['preview' => true], ['bitrix_only' => true],
          ['course_program_type' => 'pp'], ['enrollment_id' => 13],
          ['user_id' => 0], ['enrollment_id' => '11-invalid'],
          ['touchpoint_code' => 'course_enroll_15min'], ['email_template' => 'course_payment_success']] as $change) {
    checkH02($prepare($change) === [], 'Вне аудитории');
}
checkH02($prepare(['enrollment_id' => 21]) === ['skip' => true], 'Чужая заявка');
checkH02($prepare(['email' => 'two@example.test']) === ['skip' => true], 'Адресат очереди не совпадает');
$pdo->exec("UPDATE users SET email='new@example.test' WHERE id=1");
checkH02($prepare() === ['skip' => true], 'Смена адреса владельца');
$pdo->exec("UPDATE users SET email='one@example.test' WHERE id=1");
checkH02(!$pdo->query('SELECT COUNT(*) FROM email_growth_assignments')->fetchColumn(), 'Лишнее назначение');

// Если назначение не сохранилось, API возвращает null.
$pdo->exec('CREATE TRIGGER no_assignment BEFORE INSERT ON email_growth_assignments BEGIN SELECT RAISE(IGNORE); END');
checkH02($prepare() === [], 'Нет назначения — остаётся исходное письмо');
$pdo->exec('DROP TRIGGER no_assignment');
$prepare();
$assignment = $pdo->query('SELECT * FROM email_growth_assignments')->fetch();
checkH02($assignment['hypothesis'] === 2 && $assignment['user_id'] === 1 && $assignment['entity_id'] === 11,
    'Назначение привязано к владельцу и первой заявке');

$pdo->exec("UPDATE email_growth_assignments SET variant='A'");
checkH02($prepare() === [], 'A сохраняет тему, шаблон и ссылку');
$control = $render('course_enroll_welcome', $data);
checkH02(str_contains($control, $data['payment_url']) && str_contains($control, 'Перейти к оплате'), 'Старый кабинет в A');
$pdo->exec("UPDATE email_growth_assignments SET variant='B'");
$message = $prepare();
checkH02($message['template'] === 'course_growth_h02'
    && $message['subject'] === 'Заявка на «Методика <А> & Б», 72 ч. сохранена', 'Тема B из снимка заявки');
checkH02($message['data']['amount_kopecks'] === 450000, 'Скидка первых десяти минут из CourseCheckout');
$html = $render($message['template'], array_replace($data, $message['data']));
checkH02(str_contains($html, 'Продолжить оформление за 4 500 ₽') && str_contains($html, '72 ч.')
    && str_contains($html, 'Методика &lt;А&gt; &amp; Б') && str_contains($html, '&lt;Тест&gt;')
    && !str_contains($html, $data['payment_url']), 'Сумма, часы, экранирование и замена ссылки');
if (is_file(BASE_PATH . '/classes/CourseGrowthMessages.php')) {
    require_once BASE_PATH . '/classes/CourseGrowthMessages.php';
    $routed = CourseGrowthMessages::prepare($pdo, $email, $data, 'Контроль', $render);
    checkH02($routed['hypothesis'] === 2 && $routed['subject'] === $message['subject']
        && str_contains($routed['html'], 'Продолжить оформление за 4 500 ₽')
        && str_contains($routed['html'], $data['unsubscribe_url']), 'Подключение через общую точку рендера');
}

$url = $message['data']['payment_url'];
checkH02((bool)preg_match('~^https://example\.test/m/([^/]+)/([^?]+)\?~', $url, $parts), 'Маршрут входа');
[$token, $path] = [$parts[1], base64url_decode($parts[2])];
checkH02(safeAccountReturnPath($path) === '/oplata-kursa/11/', 'Возврат к своей заявке');
parse_str(parse_url($url, PHP_URL_QUERY), $utm);
checkH02($utm['utm_campaign'] === 'course-enroll-welcome' && $utm['utm_content'] === 'delay_0', 'Атрибуция приветственного письма');
$mid = str_repeat('a', 32);
$tracked = EmailTracker::prepareHtmlBody(emailSimplifyForYandex($html), $mid, $data['unsubscribe_url']);
checkH02(str_contains($tracked, htmlspecialchars($url . '&mid=' . $mid, ENT_QUOTES, 'UTF-8'))
    && str_contains($tracked, 'href="' . $data['unsubscribe_url'] . '"'), 'Ссылка входа и отписка после обработки');
session_start();
checkH02(getCourseCheckoutAccountId($pdo) === null, 'Гость без подтверждения');
$claims = emailMagicClaims($token);
checkH02($claims['user_id'] === 1 && redeemEmailMagicToken($pdo, $token) && !redeemEmailMagicToken($pdo, $token),
    'Ссылка владельца погашается один раз');
establishVerifiedAccount($pdo, $claims['user_id']);
$checkout = new CourseCheckout($pdo);
$owner = getCourseCheckoutAccountId($pdo);
checkH02($owner === 1 && $checkout->quote(11, $owner)['amount_kopecks'] === $message['data']['amount_kopecks'],
    'После входа открывается та же сумма');
try {
    $checkout->quote(21, $owner);
    throw new RuntimeException('Подмена номера открыла чужую заявку');
} catch (DomainException $e) {
    // Проверка прав на стороне оформления.
}
session_destroy();
checkH02(!$pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn(), 'Подготовка не создаёт заказ');

$second = $prepare(['enrollment_id' => 12]);
checkH02($second['data']['course_hours'] === 36 && str_contains($second['data']['payment_url'], base64url_encode('/oplata-kursa/12/'))
    && $pdo->query('SELECT entity_id FROM email_growth_assignments')->fetchAll(PDO::FETCH_COLUMN) === [11],
    'Вторая заявка того же пользователя остаётся в B со своим адресом');
$pdo->exec("UPDATE course_enrollments SET created_at='2020-01-01 00:00:00' WHERE id=11");
checkH02($prepare()['data']['amount_kopecks'] === 500000, 'После окончания скидки применяется актуальная цена');
$pdo->exec("INSERT INTO orders VALUES (81,1,3210.05,'pending','test-payment');
    INSERT INTO order_items (order_id,course_enrollment_id) VALUES (81,11);
    INSERT INTO course_checkout_payments VALUES (11,81)");
$existing = $prepare();
checkH02(str_contains($render($existing['template'], array_replace($data, $existing['data'])), 'за 3 210,05 ₽')
    && $pdo->query('SELECT id FROM orders')->fetchAll(PDO::FETCH_COLUMN) === [81], 'Продолжение заказа без округления и дубля');
foreach (['processing', 'succeeded', 'refunded'] as $status) {
    $pdo->prepare('UPDATE orders SET payment_status=?')->execute([$status]);
    checkH02($prepare() === ['skip' => true], "Остановка при статусе заказа $status");
}
$pdo->exec("UPDATE email_growth_assignments SET variant='A'");
checkH02($prepare() === ['skip' => true], 'Возврат останавливает и контрольное письмо');
foreach (['paid', 'cancelled', 'installment_requested'] as $status) {
    $pdo->prepare('UPDATE course_enrollments SET status=? WHERE id=12')->execute([$status]);
    checkH02($prepare(['enrollment_id' => 12]) === ['skip' => true], "Остановка при статусе заявки $status");
}
echo "OK — H02, назначение, A/B, рендер, вход, права, цены, оплата и возврат\n";
