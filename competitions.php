<?php
session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/classes/Database.php';
require_once __DIR__ . '/classes/Competition.php';
require_once __DIR__ . '/classes/AudienceType.php';
require_once __DIR__ . '/classes/AudienceCategory.php';
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/includes/url-helper.php';
require_once __DIR__ . '/includes/seo-url.php';
require_once __DIR__ . '/includes/catalog-meta.php';
require_once __DIR__ . '/includes/competition-presentation.php';

// A/B-тест: в варианте B (не-подписчик) цены в каталоге скрыты — дипломы доступны только по подписке.
require_once __DIR__ . '/includes/document-terms.php';
$pmUserId = $_SESSION['user_id'] ?? null;
$pmIsSubscriber = $pmUserId ? (new SubscriptionService($db))->coversCertificates((int)$pmUserId) : false;
$pmSubscriptionOnly = PricingMode::isSubscriptionOnly() || $pmIsSubscriber;

// Маппинг cc (URL slug) → category (internal key) для SEO URL из .htaccess
if (isset($_GET['cc'])) {
    $ccMap = defined('COMPETITION_CATEGORY_URL_REVERSE') ? COMPETITION_CATEGORY_URL_REVERSE : [];
    $_GET['category'] = $ccMap[$_GET['cc']] ?? 'all';
}

$category         = $_GET['category'] ?? 'all';
$selectedCategory = $_GET['ac'] ?? '';
$selectedType     = $_GET['at'] ?? '';
$selectedSpec     = $_GET['as'] ?? '';

require_once __DIR__ . '/includes/catalog-seo.php';
$catalogOptions = ['ac' => $selectedCategory, 'at' => $selectedType, 'as' => $selectedSpec, 'category' => $category !== 'all' ? $category : ''];
$catalogRequest = catalogRequest($db, 'konkursy', $catalogOptions);
$catalogListing = new CatalogListing($db, 'konkursy', $catalogOptions, $catalogRequest['q']);
require_once __DIR__ . '/includes/catalog-cards.php';

redirectToSeoUrl('konkursy', [
    'category' => $category !== 'all' ? $category : '',
    'ac' => $selectedCategory,
    'at' => $selectedType,
    'as' => $selectedSpec,
]);

// $pageTitle/$pageDescription/$h1 формируются динамически ниже — после загрузки фильтров.
$canonicalUrl    = SITE_URL . '/konkursy/';
$ogImage         = SITE_URL . '/assets/images/og-competitions.jpg';
$rdActivePage    = 'konkursy';
$additionalCSS   = ['/assets/css/competition-detail.css'];
$earlyHeadScripts = ['<script>' . file_get_contents(__DIR__ . '/assets/js/catalog-scroll.js') . '</script>'];

$perPage = CatalogListing::PAGE_SIZE;

$validCategories = array_keys(COMPETITION_CATEGORIES);
if ($category !== 'all' && !in_array($category, $validCategories)) {
    $category = 'all';
}

$audienceCatObj = new AudienceCategory($db);
$audienceTypeObj = new AudienceType($db);
$audienceCategories = $audienceCatObj->getAllWithProducts('competition');

$selectedCategoryData   = null;
$audienceTypes          = [];
$selectedTypeData       = null;
$audienceSpecializations = [];
$selectedSpecData = null;

if ($selectedCategory) {
    // getBySlug отдаёт false для деактивированного/несуществующего слага (напр. типы,
    // выключенные миграцией 162) — нормализуем в null, иначе false уходит в
    // buildAudienceSeoPhrase(?array) → TypeError 500 на старых проиндексированных URL.
    $selectedCategoryData = $audienceCatObj->getBySlug($selectedCategory) ?: null;
    if ($selectedCategoryData) {
        // Специализации (предметы) — агрегированные по slug, доступны сразу после выбора аудитории
        $audienceSpecializations = $audienceCatObj->getSpecializations($selectedCategoryData['id']);
        // Уровни (типы): если специализация выбрана — только применимые, иначе все
        if ($selectedSpec) {
            $audienceTypes = $audienceCatObj->getAudienceTypesWithSpec($selectedCategoryData['id'], $selectedSpec);
        } else {
            $audienceTypes = $audienceCatObj->getAudienceTypes($selectedCategoryData['id']);
        }
    }
}

if ($selectedSpec && !empty($audienceSpecializations)) {
    foreach ($audienceSpecializations as $as) {
        if (($as['slug'] ?? '') === $selectedSpec) {
            $selectedSpecData = $as;
            break;
        }
    }
}
if ($selectedType) {
    // ?: null — getBySlug отдаёт false для несуществующего/архивного (is_active=0) типа
    // (напр. опустевший диапазонный уровень nachalnaya-shkola), а buildAudienceSeoPhrase
    // ждёт ?array → иначе TypeError 500.
    $selectedTypeData = $audienceTypeObj->getBySlug($selectedType) ?: null;
}

$hasAnyFilter = ($category !== 'all') || !empty($selectedCategoryData) || !empty($selectedTypeData) || !empty($selectedSpecData);
$selectedCategoryData = competitionAudienceCategory($selectedCategoryData);
$audienceSeoPhrase = competitionAudienceSeoPhrase($selectedCategoryData, $selectedTypeData, $selectedSpecData);

$competitionObj = new Competition($db);
$filters = [];
if ($selectedCategoryData) $filters['audience_category'] = $selectedCategoryData['id'];
if (!empty($selectedType))  $filters['audience_type'] = $selectedType;
if (!empty($selectedSpec))  $filters['specialization'] = $selectedSpec;
if ($category !== 'all')    $filters['category'] = $category;

$totalCompetitions = $catalogListing->count();
if ($catalogRequest['page'] > max(1, (int)ceil($totalCompetitions / $perPage))) catalogNotFound();
$competitions = $catalogListing->page($catalogRequest['page']);
$hasMore = $totalCompetitions > $perPage * $catalogRequest['page'];

// Counts per filter — скрываем пустые пункты + noindex пустых страниц
$baseCatFilters = [];
if ($category !== 'all') $baseCatFilters['category'] = $category;

$compCategoryCounts = [];
foreach (COMPETITION_CATEGORIES as $cat => $label) {
    $f = [];
    if ($selectedCategoryData) $f['audience_category'] = $selectedCategoryData['id'];
    if (!empty($selectedType)) $f['audience_type']     = $selectedType;
    if (!empty($selectedSpec)) $f['specialization']    = $selectedSpec;
    $f['category'] = $cat;
    $compCategoryCounts[$cat] = count($competitionObj->getFilteredCompetitions($f));
}

$audienceCategoryCounts = [];
foreach ($audienceCategories as $ac) {
    $f = $baseCatFilters;
    $f['audience_category'] = $ac['id'];
    $audienceCategoryCounts[$ac['slug']] = count($competitionObj->getFilteredCompetitions($f));
}
$audienceCategories = array_values(array_filter($audienceCategories, function($ac) use ($audienceCategoryCounts) {
    return ($audienceCategoryCounts[$ac['slug']] ?? 0) > 0;
}));

if (!empty($audienceSpecializations) && $selectedCategoryData) {
    $audienceSpecCounts = [];
    foreach ($audienceSpecializations as $as) {
        $f = $baseCatFilters;
        $f['audience_category'] = $selectedCategoryData['id'];
        $f['specialization']    = $as['slug'];
        $audienceSpecCounts[$as['slug']] = count($competitionObj->getFilteredCompetitions($f));
    }
    $audienceSpecializations = array_values(array_filter($audienceSpecializations, function($as) use ($audienceSpecCounts) {
        return ($audienceSpecCounts[$as['slug']] ?? 0) > 0;
    }));
}

if (!empty($audienceTypes) && $selectedCategoryData) {
    $audienceTypeCounts = [];
    foreach ($audienceTypes as $at) {
        $f = $baseCatFilters;
        $f['audience_category'] = $selectedCategoryData['id'];
        $f['audience_type']     = $at['slug'];
        if (!empty($selectedSpec)) $f['specialization'] = $selectedSpec;
        $audienceTypeCounts[$at['slug']] = count($competitionObj->getFilteredCompetitions($f));
    }
    $audienceTypes = array_values(array_filter($audienceTypes, function($at) use ($audienceTypeCounts) {
        return ($audienceTypeCounts[$at['slug']] ?? 0) > 0;
    }));
}

if ($totalCompetitions === 0 && (($category !== 'all') || !empty($selectedCategoryData) || !empty($selectedTypeData) || !empty($selectedSpecData))) {
    $noindex = true;
}

// Динамические H1/title/description/тексты
$h1Subtext = 'Выберите участника, тему и вид работы. Условия оформления и документы указаны в карточках.';
$h2Title   = 'Выберите конкурс под свой уровень и предмет';
$h2Subtext = 'Найдено: <strong>' . (int)$totalCompetitions . '</strong> конкурсов. Все с дипломом победителя или участника.';

if ($hasAnyFilter && $audienceSeoPhrase !== '') {
    $seo = buildCatalogSeoBlocks([
        'phrase'         => $audienceSeoPhrase,
        'count'          => $totalCompetitions,
        'titleTpl'       => 'Конкурсы {phrase} | ' . PUBLIC_SITE_NAME,
        'descriptionTpl' => 'Конкурсы {phrase}: выберите тему и вид работы. Условия оформления, стоимость и документы указаны в карточках.',
        'h1Tpl'          => 'Конкурсы {phrase}',
        'h1SubtextTpl'   => 'Выберите конкурс {phrase}. Перед оформлением проверьте участника, номинацию, стоимость и условия.',
        'h2Tpl'          => 'Выберите конкурс {phrase} под свой уровень',
        'h2SubtextTpl'   => 'Найдено: <strong>{count}</strong> конкурсов {phrase}. Все с дипломом победителя или участника.',
    ]);
    $pageTitle       = $seo['title'];
    $pageDescription = $seo['description'];
    $h1Html          = $seo['h1_html'];
    $h1Subtext       = $seo['h1_subtext'];
    $h2Title         = $seo['h2'];
    $h2Subtext       = $seo['h2_subtext'];
} else {
    $compCategoryLabels = defined('COMPETITION_CATEGORIES') ? COMPETITION_CATEGORIES : [];
    $catalogBase = ($category !== 'all' && isset($compCategoryLabels[$category]))
        ? $compCategoryLabels[$category]
        : 'Конкурсы';
    $meta = buildCatalogMeta([
        'base'             => $catalogBase,
        'audiencePhrase'   => buildAudiencePhrase($selectedCategoryData, $selectedTypeData, $selectedSpecData),
        'hasFilter'        => $hasAnyFilter,
        'titleSuffix'      => ' | ' . PUBLIC_SITE_NAME,
        'descriptionTpl'   => '{h1}. Выберите конкурс по участнику, предмету и типу работы. Сравните условия, стоимость и документы.',
        'h1FallbackPrefix' => 'Конкурсы для педагогов ',
        'h1FallbackAccent' => 'и детей',
    ]);
    $pageTitle       = $meta['title'];
    $pageDescription = $meta['description'];
    $h1Html          = $meta['h1_html'];
}

// Готовим лёгкий массив для клиентского поиска (с предвычисленными url/label)
$currentContextForJs = getCurrentAudienceContext();


// --- Уникализация посадочной: page_key, FAQ, SEO-текст, витрина отзывов ---
require_once __DIR__ . '/includes/faq-helper.php';
require_once __DIR__ . '/includes/faq-pool-helper.php';
require_once __DIR__ . '/includes/landing-content-helper.php';

$competitionPath = buildSeoUrl('konkursy', [
    'category' => $category !== 'all' ? $category : '',
    'ac' => $selectedCategory,
    'at' => $selectedType,
    'as' => $selectedSpec,
]);
$pageKey = landingPageKey(parse_url($competitionPath, PHP_URL_PATH) ?: $competitionPath);

// Старые SEO-тексты смешивали автора и заявителя. Используем контекст конкурса.
$competitionRoleIntro = competitionCatalogIntro($selectedCategory);
$landingSeoHtml = '<p>' . htmlspecialchars($competitionRoleIntro, ENT_QUOTES, 'UTF-8') . '</p><p>'
    . htmlspecialchars(competitionProcessText(), ENT_QUOTES, 'UTF-8') . '</p>';
$h1Subtext = $competitionRoleIntro;
$skipSeoPageMetadata = true;
require_once __DIR__ . '/classes/Review.php';
$landingReviews = (new Review($db))->getApprovedForEntities('competition', array_column($competitions, 'id'), 12);
foreach ($landingReviews as &$savedReview) $savedReview['review_date'] = $savedReview['created_at'];
unset($savedReview);

// Отфильтрованная посадочная с уникальным текстом → self-canonical и индексируемая.
if (!empty($landingSeoHtml) && $hasAnyFilter) {
    $canonicalUrl = SITE_URL . (parse_url($competitionPath, PHP_URL_PATH) ?: $competitionPath);
}

$additionalCSS[] = '/assets/css/landing-seo.css?v=' . filemtime(__DIR__ . '/assets/css/landing-seo.css');
$additionalJS    = array_merge($additionalJS ?? [], ['/assets/js/landing-seo.js?v=' . filemtime(__DIR__ . '/assets/js/landing-seo.js')]);

// FAQ — гибрид: поднабор из пула по seed + переменные страницы.
$paymentText = '';
if ($totalCompetitions > 0) {
    $price = $pmSubscriptionOnly ? 0 : $catalogListing->minimumCompetitionPrice();
    $offer = documentOfferLabel($price, $pmIsSubscriber, $pmSubscriptionOnly);
    $paymentText = $pmSubscriptionOnly ? 'Диплом ' . $offer . '.' : 'Индивидуальное участие — от ' . $offer . '.';
}
$faqItems = buildLandingFaq(competitionsLandingFaqPool(in_array($selectedCategory, ['', 'pedagogi'], true)), $pageKey, [
    'count' => $totalCompetitions,
], 5);
array_unshift($faqItems, ['q'=>'Кто участвует и кто оформляет заявку?', 'a'=>htmlspecialchars($competitionRoleIntro, ENT_QUOTES, 'UTF-8')]);
if ($paymentText !== '') {
    $faqItems[] = ['q' => 'Сколько стоит участие?', 'a' => $paymentText . ' Проверьте условия и итоговую сумму в форме оформления.'];
    if (!$pmSubscriptionOnly) {
        $faqItems[] = ['q' => 'Как действуют акция «2+1» и скидка для группы?', 'a' => htmlspecialchars(competitionDiscountText(), ENT_QUOTES, 'UTF-8')];
    }
}
$archiveCatalogCopy = $totalCompetitions > 0 && $catalogRequest['page'] === 1 && $catalogRequest['q'] === ''
    ? seoCatalogArchiveLanding($catalogRequest['base']) : [];
$competitionGuide = $archiveCatalogCopy['guide'] ?? [];
if ($competitionGuide) {
    $h1Subtext = htmlspecialchars($archiveCatalogCopy['hero'], ENT_QUOTES, 'UTF-8');
    $additionalCSS[] = '/assets/css/competition-guide.css';
    array_unshift($faqItems, array_map(
        static fn(string $text) => htmlspecialchars($text, ENT_QUOTES, 'UTF-8'),
        $competitionGuide['faq']
    ));
}
$jsonLdArray = [buildFaqJsonLd($faqItems)];

// Каталог описывает реальные карточки текущей страницы.
$jsonLdArray[] = [
    '@context'=>'https://schema.org', '@type'=>'CollectionPage', 'name'=>$pageTitle,
    'url'=>SITE_URL . catalogPageUrl($competitionPath, $catalogRequest['page']),
    'mainEntity'=>['@type'=>'ItemList', 'itemListElement'=>array_map(static fn($item, $index) => [
        '@type'=>'ListItem', 'position'=>($catalogRequest['page'] - 1) * CatalogListing::PAGE_SIZE + $index + 1,
        'url'=>SITE_URL . '/konkursy/' . $item['slug'] . '/', 'name'=>$item['title']
    ], $competitions, array_keys($competitions))]
];

$catalogPolicy = catalogPolicy($db, 'konkursy', $catalogOptions, $totalCompetitions, $catalogRequest['page']);
$canonicalUrl = $catalogPolicy['canonical'];
$robotsContent = $catalogRequest['q'] !== '' ? 'noindex,follow' : $catalogPolicy['robots'];
if ($catalogRequest['page'] > 1) $pageTitle .= ' — страница ' . $catalogRequest['page'];
$additionalJS[] = '/assets/js/catalog-pagination.js';

// Не формируем ссылки на несовместимые сочетания уровня и специализации.
$audienceSpecializations = array_values(array_filter($audienceSpecializations, static function($item) use($db,$catalogOptions) {
    return catalogOptionsExist($db,array_merge($catalogOptions,['as'=>$item['slug']]));
}));
$audienceTypes = array_values(array_filter($audienceTypes, static function($item) use($db,$catalogOptions) {
    return catalogOptionsExist($db,array_merge($catalogOptions,['at'=>$item['slug']]));
}));

include __DIR__ . '/includes/header-redesign.php';
?>

<!-- HERO каталога -->
<section class="rd-hero-catalog">
  <div class="rd-wrap">

  </div>
  <div class="rd-wrap rd-hero-grid" style="margin-top:24px;">
    <div>
      <div class="rd-pill-row reveal-stagger">
        <span class="rd-pill"><span class="dot"></span><?php echo $totalCompetitions; ?>+ активных конкурсов</span>
        <span class="rd-pill indigo">Электронные дипломы</span>
        <span class="rd-pill">Для портфолио</span>
      </div>
      <h1 class="rd-hero-title rd-hero-title-sm reveal"><?php echo !empty($seoPage['seo_h1']) ? htmlspecialchars(seoHeading(''), ENT_QUOTES, 'UTF-8') : $h1Html; ?></h1>
      <?= renderSeoEditorial($seoPage ?? []) ?>
      <?= competitionRelatedLinks($catalogRequest['base']) ?>
      <p><a href="/konkursy/dlya-attestacii/">Конкурсы для портфолио и аттестации</a></p>
      <p class="rd-hero-sub reveal"><?php echo $h1Subtext; ?></p>
      <?php if ($competitionGuide): ?>
        <p><a href="#competition-guide"><?= htmlspecialchars($competitionGuide['heading'], ENT_QUOTES, 'UTF-8') ?></a></p>
      <?php endif; ?>
      <div class="rd-hero-bullets reveal-stagger">
        <div class="rd-hb"><span class="check"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></span>Диплом в личном кабинете</div>
        <div class="rd-hb"><span class="check"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></span>Условия учета уточните в вашей комиссии</div>
        <div class="rd-hb"><span class="check"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></span>Повторное скачивание PDF</div>
        <div class="rd-hb"><span class="check"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></span>Можно оформить целую группу</div>
      </div>
      <div class="rd-hero-cta reveal">
        <a href="#catalog" class="rd-btn rd-btn-primary">Выбрать конкурс
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14m-6-6 6 6-6 6"/></svg>
        </a>
        <span style="font-size:13px;color:var(--ink-500);"><?= htmlspecialchars($paymentText, ENT_QUOTES, 'UTF-8') ?></span>
      </div>
    </div>

    <div class="rd-hero-art rd-hero-art-cat reveal">
      <div class="rd-blob"></div>
      <!-- ВЕЕР ДИПЛОМОВ — НЕ МЕНЯТЬ -->
      <div class="hero-diploma" style="position:absolute;inset:0;padding:0;">
        <div class="diploma-stack">
          <div class="diploma-item diploma-1">
            <img src="/assets/images/diplomas/previews/diploma-1.svg" alt="Диплом вариант 1" loading="lazy" decoding="async">
          </div>
          <div class="diploma-item diploma-2">
            <img src="/assets/images/diplomas/previews/diploma-2.svg" alt="Диплом вариант 2" loading="lazy" decoding="async">
          </div>
          <div class="diploma-item diploma-3">
            <img src="/assets/images/diplomas/previews/diploma-3.svg" alt="Диплом вариант 3" loading="lazy" decoding="async">
          </div>
          <div class="diploma-item diploma-4">
            <img src="/assets/images/diplomas/previews/diploma-4.svg" alt="Диплом вариант 4" loading="lazy" decoding="async">
          </div>
          <div class="diploma-item diploma-5">
            <img src="/assets/images/diplomas/previews/diploma-5.svg" alt="Диплом вариант 5" loading="lazy" decoding="async">
          </div>
          <div class="diploma-item diploma-6">
            <img src="/assets/images/diplomas/previews/diploma-6.svg" alt="Диплом вариант 6" loading="lazy" decoding="async">
          </div>
        </div>
      </div>
      <div class="rd-float-card rd-fc-cat-1">
        <div class="rd-fc-icon">⚡</div>
        <div class="rd-fc-text"><div class="rd-fc-t">Диплом в кабинете</div><div class="rd-fc-s">после оформления</div></div>
      </div>
      <div class="rd-float-card rd-fc-cat-2">
        <div class="rd-fc-icon">✓</div>
        <div class="rd-fc-text"><div class="rd-fc-t">Электронные дипломы</div><div class="rd-fc-s">для портфолио</div></div>
      </div>
    </div>
  </div>
</section>

<!-- USP-полоска -->
<div class="rd-usps">
  <div class="rd-wrap rd-usp-grid reveal-stagger">
    <div class="rd-usp"><div class="ic">⚡</div><div><div class="t">Диплом в PDF</div><div class="s">после оформления</div></div></div>
    <div class="rd-usp"><div class="ic">📜</div><div><div class="t">Электронные дипломы</div><div class="s">для портфолио</div></div></div>
    <div class="rd-usp"><div class="ic">🎁</div><div><div class="t">Групповая заявка</div><div class="s">на весь класс</div></div></div>
    <div class="rd-usp"><div class="ic">🔒</div><div><div class="t">Безопасная оплата</div><div class="s">ЮКасса · PCI DSS</div></div></div>
  </div>
</div>

<!-- Каталог -->
<section class="rd-section" id="catalog">
  <div class="rd-wrap">
    <div class="rd-section-head reveal">
      <div>
        <div class="rd-eyebrow">Каталог конкурсов</div>
        <h2 class="rd-section-title"><?php echo htmlspecialchars($h2Title, ENT_QUOTES, 'UTF-8'); ?></h2>
      </div>
      <p class="rd-section-sub"><?php echo $h2Subtext; ?></p>
      <button class="rd-filter-toggle" id="rdFilterToggle" type="button">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 6h18M6 12h12M10 18h4"/></svg>
        Фильтры
      </button>
    </div>

    <div class="rd-catalog">
      <!-- Поиск (на мобильных — над фильтрами) -->
      <form method="get" action="<?= htmlspecialchars($catalogRequest['base'], ENT_QUOTES, 'UTF-8') ?>" class="rd-comp-search" style="margin-bottom:16px;">
        <div style="position:relative;">
          <svg style="position:absolute;left:16px;top:50%;transform:translateY(-50%);color:var(--ink-400);pointer-events:none;" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
          <input type="search" name="q" value="<?= htmlspecialchars($catalogRequest['q'], ENT_QUOTES, 'UTF-8') ?>" id="competitionSearchInput" placeholder="Поиск по конкурсам — например, «рисунок» или «методическая разработка»" autocomplete="off" style="width:100%;padding:14px 44px 14px 46px;font-size:15px;border:1.5px solid var(--ink-200,#e5e7eb);border-radius:12px;background:#fff;outline:none;transition:border-color .15s, box-shadow .15s;" onfocus="this.style.borderColor='var(--indigo-500,#6366f1)';this.style.boxShadow='0 0 0 4px rgba(99,102,241,.12)';" onblur="this.style.borderColor='var(--ink-200,#e5e7eb)';this.style.boxShadow='none';">
          <button type="button" id="competitionSearchClear" aria-label="Очистить" style="display:none;position:absolute;right:10px;top:50%;transform:translateY(-50%);background:transparent;border:0;cursor:pointer;padding:8px;color:var(--ink-400);line-height:0;">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18M6 6l12 12"/></svg>
          </button>
        </div>
        <div id="competitionSearchStatus" style="display:none;margin-top:10px;font-size:14px;color:var(--ink-500,#6b7280);"></div>
      </form>

      <!-- Sidebar фильтры -->
      <aside class="rd-filters" id="rdFiltersPanel">

        <!-- Категория конкурса -->
        <h4>Категория</h4>
        <div class="rd-chip-list">
          <div class="rd-chip-row<?php echo $category === 'all' ? ' active' : ''; ?>">
            <label>
              <a href="<?php echo buildSeoUrl('konkursy', ['ac' => $selectedCategory, 'at' => $selectedType, 'as' => $selectedSpec]); ?>" style="text-decoration:none;color:inherit;">Все конкурсы</a>
            </label>
          </div>
          <?php foreach (COMPETITION_CATEGORIES as $cat => $label): ?>
          <?php if (($compCategoryCounts[$cat] ?? 0) === 0 && $category !== $cat) continue; ?>
          <div class="rd-chip-row<?php echo $category === $cat ? ' active' : ''; ?>">
            <label>
              <a href="<?php echo buildSeoUrl('konkursy', ['category' => $cat, 'ac' => $selectedCategory, 'at' => $selectedType, 'as' => $selectedSpec]); ?>" style="text-decoration:none;color:inherit;"><?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?></a>
            </label>
          </div>
          <?php endforeach; ?>
        </div>

        <!-- Аудитория -->
        <?php if (!empty($audienceCategories)): ?>
        <h4>Аудитория</h4>
        <div class="rd-chip-list">
          <?php foreach ($audienceCategories as $ac): ?>
          <div class="rd-chip-row<?php echo $selectedCategory === $ac['slug'] ? ' active' : ''; ?>">
            <label>
              <a href="<?php echo buildSeoUrl('konkursy', ['category' => $category !== 'all' ? $category : '', 'ac' => $ac['slug']]); ?>" style="text-decoration:none;color:inherit;"><?php echo htmlspecialchars(competitionAudienceCategory($ac)['name'], ENT_QUOTES, 'UTF-8'); ?></a>
            </label>
          </div>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <!-- Специализация (предмет) — показывается сразу после выбора аудитории -->
        <?php if (!empty($audienceSpecializations)): ?>
        <h4>Предмет / специализация</h4>
        <div class="rd-chip-list">
          <?php foreach ($audienceSpecializations as $as): ?>
          <div class="rd-chip-row<?php echo $selectedSpec === $as['slug'] ? ' active' : ''; ?>">
            <label>
              <a href="<?php echo buildSeoUrl('konkursy', ['category' => $category !== 'all' ? $category : '', 'ac' => $selectedCategory, 'as' => $as['slug']]); ?>" style="text-decoration:none;color:inherit;"><?php echo htmlspecialchars($as['name'], ENT_QUOTES, 'UTF-8'); ?></a>
            </label>
          </div>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <!-- Уровень (тип аудитории) — показывается после выбора специализации или сразу под аудиторией -->
        <?php if (!empty($audienceTypes)): ?>
        <h4>Уровень</h4>
        <div class="rd-chip-list">
          <?php foreach ($audienceTypes as $at): ?>
          <div class="rd-chip-row<?php echo $selectedType === $at['slug'] ? ' active' : ''; ?>">
            <label>
              <a href="<?php echo buildSeoUrl('konkursy', ['category' => $category !== 'all' ? $category : '', 'ac' => $selectedCategory, 'as' => $selectedSpec, 'at' => $at['slug']]); ?>" style="text-decoration:none;color:inherit;"><?php echo htmlspecialchars($at['name'], ENT_QUOTES, 'UTF-8'); ?></a>
            </label>
          </div>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <a href="/konkursy/" class="rd-reset-btn">Сбросить фильтры</a>
      </aside>

      <!-- Каталог + карточки -->
      <div class="rd-catalog-main">
        <!-- Сетка карточек -->
        <?php if (empty($competitions)): ?>
          <div style="text-align:center;padding:60px 0;color:var(--ink-500);">
            <p style="font-size:18px;margin-bottom:16px;">Конкурсы не найдены</p>
            <p>Попробуйте выбрать другую категорию или <a href="/konkursy/" style="color:var(--indigo-600);">сбросить фильтры</a>.</p>
          </div>
        <?php else: ?>
          <div class="rd-grid reveal-stagger" id="competitionsGrid">
            <?= renderCatalogCards('konkursy', $competitions) ?>
          </div>

          <?= renderCatalogPagination($catalogRequest, $totalCompetitions) ?>
        <?php endif; ?>
      </div>
    </div>
  </div>
</section>

<?php if ($competitionGuide) renderCompetitionGuide($competitionGuide); ?>

<!-- 4 шага -->
<section class="rd-path rd-section">
  <div class="rd-wrap">
    <div class="rd-section-head reveal">
      <div>
        <div class="rd-eyebrow">Как это работает</div>
        <h2 class="rd-section-title">Четыре шага до диплома</h2>
      </div>
      <p class="rd-section-sub">Проверьте условия конкурса и сведения об авторе работы.</p>
    </div>
    <div class="rd-steps four reveal-stagger">
      <div class="rd-step">
        <div class="rd-step-n">1</div>
        <h4>Выберите конкурс</h4>
        <p>Подберите подходящую номинацию по возрасту участника и виду работы.</p>
      </div>
      <div class="rd-step">
        <div class="rd-step-n">2</div>
        <h4>Заполните заявку</h4>
        <p>Укажите участника, номинацию, название работы и выбранное место. Файл в форме не загружается.</p>
      </div>
      <div class="rd-step">
        <div class="rd-step-n">3</div>
        <h4>Подтвердите оформление</h4>
        <p><?= $pmSubscriptionOnly ? 'Оформите диплом по условиям подписки.' : 'Проверьте итоговую сумму и скидки в корзине до оплаты.' ?></p>
      </div>
      <div class="rd-step">
        <div class="rd-step-n">4</div>
        <h4>Получите диплом</h4>
        <p><?= competitionDiplomaAvailabilityText() ?></p>
      </div>
    </div>
  </div>
</section>

<!-- Trust band -->
<section class="rd-section">
  <div class="rd-wrap">
    <div class="rd-trust-band reveal">
      <div class="rd-trust-grid">
        <div>
          <div class="rd-eyebrow">Документы и аккредитации</div>
          <h2>Документы для вашего портфолио</h2>
          <p>Диплом можно включить в портфолио. Возможность его учета уточните по требованиям вашей аттестационной комиссии.</p>
        </div>
        <div class="rd-tc-grid">
          <div class="rd-tc"><div class="badge">📜</div><h5>Лицензия</h5><p>№ Л035-01212-59 от 17.12.2021</p></div>
          <div class="rd-tc"><div class="badge">📰</div><h5>СМИ</h5><p>Эл. №ФС 77-74524 от 24.12.2018</p></div>
          <div class="rd-tc"><div class="badge">⚡</div><h5>Сколково</h5><p>Резидент №1127165 от 18.02.2025</p></div>
          <div class="rd-tc"><div class="badge">✓</div><h5>Портфолио</h5><p>Условия учета определяет комиссия</p></div>
        </div>
      </div>
    </div>
  </div>
</section>

<?php if (!empty($landingReviews)):
    $lrTitle = ($hasAnyFilter && $audienceSeoPhrase !== '')
        ? 'Отзывы о конкурсах ' . $audienceSeoPhrase
        : 'Отзывы о конкурсах';
    renderLandingReviews($landingReviews, $lrTitle);
endif; ?>

<?php if (!$competitionGuide && !empty($landingSeoHtml)): ?>
<!-- Уникальный SEO-текст посадочной -->
<section class="rd-section landing-seo-text">
  <div class="rd-wrap">
    <div class="landing-seo-inner"><?php echo $landingSeoHtml; ?></div>
  </div>
</section>
<?php endif; ?>

<!-- FAQ -->
<section class="rd-section">
  <div class="rd-wrap">
    <div class="rd-faq">
      <div class="reveal">
        <div class="rd-eyebrow">FAQ</div>
        <h2 class="rd-section-title">Вопросы о конкурсах</h2>
        <p class="rd-section-sub">Не нашли ответ? Напишите <a href="mailto:info@fgos.pro" style="color:var(--indigo-600)">info@fgos.pro</a> или позвоните <a href="tel:+79223044413" style="color:var(--indigo-600)">+7 (922) 304-44-13</a>. Ежедневно 9:00–21:00.</p>
      </div>
      <?php renderFaqList($faqItems); ?>
    </div>
  </div>
</section>

<!-- Final CTA -->
<section class="rd-section" style="padding-bottom:64px;">
  <div class="rd-wrap">
    <div class="rd-final-cta reveal">
      <div>
        <div class="rd-eyebrow">Готовы участвовать?</div>
        <h2>Выберите конкурс для своей работы</h2>
        <p><?php echo $totalCompetitions; ?>+ конкурсов. Участник, номинации, стоимость и документы указаны в карточке.</p>
      </div>
      <div class="actions">
        <a href="#catalog" class="rd-btn rd-btn-primary">К каталогу
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14m-6-6 6 6-6 6"/></svg>
        </a>
        <a href="/pages/contacts.php" class="rd-btn rd-btn-ghost">Связаться с нами</a>
      </div>
    </div>
  </div>
</section>

<!-- E-commerce: Impressions -->
<script>
window.dataLayer = window.dataLayer || [];
<?php if (!empty($competitions)): ?>
window.dataLayer.push({
  ecommerce: {
    impressions: [
      <?php foreach ($competitions as $i => $c): ?>
      {
        id: '<?php echo $c['id']; ?>',
        name: <?php echo json_encode($c['title'], JSON_UNESCAPED_UNICODE); ?>,
        category: <?php echo json_encode($c['category'] ?? '', JSON_UNESCAPED_UNICODE); ?>,
        price: <?php echo $c['price']; ?>,
        position: <?php echo $i + 1; ?>,
        list: 'Catalog'
      }<?php echo $i < count($competitions) - 1 ? ',' : ''; ?>
      <?php endforeach; ?>
    ]
  }
});
<?php endif; ?>
</script>



<?php include __DIR__ . '/includes/footer-redesign.php'; ?>
