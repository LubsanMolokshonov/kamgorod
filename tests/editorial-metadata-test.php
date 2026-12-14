<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/../includes/seo-editorial.php';
define('SITE_URL', 'https://fgos.pro');
date_default_timezone_set('UTC');

$checks = 0;
function editorialCheck(bool $ok, string $test): void {
    global $checks;
    ++$checks;
    if (!$ok) throw new RuntimeException($test);
}

$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE seo_page_overrides (path TEXT, editorial_json TEXT)');
$pdo->exec('CREATE TABLE publications (source TEXT, slug TEXT, status TEXT, title TEXT, annotation TEXT, content TEXT, published_at TEXT)');
$pdo->exec('CREATE TABLE materials (slug TEXT, status TEXT, title TEXT, description TEXT, content TEXT, published_at TEXT)');
$published = '2026-10-21 09:00:02';
editorialCheck(seoPublicationTime($published) === '2026-10-21T09:00:02+03:00', 'Дата московского выпуска не сдвигается при UTC на сервере');
editorialCheck(seoReadableDate(seoPublicationTime($published)) === '21 октября 2026', 'Читаемая дата совпадает с разметкой');
foreach (['', null, '0000-00-00 00:00:00', '2025-02-29 12:00:00', '2999-01-01 09:00:00'] as $date) {
    editorialCheck(seoPublicationTime($date) === null, 'Ошибочные и будущие даты публикации не выводятся');
}
foreach (['', null, '2026-10-20', '2026-10-21', '2026-11-31', '2999-11-30', '2026-10-22 07:00:00'] as $date) {
    editorialCheck(seoEditorialDate($date, $published) === null, 'Недопустимая дата изменения');
}
editorialCheck(seoEditorialDate('2026-10-22', $published) === '2026-10-22', 'Дата правки после выпуска');

foreach (['poslovicy-o-trude', 'poslovicy-o-vremenah-goda'] as $slug) {
    $base = __DIR__ . '/../editorial/articles/' . $slug . '/';
    $meta = json_decode(file_get_contents($base . 'metadata.json'), true, 16, JSON_THROW_ON_ERROR);
    $pdo->prepare("INSERT INTO publications VALUES('blog', ?, 'published', ?, ?, ?, ?)")->execute([
        $slug, $meta['title'], $meta['annotation'], file_get_contents($base . 'article.html'), $published,
    ]);
    $path = '/blog/' . $slug . '/';
    $document = seoReviewDocument($pdo, $path);
    $document['updated_at'] = '2026-10-21 06:00:02';
    $page = seoPageData($pdo, $path);
    $review = seoEditorial($page, $document);
    editorialCheck(isset($review['reviewed_at']) && !isset($review['content_updated_at']), 'Проверка цитат не меняет дату публикации');
    seoValidateReview($review, $document);
    $blog = seoEditorialSchema(['@type' => 'BlogPosting'], $review);
    editorialCheck($blog['author']['url'] === SITE_URL . '/redakciya/' && $blog['author']['@type'] === 'Organization', 'У редакции отдельная страница');
    editorialCheck(!isset($blog['dateModified']) && !isset($blog['editor']), 'Техническая дата и неподтверждённое имя отсутствуют');
    $html = renderSeoEditorial($page, $review, '/redakciya/');
    editorialCheck(str_contains($html, '14 декабря 2026') && str_contains($html, 'шести пословиц') && !str_contains($html, '/redakciya/'), 'Конкретный объём проверки, без дублирования подписи');
    foreach (['title','annotation','content'] as $field) {
        $other = $document;
        $other[$field] .= '!';
        editorialCheck(!isset(seoEditorial($page, $other)['reviewed_at']), 'Другая редакция скрывает отметку о проверке');
        try {
            seoValidateReview($review, $other);
            throw new RuntimeException('Старый хеш принят для новой версии');
        } catch (InvalidArgumentException $expected) {
            editorialCheck(true, 'Старый хеш отклонён');
        }
    }
    $review['content_updated_at'] = '2026-10-24';
    $data = seoEditorial(['editorial_json' => json_encode($review)], $document);
    $schema = seoEditorialSchema(['@type' => 'BlogPosting'], $data);
    editorialCheck($schema['dateModified'] === '2026-10-24' && str_contains(renderSeoEditorial([], $data), '24 октября 2026'), 'В HTML и JSON-LD одна дата правки');
    foreach (['pdf', 'docx'] as $ext) {
        editorialCheck(filesize(__DIR__ . '/../assets/docs/' . $slug . '.' . $ext) > 1024, 'Файл комплекта присутствует');
    }
}
$pdo2 = new PDO('sqlite::memory:');
$pdo2->exec('CREATE TABLE seo_page_overrides (path TEXT, editorial_json TEXT)');
$pdo2->exec("INSERT INTO seo_page_overrides VALUES('/blog/poslovicy-o-trude/', '{}')");
editorialCheck(seoPageData($pdo2, '/blog/poslovicy-o-trude/')['editorial_json'] === '{}', 'Можно снять встроенную отметку через админку');
$pdo->exec("INSERT INTO materials VALUES('primer', 'published', 'Заголовок', 'Описание', 'Текст', '2026-10-21 09:00:02')");
$material = seoReviewDocument($pdo, '/material/primer/');
$review = ['reviewed_at' => '2026-10-23', 'review_scope' => '<b>Источники</b>', 'editor_url' => '/avtor/7/', 'editor_name' => 'Методист', 'review_sha256' => seoReviewHash($material)];
seoValidateReview($review, $material);
editorialCheck(!str_contains(renderSeoEditorial([], $review), '<b>'), 'Описание проверки экранируется');
editorialCheck(seoEditorialSchema(['@type' => 'LearningResource'], $review)['editor']['@type'] === 'Person', 'Подтверждённый редактор');
$review['content_updated_at'] = '2026-10-24';
editorialCheck(!isset(seoEditorial(['editorial_json'=>json_encode($review)],$material)['reviewed_at']), 'После более поздней правки отметка скрыта');
$person = ['@type'=>'Person','name'=>'Преподаватель','url'=>SITE_URL.'/avtor/6/'];
$authorOverride = ['author_url'=>'/avtor/7/','author_name'=>'Другой автор'];
editorialCheck(seoEditorialSchema(['@type'=>'Article','author'=>$person], $authorOverride)['author'] === $person, 'Автор публикации остаётся прежним');
editorialCheck(seoEditorialSchema(['@type'=>'BlogPosting'], $authorOverride)['author']['url'] === SITE_URL . '/avtor/7/', 'Подтверждённая именная подпись в блоге');
echo "Редакция и даты, проверок пройдено — $checks\n";
