<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../classes/News.php';

$slug = $_GET['slug'] ?? '';
$story = is_string($slug) && preg_match('/^[a-z0-9-]+$/D', $slug) ? (new News($db))->bySlug($slug) : null;
if (!$story) {
    require __DIR__ . '/404.php';
    exit;
}
$path = News::url($story);
if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) !== $path) {
    header('Location: ' . $path, true, 301);
    exit;
}

$origin = rtrim(SITE_URL, '/');
$canonicalUrl = $origin . $path;
$categoryName = News::CATEGORIES[$story['category']];
$published = News::date($story['published_at']);
$modified = News::date($story['modified_at'] ?: $story['published_at']);
$articlePublishedTime = $published->format(DATE_ATOM);
$articleModifiedTime = $modified->format(DATE_ATOM);
$pageTitle = $story['title'] . ' | ФГОС-практикум';
$pageDescription = $story['lead'];
$skipSeoPageMetadata = true;
$robotsContent = 'index,follow,max-image-preview:large';
$rdActivePage = 'novosti';
$additionalCSS = ['/assets/css/news.css'];
$ogType = 'article';
$image = $origin . $story['cover_url'];
$ogImage = htmlspecialchars($image, ENT_QUOTES, 'UTF-8');
$paragraphs = News::paragraphs($story);
$sourceLinks = [];
foreach (['source_url' => $story['source_name'], 'document_url' => 'Официальный документ'] as $field => $label) {
    $url = $story[$field] ?? '';
    if (str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL)) {
        $sourceLinks[$url] ??= $label;
    }
}
$author = ['@type' => 'Organization', 'name' => 'Редакция «ФГОС-практикума»', 'url' => $origin . '/novosti/redakciya/'];
$jsonLd = [
    '@context' => 'https://schema.org',
    '@type' => 'NewsArticle',
    'mainEntityOfPage' => ['@type' => 'WebPage', '@id' => $canonicalUrl],
    'url' => $canonicalUrl,
    'headline' => $story['title'],
    'description' => $story['lead'],
    'articleSection' => $categoryName,
    'articleBody' => implode("\n\n", array_merge([$story['lead']], $paragraphs)),
    'image' => ['@type' => 'ImageObject', 'url' => $image, 'width' => 1200, 'height' => 630],
    'author' => $author,
    'publisher' => [
        '@type' => 'Organization', 'name' => 'ФГОС-практикум', 'url' => $origin . '/',
        'logo' => ['@type' => 'ImageObject', 'url' => $origin . '/assets/images/logo.svg'],
    ],
    'datePublished' => $articlePublishedTime,
    'dateModified' => $articleModifiedTime,
    'isAccessibleForFree' => true,
    'inLanguage' => 'ru-RU',
    'isBasedOn' => array_keys($sourceLinks),
];

require __DIR__ . '/../includes/header-redesign.php';
$escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
?>
<article class="news-story">
  <header>
    <div class="news-meta">
      <a href="/novosti/rubrika/<?= $escape($story['category']) ?>/"><?= $escape($categoryName) ?></a>
      <time datetime="<?= $articlePublishedTime ?>"><?= $published->format('d.m.Y, H:i') ?> мск</time>
    </div>
    <h1><?= $escape($story['title']) ?></h1>
    <p class="news-lead"><?= $escape($story['lead']) ?></p>
    <div class="news-byline">
      <a href="/novosti/redakciya/" rel="author"><?= $escape($author['name']) ?></a>
      <?php if ($modified > $published): ?>
        <span>Обновлено <time datetime="<?= $articleModifiedTime ?>"><?= $modified->format('d.m.Y, H:i') ?> мск</time></span>
      <?php endif; ?>
    </div>
    <img class="news-cover" src="<?= $escape($story['cover_url']) ?>" width="1200" height="630" alt="" fetchpriority="high">
  </header>
  <div class="news-copy">
    <?php foreach ($paragraphs as $paragraph): ?>
      <p><?= $escape($paragraph) ?></p>
    <?php endforeach; ?>
  </div>
  <footer class="news-notes">
    <h2><?= count($sourceLinks) > 1 ? 'Первоисточники' : 'Первоисточник' ?></h2>
    <?php foreach ($sourceLinks as $link => $name): ?>
      <a class="news-source" href="<?= $escape($link) ?>" rel="noopener noreferrer" target="_blank"><?= $escape($name) ?> <span aria-hidden="true">↗</span></a>
    <?php endforeach; ?>
    <p>ChatGPT подготовил текст и автоматически сверил факты с первоисточником. <a href="/novosti/redakciya/#ispravleniya">Сообщить об ошибке</a></p>
  </footer>
  <a class="news-more" href="/novosti/">Все новости <span aria-hidden="true">→</span></a>
</article>
<?php require __DIR__ . '/../includes/footer-redesign.php'; ?>
