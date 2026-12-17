<?php
/**
 * Blog Post Detail Page
 * /blog/{slug}/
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
require_once __DIR__ . '/../classes/BlogComment.php';
require_once __DIR__ . '/../includes/blog-discussion.php';
require_once __DIR__ . '/../includes/catalog-choice-content.php';
require_once __DIR__ . '/../includes/blog-editorial.php';

$publicationObj = new Publication($db);

$slug = $_GET['slug'] ?? null;
if (!$slug) {
    header('Location: /blog/');
    exit;
}

$publication = $publicationObj->getBySlug($slug);
if ($publication && !empty($publication['redirect_to_slug'])) {
    header('Location: /blog/' . urlencode($publication['redirect_to_slug']) . '/', true, 301);
    exit;
}

if (!$publication || $publication['status'] !== 'published' || $publication['source'] !== 'blog') {
    header('HTTP/1.0 404 Not Found');
    $pageTitle = 'Статья не найдена | ' . PUBLIC_SITE_NAME;
    $rdActivePage = 'blog';
    $additionalCSS = ['/assets/css/competition-detail.css', '/assets/css/journal-redesign.css'];
    include __DIR__ . '/../includes/header-redesign.php';
    ?>
    <section class="rd-section">
      <div class="rd-wrap" style="text-align:center;padding:60px 0;">
        <h1 style="font:800 32px var(--font-sans);color:var(--ink-900);margin-bottom:14px;">Статья не найдена</h1>
        <p style="color:var(--ink-500);margin-bottom:24px;">Запрашиваемая статья не существует или была удалена.</p>
        <a href="/blog/" class="rd-btn rd-btn-primary">Перейти в блог</a>
      </div>
    </section>
    <?php
    include __DIR__ . '/../includes/footer-redesign.php';
    exit;
}

blogVoteToken(); // Cookie создаётся до HTML: параллельные отправки используют один идентификатор.
$discussion = new BlogComment($db);
$discussionBefore = max(0, (int)($_GET['comments_before'] ?? 0));
$discussionPage = $discussion->threads((int)$publication['id'], $discussionBefore);
$discussionStats = $discussion->stats((int)$publication['id']);
$publicationObj->incrementViews($publication['id']);
$tags = $publicationObj->getTags($publication['id']);
$articleSlug = $publication['slug'];
$pilotArticles = require __DIR__ . '/../includes/blog-related-content.php';
$pilot = $pilotArticles[$articleSlug] ?? null;
$related = $pilot
    ? $publicationObj->getPublishedBlogBySlugs($pilot['related'])
    : $publicationObj->getRelated((int)$publication['id'], 4, 'blog');

$pilotLinks = $pilot['files'] ?? [];
$pilotLearning = null;
if (isset($pilot['material'])) {
    require_once __DIR__ . '/../classes/Material.php';
    $material = (new Material($db))->getBySlug($pilot['material']);
    if ($material && $material['status'] === 'published' && (int)$material['token_cost'] === 0
        && ((int)$material['is_generated'] === 0 || (int)$material['is_unlocked'] === 1) && !empty($material['content'])) {
        $pilotLinks[] = [
            'href' => '/material/' . rawurlencode($material['slug']) . '/',
            'label' => $material['title'] . ' · бесплатный материал ФОП',
        ];
    }
}
if (isset($pilot['course'])) {
    $course = (new Course($db))->getBySlug($pilot['course']);
    $courseUrl = $course ? getCourseUrl($course['slug'], $course['id']) : null;
    if ($courseUrl) $pilotLearning = ['href' => $courseUrl, 'label' => 'Курс · ' . $course['title']];
}
if (isset($pilot['competition'])) {
    require_once __DIR__ . '/../classes/Competition.php';
    $competition = (new Competition($db))->getBySlug($pilot['competition']);
    $competitionUrl = $competition ? getCompetitionUrl($competition['slug']) : null;
    if ($competitionUrl) $pilotLearning = ['href' => $competitionUrl, 'label' => 'Конкурс · ' . $competition['title']];
}
if ($pilotLearning) $pilotLinks[] = $pilotLearning;

$isClassroomArticle = $articleSlug === 'razgovory-o-vazhnom-2026-2027';
$isSchoolStandardsArticle = $articleSlug === 'fgos-2026-2027-izmeneniya-dlya-uchitelya';
$hasEditorialRecommendations = $isClassroomArticle || $isSchoolStandardsArticle;
$recommendedCourses = ($pilot || $hasEditorialRecommendations)
    ? []
    : $publicationObj->getRecommendedCourses($publication['id'], 3, allowPopularFallback: false);
$ctaCourse = $recommendedCourses[0] ?? null;
$inlineCourse = $recommendedCourses[1] ?? null;
$ctaCard = $ctaCourse ? buildCourseCardData($ctaCourse, $db) : null;
$inlineCard = $inlineCourse ? buildCourseCardData($inlineCourse, $db) : null;

require_once __DIR__ . '/../includes/url-helper.php';
$articleHtml = normalizeContentHtml($publication['content'] ?? '');
$articleHtml = renderPublishedBlogLinks($articleHtml, $db);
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
// В микроразметку передаём только текст статьи, без рекламной карточки.
$articleBody = trim(strip_tags($articleHtml));

if ($articleHtml !== '' && $inlineCard) {
    $articleHtml = ccInjectAfterMiddleHeading($articleHtml, renderCourseCard($inlineCard, 'inline'));
}

$classroomCourseUrl = null;
if ($isClassroomArticle) {
    $catalogChoice = catalogChoiceContent('/blog/' . $articleSlug . '/');
    $classroomCourse = (new Course($db))->getBySlug('deyatelnost-klassnogo-rukovoditelya-v-oblasti-vospitaniya-obuchayuschihsya-v-sootvetstvii-s-fgos');
    if ($classroomCourse) {
        $classroomCourseUrl = getCourseUrl($classroomCourse['slug'], $classroomCourse['id']);
    }
}

$seoTitle = !empty($publication['meta_title']) ? $publication['meta_title'] : $publication['title'];
$seoDescription = !empty($publication['meta_description']) ? $publication['meta_description'] : $publication['annotation'];
$pageTitle = $seoTitle . ' | ' . PUBLIC_SITE_NAME;
$pageDescription = mb_substr($seoDescription, 0, 160);
$canonicalUrl = SITE_URL . '/blog/' . $publication['slug'] . '/';
$noindex = !empty($publication['noindex']);
if ($discussionBefore > 0 && !$noindex) $robotsContent = 'noindex,follow';

$rdActivePage = 'blog';
$additionalCSS = [
    '/assets/css/reviews.css',
    '/assets/css/blog-discussion.css',
    '/assets/css/blog-print-kit.css',
    '/assets/css/competition-detail.css?v=' . filemtime(__DIR__ . '/../assets/css/competition-detail.css'),
    '/assets/css/journal-redesign.css?v=' . filemtime(__DIR__ . '/../assets/css/journal-redesign.css'),
    '/assets/css/publication-extras.css?v=' . filemtime(__DIR__ . '/../assets/css/publication-extras.css'),
    '/assets/css/course-card.css?v=' . filemtime(__DIR__ . '/../assets/css/course-card.css'),
];
$additionalJS = [
    '/assets/js/blog-discussion.js',
    '/assets/js/course-card.js?v=' . filemtime(__DIR__ . '/../assets/js/course-card.js'),
];
if ($hasEditorialRecommendations) {
    $additionalJS[] = '/assets/js/blog-course-recommendation.js';
}

$ogType = 'article';
$ogImage = !empty($publication['cover_image_url'])
    ? (preg_match('~^https?://~i', $publication['cover_image_url']) ? $publication['cover_image_url'] : SITE_URL . '/' . ltrim($publication['cover_image_url'], '/'))
    : SITE_URL . '/assets/images/og-journal.jpg';

$blogSeoPage = seoPageData($db, '/blog/' . $articleSlug . '/');
$practiceMaterial = blogPracticeMaterial($db, $publication['slug']);

// Разметка редакционной статьи и опубликованного обсуждения.
$pageEditorial = blogEditorialFields($publication, $blogSeoPage);
$byline = seoBlogAuthor($pageEditorial);
$bylineUrl = $pageEditorial['author_url'] ?? '/redakciya/';
$articlePublishedTime = seoPublicationTime($publication['published_at']);
$articleModifiedTime = $pageEditorial['content_updated_at'] ?? null;
$jsonLd = [
    '@context' => 'https://schema.org',
    '@type' => 'BlogPosting',
    '@id' => $canonicalUrl . '#article',
    'mainEntityOfPage' => ['@type' => 'WebPage', '@id' => $canonicalUrl],
    'inLanguage' => 'ru-RU',
    'isPartOf' => ['@type' => 'Blog', '@id' => SITE_URL . '/blog/#blog', 'url' => SITE_URL . '/blog/', 'name' => 'Блог'],
    'headline' => $publication['title'],
    'description' => mb_substr(strip_tags($seoDescription), 0, 300),
    'url' => SITE_URL . '/blog/' . $publication['slug'] . '/',
    'image' => $ogImage,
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
if ($articleBody !== '') {
    $jsonLd['articleBody'] = mb_substr($articleBody, 0, 5000);
}

$breadcrumbJsonLd = [
    '@context' => 'https://schema.org',
    '@type' => 'BreadcrumbList',
    'itemListElement' => [
        ['@type' => 'ListItem', 'position' => 1, 'name' => 'Главная', 'item' => SITE_URL . '/'],
        ['@type' => 'ListItem', 'position' => 2, 'name' => 'Блог', 'item' => SITE_URL . '/blog/'],
        ['@type' => 'ListItem', 'position' => 3, 'name' => $publication['title']],
    ],
];
$jsonLd = blogDiscussionSchema($jsonLd, $discussionStats, $discussionPage['rows']);
$jsonLdArray = [$jsonLd, $breadcrumbJsonLd];

// Редакционные страницы открывают все ссылки в новой вкладке, включая шаблонные.
// Пропускаем скрипты, стили и комментарии: их содержимое не является HTML-ссылками.
ob_start(static function (string $html): string {
    return preg_replace_callback(
        '~<!--.*?-->(*SKIP)(*F)|<(script|style)\b[^>]*>.*?</\1\s*>(*SKIP)(*F)|<a\b(?:[^>\x22\x27]|\x22[^\x22]*\x22|\x27[^\x27]*\x27)*>~is',
        static function (array $match): string {
            if (preg_match('~href=[\"\'](?:#|\?comments_before=)~i', $match[0])) return $match[0];
            $tag = preg_replace(
                '~\x22[^\x22]*\x22(*SKIP)(*F)|\x27[^\x27]*\x27(*SKIP)(*F)|\s+(?:target|rel)\s*=\s*(?:\x22[^\x22]*\x22|\x27[^\x27]*\x27|[^\s>]+)~i',
                '',
                $match[0]
            );
            $rel = str_contains($match[0], 'rel="author"') ? 'author noopener noreferrer' : 'noopener noreferrer';
            return substr($tag, 0, -1) . ' target="_blank" rel="' . $rel . '">';
        },
        $html
    ) ?? $html;
});
include __DIR__ . '/../includes/header-redesign.php';
?>

<section class="rd-section" style="padding-top:0;">
  <div class="rd-wrap">
    <div class="pub-detail-layout">
      <article class="pub-article pub-article--blog">
        <?php if (!empty($publication['cover_image_url'])): ?>
          <img class="pub-cover" src="<?php echo htmlspecialchars($publication['cover_image_url']); ?>"
               alt="<?php echo htmlspecialchars($publication['title']); ?>" loading="eager">
        <?php endif; ?>
        <?php if (!empty($publication['type_name'])): ?>
          <span class="pub-type"><?php echo htmlspecialchars($publication['type_name']); ?></span>
        <?php endif; ?>

        <h1><?php echo htmlspecialchars(seoHeading($publication['title'])); ?></h1>

        <div class="pub-meta">
          <div class="author-block">
            <div class="author-info">
              <a class="author-name" rel="author" href="<?= htmlspecialchars($bylineUrl, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($byline['name'], ENT_QUOTES, 'UTF-8') ?></a>
              <?php if (!empty($pageEditorial['author_role'])): ?>
                <span class="author-org"><?= htmlspecialchars($pageEditorial['author_role'], ENT_QUOTES, 'UTF-8') ?></span>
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

        <?= renderSeoEditorial($seoPage ?? [], $pageEditorial, $bylineUrl) ?>

        <?php if (!empty($tags)): ?>
        <div class="pub-tags">
          <?php foreach ($tags as $tag): ?>
            <a href="/blog/?tag=<?php echo urlencode($tag['slug']); ?>" class="pub-tag"><?php echo htmlspecialchars($tag['name']); ?></a>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <?php if (!empty($publication['annotation'])): ?>
        <div class="pub-annotation">
          <p><?php echo nl2br(htmlspecialchars($publication['annotation'])); ?></p>
        </div>
        <?php endif; ?>

        <?php if (in_array($publication['slug'], ['poslovicy-o-trude', 'poslovicy-o-vremenah-goda'], true)):
          $kitPath = '/assets/docs/' . $publication['slug']; ?>
          <aside class="blog-print-kit" aria-label="Материалы для печати">
            <strong>Комплект для занятия</strong>
            <p>Шесть карточек, задания и подсказки для педагога можно скачать бесплатно без регистрации. Распечатайте три листа А4 с одной стороны, чтобы разрезать карточки.</p>
            <div class="blog-print-actions">
              <a href="<?= $kitPath ?>.pdf" download>Для печати · PDF</a>
              <a href="<?= $kitPath ?>.docx" download>Для редактирования · DOCX</a>
            </div>
          </aside>
        <?php endif; ?>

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
          <div class="pub-body pub-body--blog"><?php echo $articleHtml; ?></div>
        <?php else: ?>
          <div class="pub-body pub-body--empty"><p>Содержание статьи недоступно для просмотра.</p></div>
        <?php endif; ?>

        <?php
        require_once __DIR__ . '/../includes/fgos-guide.php';
        $guidePath = fgosBlogLinks()[$publication['slug']] ?? null;
        if ($guidePath): ?>
          <p class="pub-annotation"><a href="<?= htmlspecialchars($guidePath, ENT_QUOTES, 'UTF-8') ?>">Справочник воспитателя — <?= fgosEscape(fgosGuidePages()[$guidePath]['h1']) ?></a></p>
        <?php endif; ?>
        <?php if ($practiceMaterial): ?>
          <section class="seo-editorial" aria-label="Материал к занятию">
            <strong>Бесплатно к занятию</strong>
            <p><a href="/material/<?= rawurlencode($practiceMaterial['slug']) ?>/"><?= htmlspecialchars($practiceMaterial['title'], ENT_QUOTES, 'UTF-8') ?></a></p>
          </section>
        <?php endif; ?>

        <?php if ($hasEditorialRecommendations): ?>
          <section class="pub-body catalog-choice" data-blog-course-recommendation="<?= catalogChoiceEscape($articleSlug) ?>">
            <?php if ($isClassroomArticle): ?>
              <h2><?= catalogChoiceEscape($catalogChoice['intro']) ?></h2>
              <?php renderCatalogChoiceContent($catalogChoice); ?>
              <?php if ($classroomCourseUrl): ?>
                <p>Например, посмотрите <a href="<?= catalogChoiceEscape($classroomCourseUrl) ?>">программу о деятельности классного руководителя в области воспитания</a>.</p>
              <?php endif; ?>
            <?php else: ?>
              <h2>Повышение квалификации для школьного учителя</h2>
              <p>Если изменения в программе затрагивают вашу работу, сравните <a href="/kursy/povyshenie-kvalifikatsii/dlya-uchiteley/">курсы повышения квалификации для учителей</a> по предмету и учебным задачам. Для 1–4 классов есть <a href="/kursy/povyshenie-kvalifikatsii/nachalnaya-shkola/">отдельная подборка для учителей начальных классов</a>.</p>
            <?php endif; ?>
          </section>
        <?php elseif ($ctaCard): ?>
          <?php echo renderCourseCard($ctaCard, 'expanded'); ?>
        <?php endif; ?>
        <?php include __DIR__ . '/../includes/blog-discussion-section.php'; ?>
      </article>

      <!-- Sidebar -->
      <aside class="pub-sidebar">
        <?php if ($pilotLinks): ?>
        <section class="pub-side-card" aria-labelledby="blog-resources-heading">
          <h3 id="blog-resources-heading">По теме статьи</h3>
          <ul class="related-list">
            <?php foreach ($pilotLinks as $link): ?>
              <li><a href="<?= htmlspecialchars($link['href'], ENT_QUOTES, 'UTF-8') ?>"><span class="related-title"><?= htmlspecialchars($link['label'], ENT_QUOTES, 'UTF-8') ?></span></a></li>
            <?php endforeach; ?>
          </ul>
          <?php if (!$pilotLearning): ?>
            <a class="rec-courses-all" href="<?= htmlspecialchars($pilot['catalog'], ENT_QUOTES, 'UTF-8') ?>">Перейти в каталог курсов →</a>
          <?php endif; ?>
        </section>
        <?php elseif (!empty($recommendedCourses)): ?>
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
        <?php elseif (!$hasEditorialRecommendations): ?>
        <div class="pub-side-card">
          <a class="rec-courses-all" href="<?= htmlspecialchars($pilot['catalog'] ?? '/kursy/', ENT_QUOTES, 'UTF-8') ?>">Перейти в каталог курсов →</a>
        </div>
        <?php endif; ?>

        <?php if (!empty($related)): ?>
        <div class="pub-side-card">
          <h3>Похожие статьи</h3>
          <ul class="related-list">
            <?php foreach (array_slice($related, 0, 4) as $rel): ?>
              <li>
                <a href="/blog/<?php echo urlencode($rel['slug']); ?>/">
                  <span class="related-title"><?php echo htmlspecialchars($rel['title']); ?></span>
                </a>
              </li>
            <?php endforeach; ?>
          </ul>
        </div>
        <?php endif; ?>

      </aside>
    </div>
  </div>
</section>

<?php if ($ctaCard || $inlineCard) echo renderCourseCardModal(); ?>

<?php include __DIR__ . '/../includes/footer-redesign.php'; ob_end_flush(); ?>
