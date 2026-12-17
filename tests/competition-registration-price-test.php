<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/Registration.php';

function checkPriceHistory(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$db = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec("PRAGMA foreign_keys=ON;
    CREATE TABLE competitions (id INTEGER PRIMARY KEY, title TEXT, category TEXT, is_active INTEGER, redirect_to_slug TEXT, price NUMERIC);
    INSERT INTO competitions VALUES
        (1,'Первый','a',1,NULL,149),(2,'Второй','a',1,'',149),(3,'Льготный','a',1,NULL,99),
        (4,'Архив','a',0,NULL,149),(5,'Перенос','a',1,'other',149);
    CREATE TABLE registrations (id INTEGER PRIMARY KEY, competition_id INTEGER, status TEXT, user_id INTEGER, nomination TEXT, created_at INTEGER);
    INSERT INTO registrations VALUES
        (1,1,'pending',7,'А',1),(2,2,'pending',7,'Б',2),(3,3,'pending',7,'В',3),
        (4,4,'pending',7,'Г',4),(5,5,'pending',7,'Д',5),(6,1,'paid',7,'Е',6),(7,1,'diploma_ready',7,'Ж',7);");
$reg = new Registration($db);
$price = static fn(int $id): float => (float)$reg->getById($id)['competition_price'];
checkPriceHistory($price(1) === 149.0, 'Чтение до миграции');

$sql = file_get_contents(__DIR__ . '/../database/migrations/210_competition_price_history.sql');
// В SQLite нет настроек движка и кодировки таблицы.
$sql = preg_replace('/ ENGINE=InnoDB[^;]+;/', ';', $sql);
$db->exec($sql);
$sql = file_get_contents(__DIR__ . '/../database/migrations/211_competition_price_169.sql');
$db->exec($sql);
$db->exec($sql);
$locked = static fn(): array => $db->query('SELECT registration_id FROM competition_registration_prices ORDER BY registration_id')->fetchAll(PDO::FETCH_COLUMN);
checkPriceHistory($locked() === [1, 2], 'Сохранить только неоплаченные заявки с изменяемым тарифом');

$db->exec("INSERT INTO registrations VALUES (8,1,'pending',7,'З',8);");
$db->exec($sql);
checkPriceHistory($locked() === [1, 2], 'Повтор после изменения тарифа не захватывает новые заявки');
checkPriceHistory($price(1) === 149.0 && $price(2) === 149.0 && $price(8) === 169.0, 'Старая и новая заявки');
checkPriceHistory($price(3) === 99.0, 'Индивидуальный тариф');
checkPriceHistory($reg->calculateCartTotal([1, 8])['total'] === 318.0, 'В корзине вместе старая и новая заявки');
foreach (['pending', null] as $status) {
    $items = array_column($reg->getUserRegistrations(7, $status), 'competition_price', 'id');
    checkPriceHistory((float)$items[1] === 149.0 && (float)$items[8] === 169.0, 'Цена в списке заявок');
}
$db->exec('UPDATE registrations SET competition_id=3 WHERE id=1');
checkPriceHistory($price(1) === 99.0, 'Цена не переносится при смене конкурса');
$reg->delete(2);
checkPriceHistory($locked() === [1], 'Удаление заявки удаляет её цену');
echo "OK. Сохранение цен ранее поданных заявок, повтор миграции, новый тариф и смешанная корзина.\n";
