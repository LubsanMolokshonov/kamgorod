<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

define('BASE_PATH', dirname(__DIR__));
define('SITE_URL', 'https://example.invalid');
require_once BASE_PATH . '/classes/EmailGrowthH08.php';
require_once BASE_PATH . '/classes/EmailTracker.php';
require_once BASE_PATH . '/includes/email-simplify.php';

function checkH08(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE course_enrollments (id INTEGER PRIMARY KEY, user_id INTEGER, email, status, bitrix_stage);
    INSERT INTO course_enrollments VALUES (51, 7, 'user@example.invalid', 'new', 'C108:UC_DLXNLQ');
    CREATE TABLE users (id INTEGER PRIMARY KEY, email);
    INSERT INTO users VALUES (7, 'user@example.invalid');
    CREATE TABLE orders (id INTEGER PRIMARY KEY, payment_status);
    CREATE TABLE order_items (course_enrollment_id INTEGER, order_id INTEGER);
    INSERT INTO order_items VALUES (51, 4);
    INSERT INTO orders VALUES (4, 'pending');
    CREATE TABLE email_growth_assignments (hypothesis INTEGER, user_id INTEGER, variant, entity_id INTEGER,
        assigned_at, PRIMARY KEY (hypothesis, user_id));
    CREATE TABLE email_growth_events (hypothesis, user_id, event_name, entity_id, occurred_at);
    CREATE TABLE course_email_log (id INTEGER, enrollment_id INTEGER, user_id INTEGER, email, status);
    CREATE TABLE email_events (chain_log_table, chain_log_id INTEGER, user_id INTEGER, recipient_email, email_type,
        touchpoint_code, delivery_status, message_id, sent_at);
    CREATE TABLE support_alerts (id INTEGER, source, user_email, source_message_id);
    CREATE TABLE inbound_email_log (alert_id INTEGER, message_id, in_reply_to, from_email, classification, processed_at);
    CREATE TABLE alert_messages (alert_id INTEGER, in_reply_to, to_email, direction, sent_by_admin_id INTEGER,
        message_id, created_at);");

$email = [
    'touchpoint_code' => 'course_enroll_15min', 'email_template' => 'course_enroll_15min',
    'status' => 'pending', 'delay_minutes' => 15, 'user_id' => 7, 'enrollment_id' => 51,
    'email' => 'user@example.invalid', 'course_program_type' => 'kpk',
];
$data = [
    'user_id' => 7, 'user_name' => '<Тест>', 'user_email' => $email['email'], '_sender_name' => 'Анна',
    'course_title' => 'Курс «А & Б» <script>', 'site_url' => SITE_URL,
    'payment_url' => SITE_URL . '/m/test/courses?utm_source=email&utm_campaign=course_chain&utm_medium=trigger&utm_content=delay_15',
    'unsubscribe_url' => SITE_URL . '/pages/unsubscribe.php?token=test',
    'footer_reason' => 'Вы получили это письмо, потому что подали заявку на курс на портале fgos.pro',
];
$prepare = static fn(array $overrides = [], array $fields = []): array =>
    EmailGrowthH08::prepare($pdo, $overrides + $email, $fields + $data, 'Исходная тема');
$count = static fn(): int => (int)$pdo->query('SELECT COUNT(*) FROM email_growth_assignments')->fetchColumn();

foreach (['', '12', '8,1'] as $flags) {
    $_ENV['EMAIL_GROWTH_EXPERIMENTS'] = $flags;
    checkH08($prepare() === [], 'Отключение или конфликт гипотез');
}
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '8';
foreach ([
    ['dry_run' => true], ['preview' => true], ['status' => 'sent'], ['bitrix_only' => 1], ['email_template' => 'course_enroll_1h'],
    ['touchpoint_code' => 'course_enroll_welcome'], ['enrollment_id' => 52], ['user_id' => 0],
] as $invalid) {
    checkH08($prepare($invalid) === [], 'Неподходящее письмо');
}
checkH08($prepare(['user_id' => 9], ['user_id' => 9]) === [], 'Чужая заявка');
checkH08($prepare([], ['unsubscribe_url' => '']) === [], 'Нет отписки');
checkH08($prepare(['email' => 'other@example.invalid']) === [], 'Адрес в очереди устарел');
$pdo->exec("UPDATE users SET email = 'new@example.invalid'");
checkH08($prepare() === [], 'Адрес владельца кабинета изменился');
$pdo->exec("UPDATE users SET email = 'user@example.invalid'");
foreach (['paid', 'cancelled', 'contacted', 'enrolled', 'installment_requested'] as $status) {
    $pdo->prepare('UPDATE course_enrollments SET status = ?')->execute([$status]);
    checkH08($prepare() === [], "Статус заявки $status");
}
$pdo->exec("UPDATE course_enrollments SET status = 'new'");
foreach (['succeeded', 'refunded', 'processing'] as $payment) {
    $pdo->prepare('UPDATE orders SET payment_status = ?')->execute([$payment]);
    checkH08($prepare() === [], "Статус платежа $payment");
}
checkH08($count() === 0, 'Лишнее назначение');
$pdo->exec("UPDATE orders SET payment_status = 'pending';
    CREATE TRIGGER no_assignment BEFORE INSERT ON email_growth_assignments BEGIN SELECT RAISE(IGNORE); END;");
checkH08($prepare() === [] && $count() === 0, 'Нет назначения, сохранён исходный путь');
$pdo->exec('DROP TRIGGER no_assignment');
$prepare();
$assignment = $pdo->query('SELECT hypothesis, user_id, entity_id FROM email_growth_assignments')->fetch(PDO::FETCH_NUM);
checkH08($assignment === [8, 7, 51], 'Идентификаторы назначения');
$pdo->exec("UPDATE email_growth_assignments SET variant = 'A'");
checkH08($prepare() === [], 'Контроль');
$pdo->exec("UPDATE email_growth_assignments SET variant = 'B'");
$changes = $prepare();
checkH08($changes['template'] === 'course_growth_h08' && $changes['subject'] === 'Что уточнить по программе?',
    'Стадия менеджера без подтверждённого диалога');

$render = static function (string $template, array $fields): string {
    extract($fields, EXTR_SKIP);
    ob_start();
    include BASE_PATH . '/includes/email-templates/' . $template . '.php';
    return ob_get_clean();
};
$html = $render($changes['template'], array_replace($data, $changes['data']));
checkH08(str_contains($html, '&lt;Тест&gt;') && str_contains($html, 'А &amp; Б» &lt;script&gt;')
    && str_contains($html, 'Анна, ФГОС-практикум'), 'Экранирование и подпись');
checkH08(!preg_match('/звон|разговор|менеджер|оплатить курс/iu', $html), 'Лишнее обещание или призыв');
foreach ([$html, emailSimplifyForYandex($html)] as $body) {
    $tracked = EmailTracker::prepareHtmlBody($body, 'testmid', $data['unsubscribe_url']);
    checkH08(str_contains($tracked, 'href="' . $data['unsubscribe_url'] . '"')
        && str_contains($tracked, '/m/test/courses?') && str_contains($tracked, 'utm_campaign=course-enroll-15min')
        && str_contains($tracked, 'utm_content=delay_15') && str_contains($tracked, 'mid=testmid'), 'Ссылки и отписка');
    preg_match_all('~href="(mailto:[^"]+)">([^<]+)</a>~u', $tracked, $links);
    checkH08($links[2] === ['Сроки', 'Оплата'], 'Два варианта ответа');
    foreach ($links[1] as $idx => $href) {
        $url = html_entity_decode($href, ENT_QUOTES, 'UTF-8');
        parse_str(parse_url($url, PHP_URL_QUERY), $draft);
        checkH08(parse_url($url, PHP_URL_PATH) === CourseEmailChain::pickPersonalSender($email['email'])['reply_to']
            && str_starts_with($draft['subject'], $links[2][$idx]) && str_ends_with($draft['subject'], '№51')
            && !empty($draft['body']) && !str_contains($url, $email['email']), 'Черновик ответа');
    }
}

if (is_file(BASE_PATH . '/classes/CourseGrowthMessages.php')) {
    require_once BASE_PATH . '/classes/CourseGrowthMessages.php';
    $result = CourseGrowthMessages::prepare($pdo, $email, $data, 'Исходная тема', $render);
    checkH08($result['hypothesis'] === 8 && $result['html'] === $html && $result['subject'] === $changes['subject'],
        'Вызов общим обработчиком');
}

$pdo->exec("INSERT INTO course_email_log VALUES (10, 51, 7, 'user@example.invalid', 'sent');
    INSERT INTO email_events VALUES ('course_email_log', 10, 7, 'user@example.invalid', 'course',
        'course_enroll_welcome', 'sent', 'welcome', '12:00');
    INSERT INTO support_alerts VALUES (9, 'email', 'user@example.invalid', '<question>');
    INSERT INTO inbound_email_log VALUES (9, '<question>', '<welcome@example.invalid>', 'user@example.invalid', 'alert_new', '12:03');");
checkH08($prepare() === $changes, 'Одно входящее письмо не подтверждает диалог');
$pdo->exec("INSERT INTO alert_messages VALUES (9, '<question>', 'user@example.invalid', 'outbound', NULL, '<answer>', '12:05')");
checkH08($prepare() === $changes, 'Ответ без подтверждённого сотрудника');
$pdo->exec('UPDATE alert_messages SET sent_by_admin_id = 4');
checkH08($prepare() === ['skip' => true], 'Ответ сотрудника по этой заявке');
foreach ([
    "UPDATE course_email_log SET enrollment_id = 99",
    "UPDATE inbound_email_log SET in_reply_to = '<other@example.invalid>'",
    "UPDATE alert_messages SET in_reply_to = '<other>'",
    "UPDATE alert_messages SET to_email = 'other@example.invalid'",
    "UPDATE alert_messages SET created_at = '11:59'",
] as $other) {
    $pdo->beginTransaction();
    $pdo->exec($other);
    checkH08($prepare() === $changes, 'Нет надёжной связи с заявкой');
    $pdo->rollBack();
}
$pdo->exec("UPDATE email_growth_assignments SET variant = 'A'");
checkH08($prepare() === [], 'Контроль после переписки');
checkH08($count() === 1 && !$pdo->query('SELECT COUNT(*) FROM email_growth_events')->fetchColumn(),
    'Подготовка не создаёт дубли или события');
echo "OK — H08, выбор группы, фильтры, переписка, рендер, черновики ответов, кабинет и отписка\n";
