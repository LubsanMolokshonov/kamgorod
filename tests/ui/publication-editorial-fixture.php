<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

// Запускает только publication-editorial.integration.cjs. В том числе при --apply
// класс и файлы изображений находятся во временной копии, без настроек сайта.
$dir = getcwd();
if (!$dir || dirname($dir) !== realpath(sys_get_temp_dir())
    || !preg_match('/^journal-ui-[a-zA-Z0-9]+$/D', basename($dir))) {
    throw new LogicException('Требуется временная папка браузерного теста');
}
$root = dirname(__DIR__, 2);
$action = $argv[1] ?? '';
if ($action === 'setup') {
    if (!mkdir('web', 0700) || !mkdir('web/config', 0700) || !mkdir('web/kabinet', 0700)) {
        throw new RuntimeException('Не создан изолированный сайт');
    }
    $files = [
        'admin/includes/auth.php', 'admin/includes/header.php', 'admin/includes/footer.php',
        'admin/publication-editorial/index.php', 'pages/publication-editorial.php',
        'pages/submit-publication.php', 'pages/article-generator.php',
        'classes/Admin.php', 'classes/Database.php', 'classes/Publication.php',
        'classes/PublicationTag.php', 'classes/PublicationType.php',
        'classes/PublicationEditorial.php', 'classes/PublicationEditorialPackage.php',
        'includes/publication-editorial-consent.php', 'includes/publication-editorial-preview.php',
        'includes/session.php', 'includes/account-auth.php', 'includes/seo-publication-registry.php',
        'includes/seo-publication-registry.json', 'assets/css/fonts.css', 'assets/css/main.css',
        'assets/css/admin.css', 'assets/css/publication-editorial.css', 'assets/css/competition-detail.css',
        'assets/css/journal-redesign.css', 'assets/css/article-generator.css', 'assets/js/article-generator.js',
        'assets/js/publication-form.js', 'assets/js/vendor/jquery-3.6.0.min.js',
    ];
    foreach (glob($root . '/assets/fonts/*/*.woff2') as $font) $files[] = substr($font, strlen($root) + 1);
    foreach ($files as $file) {
        $target = 'web/' . $file;
        if (!is_dir(dirname($target))) mkdir(dirname($target), 0700, true);
        if (!copy($root . '/' . $file, $target)) throw new RuntimeException('Нет файла ' . $file);
    }
    file_put_contents('web/config/config.php', '<?php const SITE_NAME="Тест", PUBLIC_SITE_NAME="Тест", SITE_URL="", PUBLICATION_CERTIFICATE_PRICE=0;');
    file_put_contents('web/config/database.php', <<<'PHP'
<?php
require_once __DIR__ . '/config.php';
$db = new PDO('sqlite:' . dirname(__DIR__, 2) . '/test.sqlite', null, null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
PHP);
    // Вне проверки остаются стоимость документов, шапка с аналитикой и остальной кабинет.
    file_put_contents('web/includes/document-terms.php', <<<'PHP'
<?php
function currentDocumentOffer() { return ''; }
function documentTermsLabel() { return ''; }
function publicationTerms() { return ''; }
PHP);
    file_put_contents('web/includes/header-redesign.php', <<<'PHP'
<!doctype html><meta charset="utf-8">
<?php foreach ($additionalCSS as $href): ?><link rel="stylesheet" href="<?= htmlspecialchars($href) ?>"><?php endforeach; ?>
PHP);
    file_put_contents('web/includes/footer-redesign.php', <<<'PHP'
<script src="/assets/js/vendor/jquery-3.6.0.min.js"></script>
<?php foreach ($additionalJS as $src): ?><script src="<?= htmlspecialchars($src) ?>"></script><?php endforeach; ?>
PHP);
    file_put_contents('web/kabinet/index.html', '<p>OK</p>');
}
require $dir . '/web/config/database.php';
require $dir . '/web/classes/PublicationEditorial.php';
$queue = new PublicationEditorial($db);
if ($action === 'apply' || $action === 'state') {
    if ($action === 'apply' && $queue->applyReady() !== 1) throw new RuntimeException('Выпуск не состоялся');
    echo json_encode([
        'status' => $queue->byPublication(11)['status'],
        'content' => $db->query('SELECT content FROM publications WHERE id=11')->fetchColumn(),
        'consents' => $db->query('SELECT COUNT(*) FROM publication_editorial_consents')->fetchColumn(),
    ], JSON_THROW_ON_ERROR);
    exit;
}
if ($action !== 'setup') throw new InvalidArgumentException();
$db->exec("
    CREATE TABLE users (id INTEGER PRIMARY KEY, full_name TEXT, organization TEXT, email TEXT);
    CREATE TABLE publication_types (id INTEGER PRIMARY KEY, slug TEXT, name TEXT, is_active INTEGER, display_order INTEGER);
    CREATE TABLE publication_tags (id INTEGER PRIMARY KEY, name TEXT, tag_type TEXT, is_active INTEGER, display_order INTEGER);
    CREATE TABLE audience_categories (id INTEGER, name TEXT, slug TEXT, is_active INTEGER, display_order INTEGER);
    CREATE TABLE publications (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT, slug TEXT, annotation TEXT,
        content TEXT, content_original TEXT, publication_type_id INTEGER, source TEXT, status TEXT, cover_status TEXT,
        format_status TEXT, cover_image_url TEXT, file_path TEXT, redirect_to_slug TEXT, published_at DATETIME);
    INSERT INTO users VALUES (1,'Автор','Школа','u@example.test'),(2,'Другой','Сад','other@example.test');
    INSERT INTO publication_types VALUES (1,'article','Статья',1,1),(2,'program','Программа',1,2);
    INSERT INTO publications (id,user_id,title,slug,annotation,content,publication_type_id,source,status,published_at)
        VALUES (11,1,'Методика','one','До','<p>Исходник</p>',1,'upload','published','2026-01-03 14:00:00');
");
$sql = file_get_contents($root . '/database/migrations/207_publication_editorial.sql');
$db->exec(preg_replace(['~ ENGINE=InnoDB[^;]+~', '~ CHARACTER SET ascii~', '~^ +KEY [^\n]+\n~m',
    '~BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY~', '~INSERT IGNORE~'],
    ['', '', '', 'INTEGER PRIMARY KEY AUTOINCREMENT', 'INSERT OR IGNORE'], $sql));
$queue->discover();
$queue->updateQuota(9, time() + 3600);
$job = $queue->claim(11);
$package = PublicationEditorialPackage::prepare(['id' => 11], [
    'html' => '<h2>План</h2><p>Задание</p><!--illustration--><p>Пример</p>',
    'annotation' => 'Новая аннотация', 'cover_alt' => 'Урок', 'inline_alt' => 'Ответы',
    'review' => 'Служебное заключение', 'passed' => true,
    // Синтетические WebP 1200×675 и 1200×800.
    'cover' => 'UklGRkIAAABXRUJQVlA4TDYAAAAvr4SoAAcQEf0PCEiS/v8nI/qf8Z///Oc///nPf/7zn//85z//+c9//vOf//znP//5z3/+jzk=',
    'inline' => 'UklGRkoAAABXRUJQVlA4TD0AAAAvr8THAAcQEf0PCEiS/u8PjOh/xn/+85///Oc///nPf/7zn//85z//+c9//vOf//znP//5z3/+85///H8bAA==',
]);
$queue->complete((int)$job['id'], $job['lease'], $package);

// Сессии создаются через CLI, HTTP-точки для назначения прав нет.
session_save_path($dir);
$sessions = [];
foreach (['owner' => 1, 'other' => 2, 'admin' => 0] as $role => $id) {
    $sessions[$role] = bin2hex(random_bytes(24));
    session_id($sessions[$role]);
    session_start();
    $_SESSION = ['account_auth_version' => 2, 'cart_db_loaded' => 1, 'csrf_token' => bin2hex(random_bytes(32))];
    $_SESSION += $id ? ['user_id' => $id, 'verified_account_id' => $id, 'user_email' => $id === 1 ? 'u@example.test' : 'other@example.test']
        : ['admin_id' => 1, 'admin_username' => 'admin', 'admin_role' => 'admin'];
    session_write_close();
}
echo json_encode(['sessions' => $sessions, 'id' => $job['id'], 'version' => PublicationEditorial::CONSENT_VERSION,
    'hash' => $package['hash'], 'cover' => $package['cover'], 'inline' => $package['inline']], JSON_THROW_ON_ERROR);
