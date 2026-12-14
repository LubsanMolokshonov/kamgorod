<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../classes/News.php';
require_once __DIR__ . '/../includes/catalog-seo.php';

$news = new News($db);
$category = $_GET['category'] ?? null;
if ($category !== null && (!is_string($category) || !isset(News::CATEGORIES[$category]))) {
    require __DIR__ . '/404.php';
    exit;
}
try {
    $page = catalogPageNumber($_GET['page'] ?? 1);
} catch (InvalidArgumentException $e) {
    require __DIR__ . '/404.php';
    exit;
}

$perPage = 20;
$total = $news->countPublished($category);
$pages = max(1, (int)ceil($total / $perPage));
if ($page > $pages) {
    require __DIR__ . '/404.php';
    exit;
}
$base = $category === null ? '/novosti/' : '/novosti/rubrika/' . $category . '/';
$path = catalogPageUrl($base, $page);
if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) !== $path) {
    header('Location: ' . $path, true, 301);
    exit;
}
$offset = ($page - 1) * $perPage;
$stories = $news->published($perPage, $offset, $category);
$heading = $category === null ? 'Новости для педагогов' : News::CATEGORIES[$category];
$origin = rtrim(SITE_URL, '/');
$canonicalUrl = $origin . $path;
$pageTitle = $heading . ($page > 1 ? ' — страница ' . $page : '') . ' | ФГОС-практикум';
$pageDescription = $category === null
    ? 'Новости образования для учителей и воспитателей. Изменения в программах и экзаменах, сроки и документы с пояснениями для педагогов.'
    : 'Свежие новости в рубрике «' . $heading . '» с пояснениями для педагогов и ссылками на официальные источники.';
if ($page > 1) $pageDescription .= ' Страница ' . $page . '.';
$robotsContent = $stories ? 'index,follow,max-image-preview:large' : 'noindex,follow';
$rdActivePage = 'novosti';
$additionalCSS = ['/assets/css/news.css'];
$skipSeoPageMetadata = true;
$jsonLd = [
    '@context' => 'https://schema.org',
    '@type' => 'CollectionPage',
    'name' => $heading,
    'description' => $pageDescription,
    'url' => $canonicalUrl,
    'inLanguage' => 'ru-RU',
];
if ($stories) {
    $list = [];
    foreach ($stories as $idx => $item) {
        $list[] = ['@type' => 'ListItem', 'position' => $offset + $idx + 1,
            'name' => $item['title'], 'url' => $origin . News::url($item)];
    }
    $jsonLd['mainEntity'] = ['@type' => 'ItemList', 'numberOfItems' => $total, 'itemListElement' => $list];
}

require __DIR__ . '/../includes/header-redesign.php';
$escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
?>
<section class="rd-wrap news-hub" aria-labelledby="news-heading">
  <header class="news-mast">
    <h1 id="news-heading"><?= $escape($heading) ?></h1>
    <div class="news-tools">
      <a href="/novosti/redakciya/">О редакции</a>
      <a href="/novosti/rss.xml" type="application/rss+xml" aria-label="RSS новостей">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" aria-hidden="true"><circle cx="5" cy="19" r="1.5" fill="currentColor"/><path d="M4 10a10 10 0 0 1 10 10M4 4a16 16 0 0 1 16 16"/></svg>
        RSS
      </a>
    </div>
  </header>
  <nav class="news-topics" aria-label="Рубрики новостей">
    <a href="/novosti/"<?= $category === null ? ' aria-current="true"' : '' ?>>Все новости</a>
    <?php foreach (News::CATEGORIES as $key => $name): ?>
      <a href="/novosti/rubrika/<?= $escape($key) ?>/"<?= $category === $key ? ' aria-current="true"' : '' ?>><?= $escape($name) ?></a>
    <?php endforeach; ?>
  </nav>

  <?php if (!$stories): ?>
    <div class="news-empty">
      <?php if ($category !== null): ?>
        <p>Публикаций в этой рубрике пока нет.</p>
        <a class="news-more" href="/novosti/">Перейти ко всем новостям <span aria-hidden="true">→</span></a>
      <?php else: ?>
        <p>Здесь появятся первые новости образования с пояснениями для педагогов.</p>
        <a class="news-more" href="/novosti/redakciya/">Как мы отбираем новости <span aria-hidden="true">→</span></a>
      <?php endif; ?>
    </div>
  <?php endif; ?>
  <?php foreach ($stories as $i => $item):
      $time = News::date($item['published_at']); ?>
    <article class="news-row<?= $i === 0 && $page === 1 ? ' news-feature' : '' ?>">
      <a class="news-link" href="<?= $escape(News::url($item)) ?>">
        <img src="<?= $escape($item['cover_url']) ?>" width="1200" height="630" alt="" <?= $i === 0 ? 'fetchpriority="high"' : 'loading="lazy"' ?>>
        <div>
          <div class="news-meta">
            <span><?= $escape(News::CATEGORIES[$item['category']]) ?></span>
            <time datetime="<?= $time->format(DATE_ATOM) ?>"><?= $time->format('d.m.Y, H:i') ?> мск</time>
          </div>
          <h2><?= $escape($item['title']) ?></h2>
          <p><?= $escape($item['lead']) ?></p>
        </div>
      </a>
    </article>
  <?php endforeach; ?>
  <?php if ($pages > 1): ?>
    <nav class="news-pager" aria-label="Страницы новостей">
      <?php if ($page > 1): ?>
        <a rel="prev" href="<?= $escape(catalogPageUrl($base, $page - 1)) ?>">← Новее</a>
      <?php endif; ?>
      <span aria-current="page"><?= $page ?> из <?= $pages ?></span>
      <?php if ($page < $pages): ?>
        <a rel="next" href="<?= $escape(catalogPageUrl($base, $page + 1)) ?>">Раньше →</a>
      <?php endif; ?>
    </nav>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/footer-redesign.php'; ?>
