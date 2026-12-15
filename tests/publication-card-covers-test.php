<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/../classes/CatalogListing.php';
require_once __DIR__ . '/../includes/catalog-cards.php';

function checkCardCover(bool $result, string $message): void
{
    if (!$result) throw new RuntimeException($message);
}

// Для SQLite заменяем только MySQL-функции в запросах настоящего каталога.
$db = new class('sqlite::memory:') extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(str_replace('DATE_ADD(UTC_TIMESTAMP(), INTERVAL 3 HOUR)',
            "datetime('now', '+3 hours')", $query), $options);
    }
};
$db->sqliteCreateFunction('CONCAT_WS', static fn($sep, ...$args) => implode($sep, $args));
$db->exec("CREATE TABLE publication_types (id INTEGER, name TEXT);
    CREATE TABLE users (id INTEGER, full_name TEXT);
    CREATE TABLE publications (id INTEGER PRIMARY KEY, title TEXT, slug TEXT, status TEXT, source TEXT,
        publication_type_id INTEGER, user_id INTEGER, cover_image_url TEXT, annotation TEXT, created_at TEXT,
        published_at TEXT, views_count INTEGER, rating_count INTEGER, rating_avg REAL, redirect_to_slug TEXT,
        noindex INTEGER DEFAULT 0, indexable_at TEXT DEFAULT '2025-01-01');
    INSERT INTO publication_types VALUES (1, 'Статья');
    INSERT INTO users VALUES (1, 'Автор')");
$cover = '/assets/images/blog/multfilm-svoimi-rukami-izostudiya.jpg';
$insert = $db->prepare("INSERT INTO publications
    (id, title, slug, status, source, cover_image_url, published_at, publication_type_id, user_id)
    VALUES (?, ?, ?, 'published', ?, ?, '2026-01-01', 1, 1)");
$insert->execute([90101, 'One', 'one', 'generator', $cover]);
$insert->execute([90102, 'Two', 'two', 'upload', 'https://example.test/cover.png']);
$insert->execute([90103, 'Three', 'three', 'blog', $cover]);
$insert->execute([90104, 'Four', 'four', 'upload', null]);
$insert->execute([90105, 'Hidden', 'hidden', 'upload', $cover]);
$db->exec('UPDATE publications SET noindex=1 WHERE id=90105');

$list = new CatalogListing($db, 'publikacii');
$cards = renderCatalogCards('publikacii', $list->page(1));
checkCardCover($list->count() === 4 && !str_contains($cards, '/hidden/'), 'Изменена видимость каталога');
checkCardCover(substr_count($cards, 'src="' . $cover . '"') === 2, 'Потеряны обложки из локального каталога');
checkCardCover(substr_count($cards, 'class="rd-card-pat"') === 2 && !str_contains($cards, 'example.test'),
    'Небезопасный URL или отсутствующая обложка не заменены стандартным узором');
checkCardCover(str_contains($cards, 'href="/blog/three/"') && str_contains($cards, 'href="/publikaciya/one/"'),
    'Потеряны канонические URL');
$search = new CatalogListing($db, 'publikacii', [], 'one');
checkCardCover($search->count() === 1 && str_contains(renderCatalogCards('publikacii', $search->page(1)), $cover),
    'Поиск не возвращает обложку');
foreach (['//example.test/a.jpg', '/assets/images/blog/../blog/test.webp', '/assets/images/blog/missing.jpg',
    '/assets/images/blog/a.svg', 'data:image/png;base64,abc', '/uploads/publications/certificates/a.png',
    $cover . '?x=y', $cover . '" onload="bad'] as $src) {
    checkCardCover(publicationCardCover(['cover_image_url' => $src]) === '', 'Неверный путь принят как обложка');
}
echo "OK: выборка, поиск, обложки, адреса и запасное оформление карточки\n";
