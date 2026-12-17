<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

define('SITE_URL', 'https://fgos.pro');
require_once __DIR__ . '/../includes/blog-editorial.php';

$checks = 0;
$check = static function (bool $ok, string $reason) use (&$checks): void {
    if (!$ok) throw new RuntimeException($reason);
    $checks++;
};

// Часовой пояс процесса не должен сдвигать публикацию, даже на границе суток.
date_default_timezone_set('UTC');
$midnight = '2024-01-02 00:01:00';
$iso = '2024-01-02T00:01:00+03:00';
$check(seoPublicationTime($midnight) === $iso, 'Часовой пояс публикации');
$document = ['published_at' => $midnight];
$dates = static fn($manual, $verified) => seoEditorial(
    ['editorial_json' => json_encode(['content_updated_at' => $manual])],
    $document, ['content_updated_at' => $verified]
)['content_updated_at'] ?? null;
foreach ([null, '2024-01-01', '2024-01-02', '2024-02-31', '2999-01-01', '2024-01-03T00:00:00Z'] as $date) {
    $check($dates($date, null) === null && $dates(null, $date) === null, 'Дата без подтверждения обновления');
}
$check($dates('2024-02-29', '2024-01-12') === '2024-02-29', 'Ручная дата приоритетна');
$check($dates('2023-01-01', '2024-01-12') === '2024-01-12', 'Защита от старой записи в админке');

$base = __DIR__ . '/../editorial/';
$notes = json_decode(file_get_contents($base . 'blog-references.json'), true, 16, JSON_THROW_ON_ERROR);
$check(count($notes) >= 30, 'Сохранена исходная подборка');
foreach ($notes as $slug => $note) {
    $folder = $slug === 'kalendarno-tematicheskoe-planirovanie' ? 'ktp-shkolnomu-uchitelyu' : $slug;
    $body = file_get_contents($base . "articles/$folder/article.html");
    $check(blogVerifiedNotes($slug, hash('sha256', $body)) === $note, "Контрольная сумма $slug");
    $check(blogVerifiedNotes($slug, hash('sha256', $body . ' ')) === [], "Новая версия $slug");
    $record = ['slug' => $slug, 'content' => $body, 'published_at' => $midnight];
    $fields = blogEditorialFields($record, []);
    $check(($fields['content_updated_at'] ?? null) === ($note['updated'] ?? null), "Дата из комплекта $slug");
    $check($fields['sources'] === array_keys($note['references']), "Ссылки из комплекта $slug");
    $record['content'] .= ' ';
    $changed = blogEditorialFields($record, []);
    $check(!isset($changed['content_updated_at']) && !$changed['sources'], "Снятие устаревших сведений $slug");
    foreach ($note['references'] as $url => $title) {
        $check(seoPublicSource($url) && trim($title) !== '', "Открытый источник $slug");
    }
}
foreach (['javascript:void(0)', '/admin/', 'https://user@example.org/path', 'https://localhost/a',
    'https://127.0.0.1/a', 'https://fgos.pro/editorial/data', 'https://docs.google.com/a', 'https://drive.google.com/b'] as $bad) {
    $check(!seoPublicSource($bad), 'Отклонён служебный или закрытый адрес');
}

$slug = 'detskie-schitalki';
$_SERVER['REQUEST_URI'] = '/blog/' . $slug . '/';
$article = ['slug' => $slug, 'content' => file_get_contents($base . "articles/$slug/article.html"),
    'published_at' => $midnight, 'updated_at' => '2024-01-01 21:01:00'];
$fields = blogEditorialFields($article, []);
$author = seoBlogAuthor($fields);
$check(!isset($fields['content_updated_at']) && $author['@type'] === 'Organization', 'Техническая дата не попадает в блог');
$check(!isset($fields['editor_name']) && $author['url'] === SITE_URL . '/redakciya/', 'Подпись редакции без вымышленного редактора');
$check($fields['sources'] === array_keys($notes[$slug]['references']), 'Источники текста из комплекта');
$html = renderSeoEditorial([], $fields, '/redakciya/');
$check(str_contains($html, 'Arzamas. Как устроены детские считалки'), 'Заголовок источника');
$override = seoEditorialForm([
    'author_type' => 'Person', 'editor_name' => 'Тест <1>', 'editor_url' => '/avtor/7/', 'editor_role' => 'Методист',
    'review_scope' => 'Сверка источников', 'review_sha256' => seoReviewHash($article), 'reviewed_at' => '2024-02-12',
    'sources' => "https://example.org/a\nhttps://example.org/a", 'content_updated_at' => '2024-02-11',
]);
seoValidateReview($override, $article);
$check(!isset($override['author_type']) && count($override['sources']) === 1, 'Пустая подпись и повторы');
$page = ['editorial_json' => json_encode($override)];
$fields = blogEditorialFields($article, $page);
$html = renderSeoEditorial($page, $fields, '/redakciya/');
$check(!str_contains($html, '<1>') && str_contains($html, '&lt;1&gt;') && !str_contains($html, 'Автор материала'), 'Экранирование и единственная подпись');
$schema = seoEditorialSchema(['@type'=>'BlogPosting','datePublished' => $iso], $fields);
$check($schema['dateModified'] === '2024-02-11' && $schema['citation'] === ['https://example.org/a'], 'Редакторские правки в разметке');
$check($schema['editor']['jobTitle'] === 'Методист' && $schema['editor']['url'] === SITE_URL . '/avtor/7/', 'Профиль редактора');
$article['content'] .= ' ';
$changed = blogEditorialFields($article, $page);
$check(!isset($changed['reviewed_at']) && $changed['sources'] === ['https://example.org/a'], 'Снятие отметки и сохранение ручных источников');
$check(!isset(seoEditorialSchema(['@type'=>'BlogPosting'], $changed)['editor']), 'Устаревшая проверка исключена из разметки');
$check(seoEditorialSchema(['@type'=>'Article', 'author' => ['name' => 'Учитель']], ['author_name'=>'Тест', 'author_url'=>'/team/'])['author']['name'] === 'Учитель', 'Автор публикации сохранён');

$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE materials (slug TEXT, title TEXT, status TEXT, token_cost INTEGER, is_unlocked INTEGER, is_generated INTEGER, user_id INTEGER, funnel_session_id TEXT)');
$pdo->exec("INSERT INTO materials VALUES ('sostav-chisla-5-podgotovitelnaya-gruppa','Материал','review',0,1,0,NULL,NULL)");
$check(blogPracticeMaterial($pdo, $slug) === null, 'Модерация');
$pdo->exec("UPDATE materials SET status = 'published'");
$check(blogPracticeMaterial($pdo, $slug)['title'] === 'Материал', 'Одобренная разработка');
foreach (['token_cost = 1','token_cost = 0, is_unlocked = 0','is_unlocked = 1, is_generated = 1','is_generated = 0, user_id = 1', "user_id = NULL, funnel_session_id = 'anon'"] as $change) {
    $pdo->exec("UPDATE materials SET $change");
    $check(blogPracticeMaterial($pdo, $slug) === null, 'Не показывать платную или личную разработку');
}
echo "OK: $checks проверок редакционных сведений\n";
