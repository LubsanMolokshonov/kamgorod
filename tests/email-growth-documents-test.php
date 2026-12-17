<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/../classes/EmailGrowthDocuments.php';

// Подменяем только обработчики отдельных гипотез. Ни БД проекта, ни почта не нужны.
abstract class DocumentModuleFixture
{
    public static array $calls = [];
    public static ?string $fail = null;
    public static array $skip = [];
    public static bool $waiting = false;

    public static function onPaid(PDO $pdo, int $userId, int $orderId): void
    {
        if (static::class === self::$fail) throw new RuntimeException('Искусственный сбой назначения');
        self::$calls[] = [static::class, $userId, $orderId];
    }

    public static function render(PDO $pdo, int $userId, string $surface, ?int $orderId, bool &$waiting = false): string
    {
        if (static::class === self::$fail) throw new RuntimeException('Искусственный сбой блока');
        if (in_array(static::class, self::$skip, true)) return '';
        if (static::class === EmailGrowthH07::class && self::$waiting) {
            $waiting = true;
            return 'watcher';
        }
        return implode('/', [static::class, $userId, $surface, $orderId ?? 0]);
    }
}
class EmailGrowthH05 extends DocumentModuleFixture {}
class EmailGrowthH07 extends DocumentModuleFixture {}
class EmailGrowthH13 extends DocumentModuleFixture {}
class EmailGrowthH16 extends DocumentModuleFixture {}
class EmailGrowthH18 extends DocumentModuleFixture {}

function expectDocumentGrowth(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$db = new class extends PDO { public function __construct() {} };
$paid = ['id'=>53, 'user_id'=>9, 'payment_status'=>'succeeded', 'final_amount'=>199,
         'items'=>[['price'=>199, 'certificate_id'=>37]]];
foreach (['', '5,7', '5,13', '7,16', '13,18', '22', '8', '5,0'] as $setting) {
    $_ENV['EMAIL_GROWTH_EXPERIMENTS'] = $setting;
    EmailGrowthDocuments::onPaid($db, $paid, $paid['items']);
    expectDocumentGrowth(EmailGrowthDocuments::cabinet($db, 9) === '', "Лишний блок для $setting");
    expectDocumentGrowth(EmailGrowthDocuments::success($db, 9, $paid) === '', "Лишний показ для $setting");
}
expectDocumentGrowth(!DocumentModuleFixture::$calls, 'Назначение при выключенном варианте');
foreach ([5,7,13,16,18] as $n) {
    $_ENV['EMAIL_GROWTH_EXPERIMENTS'] = "3,$n";
    $module = sprintf('EmailGrowthH%02d', $n);
    expectDocumentGrowth(EmailGrowthDocuments::cabinet($db, null) === '', 'Гостевой доступ к кабинету');
    expectDocumentGrowth(EmailGrowthDocuments::cabinet($db, 9) === "$module/9/cabinet/0", 'Кабинет');
    expectDocumentGrowth(EmailGrowthDocuments::success($db, 9, $paid) === "$module/9/success/53", 'Свой чек');
    expectDocumentGrowth(EmailGrowthDocuments::success($db, null, $paid) === '', 'Гостевой чек');
    expectDocumentGrowth(EmailGrowthDocuments::success($db, 8, $paid) === '', 'Чужой чек');
    foreach (['refunded','pending','processing','failed','canceled'] as $status) {
        expectDocumentGrowth(EmailGrowthDocuments::success($db, 9, ['payment_status'=>$status] + $paid) === '', $status);
    }
    foreach ([
        ['final_amount'=>0], ['items'=>[]], ['items'=>[['course_enrollment_id'=>1,'price'=>200]]],
        ['items'=>[['registration_id'=>1,'price'=>200,'is_free_promotion'=>1]]],
        ['items'=>[['registration_id'=>1,'price'=>200,'covered_by_subscription'=>1]]],
        ['items'=>[['registration_id'=>1,'price'=>0]]],
    ] as $override) {
        $check = $override + $paid;
        EmailGrowthDocuments::onPaid($db, $check, $check['items']);
        expectDocumentGrowth(EmailGrowthDocuments::success($db, 9, $check) === '', 'Нет платного документа');
    }
    foreach (['registration_id','olympiad_registration_id','certificate_id','webinar_certificate_id'] as $field) {
        EmailGrowthDocuments::onPaid($db, $paid, [[$field=>1,'price'=>199]]);
    }
    $expected = in_array($n, [5,7], true) ? array_fill(0,4,[$module,9,53]) : [];
    expectDocumentGrowth(DocumentModuleFixture::$calls === $expected, 'Маршрут назначения при покупке');
    DocumentModuleFixture::$calls = [];
}
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = 'all';
EmailGrowthDocuments::onPaid($db, $paid, $paid['items']);
expectDocumentGrowth(DocumentModuleFixture::$calls === [['EmailGrowthH05',9,53],['EmailGrowthH07',9,53]], 'Оба назначения');
DocumentModuleFixture::$calls = [];
DocumentModuleFixture::$fail = EmailGrowthH05::class;
EmailGrowthDocuments::onPaid($db, $paid, $paid['items']);
expectDocumentGrowth(DocumentModuleFixture::$calls === [['EmailGrowthH07',9,53]], 'Сбой H05 помешал H07');
DocumentModuleFixture::$fail = null;
expectDocumentGrowth(EmailGrowthDocuments::cabinet($db, 9) === 'EmailGrowthH07/9/cabinet/0', 'Активная выдача');
DocumentModuleFixture::$waiting = true;
foreach ([16,5,18,13] as $n) {
    $module = sprintf('EmailGrowthH%02d', $n);
    expectDocumentGrowth(EmailGrowthDocuments::cabinet($db, 9) === "$module/9/cabinet/0",
        "Один видимый блок без наблюдателя H07 при $module");
    DocumentModuleFixture::$skip[] = $module;
}
expectDocumentGrowth(EmailGrowthDocuments::cabinet($db, 9) === 'watcher', 'Пустое место ждёт скачивания');
$_SERVER['HTTP_SEC_PURPOSE'] = 'prefetch';
expectDocumentGrowth(EmailGrowthDocuments::cabinet($db, 9) === '', 'Предзагрузка кабинета');
unset($_SERVER['HTTP_SEC_PURPOSE']);
DocumentModuleFixture::$fail = EmailGrowthH07::class;
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '7';
EmailGrowthDocuments::onPaid($db, $paid, $paid['items']);
expectDocumentGrowth(EmailGrowthDocuments::success($db, 9, $paid) === '', 'Ошибка рекомендации блокирует покупку');
echo "OK — пять модулей, доступ, назначение и отказоустойчивость\n";
