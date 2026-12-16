<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

// Изолированная БД в памяти, локальный файл, вместо API — заданный ответ. Почту не ставим в очередь.
require_once __DIR__ . '/../classes/PublicationModeration.php';
require_once __DIR__ . '/../classes/FileUploader.php';

function checkModeration(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException($test);
}

$reflection = new ReflectionClass(YandexGPTModerator::class);
$model = $reflection->newInstanceWithoutConstructor();
$parse = $reflection->getMethod('parseResponse');
foreach (['', '{}', 'true', '{"is_educational":"false","confidence":1}', '{"is_educational":true,"confidence":2}'] as $bad) {
    try {
        $parse->invoke($model, $bad);
        throw new RuntimeException('Принят ошибочный ответ модели.');
    } catch (UnexpectedValueException) {}
}
$approved = $parse->invoke($model, '{"is_educational":true,"confidence":0.95,"reason":"Урок"}');
$refused = $parse->invoke($model, '{"is_educational":false,"confidence":1,"reason":"Спам"}');
$approve = static fn() => $approved;
$reject = static fn() => $refused;
$fail = static fn() => throw new UnexpectedValueException();

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec(<<<SQL
CREATE TABLE publications(
 id INTEGER PRIMARY KEY, user_id INTEGER DEFAULT 1, title TEXT DEFAULT 'Учебный план', annotation TEXT DEFAULT '',
 source TEXT DEFAULT 'upload', status TEXT DEFAULT 'pending', moderated_at TEXT, moderation_type TEXT, moderation_comment TEXT,
 gpt_confidence REAL, file_path TEXT, file_size INTEGER, updated_at TEXT, content TEXT, content_original TEXT,
 certificate_status TEXT DEFAULT 'paid', publication_type_id INTEGER, slug TEXT, published_at TEXT, indexable_at TEXT
);
CREATE TABLE users(id INTEGER, full_name TEXT, organization TEXT, publications_count INTEGER);
INSERT INTO users(id) VALUES(1);
CREATE TABLE publication_types(id INTEGER, name TEXT, slug TEXT);
CREATE TABLE publication_tags(id INTEGER, display_order INTEGER, publications_count INTEGER);
CREATE TABLE publication_tag_relations(publication_id INTEGER, tag_id INTEGER);
CREATE TABLE moderation_log(id INTEGER PRIMARY KEY, publication_id INTEGER, action TEXT, reason TEXT, confidence REAL,
 gpt_raw_response TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE publication_certificates(id INTEGER, user_id INTEGER, publication_id INTEGER, status TEXT);
CREATE TABLE order_items(certificate_id INTEGER, order_id INTEGER, price INTEGER, is_free_promotion INTEGER, covered_by_subscription INTEGER);
CREATE TABLE orders(id INTEGER, user_id INTEGER, payment_status TEXT, final_amount INTEGER, yookassa_payment_id TEXT);
CREATE TABLE yookassa_refund_totals(payment_id TEXT, refunded_amount INTEGER);
INSERT INTO publications(id,content) VALUES (1,'<p>План урока.</p>'),(2,'Другая работа'),(3,''),(4,''),(5,''),(6,NULL),(7,'ПЛАН  урока');
SQL);
$dir = sys_get_temp_dir() . '/publication-test-' . bin2hex(random_bytes(6));
mkdir($dir, 0700);
try {
    $db = new Database($pdo);
    $service = new PublicationModeration($pdo, $dir);
    $pub = new Publication($pdo);
    $title = str_repeat('щ', 500);
    $slug = $pub->generateSlug($title);
    $db->execute('UPDATE publications SET slug = ? WHERE id = 1', [$slug]);
    $next = $pub->generateSlug($title);
    checkModeration(strlen($slug) === 255 && strlen($next) <= 255 && str_ends_with($next, '-1'), 'Длинный URL');
    checkModeration($pub->generateSlug('…') === 'publikaciya', 'Пустой URL');
    checkModeration($service->check(1, 0, $fail)['status'] === 'api_failure', 'Ошибочный ответ');
    checkModeration(!$service->candidates([1], null), 'Пауза после ошибки');
    $pdo->exec("UPDATE moderation_log SET created_at='2001-01-01'");
    checkModeration(count($service->candidates([1], null)) === 1 && !$service->candidates([], 1), 'Отбор по ID');
    checkModeration($service->check(1, 1, $approve)['status'] === 'approved', 'Повтор проверки');
    checkModeration($service->check(1, 1, $reject)['status'] === 'skipped', 'Повторное решение');
    checkModeration($pdo->query('SELECT publications_count FROM users')->fetchColumn() === 1, 'Счётчик автора');
    checkModeration($service->check(2, 0, $reject)['status'] === 'manual', 'Заказ не отклоняем автоматически');
    checkModeration($pub->getById(2)['status'] === 'pending', 'Заказ оставлен на проверку');
    $race = static function () use ($pdo): void {
        $pdo->exec("UPDATE publications SET status='published',moderation_type='manual_approved' WHERE id=3");
        throw new RuntimeException();
    };
    checkModeration($service->check(3, 0, $race)['status'] === 'skipped' && $pub->getById(3)['status'] === 'published', 'Решение принято до ответа API');
    $pdo->exec("INSERT INTO moderation_log(publication_id,action) VALUES (4,'appealed')");
    checkModeration($service->check(4, 0, $approve)['status'] === 'skipped', 'Апелляция');
    for ($i = 0; $i < 6; $i++) {
        $state = $service->check(5, $i, $fail)['status'];
        checkModeration($state === ($i === 5 ? 'manual' : 'api_failure'), 'Лимит попыток');
    }
    checkModeration($service->check(5, 6, $approve)['status'] === 'skipped', 'Проверка лимита');
    $service->check(7, 0, $fail);
    checkModeration($service->check(7, 1, $approve)['status'] === 'manual', 'Дубль нормализованного текста');
    // У исходного текста 440 уникальных пятисловных фрагментов, с шапкой — 470.
    $words = array_map(static fn($i) => "Упражнение$i", range(1, 444));
    $body = implode(' ', $words);
    $header = implode(' ', array_map(static fn($i) => "Реквизит$i", range(1, 30)));
    $copy = "<h2>$header</h2><p>" . mb_strtolower(implode('&nbsp;', $words)) . '</p>';
    $db->execute("INSERT INTO publications(id,source,status,content,content_original)
        VALUES(8,'generator','published','Редакция',?)", [$body]);
    $db->execute("INSERT INTO publications(id,content,certificate_status) VALUES (9,?,'pending'),(10,?,'paid')", [$copy, $copy]);
    checkModeration($service->check(9, 0, $approve)['status'] === 'manual', 'Первичная загрузка с дополнительной шапкой');
    $service->check(10, 0, $fail);
    checkModeration($service->check(10, 1, $approve)['status'] === 'manual', 'Повтор проверки копии с шапкой');
    checkModeration($pub->getById(10)['status'] === 'pending' && $pub->getById(10)['certificate_status'] === 'paid', 'Дубль оставлен для редактора');
    $db->execute('INSERT INTO publications(id,content) VALUES (11,?)', [$body . ' ' . str_repeat('Новая часть ', 3) . implode(' ', range(1, 160))]);
    checkModeration($service->check(11, 0, $approve)['status'] === 'approved', 'Самостоятельное расширение материала');
    $db->execute('INSERT INTO publications(id,user_id,content) VALUES (12,2,?)', [$copy]);
    checkModeration($service->check(12, 0, $approve)['status'] === 'approved', 'Не смешиваем авторов');
    $service->check(2, 0, $approve);
    checkModeration($pub->getById(2)['status'] === 'pending', 'Ручная проверка не заменяется автоматической');
    checkModeration(!class_exists('PublicationEmailChain', false), 'Почта по оплаченным работам');

    checkModeration($service->legacyPaid(6, false) === 'payment_unconfirmed', 'Нет подтверждения заказа');
    $pdo->exec("INSERT INTO publication_certificates VALUES (6,1,6,'ready');
        INSERT INTO order_items VALUES (6,1,100,0,0);
        INSERT INTO orders VALUES (1,1,'succeeded',100,'test');
        INSERT INTO yookassa_refund_totals VALUES ('test',1);");
    checkModeration($service->legacyPaid(6, false) === 'payment_unconfirmed', 'Частичный возврат');
    $pdo->exec('DELETE FROM yookassa_refund_totals');
    checkModeration($service->legacyPaid(6, false) === 'unreadable', 'Файл не найден');
    if (trim((string)shell_exec('command -v pdftotext'))) {
        // Минимальный одностраничный PDF с текстовым слоем.
        $lines = array_map(static fn($i) => "Students compare two numbers in a mathematics lesson. Exercise $i.", range(1, 25));
        $stream = "BT /F1 10 Tf 20 750 Td 15 TL\n(Additional lesson header) Tj T*\n(" . implode(") Tj T*\n(", $lines) . ") Tj T*\nET\n";
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . 'endstream',
        ];
        $pdf = "%PDF-1.4\n";
        $xref = "xref\n0 6\n0000000000 65535 f \n";
        foreach ($objects as $i => $object) {
            $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= ($i + 1) . " 0 obj\n$object\nendobj\n";
        }
        $pdf .= $xref . "trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n" . strlen($pdf) . "\n%%EOF\n";
        file_put_contents("$dir/lesson.pdf", $pdf);
        $db->execute("UPDATE publications SET file_path='lesson.pdf', file_size=? WHERE id=6", [strlen($pdf)]);
        $db->execute("INSERT INTO publications(id,status,content) VALUES (13,'published',?)", [implode(' ', $lines)]);
        checkModeration($service->legacyPaid(6, false) === 'duplicate', 'Архив с отличающейся шапкой');
        checkModeration($service->legacyPaid(6, true, $fail) === 'duplicate' && !$pub->getById(6)['content'], 'Архивный дубль без запроса и записи');
        $pdo->exec('DELETE FROM publications WHERE id=13');
        checkModeration($service->legacyPaid(6, false) === 'eligible' && !$pub->getById(6)['content'], 'Предпросмотр архива');
        checkModeration($service->legacyPaid(6, true, $reject) === 'manual' && !$pub->getById(6)['content'], 'Отказ без изменения архива');
        $refund = static function () use ($pdo, $approved) {
            $pdo->exec("INSERT INTO yookassa_refund_totals VALUES ('test',100)");
            return $approved;
        };
        checkModeration($service->legacyPaid(6, true, $refund) === 'skipped', 'Возврат во время проверки');
        $pdo->exec('DELETE FROM yookassa_refund_totals');
        checkModeration($service->legacyPaid(6, true, $approve) === 'approved', 'Одобрение архива');
        checkModeration(str_contains($pub->getById(6)['content'], 'mathematics lesson'), 'Подлинный текст PDF');
        checkModeration($service->legacyPaid(6, false) === 'skipped', 'Без повторной публикации архива');
        checkModeration(!class_exists('PublicationEmailChain', false), 'Архив не должен планировать письма');
    } else {
        echo "Пропущено чтение PDF, отсутствует pdftotext.\n";
    }

    $_FILES = ['publication_file' => ['error' => UPLOAD_ERR_INI_SIZE]];
    checkModeration(FileUploader::publicationRequestTooLarge(), 'Превышен upload_max_filesize');
    $_FILES['publication_file'] = ['error' => 0, 'size' => 10 * 1024 * 1024];
    checkModeration(!FileUploader::publicationRequestTooLarge(), 'Граница 10 МБ');
    $_FILES['publication_file']['size']++;
    checkModeration(FileUploader::publicationRequestTooLarge(), 'Превышено 10 МБ');
    $uploader = new FileUploader($dir);
    if (isset($pdf)) {
        $upload = ['tmp_name' => "$dir/lesson.pdf", 'name' => 'урок.PDF', 'type' => '', 'error' => 0, 'size' => strlen($pdf)];
        checkModeration($uploader->validate($upload), 'Пустой MIME настоящего PDF');
        $upload['name'] = 'документ.docx';
        checkModeration(!$uploader->validate($upload), 'Расширение не соответствует содержимому');
    }
    $file = ['tmp_name' => "$dir/lesson.docx", 'name' => 'урок.docx', 'type' => '', 'error' => 0];
    foreach ([false, true] as $valid) {
        $zip = new ZipArchive();
        $zip->open($file['tmp_name'], ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<Types/>');
        if ($valid) $zip->addFromString('word/document.xml', '<document/>');
        $zip->close();
        $file['size'] = filesize($file['tmp_name']);
        checkModeration($uploader->validate($file) === $valid, 'Проверка структуры DOCX');
    }
    echo "OK. Повтор модерации, защита от дублей, архив и загрузка.\n";
} finally {
    foreach (glob($dir . '/*') as $path) unlink($path);
    rmdir($dir);
}
