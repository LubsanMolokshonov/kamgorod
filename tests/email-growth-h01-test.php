<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

// Только SQLite в памяти и рендер. Не подключаем конфигурацию сайта и не запускаем очередь.
define('BASE_PATH', dirname(__DIR__));
define('SITE_URL', 'https://example.invalid');
define('COURSE_FIXED_DISCOUNT_PP', 10);
define('COURSE_INSTALLMENT_MIN_PRICE', 10000);
define('COURSE_INSTALLMENT_MONTHS', 8);
define('BITRIX24_COURSE_STAGE_NEW', 'TEST:NEW');
require_once BASE_PATH . '/classes/EmailGrowthH01.php';
require_once BASE_PATH . '/classes/CourseEmailChain.php';
require_once BASE_PATH . '/classes/CourseGrowthMessages.php';

$check = static function (bool $ok, string $test): void {
    if (!$ok) throw new RuntimeException($test);
};
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->sqliteCreateFunction('NOW', static fn() => gmdate('Y-m-d H:i:s'));
$pdo->exec("CREATE TABLE courses(id INTEGER PRIMARY KEY, program_type, is_active, price);
    INSERT INTO courses VALUES(7,'pp',1,20000);
    CREATE TABLE course_enrollments(id INTEGER PRIMARY KEY, user_id INTEGER, course_id INTEGER, status,
        created_at, ab_variant, bitrix_stage, bitrix_lead_id, payment_method, installment_requested_at);
    INSERT INTO course_enrollments VALUES(42,1,7,'new',NOW(),'D',NULL,NULL,NULL,NULL);
    CREATE TABLE orders(id INTEGER PRIMARY KEY, payment_status);
    CREATE TABLE order_items(order_id INTEGER, course_enrollment_id INTEGER);
    CREATE TABLE user_subscriptions(id, user_id INTEGER, plan_id, status, started_at, expires_at);
    CREATE TABLE subscription_plans(id, slug, name, monthly_generation_tokens, course_discount_percent, includes_ai_bot);
    CREATE TABLE email_growth_assignments(hypothesis INTEGER, user_id INTEGER, variant, entity_id INTEGER,
        assigned_at, PRIMARY KEY(hypothesis,user_id));
    CREATE TABLE email_growth_events(hypothesis, user_id, event_name, entity_id, occurred_at,
        PRIMARY KEY(hypothesis,user_id,event_name,entity_id));");
$email = [
    'user_id' => 1, 'enrollment_id' => 42, 'course_id' => 7, 'course_program_type' => 'pp',
    'touchpoint_code' => 'course_enroll_welcome', 'email_template' => 'course_enroll_welcome',
    'delay_minutes' => 0, 'course_price' => 20000, 'ab_variant' => 'D', 'status' => 'pending',
];
$data = [
    'user_id' => 1, 'user_name' => 'Тест <Пример>', 'course_title' => 'Педагогика & психология',
    'course_hours' => 504, 'course_price' => 18000.0, 'course_program_type' => 'pp',
    'program_label' => 'Профессиональная переподготовка', 'document_label' => 'Диплом о профессиональной переподготовке',
    'site_url' => SITE_URL, 'unsubscribe_url' => SITE_URL . '/pages/unsubscribe.php?token=test',
    'payment_url' => SITE_URL . '/m/test/target?utm_source=email&utm_campaign=course_chain&utm_content=delay_0',
    '_sender_name' => 'Тест', 'footer_reason' => 'подали заявку',
];
$subject = 'Подтверждение заявки';
$prepare = static function (array $fields = [], array $values = []) use ($pdo, &$email, &$data, $subject): array {
    return EmailGrowthH01::prepare($pdo, $fields + $email, $values + $data, $subject);
};
$chain = new CourseEmailChain($pdo);
$method = new ReflectionMethod($chain, 'renderTemplate');
$render = static fn(string $name, array $params): string => $method->invoke($chain, $name, $params);

foreach (['', '2', '1,8'] as $setting) {
    $_ENV['EMAIL_GROWTH_EXPERIMENTS'] = $setting;
    $check($prepare() === [], 'Выключение или конфликт гипотез');
}
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '1';
foreach ([
    ['course_program_type' => 'kpk'], ['touchpoint_code' => 'course_enroll_15min'],
    ['email_template' => 'course_enroll_24h'], ['delay_minutes' => 15], ['dry_run' => true],
    ['preview' => true], ['status' => 'sent'], ['user_id' => 0], ['enrollment_id' => 0], ['course_id' => 8],
] as $fields) {
    $check($prepare($fields) === [], 'Письмо вне охвата');
}
foreach ([
    'course_hours' => 0, 'course_price' => 0, 'course_title' => ' ', 'course_program_type' => 'kpk',
    'payment_url' => 'https://other.invalid/', 'unsubscribe_url' => '', 'user_id' => 2,
] as $key => $value) {
    $check($prepare([], [$key => $value]) === [], "Недостоверные данные: $key");
}
foreach ([
    "UPDATE course_enrollments SET user_id=2",
    "UPDATE course_enrollments SET created_at=datetime('now','-15 minutes')",
    "UPDATE course_enrollments SET bitrix_stage='TEST:MANAGER'",
    "UPDATE course_enrollments SET payment_method='installment'",
    "UPDATE courses SET program_type='kpk'",
    "UPDATE courses SET is_active=0",
    "UPDATE courses SET price=25000",
] as $sql) {
    $pdo->beginTransaction();
    $pdo->exec($sql);
    $check($prepare() === [], 'Отсеять изменившуюся заявку');
    $check(!$pdo->query('SELECT 1 FROM email_growth_assignments')->fetchColumn(), 'Лишнее назначение');
    $pdo->rollBack();
}
foreach (['paid', 'cancelled', 'contacted', 'enrolled', 'installment_requested'] as $status) {
    $pdo->prepare('UPDATE course_enrollments SET status=?')->execute([$status]);
    $check($prepare() === [], "Статус заявки $status");
}
$pdo->exec("UPDATE course_enrollments SET status='new', bitrix_stage='TEST:NEW', bitrix_lead_id=73;
    INSERT INTO order_items VALUES(5,42); INSERT INTO orders VALUES(5,'pending')");
foreach (['pending', 'processing', 'succeeded', 'refunded'] as $payment) {
    $pdo->prepare('UPDATE orders SET payment_status=?')->execute([$payment]);
    $check($prepare() === [], "Статус платежа $payment");
}
$check(!$pdo->query('SELECT 1 FROM email_growth_assignments')->fetchColumn(), 'Не назначать до проверки условий');
$pdo->exec("DELETE FROM order_items;
    CREATE TRIGGER ignore_assignment BEFORE INSERT ON email_growth_assignments BEGIN SELECT RAISE(IGNORE); END;");
$check($prepare() === [], 'При null сохраняется исходное письмо');
$pdo->exec('DROP TRIGGER ignore_assignment');

// Реальный API назначает группу. Подбираем обе ветки без привязки к формуле распределения.
$groups = [];
for ($id = 1; $id <= 32 && count($groups) < 2; $id++) {
    $email['user_id'] = $data['user_id'] = $id;
    $pdo->prepare('UPDATE course_enrollments SET user_id=?')->execute([$id]);
    $changes = $prepare();
    $group = EmailGrowthExperiment::assigned($pdo, 1, $id);
    $check(in_array($group, ['A', 'B'], true), 'Ожидалось назначение H01');
    $groups[$group] = $id;
    $message = CourseGrowthMessages::prepare($pdo, $email, $data, $subject, $render);
    $check(($message['hypothesis'] ?? null) === 1, 'Подключение в общей цепочке');
    if ($group === 'A') {
        $check($changes === [] && !isset($message['subject']) && !isset($message['html']), 'Не менять контроль');
        $check(str_contains($render($email['email_template'], $data), 'Перейти к оплате'), 'Действующее подтверждение');
        continue;
    }
    $check($changes['template'] === 'course_growth_h01', 'Шаблон B');
    $check($changes['subject'] === 'План обучения по программе «Педагогика & психология»', 'Тема B');
    $html = $render($changes['template'], array_replace($data, $changes['data']));
    $check($message['html'] === $html && $message['subject'] === $changes['subject'], 'Прямой и общий рендер совпадают');
}
$check(isset($groups['A'], $groups['B']), 'Проверены обе группы');
$check(!$pdo->query('SELECT 1 FROM email_growth_assignments WHERE hypothesis<>1 OR entity_id<>42')->fetchColumn(), 'ID заявки');
$date = (new DateTimeImmutable($pdo->query('SELECT created_at FROM course_enrollments')->fetchColumn(), new DateTimeZone('UTC')))
    ->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m.Y');
foreach ([$html, emailSimplifyForYandex($html)] as $body) {
    foreach ([
        "Заявка от $date принята", 'Тест &lt;Пример&gt;', 'Педагогика &amp; психология', '504 часа',
        '72 часа в месяц', 'примерно 7 мес.', 'Полная стоимость до дополнительных скидок', '18 000 ₽',
        'даты начала и окончания', 'ответьте на это письмо',
        'картой или через СБП', 'Оформить рассрочку', 'на 8 мес.', 'Решение принимает банк', 'запросите счёт',
        'Выбрать способ оплаты', 'href="' . htmlspecialchars($data['payment_url']) . '"',
        'href="' . $data['unsubscribe_url'] . '"', 'Отписаться от рассылки',
    ] as $part) {
        $check(str_contains($body, $part), "В письме отсутствует $part");
    }
    $check(!str_contains($body, '20 000') && !str_contains($body, '16 200'), 'Показывать полную цену варианта записи');
    $tracked = EmailTracker::prepareHtmlBody($body, 'test', $data['unsubscribe_url']);
    $check(str_contains($tracked, 'href="' . htmlspecialchars($data['payment_url'] . '&mid=test') . '"')
        && str_contains($tracked, 'href="' . $data['unsubscribe_url'] . '"'), 'Трекер сохраняет ссылки и UTM');
}

$email['user_id'] = $data['user_id'] = $groups['B'];
$pdo->prepare('UPDATE course_enrollments SET user_id=?')->execute([$groups['B']]);
$pdo->exec("UPDATE courses SET price=12000");
$cheaper = $prepare([], ['course_price' => 10800]);
$check(!str_contains($render($cheaper['template'], $cheaper['data'] + $data), 'рассроч'), 'Временная скидка ниже порога');
$pdo->exec("UPDATE courses SET price=20000;
    INSERT INTO subscription_plans VALUES(1,'pro','Тест',NULL,50,1)");
$pdo->prepare("INSERT INTO user_subscriptions VALUES(1,?,1,'active',NULL,NULL)")->execute([$groups['B']]);
$safe = $prepare([], ['course_title' => "Курс\r\n<тест>"]);
$check($safe['data']['installment_months'] === null, 'Порог с учётом подписки');
$check(!strpbrk($safe['subject'], "\r\n") && str_contains($render($safe['template'], $safe['data'] + $data), '&lt;тест&gt;'), 'Безопасные тема и HTML');
$check(!$pdo->query('SELECT 1 FROM email_growth_events')->fetchColumn(), 'Подготовка не регистрирует отправку или клик');
echo "OK — H01, условия входа, группы A/B, цена, рассрочка, шаблоны и ссылки\n";
