<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }
require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/PublicationCertificate.php';

$dir = sys_get_temp_dir() . '/fgos-test-' . bin2hex(random_bytes(8)) . '/';
mkdir($dir, 0700);
try {
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $db->exec("CREATE TABLE users(id INTEGER, full_name TEXT, organization TEXT);
        CREATE TABLE publications(id INTEGER,user_id INTEGER,status TEXT,certificate_status TEXT,
          publication_type_id INTEGER,title TEXT,slug TEXT);
        CREATE TABLE publication_types(id INTEGER,name TEXT,slug TEXT);
        CREATE TABLE publication_tags(id INTEGER,display_order INTEGER);
        CREATE TABLE publication_tag_relations(publication_id INTEGER,tag_id INTEGER);
        CREATE TABLE publication_certificates(id INTEGER,user_id INTEGER,publication_id INTEGER,
          template_id INTEGER,certificate_number TEXT,author_name TEXT,publication_date TEXT,status TEXT,
          pdf_path TEXT,issued_at TEXT);
        CREATE TABLE certificate_templates(id INTEGER,name TEXT,template_image TEXT);
        INSERT INTO certificate_templates VALUES(1,'Синий','');
        INSERT INTO publications VALUES(1,2,'published','ready',1,'Занятие по математике','test');
        INSERT INTO publication_certificates VALUES(3,2,1,1,'ТЕСТ-3','Тестовый Автор','2026-02-01',
          'ready','/uploads/publications/certificates/broken.pdf','2026-02-01 10:00:00')");
    $class = new ReflectionClass(PublicationCertificate::class);
    $service = $class->newInstanceWithoutConstructor();
    foreach (['uploadsDir'=>$dir,'pdo'=>$db,'db'=>new Database($db)] as $key=>$value) {
        $class->getProperty($key)->setValue($service,$value);
    }
    file_put_contents($dir . 'broken.pdf', '%PDF-1.4');
    if ($service->downloadPath(3,1)) throw new RuntimeException('Чужой документ');
    $db->exec("UPDATE publications SET status='pending'");
    if ($service->downloadPath(3,2)) throw new RuntimeException('Повторная выдача до модерации');
    $db->exec("UPDATE publications SET status='published'");
    $path = $service->downloadPath(3,2);
    if (!$path || !isIssuedDocumentPdf($path) || $path===$dir.'broken.pdf'
        || $service->getById(3)['issued_at']!=='2026-02-01 10:00:00') throw new RuntimeException('Восстановление PDF');
    $db->exec("UPDATE publication_certificates SET status='paid'");
    if ($service->downloadPath(3,2)!==$path || $service->getById(3)['status']!=='ready') {
        throw new RuntimeException('Согласование статуса без перегенерации');
    }
    $db->exec("UPDATE publication_certificates SET status='pending'");
    if ($service->downloadPath(3,2) || $db->inTransaction()) throw new RuntimeException('Нет оплаты');
    echo "OK — восстановление mPDF, исходная дата, статус, права и оплата\n";
} finally {
    foreach (glob($dir . '*.pdf') as $path) unlink($path);
    rmdir($dir);
}
