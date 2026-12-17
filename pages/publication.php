<?php
/**
 * Publication Detail Page (redesigned)
 */

session_start();
require_once __DIR__ . '/../includes/seo-editorial.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/Publication.php';
require_once __DIR__ . '/../classes/PublicationTag.php';
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/article-toc.php';
require_once __DIR__ . '/../includes/course-card.php';

require_once __DIR__ . '/../includes/url-helper.php';

$requestUri = $_SERVER['REQUEST_URI'] ?? '/';
$requestedPath = (string)parse_url($requestUri, PHP_URL_PATH);
$rawQuery = (string)parse_url($requestUri, PHP_URL_QUERY);
$registeredPath = rtrim($requestedPath, '/') . '/';

$redirectWithUtm = static function (string $location) use ($rawQuery): void {
    // Читаем параметры исходного запроса без служебного slug от Apache.
    parse_str($rawQuery, $requestQuery);
    $utm = array_filter($requestQuery, static fn($value, $key): bool =>
        is_string($key) && str_starts_with($key, 'utm_') && is_string($value), ARRAY_FILTER_USE_BOTH);
    header('Location: ' . $location . ($utm ? '?' . http_build_query($utm, '', '&', PHP_QUERY_RFC3986) : ''), true, 301);
    exit;
};
$redirect = publicationSeoPath($registeredPath);
if ($redirect !== $registeredPath) {
    $redirectWithUtm($redirect);
}

$publicationObj = new Publication($db);
preg_match('~^/publikaciya/([a-z0-9-]+)(/?)$~D', $requestedPath, $route);
$slug = $route[1] ?? ($_GET['slug'] ?? null);
$id = $_GET['id'] ?? null;
$fromSlug = is_string($slug) && $slug !== '';
if ($fromSlug) {
    $publication = $publicationObj->getBySlug($slug);
} elseif (is_scalar($id) && $id) {
    $publication = $publicationObj->getById($id);
} else {
    header('Location: /zhurnal/');
    exit;
}

if ($publication && $publication['status'] === 'published' && $publication['source'] === 'blog') {
    // Все адреса журнала для блога сразу ведут на конечную статью, даже если её slug менялся.
    $target = $publication;
    $visited = [];
    while ($target && $target['source'] === 'blog' && !empty($target['redirect_to_slug'])) {
        $visited[$target['slug']] = true;
        $nextSlug = $target['redirect_to_slug'];
        $target = isset($visited[$nextSlug]) ? null : $publicationObj->getBySlug($nextSlug);
    }
    if ($target && $target['source'] === 'blog' && ($blogPath = getPublicationUrl($target)) !== null) {
        $redirectWithUtm($blogPath);
    }
    $publication = null;
} elseif (isset($route[2]) && $route[2] === '') {
    header('Location: ' . $registeredPath . ($rawQuery !== '' ? '?' . $rawQuery : ''), true, 301);
    exit;
} elseif ($publication && $publication['status'] === 'published') {
    // Сохраняем существующие правила склейки пользовательских публикаций.
    if ($fromSlug && !publicationSeoEntry((int)$publication['id']) && !empty($publication['redirect_to_slug'])) {
        header('Location: /publikaciya/' . urlencode($publication['redirect_to_slug']) . '/', true, 301);
        exit;
    }
    if (!$fromSlug && !empty($publication['slug'])) {
        header('Location: /publikaciya/' . urlencode($publication['slug']) . '/', true, 301);
        exit;
    }
}

if (!$publication || $publication['status'] !== 'published') {
    header('HTTP/1.0 404 Not Found');
    $pageTitle = 'Публикация не найдена | ' . PUBLIC_SITE_NAME;
    $rdActivePage = 'zhurnal';
    $additionalCSS = ['/assets/css/competition-detail.css', '/assets/css/journal-redesign.css'];
    include __DIR__ . '/../includes/header-redesign.php';
    ?>
    <section class="rd-section">
      <div class="rd-wrap" style="text-align:center;padding:60px 0;">
        <h1 style="font:800 32px var(--font-sans);color:var(--ink-900);margin-bottom:14px;">Публикация не найдена</h1>
        <p style="color:var(--ink-500);margin-bottom:24px;">Запрашиваемая публикация не существует или была удалена.</p>
        <a href="/zhurnal/" class="rd-btn rd-btn-primary">Перейти к журналу</a>
      </div>
    </section>
    <?php
    include __DIR__ . '/../includes/footer-redesign.php';
    exit;
}


$registeredPublication = publicationSeoEntry((int)$publication['id']);
if ($registeredPublication) {
    $publicationSeoMetadata = array_filter([
        'meta_title' => $registeredPublication['title'] ?? null,
        'meta_description' => $registeredPublication['description'] ?? null,
    ]);
}
if (($registeredPublication['action'] ?? '') === 'HIDE_PENDING_ORIGINAL') {
    $notice = publicationSeoRegistry()['notice'];
    $pageTitle = $publicationSeoMetadata['meta_title'] ?? $notice['heading'];
    $pageDescription = $publicationSeoMetadata['meta_description'] ?? $notice['text'];
    $canonicalUrl = rtrim(SITE_URL, '/') . $registeredPublication['canonical'];
    $robotsContent = 'noindex,follow';
    $skipSeoPageMetadata = true;
    $rdActivePage = 'zhurnal';
    include __DIR__ . '/../includes/header-redesign.php';
    ?>
    <section class="rd-section">
      <div class="rd-wrap">
        <h1><?= htmlspecialchars($notice['heading'], ENT_QUOTES, 'UTF-8') ?></h1>
        <p><?= htmlspecialchars($notice['text'], ENT_QUOTES, 'UTF-8') ?></p>
        <a class="rd-btn rd-btn-primary" href="<?= htmlspecialchars($notice['link']['href'], ENT_QUOTES, 'UTF-8') ?>">
          <?= htmlspecialchars($notice['link']['text'], ENT_QUOTES, 'UTF-8') ?>
        </a>
      </div>
    </section>
    <?php
    include __DIR__ . '/../includes/footer-redesign.php';
    exit;
}

$publicationObj->incrementViews($publication['id']);
$tags = $publicationObj->getTags($publication['id']);
$related = $publicationObj->getRelated($publication['id'], 4);

// Рекомендуемые курсы по теме статьи (3 точки конверсии: сайдбар, CTA, инлайн)
$recommendedCourses = $publicationObj->getRecommendedCourses($publication['id'], 3);
$ctaCourse    = $recommendedCourses[0] ?? null;
// Курсов два — сверху один, внизу другой; курс один — одна и та же карточка
$inlineCourse = $recommendedCourses[1] ?? $ctaCourse;

$ctaCard    = $ctaCourse    ? buildCourseCardData($ctaCourse, $db)    : null;
$inlineCard = $inlineCourse ? buildCourseCardData($inlineCourse, $db) : null;

// Отзывы + рейтинг публикации (единая система reviews / review_stats).
require_once __DIR__ . '/../classes/Review.php';
require_once __DIR__ . '/../includes/review-schema-helper.php';
$reviewEntityType = 'publication';
$reviewEntityId   = (int)$publication['id'];
$reviewObj   = new Review($db);
$reviewStats = $reviewObj->getStats($reviewEntityType, $reviewEntityId);
$reviewList  = $reviewObj->getApproved($reviewEntityType, $reviewEntityId, 20);

// Тело статьи: чистка br-артефактов + автоматическое оглавление по <h2>/<h3>
$articleHtml = normalizeContentHtml($publication['content'] ?? '');
if ($articleHtml !== '') {
    $articleHtml = preg_replace('/<strong>\s*-\s*<br\s*\/?>\s*<\/strong>/i', '<br>&ndash;&nbsp;', $articleHtml);
    $articleHtml = preg_replace('/;\s*-\s*<br\s*\/?>/i', ';<br>&ndash;&nbsp;', $articleHtml);
    $articleHtml = preg_replace('/;\s*-\s*\n/i', ';<br>&ndash;&nbsp;', $articleHtml);
    $articleHtml = preg_replace('/<p>\s*-\s+/i', '<p>&ndash;&nbsp;', $articleHtml);
    $articleHtml = preg_replace('/(<br\s*\/?>){3,}/i', '<br><br>', $articleHtml);
}
$tocData = buildArticleToc($articleHtml);
$articleHtml = $tocData['html'];
$toc = $tocData['toc'];

// Карточка курса ближе к середине статьи — после того, как buildArticleToc()
// проставил якоря, иначе карточка попадёт в оглавление
if ($articleHtml !== '' && $inlineCard) {
    $articleHtml = ccInjectAfterMiddleHeading($articleHtml, renderCourseCard($inlineCard, 'inline'));
}

$authorUrl = '/avtor/' . (int)$publication['user_id'] . '/';

$pageTitle = ($publication['meta_title'] ?: $publication['title']) . ' | ' . PUBLIC_SITE_NAME;
$pageDescription = mb_substr($publication['meta_description'] ?: $publication['annotation'], 0, 160);
$canonicalUrl = SITE_URL . '/publikaciya/' . $publication['slug'] . '/';
$noindex = !$publicationObj->isIndexable($publication);
if ($registeredPublication) {
    $canonicalUrl = rtrim(SITE_URL, '/') . $registeredPublication['canonical'];
    $pageTitle = $publicationSeoMetadata['meta_title'] ?? $pageTitle;
    $pageDescription = $publicationSeoMetadata['meta_description'] ?? $pageDescription;
    $noindex = false;
    $robotsContent = 'index,follow';
}

$rdActivePage = 'zhurnal';
$additionalCSS = [
    '/assets/css/competition-detail.css?v=' . filemtime(__DIR__ . '/../assets/css/competition-detail.css'),
    '/assets/css/journal-redesign.css?v=' . filemtime(__DIR__ . '/../assets/css/journal-redesign.css'),
    '/assets/css/publication-extras.css?v=' . filemtime(__DIR__ . '/../assets/css/publication-extras.css'),
    '/assets/css/share-publication.css?v=' . filemtime(__DIR__ . '/../assets/css/share-publication.css'),
    '/assets/css/reviews.css?v=' . filemtime(__DIR__ . '/../assets/css/reviews.css'),
    '/assets/css/course-card.css?v=' . filemtime(__DIR__ . '/../assets/css/course-card.css'),
];
$additionalJS = [
    '/assets/js/share-publication.js?v=' . filemtime(__DIR__ . '/../assets/js/share-publication.js'),
    '/assets/js/reviews.js?v=' . filemtime(__DIR__ . '/../assets/js/reviews.js'),
    '/assets/js/course-card.js?v=' . filemtime(__DIR__ . '/../assets/js/course-card.js'),
];

$ogType = 'article';
$publicationCover = getPublicationCoverUrl($publication);
$companion = null;
if ($publicationCover && str_starts_with($publicationCover, '/assets/images/blog/journal/')) {
    $ogImageHeight = 675;
    if (($publication['type_slug'] ?? '') === 'article') {
        require_once __DIR__ . '/../classes/PublicationEditorial.php';
        try {
            $companion = (new PublicationEditorial($db))->companion($publication);
        } catch (Throwable $e) {
            // Ошибка отдельного комплекта не должна скрывать публикацию педагога.
            error_log('Ошибка показа практикума #' . (int)$publication['id'] . ' (' . get_class($e) . ')');
            $publicationCover = null;
            unset($ogImageHeight);
        }
    }
}
$ogImage = $publicationCover
    ? rtrim(SITE_URL, '/') . $publicationCover
    : SITE_URL . '/og-image/publication/' . $publication['slug'] . '.jpg';
$pageEditorial = seoEditorial(seoPageData($db), $publication);
$articlePublishedTime = seoPublicationTime($publication['published_at']);
$articleModifiedTime = $pageEditorial['content_updated_at'] ?? null;
$jsonLd = [
    '@context' => 'https://schema.org',
    '@type' => 'Article',
    'headline' => $publication['title'],
    'description' => mb_substr(strip_tags($publication['annotation']), 0, 300),
    'url' => $canonicalUrl,
    'image' => $ogImage,
    'author' => [
        '@type' => 'Person',
        'name' => $publication['author_name'] ?? '',
        'url' => SITE_URL . $authorUrl,
    ],
    'publisher' => [
        '@type' => 'Organization',
        '@id' => rtrim(SITE_URL, '/') . '/#organization',
        'name' => PUBLIC_SITE_NAME,
        'url' => SITE_URL . '/',
        'logo' => SITE_URL . '/assets/images/logo.svg'
    ]
];
if ($articlePublishedTime) $jsonLd['datePublished'] = $articlePublishedTime;
if (!empty($tags)) {
    $jsonLd['keywords'] = array_column($tags, 'name');
}
if ($articleHtml !== '') {
    $jsonLd['articleBody'] = mb_substr(trim(strip_tags($articleHtml)), 0, 5000);
}
require_once __DIR__ . '/../includes/rating-synthetic-helper.php';
$reviewSeedKey = $reviewEntityType . ':' . $reviewEntityId;
$jsonLd['sku'] = syntheticSku($reviewSeedKey);
$jsonLd = applyReviewSchema($jsonLd, $reviewStats, $reviewList, $reviewSeedKey);

$breadcrumbs = [
    ['label' => 'Главная', 'url' => '/'],
    ['label' => 'Журнал', 'url' => '/zhurnal/'],
    ['label' => $publication['title']]
];

include __DIR__ . '/../includes/header-redesign.php';
?>

<section class="rd-section" style="padding-top:0;">
  <div class="rd-wrap">
    <div class="pub-detail-layout">
      <?php if ($companion): ?>
      <div class="pub-editions">
        <?php require __DIR__ . '/../includes/publication-companion.php'; ?>
      <?php endif; ?>

      <article class="pub-article" id="teacher-publication">
        <?php if ($publicationCover && !$companion): ?>
          <img class="pub-cover" src="<?= htmlspecialchars($publicationCover, ENT_QUOTES, 'UTF-8') ?>"
               alt="<?php echo htmlspecialchars($publication['title']); ?>" loading="eager">
        <?php endif; ?>
        <?php if (!empty($publication['type_name'])): ?>
          <span class="pub-type"><?php echo htmlspecialchars($publication['type_name']); ?></span>
        <?php endif; ?>

        <h1><?php echo htmlspecialchars(seoHeading($publication['title'])); ?></h1>

        <div class="pub-meta">
          <div class="author-block">
            <a class="author-avatar" href="<?php echo $authorUrl; ?>"><?php echo htmlspecialchars(mb_substr($publication['author_name'], 0, 1)); ?></a>
            <div class="author-info">
              <a class="author-name" href="<?php echo $authorUrl; ?>"><?php echo htmlspecialchars($publication['author_name']); ?></a>
              <?php if (!empty($publication['author_organization'])): ?>
                <span class="author-org"><?php echo htmlspecialchars($publication['author_organization']); ?></span>
              <?php endif; ?>
            </div>
          </div>
          <div class="meta-stats">
            <?php if ($articlePublishedTime): ?>
            <span class="meta-item">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
              <time datetime="<?= $articlePublishedTime ?>"><?= seoReadableDate($articlePublishedTime) ?></time>
            </span>
            <?php endif; ?>
            <span class="meta-item">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
              Просмотры&nbsp;<?= number_format((int)$publication['views_count'], 0, ',', ' ') ?>
            </span>
          </div>
        </div>

        <?= renderSeoEditorial($seoPage ?? [], $pageEditorial, $authorUrl) ?>

        <?php if (!empty($tags)): ?>
        <div class="pub-tags">
          <?php foreach ($tags as $tag): ?>
            <a href="/zhurnal/?tag=<?php echo urlencode($tag['slug']); ?>" class="pub-tag"><?php echo htmlspecialchars($tag['name']); ?></a>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <div class="pub-annotation">
          <h2>Аннотация</h2>
          <p><?php echo nl2br(htmlspecialchars($publication['annotation'])); ?></p>
        </div>

        <?php if (!empty($toc)): ?>
        <nav class="pub-toc" aria-label="Содержание статьи">
          <div class="pub-toc-title">Содержание</div>
          <ol class="pub-toc-list">
            <?php foreach ($toc as $item): ?>
              <li class="pub-toc-item pub-toc-l<?php echo (int)$item['level']; ?>">
                <a href="#<?php echo htmlspecialchars($item['id']); ?>"><?php echo htmlspecialchars($item['text']); ?></a>
              </li>
            <?php endforeach; ?>
          </ol>
        </nav>
        <?php endif; ?>

        <?php if ($articleHtml !== ''): ?>
          <div class="pub-body"><?php echo $articleHtml; ?></div>
        <?php else: ?>
          <div class="pub-body pub-body--empty"><p>Содержание публикации недоступно для просмотра.</p></div>
        <?php endif; ?>

        <?php include __DIR__ . '/../includes/review-section.php'; ?>

        <?php if ($ctaCard): ?>
        <?php echo renderCourseCard($ctaCard, 'expanded'); ?>
        <?php else: ?>
        <div class="pub-cta-card">
          <h3>Хотите опубликовать свой материал?</h3>
          <p>Поделитесь опытом с&nbsp;коллегами. После публикации можно отдельно оформить свидетельство.</p>
          <a href="/opublikovat/" class="rd-btn">Опубликовать статью
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14m-6-6 6 6-6 6"/></svg>
          </a>
        </div>
        <?php endif; ?>
      </article>
      <?php if ($companion): ?>
      </div>
      <?php endif; ?>

      <!-- Sidebar -->
      <aside class="pub-sidebar">
        <div class="pub-side-card">
          <h3><?= $companion ? 'Об авторе исходной статьи' : 'Об авторе' ?></h3>
          <div class="author-profile">
            <a class="author-avatar" href="<?php echo $authorUrl; ?>"><?php echo htmlspecialchars(mb_substr($publication['author_name'], 0, 1)); ?></a>
            <div>
              <a class="author-name" href="<?php echo $authorUrl; ?>"><?php echo htmlspecialchars($publication['author_name']); ?></a>
              <?php if (!empty($publication['author_organization'])): ?>
                <span class="author-org"><?php echo htmlspecialchars($publication['author_organization']); ?></span>
              <?php endif; ?>
            </div>
          </div>
          <a class="author-profile-link" href="<?php echo $authorUrl; ?>">Все публикации автора →</a>
        </div>

        <?php if (!empty($recommendedCourses)): ?>
        <div class="pub-side-card pub-side-courses">
          <h3>Курсы по теме</h3>
          <ul class="rec-courses-list">
            <?php foreach ($recommendedCourses as $course): ?>
              <li class="rec-course-item">
                <a <?= getCourseUrl($course['slug'], $course['id']) ? 'href="' . htmlspecialchars(getCourseUrl($course['slug'], $course['id']), ENT_QUOTES, 'UTF-8') . '"' : '' ?>>
                  <span class="rec-course-title"><?php echo htmlspecialchars($course['title'], ENT_QUOTES, 'UTF-8'); ?></span>
                  <span class="rec-course-meta"><?php echo (int)$course['hours']; ?> ч. · от <?php echo number_format((float)$course['price'], 0, '.', ' '); ?> ₽</span>
                </a>
              </li>
            <?php endforeach; ?>
          </ul>
          <a class="rec-courses-all" href="/kursy/">Все курсы →</a>
        </div>
        <?php endif; ?>

        <?php if (!empty($related)): ?>
        <div class="pub-side-card">
          <h3>Похожие публикации</h3>
          <ul class="related-list">
            <?php foreach ($related as $rel):
                $relatedUrl = getPublicationUrl($rel);
                if ($relatedUrl === null) continue;
            ?>
              <li>
                <a href="<?= htmlspecialchars($relatedUrl, ENT_QUOTES, 'UTF-8') ?>">
                  <span class="related-title"><?php echo htmlspecialchars($rel['title']); ?></span>
                  <span class="related-author"><?php echo htmlspecialchars(portalPublicationByline($rel), ENT_QUOTES, 'UTF-8'); ?></span>
                </a>
              </li>
            <?php endforeach; ?>
          </ul>
        </div>
        <?php endif; ?>

        <div class="pub-side-card">
          <h3>Поделиться</h3>
          <?php $shareContext = 'publication'; include __DIR__ . '/../includes/share-publication.php'; ?>
        </div>
      </aside>
    </div>
  </div>
</section>

<!-- Final CTA -->
<section class="rd-section" style="padding-bottom:64px;">
  <div class="rd-wrap">
    <div class="rd-final-cta reveal">
      <div>
        <div class="rd-eyebrow">Журнал «ФГОС‑Практикум»</div>
        <h2>Опубликуйте свою работу</h2>
        <p>Размещение после проверки бесплатно. Свидетельство о&nbsp;публикации оформляется по&nbsp;желанию.</p>
      </div>
      <div class="actions">
        <a href="/opublikovat/" class="rd-btn rd-btn-primary">Опубликовать бесплатно</a>
        <a href="/zhurnal/" class="rd-btn rd-btn-ghost">К каталогу</a>
      </div>
    </div>
  </div>
</section>

<?php echo renderCourseCardModal(); ?>

<?php include __DIR__ . '/../includes/footer-redesign.php'; ?>
