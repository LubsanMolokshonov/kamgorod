<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

// Настоящие очередь, рендер и назначение групп. Вместо получателя и CRM — локальные заглушки.
define('BASE_PATH', sys_get_temp_dir() . '/course-growth-' . bin2hex(random_bytes(8)));
define('SITE_URL', 'https://example.invalid');
define('MAGIC_LINK_SECRET', bin2hex(random_bytes(32)));
define('CHAIN_MIN_INTERVAL_MINUTES', 1);
define('CHAIN_DAILY_CAP_PER_RECIPIENT', 3);

function checkGrowth(bool $ok, string $test): void {
    if (!$ok) throw new RuntimeException($test);
}
function recipientRecentlyEmailed(): bool { return false; }
function recipientReachedDailyCap(): bool { return false; }

final class EmailDispatcher {
    public static array $calls = [];
    public static bool $fail = false;
    public static bool $ok = true;
    public static function send(array $message): array {
        self::$calls[] = $message;
        if (self::$fail) throw new RuntimeException('Сбой провайдера');
        return ['ok' => self::$ok];
    }
}
final class Bitrix24Integration {
    public static int $moves = 0;
    public function isConfigured(): bool { return true; }
    public function moveDeal(): void { self::$moves++; }
}

abstract class CourseGrowthHandlerFixture {
    public static string $mode = '';
    public static function prepare(PDO $pdo, array $email, array $data, string $subject): array {
        $nn = substr(static::class, -2);
        $group = EmailGrowthExperiment::variant($pdo, (int)$nn, (int)$email['user_id'], (int)$email['enrollment_id']);
        // Между выборкой очереди и отправкой могло измениться состояние записи.
        if (self::$mode === 'cancel') $pdo->exec("UPDATE course_enrollments SET status='cancelled'");
        if (self::$mode === 'address') $pdo->exec("UPDATE users SET email='new@example.invalid'");
        if (self::$mode === 'handled') $pdo->exec("UPDATE course_email_log SET status='sent'");
        if ($group !== 'B') return [];
        return match (self::$mode) {
            'empty' => [],
            'skip' => ['skip' => true],
            'error' => throw new RuntimeException('Сбой обработчика'),
            'invalid' => ['template' => 'course_growth_h12', 'subject' => 'Недопустимая подмена'],
            default => [
                'template' => "course_growth_h$nn", 'subject' => "H$nn $subject",
                'data' => ['extra' => 'Дополнение', 'templatePath' => 'bad', 'unsubscribe_url' => 'bad'],
            ],
        };
    }
}
final class EmailGrowthH01 extends CourseGrowthHandlerFixture {}
final class EmailGrowthH02 extends CourseGrowthHandlerFixture {}
final class EmailGrowthH08 extends CourseGrowthHandlerFixture {}
final class EmailGrowthH12 extends CourseGrowthHandlerFixture {}

mkdir(BASE_PATH, 0700);
register_shutdown_function(static function (): void {
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(BASE_PATH, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($files as $item) {
        if ($item->isDir()) rmdir($item->getPathname());
        else unlink($item->getPathname());
    }
    rmdir(BASE_PATH);
});
mkdir(BASE_PATH . '/classes');
mkdir(BASE_PATH . '/includes/email-templates', 0700, true);
ini_set('error_log', BASE_PATH . '/expected-errors.log');
foreach (['CourseEmailChain', 'CourseGrowthMessages', 'EmailGrowthExperiment', 'Database'] as $name) {
    copy(__DIR__ . "/../classes/$name.php", BASE_PATH . "/classes/$name.php");
}
copy(__DIR__ . '/../includes/magic-link-helper.php', BASE_PATH . '/includes/magic-link-helper.php');
foreach (['classes/EmailDispatcher', 'classes/Bitrix24Integration', 'includes/email-helper'] as $stub) {
    touch(BASE_PATH . "/$stub.php");
}
require BASE_PATH . '/classes/CourseEmailChain.php';
$templates = BASE_PATH . '/includes/email-templates';
file_put_contents("$templates/original.php", 'Штатное письмо');
foreach (['01','02','08','12'] as $nn) {
    touch(BASE_PATH . "/classes/EmailGrowthH$nn.php");
    file_put_contents("$templates/course_growth_h$nn.php", $nn . ' <?= $extra ?> <?= $unsubscribe_url ?>');
}

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec("CREATE TABLE courses(id, title, price, hours, program_type, slug);
    INSERT INTO courses VALUES(1, 'Название', 500, 48, 'pp', 'course');
    CREATE TABLE users(id INTEGER PRIMARY KEY, email);
    INSERT INTO users VALUES(17,'user@example.invalid');
    CREATE TABLE orders(id INTEGER PRIMARY KEY, payment_status);
    CREATE TABLE order_items(order_id INTEGER, course_enrollment_id INTEGER);
    INSERT INTO order_items VALUES(1,42);
    CREATE TABLE course_enrollments(id INTEGER PRIMARY KEY, course_id INTEGER, full_name, user_id INTEGER, ab_variant,
        course_title_snapshot, status, bitrix_lead_id, bitrix_stage, email);
    INSERT INTO course_enrollments VALUES(42,1,'Тест',17,'A','','new',1,NULL,'user@example.invalid');
    CREATE TABLE course_email_touchpoints(id, email_subject, email_template, code, delay_minutes,
        bitrix_stage_id, bitrix_only);
    INSERT INTO course_email_touchpoints VALUES(1, 'Заявка {course_title}', 'original', '', 0, 'next', 0);
    CREATE TABLE course_email_log(id INTEGER PRIMARY KEY, enrollment_id, touchpoint_id, email, status, scheduled_at,
        attempts INTEGER, sent_at, error_message, user_id INTEGER);
    INSERT INTO course_email_log VALUES(3,42,1,'user@example.invalid','pending','2000-01-01',0,NULL,NULL,17);
    CREATE TABLE email_unsubscribes(id, email);
    CREATE TABLE email_growth_assignments(hypothesis INTEGER, user_id INTEGER, variant, entity_id, assigned_at,
        PRIMARY KEY(hypothesis,user_id));
    CREATE TABLE email_growth_events(hypothesis INTEGER, user_id INTEGER, event_name, entity_id INTEGER, occurred_at,
        PRIMARY KEY(hypothesis,user_id,event_name,entity_id));");
$chain = new CourseEmailChain($db);
$run = static function (int $id, string $code, string $type, string $group, string $mode = '') use ($db, $chain): array {
    $_ENV['EMAIL_GROWTH_EXPERIMENTS'] = (string)$id;
    EmailDispatcher::$calls = [];
    Bitrix24Integration::$moves = 0;
    CourseGrowthHandlerFixture::$mode = $mode;
    $db->exec("UPDATE course_email_log SET status='pending', attempts=0, sent_at=NULL;
        DELETE FROM email_growth_events; DELETE FROM email_growth_assignments;");
    $db->prepare('UPDATE course_email_touchpoints SET code=?')->execute([$code]);
    $db->prepare('UPDATE courses SET program_type=?')->execute([$type]);
    $db->prepare('INSERT INTO email_growth_assignments VALUES(?,17,?,42,NULL)')->execute([$id, $group]);
    return $chain->processPendingEmails();
};
$events = static fn() => $db->query('SELECT hypothesis,user_id,event_name,entity_id FROM email_growth_events')->fetchAll(PDO::FETCH_NUM);
$welcome = 'course_enroll_welcome';
$cases = [[1,$welcome,'pp'], [2,$welcome,'kpk'], [8,'course_enroll_15min','pp'], [12,'course_enroll_24h','kpk']];
foreach ($cases as [$id,$code,$type]) {
    foreach (['A','B'] as $group) {
        $nn = sprintf('%02d', $id);
        checkGrowth($run($id,$code,$type,$group)['sent'] === 1 && Bitrix24Integration::$moves === 1, "Отправка H$nn $group");
        $mail = EmailDispatcher::$calls[0];
        checkGrowth($mail['subject'] === ($group === 'B' ? "H$nn " : '') . 'Заявка Название', 'Тема');
        checkGrowth($mail['html'] === ($group === 'B' ? "$nn Дополнение " . $mail['unsubscribe_url'] : 'Штатное письмо'), 'Рендер и отписка');
        checkGrowth($events() === [[$id,17,'sent',42]], 'Событие после передачи провайдеру');
        foreach (['address','cancel'] as $mode) {
            $db->beginTransaction();
            checkGrowth($run($id,$code,$type,$group,$mode)['skipped'] === 1 && !EmailDispatcher::$calls
                && !Bitrix24Integration::$moves && $events() === [[$id,17,'skipped',42]], "Смена адреса или статуса H$nn $group");
            $db->rollBack();
        }
    }
}
foreach ([
    "UPDATE course_enrollments SET email='new@example.invalid'",
    'UPDATE course_email_log SET user_id=18',
    "INSERT INTO orders VALUES(1,'succeeded')",
    "INSERT INTO orders VALUES(1,'refunded')",
    "INSERT INTO orders VALUES(1,'processing')",
] as $change) {
    $db->beginTransaction();
    $db->exec($change);
    checkGrowth($run(8,'course_enroll_15min','kpk','B','empty')['skipped'] === 1 && !EmailDispatcher::$calls
        && !Bitrix24Integration::$moves && $events() === [[8,17,'skipped',42]], 'Перепроверка при пустом ответе');
    $db->rollBack();
}
$db->beginTransaction();
$db->exec('DROP TABLE orders');
checkGrowth($run(1,$welcome,'pp','A')['failed'] === 1 && !EmailDispatcher::$calls && !Bitrix24Integration::$moves
    && !$events() && $db->query('SELECT status,attempts FROM course_email_log')->fetch(PDO::FETCH_NUM) === ['pending',1],
    'Сбой проверки без отправки, повтор через очередь');
checkGrowth($run(0,$welcome,'pp','A')['sent'] === 1 && EmailDispatcher::$calls[0]['html'] === 'Штатное письмо',
    'При выключении нет дополнительных запросов');
$db->rollBack();
checkGrowth($run(1,$welcome,'pp','B','handled')['skipped'] === 1 && !EmailDispatcher::$calls && !$events()
    && $db->query('SELECT status FROM course_email_log')->fetchColumn() === 'sent', 'Не изменять завершённое задание');
$result = $run(8,'course_enroll_15min','pp','B','skip');
checkGrowth($result === ['sent'=>0,'failed'=>0,'skipped'=>1] && !EmailDispatcher::$calls && !Bitrix24Integration::$moves, 'Пропуск без отправки и CRM');
checkGrowth($db->query('SELECT status,attempts FROM course_email_log')->fetch(PDO::FETCH_NUM) === ['skipped',0]
    && $events() === [[8,17,'skipped',42]], 'Пропуск без повтора');
EmailDispatcher::$fail = true;
checkGrowth($run(1,$welcome,'pp','B')['failed'] === 1 && !$events() && !Bitrix24Integration::$moves, 'Сбой транспорта');
checkGrowth($db->query('SELECT status,attempts FROM course_email_log')->fetch(PDO::FETCH_NUM) === ['pending',1], 'Оставить в очереди');
EmailDispatcher::$fail = false;
EmailDispatcher::$ok = false;
checkGrowth($chain->processPendingEmails()['failed'] === 1 && !$events(), 'Нет подтверждения при повторной попытке');
checkGrowth($chain->processPendingEmails()['failed'] === 1 && !$events()
    && $db->query('SELECT status,attempts FROM course_email_log')->fetch(PDO::FETCH_NUM) === ['failed',3], 'Лимит попыток');
EmailDispatcher::$ok = true;
foreach ([[0,$welcome,'pp'], [1,$welcome,'kpk'], [8,'course_enroll_1h','pp'], [1,$welcome,'pp','error'], [1,$welcome,'pp','invalid']] as $case) {
    $run($case[0],$case[1],$case[2],'B',$case[3] ?? '');
    checkGrowth(EmailDispatcher::$calls[0]['html'] === 'Штатное письмо' && !$events(), 'Выключение или сбой варианта');
}
file_put_contents("$templates/course_growth_h01.php", 'Начало <?php throw new RuntimeException();');
$level = ob_get_level();
$run(1,$welcome,'pp','B');
checkGrowth(ob_get_level() === $level && EmailDispatcher::$calls[0]['html'] === 'Штатное письмо', 'Ошибка рендера');
$db->exec("INSERT INTO orders VALUES(1,'succeeded')");
checkGrowth($run(1,$welcome,'pp','B')['skipped'] === 1 && !EmailDispatcher::$calls && !Bitrix24Integration::$moves,
    'Оплата блокирует резервное письмо после сбоя шаблона');
$db->exec('DELETE FROM orders');
unlink(BASE_PATH . '/classes/EmailGrowthH02.php');
$run(2,$welcome,'kpk','B');
checkGrowth(EmailDispatcher::$calls[0]['html'] === 'Штатное письмо' && !$events(), 'Нет обработчика');
$db->exec("UPDATE course_enrollments SET status='paid'");
checkGrowth($run(8,'course_enroll_15min','kpk','B')['skipped'] === 1 && !EmailDispatcher::$calls && !$events(), 'Оплаченная заявка');
$mail = ['touchpoint_code'=>'course_enroll_15min','user_id'=>17,'enrollment_id'=>42];
foreach (['preview','dry_run','bitrix_only'] as $flag) {
    checkGrowth(CourseGrowthMessages::prepare($db, $mail + [$flag=>true], [], '', fn() => 'test') === [], $flag);
}
define('EMAIL_SENDING_ENABLED', false);
checkGrowth(CourseGrowthMessages::prepare($db, $mail, [], '', fn() => 'test') === [], 'Рассылка отключена');
echo "OK — H01/H02/H08/H12, контроль, пропуск, сбой, резервное письмо и остановка после оплаты\n";
