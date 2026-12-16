<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

// Временная копия без настроек сайта. Внешние запросы и работа с почтой исключены.
const SITE_URL = 'https://example.invalid';
const PUBLICATION_CERTIFICATE_PRICE = 499;
const YANDEX_GPT_API_KEY = 'test';
const YANDEX_GPT_FOLDER_ID = 'test';
$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/article-qa-' . bin2hex(random_bytes(6));
mkdir($tmp, 0700);
register_shutdown_function(static function () use ($tmp) {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp,
        FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($tmp);
});
session_save_path($tmp);
session_start();
foreach (['classes', 'includes', 'vendor'] as $directory) mkdir($tmp . '/' . $directory, 0700);
foreach (['Database', 'ArticleGenerator', 'User', 'Publication', 'PublicationCertificate',
    'PublicationEditorial', 'PublicationEditorialPackage'] as $class) {
    copy("$root/classes/$class.php", "$tmp/classes/$class.php");
}
foreach (['account-auth', 'seo-publication-registry', 'document-file'] as $file) {
    copy("$root/includes/$file.php", "$tmp/includes/$file.php");
}
file_put_contents("$tmp/vendor/autoload.php", '<?php');
file_put_contents("$tmp/classes/PublicationEmailChain.php", '<?php class PublicationEmailChain {
    public static int $calls = 0;
    public function scheduleInitialEmail($id) { self::$calls++; }
}');
require "$tmp/classes/Database.php";
require "$tmp/classes/ArticleGenerator.php";
require "$tmp/classes/PublicationEditorial.php";

class TestArticleGenerator extends ArticleGenerator {
    public array $responses = [];
    public int $calls = 0;

    protected function sendRequest(array $payload, int $timeout): array {
        $this->calls++;
        $message = $payload['messages'][1]['text'];
        assertGenerator(!str_contains($message, 'Автор Тестовый') && !str_contains($message, '@example.invalid'), 'Переданы реквизиты автора');
        $item = array_shift($this->responses);
        if ($item === null) throw new LogicException('Лишний вызов модели');
        if ($item instanceof Throwable) throw $item;
        return ['result' => ['alternatives' => [['message' => ['text' => $item], 'status' => 'ALTERNATIVE_STATUS_FINAL']]]];
    }
}
function assertGenerator(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
function rejectGenerator(callable $fn, string $exception = ArticleInputError::class): void {
    try { $fn(); } catch (Throwable $e) {
        if ($e instanceof $exception) return;
        throw $e;
    }
    throw new RuntimeException("Ожидался отказ $exception");
}

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec("
    CREATE TABLE article_generation_sessions (id INTEGER PRIMARY KEY, session_token TEXT UNIQUE, user_id INTEGER,
        email TEXT, author_name TEXT, organization TEXT, position TEXT, city TEXT, audience_category_id INTEGER,
        topic TEXT, description TEXT, generated_title TEXT, generated_content TEXT, generation_count INTEGER DEFAULT 0,
        current_step INTEGER, publication_id INTEGER, status TEXT DEFAULT 'in_progress');
    CREATE TABLE users (id INTEGER PRIMARY KEY, full_name TEXT, email TEXT UNIQUE, phone TEXT, organization TEXT,
        city TEXT, profession TEXT, institution_type_id INTEGER, publications_count INTEGER);
    CREATE TABLE publications (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT, slug TEXT UNIQUE,
        annotation TEXT, content TEXT, file_path TEXT, file_original_name TEXT, file_size INTEGER, file_type TEXT,
        publication_type_id INTEGER, meta_title TEXT, meta_description TEXT, noindex INTEGER, source TEXT,
        status TEXT, certificate_status TEXT, published_at TEXT, indexable_at TEXT, redirect_to_slug TEXT);
    CREATE TABLE publication_types (id INTEGER PRIMARY KEY, slug TEXT, is_active INTEGER);
    CREATE TABLE publication_certificates (id INTEGER PRIMARY KEY, publication_id INTEGER, user_id INTEGER,
        template_id INTEGER, author_name TEXT, phone TEXT, organization TEXT, position TEXT, city TEXT,
        certificate_number TEXT, price REAL, status TEXT);
    INSERT INTO publication_types VALUES (1,'article',1);
");
$sql = file_get_contents($root . '/database/migrations/207_publication_editorial.sql');
$pdo->exec(preg_replace(['~ ENGINE=InnoDB[^;]+~', '~ CHARACTER SET ascii~', '~^ +KEY [^\n]+\n~m',
    '~BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY~', '~INSERT IGNORE~'],
    ['', '', '', 'INTEGER PRIMARY KEY AUTOINCREMENT', 'INSERT OR IGNORE'], $sql));
$generator = new TestArticleGenerator($pdo);
$fields = ['author_name'=>'Автор Тестовый', 'email'=>'author@example.invalid', 'organization'=>'Школа',
    'city'=>'Томск', 'topic'=>'Как работать в парах'];
foreach (['author_name'=>56, 'city'=>101, 'position'=>101, 'organization'=>256, 'topic'=>501, 'description'=>4001] as $name=>$length) {
    rejectGenerator(fn() => $generator->saveStep('draft', '', [$name=>str_repeat('Я', $length)] + $fields));
}
rejectGenerator(fn() => $generator->saveStep('draft', '', ['email'=>[]] + $fields));
$token = $generator->saveStep('draft', '', $fields);
assertGenerator($generator->getSession(str_repeat('a',64)) === null, 'Неизвестный черновик');
$cookie = $_COOKIE;
$_COOKIE = [];
rejectGenerator(fn() => $generator->restore($token));
$_COOKIE = $cookie;
$sample = json_encode(['title' => 'Тема', 'sections' => array_fill(0, 5, [
    'heading' => 'А & Б', 'html' => '<img src=x onerror=alert(1)><p>' . str_repeat('Работа в парах. ', 22) . '</p>',
])], JSON_THROW_ON_ERROR);
$other = new TestArticleGenerator($pdo);
$otherToken = $other->saveStep('draft', '', $fields);
$structured = ['heading'=>'Проверка', 'explanation'=>'<img src=x onerror=alert(1)>Решаем задачу вместе с классом.',
    'practice'=>'Первый шаг на уроке.', 'example'=>'Рассмотрим решение примера в парах.', 'conclusion'=>'Обсудим ошибки с классом.'];
$other->responses = [json_encode(['title'=>'Тема', 'sections'=>array_fill(0,7,$structured)]), '{}'];
$short = $other->generateArticle($otherToken, 0);
assertGenerator($other->calls === 2 && count($short['sections']) === 7 &&
    substr_count($short['sections'][0]['html'],'<p>') === 4 && !str_contains($short['sections'][0]['html'], 'onerror'),
    'Утерян короткий полноценный черновик при ошибке повторного запроса');
$generator->responses = ['{"title":', $sample];
$first = $generator->generateArticle($token, 0);
assertGenerator($generator->calls === 2 && $first['generation_count'] === 1, 'Повтор неполного JSON');
assertGenerator(!str_contains($first['sections'][0]['html'], 'onerror'), 'Небезопасный HTML');
rejectGenerator(fn() => $generator->saveStep('draft', $token, ['topic'=>'Другая тема'] + $fields));
assertGenerator($generator->saveStep('draft', $token, $fields) === $token, 'Повтор сохранения создал второй черновик');
$again = $generator->generateArticle($token, 0);
assertGenerator($generator->calls === 2 && $again == $first, 'Повторная отправка потратила попытку');
$generator->responses = [new RuntimeException('401',401)];
rejectGenerator(fn() => $generator->generateArticle($token, 1), RuntimeException::class);
assertGenerator($generator->calls === 3, 'Повтор на 401');
$generator->responses = ['{}', '{}'];
rejectGenerator(fn() => $generator->generateArticle($token, 1), UnexpectedValueException::class);
assertGenerator($generator->restore($token)['revision'] === $first['revision'], 'Утерян исходный текст');
$generator->responses = ['<p>Пример для урока</p>'];
$edit = $generator->editSection($token, 'section-1', 'Добавить пример', $first['revision']);
assertGenerator($generator->restore($token)['revision'] === $edit['revision'], 'Не сохранена редакция');
$agreement = PublicationEditorial::SUBMISSION_TERMS;
rejectGenerator(fn() => $generator->publish($token, '', $edit['revision']));
rejectGenerator(fn() => $generator->publish($token, $agreement, $first['revision']));
$pdo->exec('UPDATE article_generation_sessions SET generation_count=5');
assertGenerator($generator->generateArticle($token, 5)['revision'] === $edit['revision'], 'Исчез черновик при достижении лимита');
$links = $generator->publish($token, $agreement, $edit['revision']);
$_SESSION = [];
assertGenerator($generator->restore($token) === $links, 'Нет ссылки после потери ответа');
assertGenerator($generator->publish($token, $agreement, $edit['revision']) === $links, 'Повтор публикации');
assertGenerator($generator->getSession($token) === null, 'После публикации возвращена активная сессия');
assertGenerator(guestOwnsCartItem('publication', $links['publication_id'], 1), 'Потеря гостевого права');
foreach (['publications', 'publication_certificates', 'publication_editorial_consents'] as $table) {
    assertGenerator((int)$pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn() === 1, "Ошибка в $table");
}
assertGenerator($pdo->query('SELECT city FROM publication_certificates')->fetchColumn() === 'Томск', 'Нет города');
assertGenerator(PublicationEmailChain::$calls === 1, 'Повторная постановка в очередь');
$_COOKIE['fgos_article_browser'] = bin2hex(random_bytes(32));
rejectGenerator(fn() => $generator->restore($token));
rejectGenerator(fn() => $generator->publish($token, $agreement));
$_COOKIE = $cookie;
$_SESSION['verified_account_id'] = $_SESSION['user_id'] = 1;
rejectGenerator(fn() => $generator->saveStep('draft','',['email'=>'another@example.invalid'] + $fields));
$old = $generator->saveStep('1','',$fields);
$generator->saveStep('2', $old, $fields);
assertGenerator($generator->getSession($old)['topic'] === $fields['topic'], 'Старый сценарий в два запроса');
$_SESSION = [];
rejectGenerator(fn() => $generator->restore($old));
echo "OK — генерация, повтор, восстановление, права, редактура, публикация и согласие\n";
