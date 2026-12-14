<?php
/**
 * Journal Landing & Catalog Page (redesigned)
 * /zhurnal/
 */

session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/Publication.php';
require_once __DIR__ . '/../classes/PublicationType.php';
require_once __DIR__ . '/../classes/PublicationTag.php';
require_once __DIR__ . '/../classes/AudienceCategory.php';
require_once __DIR__ . '/../classes/AudienceType.php';
require_once __DIR__ . '/../includes/seo-url.php';
require_once __DIR__ . '/../includes/url-helper.php';
require_once __DIR__ . '/../includes/catalog-meta.php';
require_once __DIR__ . '/../includes/catalog-seo.php';

$publicationObj = new Publication($db);
$typeObj = new PublicationType($db);
$tagObj = new PublicationTag($db);

$selectedCategory = $_GET['ac'] ?? '';
$selectedType = $_GET['at'] ?? '';
$selectedSpec = $_GET['as'] ?? '';

$tagSlug = $_GET['tag'] ?? null;
$typeSlug = $_GET['type'] ?? null;
$sort = $_GET['sort'] ?? 'date';
$search = $_GET['q'] ?? '';

foreach ([$selectedCategory, $selectedType, $selectedSpec, $tagSlug, $typeSlug, $sort, $search] as $filter) {
    if ($filter !== null && !is_string($filter)) catalogNotFound();
}
$search = mb_substr(trim($search), 0, 200);
if (($selectedType !== '' && $selectedCategory === '') || ($selectedSpec !== '' && $selectedType === '')) catalogNotFound();
$journalPathOptions = [
    'ac' => $selectedCategory,
    'at' => $selectedType,
    'as' => $selectedSpec,
    'type' => $typeSlug,
];
$journalBase = parse_url(buildSeoUrl('zhurnal', $journalPathOptions), PHP_URL_PATH);
$journalPathQueryKeys = $selectedCategory !== '' ? ['ac', 'at', 'as'] : [];
if ($selectedCategory === '' && isset(PUBLICATION_TYPE_URL_MAP[$typeSlug])) $journalPathQueryKeys[] = 'type';

// Audience segmentation (3-level)
$audienceCatObj = new AudienceCategory($db);
$audienceTypeObj = new AudienceType($db);
$audienceCategories = $audienceCatObj->getAll();

$selectedCategoryData = null;
$audienceTypes = [];
$selectedTypeData = null;
$audienceSpecializations = [];
$selectedSpecData = null;

if ($selectedCategory !== '') {
    $selectedCategoryData = $audienceCatObj->getBySlug($selectedCategory);
    if (!$selectedCategoryData) catalogNotFound();
    $audienceTypes = $audienceCatObj->getAudienceTypes($selectedCategoryData['id']);
}
if ($selectedType !== '') {
    $selectedTypeData = $audienceTypeObj->getBySlug($selectedType);
    if (!$selectedTypeData || (int)$selectedTypeData['category_id'] !== (int)$selectedCategoryData['id']) catalogNotFound();
    $audienceSpecializations = $audienceTypeObj->getSpecializations($selectedTypeData['id']);
}

// Журнал показывает материалы; размещение вынесено в отдельную посадочную.
$showLanding = false;

$currentTag = null;
$currentType = null;
if ($tagSlug) { $currentTag = $tagObj->getBySlug($tagSlug); }
if ($typeSlug) { $currentType = $typeObj->getBySlug($typeSlug); }
if (($tagSlug !== null && $tagSlug !== '' && !$currentTag) || ($typeSlug !== null && $typeSlug !== '' && !$currentType)) catalogNotFound();

$filters = ['sort' => $sort];
if ($currentTag) { $filters['tag_id'] = $currentTag['id']; }
if ($currentType) { $filters['type_id'] = $currentType['id']; }
if ($selectedCategoryData) { $filters['category_id'] = $selectedCategoryData['id']; }
if ($selectedTypeData) { $filters['audience_type_id'] = $selectedTypeData['id']; }
if ($selectedSpec !== '') {
    require_once __DIR__ . '/../classes/AudienceSpecialization.php';
    $specObj = new AudienceSpecialization($db);
    $selectedSpecData = $specObj->getBySlugAndAudienceType($selectedTypeData['id'], $selectedSpec);
    if (!$selectedSpecData) catalogNotFound();
    $filters['specialization_id'] = $selectedSpecData['id'];
}

$page = requestedArchivePage($journalBase, $journalPathQueryKeys);
$perPage = 12;
$offset = ($page - 1) * $perPage;
if ($search !== '') {
    $filters['q'] = $search;
    $filters['indexable_only'] = true;
}
$totalCount = (int)$publicationObj->countPublished($filters);
$totalPages = max(1, (int)ceil($totalCount / $perPage));
if ($page > $totalPages) catalogNotFound();
$publications = $publicationObj->getPublished($perPage, $offset, $filters);

$subjects = $tagObj->getSubjects();
$types = $typeObj->getWithCounts();

$publicationFilterKeys = array_intersect_key($filters, array_flip(['tag_id', 'type_id', 'q', 'indexable_only']));
$availableCategories = $publicationObj->getPublishedAudienceFacetIds('category_id', $publicationFilterKeys);
$audienceCategories = array_filter($audienceCategories, static fn(array $item): bool => in_array((int)$item['id'], $availableCategories, true));
if ($audienceTypes) {
    $availableTypes = $publicationObj->getPublishedAudienceFacetIds('audience_type_id', $publicationFilterKeys + ['category_id' => $filters['category_id']]);
    $audienceTypes = array_filter($audienceTypes, static fn(array $item): bool => in_array((int)$item['id'], $availableTypes, true));
}
if ($audienceSpecializations) {
    $availableSpecializations = $publicationObj->getPublishedAudienceFacetIds('specialization_id', $publicationFilterKeys
        + ['category_id' => $filters['category_id'], 'audience_type_id' => $filters['audience_type_id']]);
    $audienceSpecializations = array_filter($audienceSpecializations, static fn(array $item): bool => in_array((int)$item['id'], $availableSpecializations, true));
}

// Динамические H1/title/description
$hasAudience = $selectedCategoryData || $selectedTypeData || !empty($selectedSpecData);
$audiencePhrase = buildAudiencePhrase($selectedCategoryData, $selectedTypeData, $selectedSpecData);

if ($currentTag) {
    $tagName = $currentTag['name'];
    $h1Plain = 'Публикации по теме «' . $tagName . '»';
    $h1Html = 'Публикации по теме <span class="accent">«' . htmlspecialchars($tagName, ENT_QUOTES, 'UTF-8') . '»</span>';
    $pageTitle = ($currentTag['meta_title'] ?: ($tagName . ' — публикации в педагогическом журнале')) . ' | ' . PUBLIC_SITE_NAME;
    $pageDescription = $currentTag['meta_description']
        ?? ('Статьи и методические разработки по теме «' . $tagName . '» — публикация бесплатна, свидетельство оформляется по желанию.');
} elseif ($currentType) {
    $typeName = $currentType['name'];
    $h1Plain = $typeName . ' в педагогическом журнале';
    $h1Html = htmlspecialchars($typeName, ENT_QUOTES, 'UTF-8') . ' <span class="accent">в педагогическом журнале</span>';
    $pageTitle = $typeName . ' — публикация в педагогическом онлайн-журнале | ' . PUBLIC_SITE_NAME;
    $pageDescription = 'Читайте материалы раздела «' . $typeName . '»: авторские педагогические идеи, примеры и разработки для образовательной практики.';
} elseif ($hasAudience) {
    $h1Plain = 'Публикации для ' . $audiencePhrase;
    $h1Html = 'Публикации для <span class="accent">' . htmlspecialchars($audiencePhrase, ENT_QUOTES, 'UTF-8') . '</span>';
    $pageTitle = $h1Plain . ' — педагогический онлайн-журнал | ' . PUBLIC_SITE_NAME;
    $pageDescription = 'Читайте статьи и методические разработки для ' . $audiencePhrase . ': идеи для занятий, опыт коллег и авторские педагогические материалы.';
} else {
    // Fallback (страница без фильтров) — hero-CTA сохраняем
    $h1Plain = 'Электронный педагогический журнал';
    $h1Html = 'Электронный <span class="accent">педагогический журнал</span>';
    $pageTitle = 'Педагогический онлайн-журнал — статьи и методические разработки | ' . PUBLIC_SITE_NAME;
    $pageDescription = 'Читайте статьи, методические разработки и материалы педагогов. Находите идеи для уроков, воспитательной работы и профессионального развития.';
}

$journalVariant = isset($_GET['tag']) || isset($_GET['sort']) || isset($_GET['q'])
    || ($typeSlug !== null && (!$currentType || $hasAudience));
$emptyJournal = (int)$totalCount === 0;
$skipSeoPageMetadata = $journalVariant || $emptyJournal || $page > 1;
$canonicalPath = catalogPageUrl($journalBase, $journalVariant ? 1 : $page);
$canonicalUrl = SITE_URL . $canonicalPath;
if ($journalVariant || $emptyJournal) $robotsContent = 'noindex,follow';
if ($page > 1) $pageTitle .= ' — страница ' . $page;

$archiveEmptyCopy = seoCatalogArchive()['journal_empty'][$canonicalPath] ?? null;
$showArchiveEmpty = $archiveEmptyCopy !== null && $totalCount === 0;
if ($archiveEmptyCopy !== null) {
    $typeContext = $filters;
    unset($typeContext['type_id']);
    $tagContext = $filters;
    unset($tagContext['tag_id']);
    foreach ($types as &$facet) {
        $facet['publications_count'] = (int)$publicationObj->countPublished($typeContext + ['type_id' => $facet['id']]);
    }
    unset($facet);
    foreach ($subjects as &$facet) {
        $facet['publications_count'] = (int)$publicationObj->countPublished($tagContext + ['tag_id' => $facet['id']]);
    }
    unset($facet);
    $types = array_filter($types, static fn($facet) => $facet['publications_count'] > 0);
    $subjects = array_filter($subjects, static fn($facet) => $facet['publications_count'] > 0);
}

$rdActivePage = 'zhurnal';
$additionalCSS = [
    '/assets/css/competition-detail.css?v=' . filemtime(__DIR__ . '/../assets/css/competition-detail.css'),
    '/assets/css/journal-redesign.css?v=' . filemtime(__DIR__ . '/../assets/css/journal-redesign.css'),
    '/assets/css/audience-filter.css?v=' . filemtime(__DIR__ . '/../assets/css/audience-filter.css'),
    '/assets/css/publication-extras.css?v=' . filemtime(__DIR__ . '/../assets/css/publication-extras.css'),
    '/assets/css/landing-seo.css?v=' . filemtime(__DIR__ . '/../assets/css/landing-seo.css'),
];
$additionalJS = ['/assets/js/audience-filter.js?v=' . filemtime(__DIR__ . '/../assets/js/audience-filter.js')];
$ogImage = SITE_URL . '/assets/images/og-journal.jpg';

require_once __DIR__ . '/../includes/listing-schema-helper.php';
$jsonLd = buildCollectionJsonLd($canonicalUrl, $pageTitle, $pageDescription, $publications,
    'getPublicationUrl', $offset, $totalCount);

// FAQ-блок + микроразметка Schema.org/FAQPage
require_once __DIR__ . '/../includes/faq-helper.php';
require_once __DIR__ . '/../includes/document-terms.php';
$faqItems = [
    ['q' => 'Публикация действительно бесплатная?', 'a' => publicationTerms(currentDocumentOffer($db, (float)PUBLICATION_CERTIFICATE_PRICE))],
    ['q' => 'Какие материалы можно публиковать?', 'a' => 'Методические разработки, конспекты уроков, статьи, сценарии мероприятий, презентации, рабочие программы и&nbsp;другие авторские педагогические материалы.'],
    ['q' => 'Как быстро публикуется материал?', 'a' => 'Материал проходит автоматическую и при необходимости ручную проверку. Точное время публикации не гарантируется.'],
    ['q' => 'Подходит ли свидетельство для аттестации?', 'a' => 'Учёт документа зависит от требований вашей аттестационной комиссии; результат аттестации не гарантируется.'],
    ['q' => 'Могу ли я удалить свою публикацию?', 'a' => 'Да, вы можете обратиться в&nbsp;поддержку для удаления или редактирования публикации в&nbsp;любой момент.'],
];
// Условия публикации показываем на первой странице журнала без фильтров.
$showJournalFaq = $page === 1 && !$selectedCategory && !$selectedType && !$selectedSpec
    && !$tagSlug && !$typeSlug && $search === '' && $sort === 'date';
$jsonLdArray = $showJournalFaq ? [$jsonLd, buildFaqJsonLd($faqItems)] : [$jsonLd];

function jr_format_date($iso) {
    $months = ['января','февраля','марта','апреля','мая','июня','июля','августа','сентября','октября','ноября','декабря'];
    $date = new DateTime($iso);
    return $date->format('d') . ' ' . $months[$date->format('n') - 1] . ' ' . $date->format('Y');
}
function jr_publications_word($n) {
    $lastDigit = $n % 10;
    $lastTwo = $n % 100;
    if ($lastTwo >= 11 && $lastTwo <= 19) return 'публикаций';
    if ($lastDigit == 1) return 'публикация';
    if ($lastDigit >= 2 && $lastDigit <= 4) return 'публикации';
    return 'публикаций';
}

include __DIR__ . '/../includes/header-redesign.php';
?>

<?php if (!$showLanding): ?>
<!-- CATALOG -->
<section class="rd-section" id="catalog">
  <div class="rd-wrap">
    <div class="rd-section-head reveal">
      <div>
        <div class="rd-eyebrow">Каталог журнала</div>
        <h1 class="rd-section-title">
          <?php if ($search !== ''): ?>Результаты поиска: «<?php echo htmlspecialchars($search); ?>»<?php
          else: echo !empty($seoPage['seo_h1']) ? htmlspecialchars(seoHeading(''), ENT_QUOTES, 'UTF-8') : $h1Html; endif; ?>
        </h1>
      </div>
      <p class="rd-section-sub">Найдено: <strong><?php echo $totalCount; ?></strong> <?php echo jr_publications_word($totalCount); ?>.<?php if ($currentTag && $currentTag['description']): ?> <?php echo htmlspecialchars($currentTag['description']); endif; ?></p>
      <a href="/publikaciya-dlya-pedagogov/" class="rd-btn rd-btn-primary head-cta">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
        Опубликовать
      </a>
    </div>

    <!-- Audience filter -->
    <?php
    $audienceFilterBaseUrl = '/zhurnal';
    $extraPathPrefix = '';
    $extraQueryParams = '';
    if ($tagSlug) $extraQueryParams .= '&tag=' . urlencode($tagSlug);
    if ($typeSlug) $extraQueryParams .= '&type=' . urlencode($typeSlug);
    if ($search !== '') $extraQueryParams .= '&q=' . urlencode($search);
    ?>
    <div class="zhurnal-redesign">
      <?php include __DIR__ . '/../includes/audience-filter.php'; ?>
    </div>

    <div class="rd-catalog">
      <!-- Поиск (на мобильных — над фильтрами) -->
      <form method="get" action="<?= htmlspecialchars($journalBase, ENT_QUOTES, 'UTF-8') ?>#catalog" class="rd-comp-search" style="margin-bottom:16px;">
        <?php foreach (['tag' => $tagSlug, 'type' => $selectedCategory ? $typeSlug : null, 'sort' => $sort !== 'date' ? $sort : null] as $key => $value): ?>
          <?php if ($value !== null && $value !== ''): ?>
            <input type="hidden" name="<?= $key ?>" value="<?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?>">
          <?php endif; ?>
        <?php endforeach; ?>
        <div style="display:flex;gap:8px;align-items:center;">
          <div style="position:relative;flex:1;min-width:0;">
            <svg aria-hidden="true" style="position:absolute;left:16px;top:50%;transform:translateY(-50%);color:var(--ink-400);pointer-events:none;" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
            <input type="search" name="q" id="publicationSearchInput" maxlength="200"
                   placeholder="Поиск по публикациям — например, «методическая разработка» или «дошкольники»"
                   aria-label="Поиск по публикациям" autocomplete="off"
                   value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>"
                   style="width:100%;padding:14px 16px 14px 46px;font-size:15px;border:1.5px solid var(--ink-200,#e5e7eb);border-radius:12px;background:#fff;">
          </div>
          <button type="submit" class="rd-btn rd-btn-primary">Найти</button>
        </div>
        <?php if ($search !== ''): ?>
          <a href="<?= buildUrl(['q' => null]) ?>">Очистить</a>
        <?php endif; ?>
      </form>

      <!-- Sidebar -->
      <aside class="rd-filters" id="rdFiltersPanel">
        <h4>Тип публикации</h4>
        <div class="rd-chip-list">
          <div class="rd-chip-row<?php echo !$currentType ? ' active' : ''; ?>">
            <label><a href="<?php echo buildUrl(['type' => null]); ?>" style="text-decoration:none;color:inherit;">Все типы</a></label>
          </div>
          <?php foreach ($types as $type): ?>
          <div class="rd-chip-row<?php echo $typeSlug === $type['slug'] ? ' active' : ''; ?>">
            <label>
              <a href="<?php echo buildUrl(['type' => $type['slug']]); ?>" style="text-decoration:none;color:inherit;">
                <?php echo htmlspecialchars($type['name']); ?>
                <?php if ($type['publications_count'] > 0): ?>
                  <span style="opacity:.6;"><?php echo $type['publications_count']; ?></span>
                <?php endif; ?>
              </a>
            </label>
          </div>
          <?php endforeach; ?>
        </div>

        <?php if (!empty($subjects)): ?>
        <h4>Предметы</h4>
        <div class="rd-chip-list">
          <?php foreach ($subjects as $tag): ?>
          <div class="rd-chip-row<?php echo $tagSlug === $tag['slug'] ? ' active' : ''; ?>">
            <label>
              <a href="<?php echo buildUrl(['tag' => $tag['slug']]); ?>" style="text-decoration:none;color:inherit;">
                <?php echo htmlspecialchars($tag['name']); ?>
                <?php if (!empty($tag['publications_count'])): ?>
                  <span style="opacity:.6;"><?php echo $tag['publications_count']; ?></span>
                <?php endif; ?>
              </a>
            </label>
          </div>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <a href="/zhurnal/" class="rd-reset-btn">Сбросить фильтры</a>
      </aside>

      <!-- Main -->
      <div class="rd-catalog-main">
        <!-- Sort -->
        <div class="rd-sort-bar">
          <span class="results-count"><?php echo $totalCount; ?> <?php echo jr_publications_word($totalCount); ?></span>
          <div class="sort-options">
            <span class="sort-label">Сортировка:</span>
            <a href="<?php echo buildUrl(['sort' => 'date']); ?>" class="sort-option<?php echo $sort === 'date' ? ' active' : ''; ?>">По дате</a>
            <a href="<?php echo buildUrl(['sort' => 'popular']); ?>" class="sort-option<?php echo $sort === 'popular' ? ' active' : ''; ?>">По популярности</a>
          </div>
        </div>

        <?php if ($showArchiveEmpty): ?>
          <div class="rd-empty-state">
            <h3><?= htmlspecialchars($archiveEmptyCopy['empty_heading'], ENT_QUOTES, 'UTF-8') ?></h3>
            <p><?= htmlspecialchars($archiveEmptyCopy['empty_text'], ENT_QUOTES, 'UTF-8') ?></p>
            <a class="rd-btn rd-btn-primary" href="<?= htmlspecialchars($archiveEmptyCopy['back_link']['href'], ENT_QUOTES, 'UTF-8') ?>">
              <?= htmlspecialchars($archiveEmptyCopy['back_link']['text'], ENT_QUOTES, 'UTF-8') ?>
            </a>
          </div>
        <?php elseif (empty($publications)): ?>
          <div class="rd-empty-state">
            <div class="ic">
              <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5">
                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                <polyline points="14 2 14 8 20 8"></polyline>
              </svg>
            </div>
            <h3>Публикаций не&nbsp;найдено</h3>
            <p>Попробуйте сбросить фильтры или станьте первым автором в&nbsp;этом разделе!</p>
            <div class="actions">
              <a href="/publikaciya-dlya-pedagogov/" class="rd-btn rd-btn-primary">Опубликовать статью</a>
              <a href="/zhurnal/" class="rd-btn rd-btn-ghost">Сбросить фильтры</a>
            </div>
          </div>
        <?php else: ?>
          <div class="rd-grid reveal-stagger" id="publicationsGrid">
            <?php foreach ($publications as $pub):
                $publicationUrl = getPublicationUrl($pub);
                if ($publicationUrl === null) continue;
            ?>
              <a class="rd-card pub-card<?php echo !empty($pub['cover_image_url']) ? ' has-cover' : ''; ?>" href="<?= htmlspecialchars($publicationUrl, ENT_QUOTES, 'UTF-8') ?>">
                <?php if (!empty($pub['cover_image_url'])): ?>
                  <img class="pub-card-cover" src="<?php echo htmlspecialchars($pub['cover_image_url']); ?>" alt="<?php echo htmlspecialchars($pub['title']); ?>" loading="lazy">
                <?php else: ?>
                  <div class="rd-card-pat"></div>
                <?php endif; ?>
                <div class="rd-card-tags">
                  <?php if (!empty($pub['type_name'])): ?>
                    <span class="rd-tag indigo"><?php echo htmlspecialchars($pub['type_name']); ?></span>
                  <?php endif; ?>
                </div>
                <h4><?php echo htmlspecialchars($pub['title']); ?></h4>
                <?php if (!empty($pub['annotation'])): ?>
                <div class="rd-card-meta">
                  <?php echo htmlspecialchars(mb_substr($pub['annotation'], 0, 130) . (mb_strlen($pub['annotation']) > 130 ? '…' : '')); ?>
                </div>
                <?php endif; ?>
                <div class="pub-author"><?php echo htmlspecialchars(portalPublicationByline($pub), ENT_QUOTES, 'UTF-8'); ?></div>
                <div class="pub-meta-line">
                  <span><?php echo jr_format_date($pub['published_at']); ?></span>
                  <?php if ((int)($pub['rating_count'] ?? 0) > 0): ?>
                    <span class="rd-card-rating">★ <?php echo number_format((float)$pub['rating_avg'], 1, '.', ''); ?></span>
                  <?php endif; ?>
                  <span class="meta-views">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                    <?php echo number_format($pub['views_count']); ?>
                  </span>
                </div>
              </a>
            <?php endforeach; ?>
          </div>

          <!-- Pagination -->
          <?php if ($totalPages > 1): ?>
            <nav class="rd-pagination">
              <?php if ($page > 1): ?>
                <a href="<?php echo buildUrl(['page' => $page - 1]); ?>" class="page-link">
                  <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="15 18 9 12 15 6"></polyline></svg>
                  Назад
                </a>
              <?php endif; ?>
              <?php
              $start = max(1, $page - 2);
              $end = min($totalPages, $page + 2);
              if ($start > 1) {
                  echo '<a href="' . buildUrl(['page' => 1]) . '" class="page-link">1</a>';
                  if ($start > 2) echo '<span class="page-dots">…</span>';
              }
              for ($i = $start; $i <= $end; $i++): ?>
                <a href="<?php echo buildUrl(['page' => $i]); ?>" class="page-link<?php echo $i === $page ? ' active' : ''; ?>"><?php echo $i; ?></a>
              <?php endfor;
              if ($end < $totalPages) {
                  if ($end < $totalPages - 1) echo '<span class="page-dots">…</span>';
                  echo '<a href="' . buildUrl(['page' => $totalPages]) . '" class="page-link">' . $totalPages . '</a>';
              }
              ?>
              <?php if ($page < $totalPages): ?>
                <a href="<?php echo buildUrl(['page' => $page + 1]); ?>" class="page-link">
                  Далее
                  <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="9 18 15 12 9 6"></polyline></svg>
                </a>
              <?php endif; ?>
            </nav>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    </div>
  </div>
</section>

<?php if ($showJournalFaq): ?>
<section class="rd-section tight">
  <div class="rd-wrap">
    <div class="rd-faq">
      <div>
        <h2 class="rd-section-title">Как опубликовать работу</h2>
        <p class="rd-section-sub"><a href="/publikaciya-dlya-pedagogov/">Требования к материалам и образец свидетельства</a></p>
      </div>
      <?php renderFaqList($faqItems); ?>
    </div>
  </div>
</section>
<?php endif; ?>

<!-- Final CTA на каталоге -->
<section class="rd-section" style="padding-bottom:64px;">
  <div class="rd-wrap">
    <div class="rd-final-cta reveal">
      <div>
        <div class="rd-eyebrow">Готовы поделиться?</div>
        <h2>Опубликуйте свою работу</h2>
        <p>Размещение бесплатно после проверки. Условия оформления свидетельства указаны отдельно.</p>
      </div>
      <div class="actions">
        <a href="/publikaciya-dlya-pedagogov/" class="rd-btn rd-btn-primary">Опубликовать бесплатно</a>
      </div>
    </div>
  </div>
</section>


<?php endif; /* !$showLanding */ ?>

<?php
function buildUrl($params = []) {
    global $tagSlug, $typeSlug, $sort, $search, $selectedCategory, $selectedType, $selectedSpec;

    $current = [];
    if ($selectedCategory) $current['ac'] = $selectedCategory;
    if ($selectedType) $current['at'] = $selectedType;
    if ($selectedSpec) $current['as'] = $selectedSpec;
    if ($tagSlug) $current['tag'] = $tagSlug;
    if ($typeSlug) $current['type'] = $typeSlug;
    if ($sort !== 'date') $current['sort'] = $sort;
    if ($search !== '') $current['q'] = $search;

    $merged = array_merge($current, $params);
    $merged = array_filter($merged, function($v) { return $v !== null && $v !== ''; });
    return htmlspecialchars(buildSeoUrl('zhurnal', $merged) . '#catalog', ENT_QUOTES, 'UTF-8');
}
?>

<?php include __DIR__ . '/../includes/footer-redesign.php'; ?>
