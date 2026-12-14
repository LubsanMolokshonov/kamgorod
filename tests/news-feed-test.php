<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }
require_once __DIR__ . '/../classes/NewsFeed.php';

function newsFeedCheck(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
    echo 'OK — ' . $message . "\n";
}

date_default_timezone_set('Asia/Tomsk');
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE news_articles (
    id INTEGER PRIMARY KEY, slug TEXT, status TEXT, published_at TEXT, modified_at TEXT,
    title TEXT, category TEXT, "lead" TEXT, body TEXT, cover_url TEXT
)');
$base = 'https://fgos.pro';
$now = strtotime('2026-12-14 23:30:02 UTC');
$render = static fn(string $type) => simplexml_load_string(NewsFeed::render($db, $type, $base . '/', $now));
$archive = static fn() => simplexml_load_string('<urlset>' . NewsFeed::archive($db, $base, $now) . '</urlset>');
newsFeedCheck(count($archive()->url) === 1 && (string)$archive()->url->loc === $base . '/novosti/redakciya/',
    'До первого выпуска в карте есть только страница редакции');
newsFeedCheck(count($render('dzen')->channel->item) === 0 && count($render('yandex')->channel->item) === 0
    && $render('news')->getName() === 'urlset', 'Пустые ленты остаются корректным XML');

$title = 'Новости «ФГОС» & российские школы';
$lead = 'Педагогам дали время на подготовку к нагрузке.';
$body = "Первый абзац & условия.\n\nВторой абзац <script> ]]> \x01для проверки.";
$insert = $db->prepare('INSERT INTO news_articles VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
$day = 86400;
foreach ([0, 2*$day, 2*$day+1, 7*$day, 7*$day+1, 8*$day, 8*$day+1, -1, 100, 200] as $i => $age) {
    $status = [8 => 'withdrawn', 9 => 'draft'][$i] ?? 'published';
    $insert->execute([$i, 'article-' . $i, $status, gmdate('Y-m-d H:i:s', $now - $age), gmdate('Y-m-d H:i:s', $now),
        $title, 'school', $lead, $body, '/uploads/news/../../secret.jpg']);
}
$url = $base . '/novosti/article-0/';
$google = $render('news');
$google->registerXPathNamespace('sm', 'http://www.sitemaps.org/schemas/sitemap/0.9');
$google->registerXPathNamespace('n', 'http://www.google.com/schemas/sitemap-news/0.9');
newsFeedCheck(count($google->xpath('//sm:url')) === 2 && count($google->xpath('//n:news')) === 2
    && (string)$google->xpath('//sm:loc')[0] === $url, 'Google получает канонические URL за 48 часов, включая границу');
newsFeedCheck((string)$google->xpath('//n:publication/n:name')[0] === 'ФГОС-практикум'
    && (string)$google->xpath('//n:publication/n:language')[0] === 'ru'
    && (string)$google->xpath('//n:title')[0] === $title
    && (string)$google->xpath('//n:publication_date')[0] === '2026-12-15T02:30:02+03:00',
    'Издатель, язык, заголовок и время с часовым поясом согласованы с карточкой');

$yandex = $render('yandex')->channel;
$dzen = $render('dzen')->channel;
newsFeedCheck(count($yandex->item) === 6 && count($dzen->item) === 4, 'Яндекс получает публикации за 8 дней, Дзен за 7');
foreach (['Яндекс' => $yandex, 'Дзен' => $dzen] as $name => $channel) {
    $first = $channel->item[0];
    newsFeedCheck((string)$first->link === $url && (string)$first->guid === $url
        && (string)$first->title === $title && (string)$first->description === $lead
        && (string)$first->pubDate === 'Tue, 15 Dec 2026 02:30:02 +0300'
        && (string)$first->category === News::CATEGORIES['school'] && !isset($first->enclosure),
        $name . ' получает оригинальные адреса, рубрику и даты без посторонних файлов');
}
$plain = (string)$yandex->item[0]->children('http://news.yandex.ru')->{'full-text'};
newsFeedCheck($plain === $lead . "\n\n" . str_replace("\x01", '', $body), 'Текст для Яндекса совпадает с видимым текстом статьи');
$html = (string)$dzen->item[0]->children('https://purl.org/rss/1.0/modules/content/')->encoded;
newsFeedCheck((string)$dzen->item[0]->contentType === 'news_only' && substr_count($html, '<p>') === 3
    && !str_contains($html, '<script>') && str_contains($html, '&lt;script&gt; ]]&gt;'), 'Дзен получает безопасный HTML в CDATA для новостного раздела');

$all = $archive();
newsFeedCheck(count($all->url) === 9 && (string)$all->url[1]->loc === $base . '/novosti/'
    && (string)$all->url[8]->loc === $base . '/novosti/article-6/'
    && (string)$all->url[8]->lastmod === '2026-12-15T02:30:02+03:00',
    'Общая карта содержит архив, редакцию и все вышедшие материалы с датой изменения');
$db->exec("UPDATE news_articles SET title = 'Изменённый заголовок' WHERE id = 0");
$edited = $render('dzen')->channel->item[0];
newsFeedCheck((string)$edited->guid === $url && (string)$edited->title === 'Изменённый заголовок',
    'После редактирования заголовка идентификатор остаётся прежним');
(new News($db))->withdraw(0);
newsFeedCheck(count($render('yandex')->channel->item) === 5 && count($render('dzen')->channel->item) === 3
    && count($archive()->url) === 8 && !str_contains(NewsFeed::render($db, 'news', $base, $now), $url),
    'Снятый материал немедленно исчезает из всех лент и обеих карт');
$db->exec('DROP TABLE news_articles');
try {
    $render('news');
    throw new LogicException('Ошибка базы скрыта');
} catch (PDOException $e) {
    newsFeedCheck(true, 'Ошибка базы не подменена пустой лентой');
}
