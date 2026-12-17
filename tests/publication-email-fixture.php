<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

// Без конфигурации сайта и реального транспорта. --mysql требует отдельного
// локального MySQL с пустой базой publication_email_qa и правом создать тестовую БД.
date_default_timezone_set('Europe/Moscow');
define('SITE_URL', 'https://example.invalid');
define('MAGIC_LINK_SECRET', bin2hex(random_bytes(32)));
define('CHAIN_MIN_INTERVAL_MINUTES', 30);
define('CHAIN_DAILY_CAP_PER_RECIPIENT', 3);
define('EMAIL_SENDING_ENABLED', true);
define('EMAIL_CAP_RECIPIENT_HOUR', 1);
require __DIR__ . '/../classes/PublicationEmailChain.php';

final class PublicationTestClient extends UnisenderClient {
    public array $calls = [];
    public bool $fail = false;
    public function __construct() {}
    public function sendEmail(array $params): array {
        $this->calls[] = $params;
        return ['ok'=>!$this->fail, 'error'=>'temporary', 'http_code'=>503, 'code'=>503, 'email_id'=>null];
    }
}
function checkPublicationEmail(bool $result, string $test): void {
    if (!$result) throw new RuntimeException($test);
}

$client = new PublicationTestClient();
EmailDispatcher::setClient($client);

function publicationTestDb(): PDO {
    return new PDO('mysql:host=127.0.0.1;dbname=publication_email_qa;charset=utf8mb4', 'root', '', [
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES=>false,
    ]);
}

function withPublicationTestDb(callable $run): void {
    global $db;
    $db = publicationTestDb();
    $schema = 'pub_qa_' . bin2hex(random_bytes(8));
    $db->exec("CREATE DATABASE $schema CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    try {
        $db->exec("USE $schema");
        $add = publicationTestSchema($db);
        $rows = static fn(string $sql) => $db->query($sql)->fetchColumn();
        $run($db,$add,$rows);
    } finally {
        $db->exec("DROP DATABASE $schema");
    }
}

function publicationTestSchema(PDO $db): Closure {
    $db->exec("SET time_zone='+00:00'");
    foreach (['033_add_publication_email_chain','081_create_email_tracking'] as $name) {
        $db->exec(file_get_contents(__DIR__ . "/../database/migrations/$name.sql"));
    }
    $db->exec("ALTER TABLE email_events ADD delivery_status VARCHAR(20);
        CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,email VARCHAR(255),full_name VARCHAR(255));
        CREATE TABLE publications(id INT PRIMARY KEY,user_id INT, title VARCHAR(255), status VARCHAR(32) DEFAULT 'published',
            certificate_status VARCHAR(25) DEFAULT 'pending',source VARCHAR(32) DEFAULT 'generator',
            redirect_to_slug VARCHAR(255) NULL,published_at DATETIME NULL,moderated_at DATETIME NULL,moderation_comment TEXT,created_at TIMESTAMP);
        CREATE TABLE publication_certificates(id INT PRIMARY KEY,user_id INT,publication_id INT,author_name VARCHAR(255) DEFAULT 'Тест',
            status VARCHAR(32) DEFAULT 'pending',price INT DEFAULT 499,template_id INT DEFAULT 1);
        CREATE TABLE order_items(order_id INT,certificate_id INT,course_enrollment_id INT NULL,
            price DECIMAL(10,2) DEFAULT 499,is_free_promotion INT DEFAULT 0,covered_by_subscription INT DEFAULT 0);
        CREATE TABLE orders(id INT PRIMARY KEY,user_id INT,payment_status VARCHAR(20), final_amount INT DEFAULT 499,
            created_at TIMESTAMP,subscription_plan_id INT);
        CREATE TABLE email_unsubscribes(id INT AUTO_INCREMENT PRIMARY KEY,email VARCHAR(255),user_id INT);
        CREATE TABLE old_base_subscribers(email VARCHAR(255) PRIMARY KEY,status VARCHAR(25));
        CREATE TABLE user_subscriptions(user_id INT,status VARCHAR(12),started_at DATETIME NULL,expires_at DATETIME NULL)");
    $db->exec(file_get_contents(__DIR__ . '/../database/migrations/107_create_dismissed_pending_items.sql'));
    return function (int $id, ?string $order = null, ?int $user = null) use ($db): void {
        if (!$user) {
            $user = $id;
            $db->prepare("INSERT INTO users VALUES (?,?,'Тест')")->execute([$user,"u$user@example.invalid"]);
        }
        $db->prepare("INSERT INTO publications(id,user_id,title,created_at,published_at)
                    VALUES (?,?,'Работа',NOW()-INTERVAL 3 HOUR,NOW())")->execute([$id,$user]);
        $db->prepare("INSERT INTO publication_certificates(id,user_id,publication_id) VALUES (?,?,?)")->execute([$id,$user,$id]);
        if ($order) {
            $db->prepare("INSERT INTO orders(id,user_id,payment_status,created_at) VALUES (?,?,?,NOW()-INTERVAL 2 HOUR)")
                ->execute([$id,$user,$order]);
            $db->prepare("INSERT INTO order_items(order_id,certificate_id) VALUES (?,?)")->execute([$id,$id]);
        }
    };
}
