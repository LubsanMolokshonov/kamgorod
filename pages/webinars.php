<?php
/**
 * Webinars Catalog Page (/vebinary/) — редизайн.
 * Использует header-redesign.php / footer-redesign.php и rd-* классы.
 */

require_once __DIR__ . "/../config/database.php";
require_once __DIR__ . "/../classes/Database.php";
require_once __DIR__ . "/../classes/Webinar.php";
require_once __DIR__ . "/../classes/AudienceCategory.php";
require_once __DIR__ . "/../classes/AudienceType.php";
require_once __DIR__ . "/../includes/seo-url.php";
require_once __DIR__ . "/../includes/catalog-meta.php";

require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/document-terms.php';
require_once __DIR__ . '/../includes/commercial-answers.php';
require_once __DIR__ . '/../includes/webinar-schema-helper.php';
require_once __DIR__ . '/../classes/WebinarQuiz.php';

initSession();
$now = new DateTimeImmutable();
$webinarObj = new Webinar($db);

// Маппинг sc (URL slug) → status (internal key) для SEO URL из .htaccess
if (isset($_GET['sc'])) {
    $scMap = defined('WEBINAR_STATUS_URL_REVERSE') ? WEBINAR_STATUS_URL_REVERSE : [];
    $_GET['status'] = $scMap[$_GET['sc']] ?? '';
}

$selectedCategory = $_GET['ac'] ?? '';
$selectedType     = $_GET['at'] ?? '';
$selectedSpec     = $_GET['as'] ?? '';
$status           = $_GET["status"] ?? "";

require_once __DIR__ . '/../includes/catalog-seo.php';
require_once __DIR__ . '/../includes/catalog-choice-content.php';
$catalogOptions = ['ac' => $selectedCategory, 'at' => $selectedType, 'as' => $selectedSpec, 'status' => $status];
$catalogRequest = catalogRequest($db, 'vebinary', $catalogOptions);
$archiveCatalogCopy = $catalogRequest['page'] === 1 ? (seoCatalogArchive()['a05'][$catalogRequest['base']] ?? []) : [];
$catalogListing = new CatalogListing($db, 'vebinary', $catalogOptions, $catalogRequest['q']);

redirectToSeoUrl('vebinary', [
    'status' => $status,
    'ac' => $selectedCategory,
    'at' => $selectedType,
    'as' => $selectedSpec,
]);

$audienceCatObj = new AudienceCategory($db);
$audienceTypeObj = new AudienceType($db);
$audienceCategories = $audienceCatObj->getAllWithProducts('webinar');

$selectedCategoryData = null;
$audienceTypes = [];
$selectedTypeData = null;
$audienceSpecializations = [];
$selectedSpecData = null;

if ($selectedCategory) {
    // getBySlug отдаёт false для деактивированного/несуществующего слага (напр. типы,
    // выключенные миграцией 162) — нормализуем в null, иначе false уходит в
    // buildAudiencePhrase(?array) → TypeError 500 на старых проиндексированных URL.
    $selectedCategoryData = $audienceCatObj->getBySlug($selectedCategory) ?: null;
    if ($selectedCategoryData) {
        $audienceSpecializations = $audienceCatObj->getSpecializations($selectedCategoryData['id']);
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
    $selectedTypeData = $audienceTypeObj->getBySlug($selectedType) ?: null;
}

$filters = [];
if ($status) $filters["status"] = $status;
if ($selectedCategoryData) $filters['category_id'] = $selectedCategoryData['id'];
if ($selectedTypeData)     $filters['audience_type_id'] = $selectedTypeData['id'];
if (!empty($selectedSpec)) {
    $filters['specialization_slug'] = $selectedSpec;
}

$webinarPrices = $catalogListing->priceSummary();
$totalWebinars = $webinarPrices['count'];
if ($catalogRequest['page'] > max(1, (int)ceil($totalWebinars / CatalogListing::PAGE_SIZE))) catalogNotFound();
$webinars = $catalogListing->page($catalogRequest['page']);
$counts = [];
foreach (['upcoming' => 'upcoming', 'recordings' => 'recordings', 'autowebinars' => 'videolecture'] as $key => $filter) {
    $options = array_replace($catalogOptions, ['status' => $filter]);
    $counts[$key] = $status === $filter ? $totalWebinars : (new CatalogListing($db, 'vebinary', $options, $catalogRequest['q']))->count();
}

// Counts per filter — скрываем пустые пункты + noindex пустых страниц
$baseStatusFilters = [];
if ($status) $baseStatusFilters['status'] = $status;

$audienceCategoryCounts = [];
foreach ($audienceCategories as $ac) {
    $f = $baseStatusFilters;
    $f['category_id'] = $ac['id'];
    $audienceCategoryCounts[$ac['slug']] = count($webinarObj->getAll($f, 9999));
}
$audienceCategories = array_values(array_filter($audienceCategories, function($ac) use ($audienceCategoryCounts) {
    return ($audienceCategoryCounts[$ac['slug']] ?? 0) > 0;
}));

if (!empty($audienceSpecializations) && $selectedCategoryData) {
    $audienceSpecCounts = [];
    foreach ($audienceSpecializations as $as) {
        $f = $baseStatusFilters;
        $f['category_id']         = $selectedCategoryData['id'];
        $f['specialization_slug'] = $as['slug'];
        $audienceSpecCounts[$as['slug']] = count($webinarObj->getAll($f, 9999));
    }
    $audienceSpecializations = array_values(array_filter($audienceSpecializations, function($as) use ($audienceSpecCounts) {
        return ($audienceSpecCounts[$as['slug']] ?? 0) > 0;
    }));
}

if (!empty($audienceTypes) && $selectedCategoryData) {
    $audienceTypeCounts = [];
    foreach ($audienceTypes as $at) {
        $f = $baseStatusFilters;
        $f['category_id']      = $selectedCategoryData['id'];
        $f['audience_type_id'] = $at['id'];
        if (!empty($selectedSpec)) $f['specialization_slug'] = $selectedSpec;
        $audienceTypeCounts[$at['slug']] = count($webinarObj->getAll($f, 9999));
    }
    $audienceTypes = array_values(array_filter($audienceTypes, function($at) use ($audienceTypeCounts) {
        return ($audienceTypeCounts[$at['slug']] ?? 0) > 0;
    }));
}

$hasWebinarFilter = !empty($status) || !empty($selectedCategoryData) || !empty($selectedTypeData) || !empty($selectedSpecData);
if ($totalWebinars === 0 && $hasWebinarFilter) {
    $noindex = true;
}

// Динамические H1/title/description/тексты с учётом статуса и аудитории
$webinarStatusLabels = defined('WEBINAR_STATUS_LABELS') ? WEBINAR_STATUS_LABELS : [];
$catalogBase = $webinarStatusLabels[$status] ?? 'Вебинары';
$hasAudienceFilter = !empty($selectedCategoryData) || !empty($selectedTypeData) || !empty($selectedSpecData);
$hasAnyFilter      = !empty($status) || $hasAudienceFilter;
$audienceSeoPhrase = buildAudienceSeoPhrase($selectedCategoryData, $selectedTypeData, $selectedSpecData ?? null);

// Дефолтные тексты (fallback)
$h1Subtext = 'Выберите тему и формат. Даты эфиров, условия просмотра и оформления сертификата указаны в карточках.';
$h2Title   = 'Выберите вебинар или видеолекцию';
$h2Subtext = 'Найдено: <strong>' . (int)$totalWebinars . '</strong>.';

if ($hasAudienceFilter && $audienceSeoPhrase !== '') {
    $seo = buildCatalogSeoBlocks([
        'phrase'         => $audienceSeoPhrase,
        'count'          => $totalWebinars,
        'titleTpl'       => $catalogBase . ' {phrase} | ' . PUBLIC_SITE_NAME,
        'descriptionTpl' => 'Вебинары и видеолекции {phrase}. Программа, спикеры, условия участия и получения сертификата.',
        'h1Tpl'          => $catalogBase . ' {phrase}',
        'h1SubtextTpl'   => 'Выберите вебинар {phrase}. Условия участия и оформления сертификата указаны в карточках.',
        'h2Tpl'          => 'Выберите вебинар {phrase} под свой уровень',
        'h2SubtextTpl'   => 'Найдено: <strong>{count}</strong> вебинаров {phrase}.',
    ]);
    $pageTitle       = $seo['title'];
    $pageDescription = $seo['description'];
    $h1Html          = $seo['h1_html'];
    $h1Subtext       = $seo['h1_subtext'];
    $h2Title         = $seo['h2'];
    $h2Subtext       = $seo['h2_subtext'];
} else {
    $meta = buildCatalogMeta([
        'base'             => $catalogBase,
        'audiencePhrase'   => buildAudiencePhrase($selectedCategoryData, $selectedTypeData, $selectedSpecData ?? null),
        'hasFilter'        => $hasAnyFilter,
        'titleSuffix'      => ' | ' . PUBLIC_SITE_NAME,
        'descriptionTpl'   => '{h1}. Программы, спикеры, даты эфиров и условия оформления сертификата.',
        'h1FallbackPrefix' => 'Вебинары для педагогов с ',
        'h1FallbackAccent' => 'именным сертификатом',
    ]);
    $pageTitle       = $meta['title'];
    $pageDescription = $meta['description'];
    $h1Html          = $meta['h1_html'];
}
$canonicalUrl    = SITE_URL . '/vebinary/';
$ogImage         = SITE_URL . '/assets/images/og-webinars.jpg';
$rdActivePage    = 'vebinary';

$additionalCSS = [
    "/assets/css/competition-detail.css?v=" . filemtime(__DIR__ . "/../assets/css/competition-detail.css"),
    "/assets/css/webinars-redesign.css?v=" . filemtime(__DIR__ . "/../assets/css/webinars-redesign.css"),
    "/assets/css/audience-filter.css?v=" . filemtime(__DIR__ . "/../assets/css/audience-filter.css"),
];
$additionalJS = ["/assets/js/audience-filter.js?v=" . filemtime(__DIR__ . "/../assets/js/audience-filter.js")];
$earlyHeadScripts = ['<script>' . file_get_contents(__DIR__ . '/../assets/js/catalog-scroll.js') . '</script>'];

// A/B-тест: в варианте B (не-подписчик) цены сертификата в каталоге скрыты — только по подписке.
$pmUserId = $_SESSION['user_id'] ?? null;
$pmIsSubscriber = $pmUserId ? (new SubscriptionService($db))->coversCertificates((int)$pmUserId) : false;
$pmSubscriptionOnly = PricingMode::isSubscriptionOnly() && !$pmIsSubscriber;

// FAQ-блок + микроразметка Schema.org/FAQPage
require_once __DIR__ . "/../includes/faq-helper.php";
$certificatePrice = commercialPriceLabel($webinarPrices);
$certificateTerms = $pmIsSubscriber ? 'Сертификат входит в вашу подписку.'
    : ($pmSubscriptionOnly ? 'Сертификат можно оформить по подписке.' : ($certificatePrice !== '' ? 'Сертификат — ' . $certificatePrice . '.' : 'Стоимость сертификата указана в карточке мероприятия.'));
$faqItems = [
    ['q' => 'Сколько стоит участие?', 'a' => 'Бесплатные эфиры и видеолекции отмечены в каталоге. Сертификат оформляется по желанию. ' . $certificateTerms],
    ['q' => 'Как зарегистрироваться?', 'a' => 'Откройте карточку, проверьте формат и заполните форму регистрации. Ваши мероприятия появятся в личном кабинете.'],
    ['q' => 'Где найти запись?', 'a' => 'Откройте фильтр «Архив записей». Условия просмотра указаны на странице каждого материала.'],
    ['q' => 'Для сертификата нужен тест?', 'a' => 'Тест нужен для сертификата за видеолекцию. Нужно не менее ' . WebinarQuiz::PASS_THRESHOLD . ' правильных ответов. Для прямого эфира такой тест не требуется.'],
    ['q' => 'Можно ли использовать сертификат при аттестации?', 'a' => 'Сертификат можно добавить в портфолио. Заранее уточните требования к документам в вашей аттестационной комиссии.'],
];
$jsonLdArray = [buildFaqJsonLd($faqItems)];

$catalogPolicy = catalogPolicy($db, 'vebinary', $catalogOptions, $totalWebinars, $catalogRequest['page']);
$canonicalUrl = $catalogPolicy['canonical'];
$robotsContent = $catalogRequest['q'] !== '' ? 'noindex,follow' : $catalogPolicy['robots'];
if ($catalogRequest['page'] > 1) $pageTitle .= ' — страница ' . $catalogRequest['page'];

$catalogChoice = !$hasAnyFilter && $catalogRequest['page'] === 1 && $catalogRequest['q'] === ''
    ? catalogChoiceContent('/vebinary/')
    : null;
if ($catalogChoice) {
    $h1Subtext = catalogChoiceEscape($catalogChoice['intro']);
}
require_once __DIR__ . '/../includes/listing-schema-helper.php';
$jsonLdArray[] = buildCollectionJsonLd($canonicalUrl, $pageTitle, $pageDescription, $webinars,
    static fn(array $item) => '/vebinar/' . rawurlencode($item['slug']) . '/',
    ($catalogRequest['page'] - 1) * CatalogListing::PAGE_SIZE, $totalWebinars);

// Не формируем ссылки на несовместимые сочетания уровня и специализации.
$audienceSpecializations = array_values(array_filter($audienceSpecializations, static function($item) use($db,$catalogOptions) {
    return catalogOptionsExist($db,array_merge($catalogOptions,['as'=>$item['slug']]));
}));
$audienceTypes = array_values(array_filter($audienceTypes, static function($item) use($db,$catalogOptions) {
    return catalogOptionsExist($db,array_merge($catalogOptions,['at'=>$item['slug']]));
}));

include __DIR__ . "/../includes/header-redesign.php";
?>

<!-- HERO каталога -->
<section class="rd-hero-catalog">
  <div class="rd-wrap">

  </div>
  <div class="rd-wrap rd-hero-grid" style="margin-top:24px;">
    <div>
      <div class="rd-pill-row reveal-stagger">
        <span class="rd-pill"><span class="dot"></span>Найдено мероприятий — <?= $totalWebinars ?></span>
        <span class="rd-pill indigo">Эфиры и записи</span>
        <span class="rd-pill">Сертификат по желанию</span>
      </div>
      <h1 class="rd-hero-title rd-hero-title-sm reveal"><?php echo !empty($seoPage['seo_h1']) ? htmlspecialchars(seoHeading(''), ENT_QUOTES, 'UTF-8') : $h1Html; ?></h1>
      <?= renderSeoEditorial($seoPage ?? []) ?>
      <p class="rd-hero-sub reveal"><?php if ($archiveCatalogCopy && !$catalogChoice): ?>
          <?= htmlspecialchars($archiveCatalogCopy['hero'], ENT_QUOTES, 'UTF-8') ?>
        <?php else: ?><?php echo $h1Subtext; ?><?php endif; ?></p>
      <div class="rd-hero-bullets reveal-stagger">
        <div class="rd-hb"><span class="check"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></span>Прямые эфиры по расписанию</div>
        <div class="rd-hb"><span class="check"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></span>Видеолекции для самостоятельной работы</div>
        <div class="rd-hb"><span class="check"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></span>Именной сертификат для портфолио</div>
        <div class="rd-hb"><span class="check"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></span>Тест для сертификата за видеолекцию</div>
      </div>
      <div class="rd-hero-cta reveal">
        <a href="#catalog" class="rd-btn rd-btn-primary"><?= htmlspecialchars($archiveCatalogCopy['primary_cta']['text'] ?? 'Выбрать вебинар', ENT_QUOTES, 'UTF-8') ?>
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14m-6-6 6 6-6 6"/></svg>
        </a>
        <span style="font-size:13px;color:var(--ink-500);"><?= $certificateTerms ?></span>
      </div>
    </div>

    <div class="rd-hero-art rd-hero-art-cat reveal">
      <div class="rd-blob"></div>
      <div class="hero-diploma" style="position:absolute;inset:0;padding:0;">
        <div class="diploma-stack">
          <div class="diploma-item diploma-1"><img src="/assets/images/diplomas/previews/diploma-1.svg" alt="Вариант оформления документа 1" loading="lazy" decoding="async"></div>
          <div class="diploma-item diploma-2"><img src="/assets/images/diplomas/previews/diploma-2.svg" alt="Вариант оформления документа 2" loading="lazy" decoding="async"></div>
          <div class="diploma-item diploma-3"><img src="/assets/images/diplomas/previews/diploma-3.svg" alt="Вариант оформления документа 3" loading="lazy" decoding="async"></div>
          <div class="diploma-item diploma-4"><img src="/assets/images/diplomas/previews/diploma-4.svg" alt="Вариант оформления документа 4" loading="lazy" decoding="async"></div>
          <div class="diploma-item diploma-5"><img src="/assets/images/diplomas/previews/diploma-5.svg" alt="Вариант оформления документа 5" loading="lazy" decoding="async"></div>
          <div class="diploma-item diploma-6"><img src="/assets/images/diplomas/previews/diploma-6.svg" alt="Вариант оформления документа 6" loading="lazy" decoding="async"></div>
        </div>
      </div>
      <div class="rd-float-card rd-fc-cat-1">
        <div class="rd-fc-icon">🎥</div>
        <div class="rd-fc-text"><div class="rd-fc-t">Прямой эфир</div><div class="rd-fc-s">по расписанию</div></div>
      </div>
      <div class="rd-float-card rd-fc-cat-2">
        <div class="rd-fc-icon">📜</div>
        <div class="rd-fc-text"><div class="rd-fc-t">Сертификат</div><div class="rd-fc-s">именной, для портфолио</div></div>
      </div>
    </div>
  </div>
</section>

<!-- USP-полоска -->
<div class="rd-usps">
  <div class="rd-wrap rd-usp-grid reveal-stagger">
    <div class="rd-usp"><div class="ic">📅</div><div><div class="t">Расписание</div><div class="s">время эфиров указано по Москве</div></div></div>
    <div class="rd-usp"><div class="ic">📜</div><div><div class="t">Сертификат</div><div class="s">по желанию, для портфолио</div></div></div>
    <div class="rd-usp"><div class="ic">🎬</div><div><div class="t">Архив</div><div class="s">доступные записи вебинаров</div></div></div>
    <div class="rd-usp"><div class="ic">⏰</div><div><div class="t">Длительность</div><div class="s">указана в карточке</div></div></div>
  </div>
</div>

<!-- Каталог -->
<?php renderArchiveCatalogInfo($archiveCatalogCopy); ?>
<section class="rd-section" id="catalog">
  <div class="rd-wrap">
    <div class="rd-section-head reveal">
      <div>
        <div class="rd-eyebrow">Каталог вебинаров</div>
        <h2 class="rd-section-title"><?= htmlspecialchars($archiveCatalogCopy['catalog_h2'] ?? $h2Title, ENT_QUOTES, 'UTF-8') ?></h2>
      </div>
      <p class="rd-section-sub"><?php echo $h2Subtext; ?></p>
      <button class="rd-filter-toggle" id="rdFilterToggle" type="button">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 6h18M6 12h12M10 18h4"/></svg>
        Фильтры
      </button>
    </div>

    <!-- Горизонтальные фильтры (мобильные) -->
    <div class="af-horizontal-only">
      <?php
      $audienceFilterBaseUrl = '/vebinary';
      $extraPathPrefix = getSectionPathPrefix('vebinary', ['status' => $status]);
      $audienceFilterReorderedUrl = true; // ac → as → at
      include __DIR__ . '/../includes/audience-filter.php';
      ?>
      <div class="af-categories" style="margin-top:8px;">
        <a href="<?php echo buildSeoUrl('vebinary', ['ac' => $selectedCategory, 'at' => $selectedType, 'as' => $selectedSpec]); ?>"
           class="af-pill<?php echo empty($status) ? ' active' : ''; ?>">Все вебинары</a>
        <?php if ($counts["upcoming"] > 0 || $status === 'upcoming'): ?>
        <a href="<?php echo buildSeoUrl('vebinary', ['status' => 'upcoming', 'ac' => $selectedCategory, 'at' => $selectedType, 'as' => $selectedSpec]); ?>"
           class="af-pill<?php echo $status === 'upcoming' ? ' active' : ''; ?>">Предстоящие (<?php echo $counts["upcoming"]; ?>)</a>
        <?php endif; ?>
        <?php if ($counts["recordings"] > 0 || $status === 'recordings'): ?>
        <a href="<?php echo buildSeoUrl('vebinary', ['status' => 'recordings', 'ac' => $selectedCategory, 'at' => $selectedType, 'as' => $selectedSpec]); ?>"
           class="af-pill<?php echo $status === 'recordings' ? ' active' : ''; ?>">Архив записей (<?php echo $counts["recordings"]; ?>)</a>
        <?php endif; ?>
        <?php if ($counts["autowebinars"] > 0 || $status === 'videolecture'): ?>
        <a href="<?php echo buildSeoUrl('vebinary', ['status' => 'videolecture', 'ac' => $selectedCategory, 'at' => $selectedType, 'as' => $selectedSpec]); ?>"
           class="af-pill<?php echo $status === 'videolecture' ? ' active' : ''; ?>">Видеолекции (<?php echo $counts["autowebinars"]; ?>)</a>
        <?php endif; ?>
      </div>
    </div>

    <div class="rd-catalog">
      <!-- Sidebar фильтры (десктоп) -->
      <aside class="rd-filters" id="rdFiltersPanel">
        <?php
        $sidebarExtraFilters = [
            'title' => 'Тип',
            'allLabel' => 'Все вебинары',
            'allUrl' => buildSeoUrl('vebinary', ['ac' => $selectedCategory, 'at' => $selectedType, 'as' => $selectedSpec]),
            'allActive' => empty($status),
            'links' => array_values(array_filter([
                [
                    'label' => 'Предстоящие',
                    'url' => buildSeoUrl('vebinary', ['status' => 'upcoming', 'ac' => $selectedCategory, 'at' => $selectedType, 'as' => $selectedSpec]),
                    'active' => ($status === 'upcoming'),
                    'count' => $counts["upcoming"]
                ],
                [
                    'label' => 'Архив записей',
                    'url' => buildSeoUrl('vebinary', ['status' => 'recordings', 'ac' => $selectedCategory, 'at' => $selectedType, 'as' => $selectedSpec]),
                    'active' => ($status === 'recordings'),
                    'count' => $counts["recordings"]
                ],
                [
                    'label' => 'Видеолекции',
                    'url' => buildSeoUrl('vebinary', ['status' => 'videolecture', 'ac' => $selectedCategory, 'at' => $selectedType, 'as' => $selectedSpec]),
                    'active' => ($status === 'videolecture'),
                    'count' => $counts["autowebinars"]
                ]
            ], function($l) { return ($l['count'] ?? 0) > 0 || !empty($l['active']); }))
        ];
        include __DIR__ . '/../includes/sidebar-filter.php';
        ?>
        <a href="/vebinary/" class="rd-reset-btn">Сбросить фильтры</a>
      </aside>

      <!-- Контент с карточками -->
      <div class="rd-catalog-main">
        <?php if (empty($webinars)): ?>
          <div style="text-align:center;padding:60px 0;color:var(--ink-500);">
            <p style="font-size:18px;margin-bottom:16px;">Вебинары не найдены</p>
            <p>Попробуйте выбрать другой фильтр или <a href="/vebinary/" style="color:var(--indigo-600);">сбросить фильтры</a>.</p>
          </div>
        <?php else: ?>
          <div class="rd-grid reveal-stagger" id="webinarsGrid">
            <?php foreach ($webinars as $webinar):
                $webinar = lecturePublicCopy($webinar);
                $format = webinarFormat($webinar, $now);
                $isUpcoming = $format['type'] === 'event';
                $isAuto = $format['type'] === 'lecture';
                $unavailable = $isAuto && !lectureRecordingAvailable($webinar);
                $dateInfo = $isUpcoming ? Webinar::formatDateTime($webinar['scheduled_at']) : null;
                $certificateOffer = documentOfferLabel((float)($webinar['certificate_price'] ?? 200), $pmIsSubscriber, $pmSubscriptionOnly);
                $isFree = !empty($webinar['is_free']) && $format['type'] !== 'archive';
            ?>
              <a class="rd-card rd-card-webinar" href="/vebinar/<?php echo htmlspecialchars($webinar["slug"]); ?>/">
                <div class="rd-card-pat"></div>
                <div class="rd-card-tags">
                  <?php if ($isUpcoming): ?>
                    <span class="rd-tag indigo upcoming"><?= $webinar['status'] === Webinar::STATUS_LIVE ? 'В эфире' : 'Скоро' ?></span>
                  <?php elseif ($format['type'] === 'recording'): ?>
                    <span class="rd-tag recording">Запись</span>
                  <?php elseif ($isAuto): ?>
                    <span class="rd-tag auto">Видеолекция</span>
                  <?php endif; ?>
                  <?php if ($isFree): ?>
                    <span class="rd-tag free"><?= $unavailable ? "Бесплатная регистрация" : ($isUpcoming ? "Участие бесплатно" : "Бесплатный просмотр") ?></span>
                  <?php endif; ?>
                </div>
                <div class="rd-card-date">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>
                  <?php if ($isUpcoming): ?>
                    <?= htmlspecialchars($dateInfo['date_full']) ?>, <?= htmlspecialchars($dateInfo['time']) ?> МСК
                  <?php elseif ($format['type'] === 'archive'): ?>
                    Регистрация закрыта
                  <?php else: ?>
                    <?= $unavailable ? 'Видео временно недоступно' : 'Просмотр после регистрации' ?>
                  <?php endif; ?>
                </div>
                <h4><?php echo htmlspecialchars($webinar["title"]); ?></h4>
                <?php if (!empty($webinar["short_description"])): ?>
                  <div class="rd-card-meta"><?php echo htmlspecialchars(mb_substr($webinar["short_description"], 0, 130)); ?>…</div>
                <?php endif; ?>
                <?php if (!empty($webinar["speaker_name"])): ?>
                  <div class="rd-card-speaker">
                    <?php if (!empty($webinar["speaker_photo"])): ?>
                      <img src="<?php echo htmlspecialchars($webinar["speaker_photo"]); ?>" alt="">
                    <?php endif; ?>
                    <span class="name"><?php echo htmlspecialchars($webinar["speaker_name"]); ?></span>
                  </div>
                <?php endif; ?>
                <?php if ($format['type'] !== 'archive'): ?>
                  <div class="rd-card-meta"><?= htmlspecialchars(documentTermsLabel('Сертификат на ' . (int)($webinar['certificate_hours'] ?? 2) . ' ак. ч.', $certificateOffer), ENT_QUOTES, 'UTF-8') ?></div>
                <?php endif; ?>
                <div class="rd-card-foot">
                  <div class="rd-meta-row">
                    <span><?php echo (int)$webinar["duration_minutes"]; ?> мин</span>
                    <span><?php echo (int)$webinar["registrations_count"]; ?> участников</span>
                  </div>
                  <span class="rd-join-btn">Подробнее</span>
                </div>
              </a>
            <?php endforeach; ?>
          </div>
          <?= renderCatalogPagination($catalogRequest, $totalWebinars) ?>
        <?php endif; ?>
      </div>
    </div>
  </div>
</section>
<?php renderArchiveCatalogLinks($archiveCatalogCopy); ?>

<?php if ($catalogChoice): ?>
<section class="rd-section">
  <div class="rd-wrap"><div class="catalog-choice">
    <?php renderCatalogChoiceContent($catalogChoice); ?>
  </div></div>
</section>
<?php endif; ?>

<!-- 4 шага -->
<section class="rd-path rd-section">
  <div class="rd-wrap">
    <div class="rd-section-head reveal">
      <div>
        <div class="rd-eyebrow">Как это работает</div>
        <h2 class="rd-section-title">Четыре шага до сертификата</h2>
      </div>
      <p class="rd-section-sub">Документ оформляется по желанию.</p>
    </div>
    <div class="rd-steps four reveal-stagger">
      <div class="rd-step">
        <div class="rd-step-n">1</div>
        <h4>Выберите вебинар</h4>
        <p>Прямой эфир или видеолекция — фильтры по теме и аудитории.</p>
      </div>
      <div class="rd-step">
        <div class="rd-step-n">2</div>
        <h4>Зарегистрируйтесь</h4>
        <p>Укажите имя и адрес электронной почты в форме на странице мероприятия.</p>
      </div>
      <div class="rd-step">
        <div class="rd-step-n">3</div>
        <h4>Посмотрите материал</h4>
        <p>Для сертификата за видеолекцию пройдите тест в личном кабинете.</p>
      </div>
      <div class="rd-step">
        <div class="rd-step-n">4</div>
        <h4>Получите сертификат</h4>
        <p>Проверьте свои данные и оформите сертификат в личном кабинете.</p>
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
          <h2>Сертификат участника для портфолио</h2>
          <p>Проверьте, сколько академических часов указано в карточке мероприятия. Если планируете приложить документ к аттестационным материалам, уточните требования комиссии.</p>
        </div>
        <div class="rd-tc-grid">
          <div class="rd-tc"><div class="badge">📜</div><h5>Лицензия</h5><p>№ Л035-01212-59 от 17.12.2021</p></div>
          <div class="rd-tc"><div class="badge">📰</div><h5>СМИ</h5><p>Эл. №ФС 77-74524 от 24.12.2018</p></div>
          <div class="rd-tc"><div class="badge">⚡</div><h5>Сколково</h5><p>Резидент №1127165 от 18.02.2025</p></div>
          <div class="rd-tc"><div class="badge">✓</div><h5>Именной документ</h5><p>проверьте ФИО при оформлении</p></div>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- FAQ -->
<section class="rd-section">
  <div class="rd-wrap">
    <div class="rd-faq">
      <div class="rd-section-head reveal">
        <div>
          <div class="rd-eyebrow">FAQ</div>
          <h2 class="rd-section-title"><?= htmlspecialchars($archiveCatalogCopy['faq_h2'] ?? 'Вопросы о вебинарах', ENT_QUOTES, 'UTF-8') ?></h2>
        </div>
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
        <?php if ($archiveCatalogCopy): ?>
          <h2><?= htmlspecialchars($archiveCatalogCopy['bottom_h2'], ENT_QUOTES, 'UTF-8') ?></h2>
          <p><?= htmlspecialchars($archiveCatalogCopy['bottom_text'], ENT_QUOTES, 'UTF-8') ?></p>
        <?php else: ?>
          <h2>Выберите вебинар и получите сертификат</h2>
        <p><?= $certificateTerms ?></p>
        <?php endif; ?>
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

<?php include __DIR__ . "/../includes/social-links.php"; ?>

<?php include __DIR__ . "/../includes/footer-redesign.php"; ?>
