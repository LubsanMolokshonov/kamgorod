<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

// Реальные шаблон, трекер и диспетчер. Вместо сети — запись параметров в память.
define('BASE_PATH', sys_get_temp_dir() . '/fgos-h11-' . bin2hex(random_bytes(8)));
define('SITE_URL', 'https://example.invalid');
define('MAX_MANAGER_URL', 'https://example.invalid/manager');
define('MAX_MANAGER_PHONE', 'Тестовый номер');
define('MAGIC_LINK_SECRET', bin2hex(random_bytes(32)));
require_once __DIR__ . '/../classes/CourseEmailChain.php';

function checkH11(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new RuntimeException($reason);
    }
}

$client = new class extends UnisenderClient {
    public array $messages = [];
    public bool $fail = false;
    public function __construct() {}
    public function sendEmail(array $params): array
    {
        $this->messages[] = $params;
        return ['ok' => !$this->fail, 'error' => 'Тестовый отказ', 'code' => 503];
    }
};
EmailDispatcher::setClient($client);
unset($_ENV['EMAIL_GROWTH_EXPERIMENTS']);

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->sqliteCreateFunction('NOW', static fn() => gmdate('Y-m-d H:i:s'));
$db->exec("CREATE TABLE courses (id INT PRIMARY KEY, title TEXT, hours INT, program_type TEXT, slug TEXT);
    CREATE TABLE course_enrollments (id INT PRIMARY KEY, user_id INT, course_id INT, email TEXT, full_name TEXT,
        course_title_snapshot TEXT, status TEXT, payment_method TEXT, installment_monthly_amount DECIMAL);
    CREATE TABLE course_installment_quotes (enrollment_id INT PRIMARY KEY, total_amount DECIMAL, months INT);
    CREATE TABLE email_unsubscribes (id INT, email TEXT);
    CREATE TABLE email_events (message_id TEXT, email_type TEXT, touchpoint_code TEXT, chain_log_id INT,
        chain_log_table TEXT, user_id INT, recipient_email TEXT, subject TEXT, sent_at TEXT, delivery_status TEXT);
    CREATE TABLE email_growth_assignments (hypothesis INT, user_id INT, variant TEXT, entity_id INT,
        assigned_at TEXT, PRIMARY KEY (hypothesis, user_id));
    CREATE TABLE email_growth_events (hypothesis INT, user_id INT, event_name TEXT, entity_id INT,
        occurred_at TEXT, PRIMARY KEY (hypothesis, user_id, event_name, entity_id));
    INSERT INTO courses VALUES (5,'Новое название',520,'pp','program');
    INSERT INTO course_enrollments VALUES
        (41,3,5,'a@example.invalid','Тест','','installment_requested','installment',900),
        (42,1,5,'b@example.invalid','Тест <b>','Курс <X>','installment_requested','installment',1834),
        (43,1,5,'b@example.invalid','Тест','','installment_requested','installment',12000),
        (44,2,5,'c@example.invalid','Тест','','installment_requested','installment',900);
    INSERT INTO course_installment_quotes VALUES (41,10800,12),(42,11000.50,6),(43,12000,1),(44,10800,12)");

$chain = new CourseEmailChain($db);
$events = static fn() => $db->query(
    "SELECT user_id, entity_id, event_name FROM email_growth_events WHERE hypothesis = 11 ORDER BY rowid"
)->fetchAll(PDO::FETCH_NUM);
$send = static function (int $id, int $monthly, int $months, float $total) use ($chain, $client): array {
    $index = count($client->messages);
    checkH11($chain->sendInstallmentRequestedConfirmation($id, $monthly, $months, $total), 'Ошибка отправки');
    checkH11(count($client->messages) === $index + 1, 'Нужна ровно одна отправка');
    $mail = $client->messages[$index];
    $html = $mail['html'];
    checkH11(str_contains($html, 'u=' . base64url_encode(MAX_MANAGER_URL)) && str_contains($html, MAX_MANAGER_PHONE),
        'Ссылка или телефон менеджера потеряны');
    checkH11(str_contains($html, SITE_URL . '/m/') && str_contains($html, base64url_encode('/kabinet/?tab=courses'))
        && str_contains($html, 'utm_campaign=course-installment-requested'), 'Ссылка в кабинет');
    $unsubscribe = trim($mail['headers']['List-Unsubscribe'], '<>');
    checkH11(str_starts_with($unsubscribe, SITE_URL . '/pages/unsubscribe.php?token=')
        && str_contains($html, 'href="' . $unsubscribe . '"'), 'Ссылка отписки должна совпадать с заголовком');
    checkH11(substr_count($html, 'Вы получили это письмо, потому что') === 1, 'Дубль в подвале');
    checkH11($mail['from_name'] === CourseEmailChain::pickPersonalSender($mail['to_email'])['from_name']
        && !empty($mail['reply_to']), 'Отправитель и обратная связь');
    return $mail;
};

// Журнал цепочки остаётся во временной папке. Конфигурация проекта не загружается.
mkdir(BASE_PATH, 0700);
try {
    symlink(__DIR__ . '/../classes', BASE_PATH . '/classes');
    symlink(__DIR__ . '/../includes', BASE_PATH . '/includes');
    $off = $send(41, 900, 12, 10800);
    checkH11(!str_contains($off['html'], 'Предварительный график') && !$events()
        && !$db->query('SELECT COUNT(*) FROM email_growth_assignments')->fetchColumn(), 'По умолчанию выключено');

    $_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '11';
    $a = $send(41, 900, 12, 10800);
    checkH11(EmailGrowthExperiment::assigned($db, 11, 3) === 'A' && $a['subject'] === $off['subject']
        && str_contains($a['html'], 'Стоимость курса 10 800 ₽') && str_contains($a['html'], 'Около 900')
        && !str_contains($a['html'], 'Предварительный график'), 'Контрольное письмо');

    // Устаревшие аргументы не должны заменить согласованную при подаче сумму, срок и платёж.
    $b = $send(42, 900, 12, 10800);
    checkH11(EmailGrowthExperiment::assigned($db, 11, 1) === 'B' && $b['subject'] !== $a['subject'], 'Вариант B');
    foreach (['Предварительный график', 'Месяцы 1–6', 'Около 1 834 ₽ в месяц', '11 000,50 ₽ на 6 мес.',
              'округлили', 'Решение по заявке ещё не принято', 'Повторно подавать заявку не нужно',
              'Если банк одобрит', 'Курс &lt;X&gt;', 'Тест &lt;b&gt;'] as $fragment) {
        checkH11(str_contains($b['html'], $fragment), "Не найдено в B: $fragment");
    }
    foreach (['<X>', 'Новое название', '10 800', '11 004', 'Заявка на рассрочку принята', 'Подпишем договор'] as $bad) {
        checkH11(!str_contains($b['html'], $bad), "Лишнее в B: $bad");
    }
    checkH11($events() === [[3,41,'requested'], [3,41,'sent'], [1,42,'requested'], [1,42,'sent']], 'События A/B');
    $one = $send(43, 12000, 1, 12000);
    checkH11(str_contains($one['html'], 'Месяц 1') && !str_contains($one['html'], 'округлили')
        && str_contains($one['html'], '12 000 ₽ на 1 мес.'), 'Заявка того же пользователя на один месяц');
    checkH11((int)$db->query('SELECT entity_id FROM email_growth_assignments WHERE user_id = 1')->fetchColumn() === 42,
        'Должна сохраниться первая заявка');
    checkH11((int)$db->query("SELECT COUNT(*) FROM email_events WHERE email_type = 'course'
        AND touchpoint_code = 'course_installment_requested'")->fetchColumn() === 4, 'Штатный трекинг');

    $before = $events();
    foreach ([
        "UPDATE course_enrollments SET status = 'paid' WHERE id = 44",
        "UPDATE course_enrollments SET payment_method = 'online' WHERE id = 44",
        "UPDATE course_enrollments SET installment_monthly_amount = 899 WHERE id = 44",
        "UPDATE course_installment_quotes SET months = 0 WHERE enrollment_id = 44",
        "DELETE FROM course_installment_quotes WHERE enrollment_id = 44",
        "INSERT INTO email_unsubscribes VALUES (1,'c@example.invalid')",
    ] as $change) {
        $db->beginTransaction();
        $db->exec($change);
        checkH11(EmailGrowthH11::prepare($db, ['id' => 44, 'user_id' => 2]) === null
            && EmailGrowthExperiment::assigned($db, 11, 2) === null && $events() === $before, 'Лишнее назначение');
        $db->rollBack();
    }

    // У назначения нет результата. Письмо по-прежнему уходит один раз, с обычной темой.
    $db->beginTransaction();
    $db->exec("CREATE TRIGGER no_assignment BEFORE INSERT ON email_growth_assignments BEGIN SELECT RAISE(IGNORE); END");
    $fallback = $send(44, 900, 12, 10800);
    checkH11($fallback['subject'] === $off['subject'] && $events() === $before, 'Нет группы');
    $db->rollBack();

    $client->fail = true;
    checkH11(!$chain->sendInstallmentRequestedConfirmation(44, 900, 12, 10800)
        && $events() === [...$before, [2,44,'requested']], 'Отказ транспорта нельзя считать отправкой');
    $client->fail = false;
    $attempts = count($client->messages);
    $before = $events();
    $db->exec('UPDATE course_enrollments SET user_id = 4 WHERE id = 43');
    define('EMAIL_SENDING_ENABLED', false);
    checkH11(!$chain->sendInstallmentRequestedConfirmation(43, 12000, 1, 12000)
        && count($client->messages) === $attempts && $events() === $before
        && EmailGrowthExperiment::assigned($db, 11, 4) === null, 'Почта отключена');
} finally {
    foreach (['/classes', '/includes', '/logs/course-email-chain.log'] as $path) {
        if (is_link(BASE_PATH . $path) || is_file(BASE_PATH . $path)) unlink(BASE_PATH . $path);
    }
    if (is_dir(BASE_PATH . '/logs')) rmdir(BASE_PATH . '/logs');
    rmdir(BASE_PATH);
}
echo "OK: H11 — заявка на рассрочку, контроль и предварительный график\n";
