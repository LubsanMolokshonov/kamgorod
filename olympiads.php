<?php
/**
 * Olympiad Catalog Page — редизайн (стиль конкурсов)
 * 3-уровневая фильтрация: ac (категория) / at (тип) / as (специализация)
 */

session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/classes/Database.php';
require_once __DIR__ . '/classes/Olympiad.php';
require_once __DIR__ . '/classes/AudienceCategory.php';
require_once __DIR__ . '/classes/AudienceType.php';
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/includes/seo-url.php';
require_once __DIR__ . '/includes/catalog-seo.php';
require_once __DIR__ . '/includes/catalog-cards.php';
require_once __DIR__ . '/includes/catalog-meta.php';
require_once __DIR__ . '/includes/olympiad-terms.php';
require_once __DIR__ . '/includes/competition-presentation.php';

$originalPath = parse_url($_SERVER['REQUEST_URI'] ?? '/olimpiady/', PHP_URL_PATH);
parse_str((string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_QUERY), $originalQuery);
$tracking = array_filter($originalQuery, static fn($value, $key): bool =>
    is_string($key) && str_starts_with($key, 'utm_') && is_string($value), ARRAY_FILTER_USE_BOTH);
if (($originalQuery['ac'] ?? null) === 'pedagogi'
    && !array_diff_key($originalQuery, ['ac' => true, 'page' => true], $tracking)) {
    $pathPage = preg_match('~^/olimpiady/pedagogi/page/([^/]+)/?$~D', (string)$originalPath, $matches);
    if ($pathPage || (rtrim((string)$originalPath, '/') === '/olimpiady' && array_key_exists('page', $originalQuery))) {
        try {
            $legacyPage = catalogPageNumber($pathPage ? $matches[1] : $originalQuery['page']);
        } catch (InvalidArgumentException $e) {
            catalogNotFound();
        }
        $legacyTotal = (new CatalogListing($db, 'olimpiady', ['ac' => 'pedagogi']))->count();
        if ($legacyPage > max(1, (int)ceil($legacyTotal / CatalogListing::PAGE_SIZE))) catalogNotFound();
        header('Location: ' . catalogPageUrl('/olimpiady/pedagogi/', $legacyPage)
            . ($tracking ? '?' . http_build_query($tracking, '', '&', PHP_QUERY_RFC3986) : ''), true, 301);
        exit;
    }
}

$selectedCategory = $_GET['ac'] ?? '';
$selectedType     = $_GET['at'] ?? '';
$selectedSpec     = $_GET['as'] ?? '';

$catalogOptions = ['ac' => $selectedCategory, 'at' => $selectedType, 'as' => $selectedSpec];
// Ранее утверждённая карта сохраняется даже после деактивации исходного фасета.
if (!array_filter($catalogOptions, static fn($v) => !is_string($v))) {
    $legacyBase = buildSeoUrl('olimpiady', $catalogOptions);
    try {
        $redirect = (new Database($db))->queryOne('SELECT target_url FROM olympiad_catalog_redirects WHERE old_path = ?', [trim(substr($legacyBase, strlen('/olimpiady/')), '/')]);
        if ($redirect && (new CatalogListing($db, 'olimpiady', $catalogOptions))->count() === 0
            && $redirect['target_url'] !== $legacyBase && ($_GET['page'] ?? 1) == 1) {
            header('Location: ' . normalizeInternalUrl($redirect['target_url']), true, 301); exit;
        }
    } catch (PDOException $e) { error_log('Карта олимпиад: ' . $e->getMessage()); }
}
$catalogRequest = catalogRequest($db, 'olimpiady', $catalogOptions);
$catalogListing = new CatalogListing($db, 'olimpiady', $catalogOptions, $catalogRequest['q']);

redirectToSeoUrl('olimpiady', [
    'ac' => $selectedCategory,
    'at' => $selectedType,
    'as' => $selectedSpec,
]);

$audienceCatObj  = new AudienceCategory($db);
$audienceTypeObj = new AudienceType($db);
$audienceCategories = $audienceCatObj->getAllWithProducts('olympiad');

$selectedCategoryData    = null;
$audienceTypes           = [];
$selectedTypeData        = null;
$audienceSpecializations = [];
$selectedSpecData        = null;

if ($selectedCategory) {
    // getBySlug может вернуть false для несуществующего слага — нормализуем в null,
    // иначе false попадёт в строго типизированный buildAudienceSeoPhrase(?array) → TypeError 500.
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
    // ?: null — getBySlug отдаёт false для несуществующего типа (напр. слаг-специализация
    // в позиции типа), а buildAudienceSeoPhrase ждёт ?array.
    $selectedTypeData = $audienceTypeObj->getBySlug($selectedType) ?: null;
}

$olympiadObj = new Olympiad($db);
$filters = [];
if ($selectedCategoryData) $filters['category_id'] = $selectedCategoryData['id'];
if ($selectedTypeData)     $filters['audience_type_id'] = $selectedTypeData['id'];
if (!empty($selectedSpec)) {
    // Фильтр по slug — агрегирует все строки audience_specializations с этим slug
    $filters['specialization_slug'] = $selectedSpec;
}

$perPage = CatalogListing::PAGE_SIZE;
$olympiadPrices = $catalogListing->priceSummary();
$totalOlympiads = $olympiadPrices['count'];
if ($catalogRequest['page'] > max(1, (int)ceil($totalOlympiads / CatalogListing::PAGE_SIZE))) catalogNotFound();
$olympiads = $catalogListing->page($catalogRequest['page']);
$hasMore = $totalOlympiads > $catalogRequest['page'] * $perPage;

// Counts per filter — скрываем пустые пункты + noindex пустых страниц
$audienceCategoryCounts = [];
foreach ($audienceCategories as $ac) {
    $audienceCategoryCounts[$ac['slug']] = (new CatalogListing($db, 'olimpiady', ['ac' => $ac['slug']]))->count();
}
$audienceCategories = array_values(array_filter($audienceCategories, function($ac) use ($audienceCategoryCounts) {
    return ($audienceCategoryCounts[$ac['slug']] ?? 0) > 0;
}));

if (!empty($audienceSpecializations) && $selectedCategoryData) {
    $audienceSpecCounts = [];
    foreach ($audienceSpecializations as $as) {
        $audienceSpecCounts[$as['slug']] = (new CatalogListing($db, 'olimpiady', ['ac' => $selectedCategory, 'as' => $as['slug']]))->count();
    }
    $audienceSpecializations = array_values(array_filter($audienceSpecializations, function($as) use ($audienceSpecCounts) {
        return ($audienceSpecCounts[$as['slug']] ?? 0) > 0;
    }));
}

// Разделяем объединённый список «Предмет / специализация» на две самостоятельные
// категории фильтра: «Предмет» (specialization_type = subject) и «Специализация»
// (specialization_type = role). Оба фильтруют каталог через один query-параметр `as`
// (specialization_slug) — различие только визуальное, в аккордеоне фильтра.
// Не формируем ссылки на несовместимые сочетания уровня и специализации.
$audienceSpecializations = array_values(array_filter($audienceSpecializations, static function($item) use($db,$catalogOptions) {
    return catalogOptionsExist($db,array_merge($catalogOptions,['as'=>$item['slug']]));
}));
$audienceTypes = array_values(array_filter($audienceTypes, static function($item) use($db,$catalogOptions) {
    return catalogOptionsExist($db,array_merge($catalogOptions,['at'=>$item['slug']]));
}));

$specSubjects = [];
$specRoles    = [];
foreach ($audienceSpecializations as $as) {
    if (($as['specialization_type'] ?? 'subject') === 'role') {
        $specRoles[] = $as;
    } else {
        $specSubjects[] = $as;
    }
}
// Тип выбранной специализации — чтобы раскрыть нужную группу и не открывать чужую.
$selectedSpecType = $selectedSpecData['specialization_type'] ?? '';

if (!empty($audienceTypes) && $selectedCategoryData) {
    $audienceTypeCounts = [];
    foreach ($audienceTypes as $at) {
        $f = [
            'category_id'      => $selectedCategoryData['id'],
            'audience_type_id' => $at['id'],
        ];
        if (!empty($selectedSpec)) $f['specialization_slug'] = $selectedSpec;
        $audienceTypeCounts[$at['slug']] = (new CatalogListing($db, 'olimpiady', ['ac' => $selectedCategory, 'as' => $selectedSpec, 'at' => $at['slug']]))->count();
    }
    $audienceTypes = array_values(array_filter($audienceTypes, function($at) use ($audienceTypeCounts) {
        return ($audienceTypeCounts[$at['slug']] ?? 0) > 0;
    }));
}

$hasAnyFilter      = !empty($selectedCategoryData) || !empty($selectedTypeData) || !empty($selectedSpecData);
$audienceSeoPhrase = buildAudienceSeoPhrase($selectedCategoryData, $selectedTypeData, $selectedSpecData);

// Дефолтные тексты (fallback)
$h1Subtext = 'Пройдите тест бесплатно и сразу узнайте результат. За 1–3 место можно по желанию оформить именной диплом для портфолио.';
$h2Title   = 'Выберите олимпиаду под свою аудиторию';
$h2Subtext = 'Найдено: <strong>' . (int)$totalOlympiads . '</strong> олимпиад. Выберите тему для бесплатного теста.';

if ($hasAnyFilter && $audienceSeoPhrase !== '') {
    $seo = buildCatalogSeoBlocks([
        'phrase'         => $audienceSeoPhrase,
        'count'          => $totalOlympiads,
        'titleTpl'       => 'Олимпиады {phrase} — бесплатный онлайн-тест | ' . PUBLIC_SITE_NAME,
        'descriptionTpl' => 'Олимпиады {phrase}. Бесплатный онлайн-тест и автоматическая проверка ответов. Диплом за 1–3 место оформляется по желанию.',
        'h1Tpl'          => 'Олимпиады {phrase}',
        'h1SubtextTpl'   => 'Выберите олимпиаду {phrase}. Тест и результат бесплатны. Диплом за 1–3 место можно оформить по желанию.',
        'h2Tpl'          => 'Выберите олимпиаду {phrase} под свой уровень',
        'h2SubtextTpl'   => 'Найдено: <strong>{count}</strong> олимпиад {phrase}. Выберите тему для бесплатного теста.',
    ]);
    $pageTitle       = $seo['title'];
    $pageDescription = $seo['description'];
    $h1Html          = $seo['h1_html'];
    $h1Subtext       = $seo['h1_subtext'];
    $h2Title         = $seo['h2'];
    $h2Subtext       = $seo['h2_subtext'];
} else {
    $meta = buildCatalogMeta([
        'base'             => 'Олимпиады',
        'audiencePhrase'   => buildAudiencePhrase($selectedCategoryData, $selectedTypeData, $selectedSpecData ?? null, 'педагогов и учеников'),
        'hasFilter'        => $hasAnyFilter,
        'titleSuffix'      => ' | ' . PUBLIC_SITE_NAME,
        'descriptionTpl'   => '{h1}. Тест и результат бесплатны. Именной диплом за 1–3 место оформляется отдельно по желанию.',
        'h1FallbackPrefix' => 'Олимпиады для педагогов и&nbsp;учеников: ',
        'h1FallbackAccent' => 'бесплатные тесты',
    ]);
    $pageTitle       = $meta['title'];
    $pageDescription = $meta['description'];
    $h1Html          = $meta['h1_html'];
}
$canonicalUrl    = SITE_URL . '/olimpiady/';
$ogImage         = SITE_URL . '/assets/images/og-olympiads.jpg';
$rdActivePage    = 'olimpiady';
$additionalCSS   = [
    '/assets/css/competition-detail.css?v=' . filemtime(__DIR__ . '/assets/css/competition-detail.css'),
    '/assets/css/olympiad-detail.css?v=' . filemtime(__DIR__ . '/assets/css/olympiad-detail.css'),
];
$earlyHeadScripts = ['<script>' . file_get_contents(__DIR__ . '/assets/js/catalog-scroll.js') . '</script>'];

// --- Уникализация посадочной: page_key, FAQ, SEO-текст, витрина отзывов ---
require_once __DIR__ . '/includes/faq-helper.php';
require_once __DIR__ . '/includes/faq-pool-helper.php';
require_once __DIR__ . '/includes/landing-content-helper.php';

// Путь строим через buildSeoUrl (rawurlencode сегментов + корректный порядок ac/as/at) —
// сырые $_GET не должны попадать в canonical/og:url конкатенацией.
$olympiadPath = parse_url(
    buildSeoUrl('olimpiady', ['ac' => $selectedCategory, 'as' => $selectedSpec, 'at' => $selectedType]),
    PHP_URL_PATH
) ?: '/olimpiady/';
$pageKey = landingPageKey($olympiadPath);

$landingSeoHtml = getLandingSeoHtml($db, $pageKey);
$landingReviews = getLandingReviews($db, $pageKey);

// Отфильтрованная посадочная с уникальным текстом становится self-canonical и
// индексируемой; без такого контента — прежняя каноникализация на корень (без тонких дублей).
if (!empty($landingSeoHtml) && $hasAnyFilter) {
    $canonicalUrl = SITE_URL . $olympiadPath; // $olympiadPath уже rawurlencode-безопасен
}

$additionalCSS[] = '/assets/css/landing-seo.css?v=' . filemtime(__DIR__ . '/assets/css/landing-seo.css');
$additionalJS    = array_merge($additionalJS ?? [], ['/assets/js/landing-seo.js?v=' . filemtime(__DIR__ . '/assets/js/landing-seo.js')]);

// FAQ — гибрид: поднабор из пула по seed + переменные страницы.
$pmUserId = (int)($_SESSION['user_id'] ?? 0);
$pmIsSubscriber = $pmUserId > 0 && (new SubscriptionService($db))->coversCertificates($pmUserId);
$pmSubscriptionOnly = PricingMode::isSubscriptionOnly() || $pmIsSubscriber;
$diplomaText = $totalOlympiads > 0
    ? olympiadDiplomaTerms((float)$olympiadPrices['min'], $pmIsSubscriber, $pmSubscriptionOnly, $olympiadPrices['min'] < $olympiadPrices['max'])
    : 'Условия оформления диплома указаны в карточке олимпиады.';
$faqItems = olympiadFaqWithTerms(buildLandingFaq(olympiadsLandingFaqPool(), $pageKey, [
    'count' => $totalOlympiads,
], 5), $diplomaText);
if (!$pmSubscriptionOnly) {
    $faqItems[] = ['q' => 'Как действуют акция «2+1» и скидка для группы?', 'a' => htmlspecialchars(competitionDiscountText(), ENT_QUOTES, 'UTF-8')];
}
$jsonLdArray = [buildFaqJsonLd($faqItems)];

$archiveCatalogCopy = $catalogRequest['page'] === 1 && $catalogRequest['q'] === ''
    ? seoCatalogArchiveLanding($catalogRequest['base']) : [];
$h1Subtext = isset($archiveCatalogCopy['hero'])
    ? htmlspecialchars($archiveCatalogCopy['hero'], ENT_QUOTES, 'UTF-8') : $h1Subtext;
$h2Title = $archiveCatalogCopy['catalog_heading'] ?? $h2Title;
$catalogPolicy = catalogPolicy($db, 'olimpiady', $catalogOptions, $totalOlympiads, $catalogRequest['page']);
$canonicalUrl = $catalogPolicy['canonical'];
$robotsContent = $catalogRequest['q'] !== '' ? 'noindex,follow' : $catalogPolicy['robots'];
if ($catalogRequest['page'] > 1) $pageTitle .= ' — страница ' . $catalogRequest['page'];
require_once __DIR__ . '/includes/listing-schema-helper.php';
$jsonLdArray[] = buildCollectionJsonLd(
    rtrim(SITE_URL, '/') . catalogPageUrl($olympiadPath, $catalogRequest['page']),
    $archiveCatalogCopy['title'] ?? $pageTitle, $archiveCatalogCopy['description'] ?? $pageDescription, $olympiads,
    static fn(array $item) => buildProductUrl('olimpiady', $item['slug'], $item['id']),
    ($catalogRequest['page'] - 1) * CatalogListing::PAGE_SIZE, $totalOlympiads);
$additionalJS[] = '/assets/js/catalog-pagination.js';
$additionalCSS[] = '/assets/css/catalog-pagination.css';
$additionalCSS[] = '/assets/css/olympiad-catalog.css';

include __DIR__ . '/includes/header-redesign.php';
?>

<!-- HERO каталога -->
<section class="rd-hero-catalog">
  <div class="rd-wrap">

  </div>
  <div class="rd-wrap rd-hero-grid" style="margin-top:24px;">
    <div>
      <div class="rd-pill-row reveal-stagger">
        <span class="rd-pill free"><span class="dot"></span>Бесплатное участие</span>
        <span class="rd-pill"><?php echo $totalOlympiads; ?>+ активных олимпиад</span>
        <span class="rd-pill indigo"><?= htmlspecialchars($archiveCatalogCopy['participant_label'] ?? 'Диплом по желанию', ENT_QUOTES, 'UTF-8') ?></span>
      </div>
      <h1 class="rd-hero-title rd-hero-title-sm"><?php echo !empty($seoPage['seo_h1']) ? htmlspecialchars(seoHeading(''), ENT_QUOTES, 'UTF-8') : $h1Html; ?></h1>
      <?= renderSeoEditorial($seoPage ?? []) ?>
      <p class="rd-hero-sub"><?php echo $h1Subtext; ?></p>
      <div class="rd-hero-bullets reveal-stagger">
        <div class="rd-hb"><span class="check"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></span>Задания и проверка ответов бесплатно</div>
        <div class="rd-hb"><span class="check"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></span>Результат сразу после теста</div>
        <div class="rd-hb"><span class="check"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></span>Диплом для портфолио</div>
        <div class="rd-hb"><span class="check"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></span>Хранение в личном кабинете</div>
      </div>
      <div class="rd-hero-cta">
        <a href="#catalog" class="rd-btn rd-btn-primary">Выбрать олимпиаду
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14m-6-6 6 6-6 6"/></svg>
        </a>
        <span style="font-size:13px;color:var(--ink-500);"><?= htmlspecialchars($diplomaText, ENT_QUOTES, 'UTF-8') ?> <a href="/assets/images/diplomas/previews/diploma-1.svg">Образец диплома</a></span>
      </div>
    </div>

    <div class="rd-hero-art rd-hero-art-cat reveal">
      <div class="rd-blob"></div>
      <!-- ВЕЕР ДИПЛОМОВ -->
      <div class="hero-diploma" style="position:absolute;inset:0;padding:0;">
        <div class="diploma-stack">
          <div class="diploma-item diploma-1"><img src="/assets/images/diplomas/previews/diploma-1.svg" alt="Диплом вариант 1" loading="lazy" decoding="async"></div>
          <div class="diploma-item diploma-2"><img src="/assets/images/diplomas/previews/diploma-2.svg" alt="Диплом вариант 2" loading="lazy" decoding="async"></div>
          <div class="diploma-item diploma-3"><img src="/assets/images/diplomas/previews/diploma-3.svg" alt="Диплом вариант 3" loading="lazy" decoding="async"></div>
          <div class="diploma-item diploma-4"><img src="/assets/images/diplomas/previews/diploma-4.svg" alt="Диплом вариант 4" loading="lazy" decoding="async"></div>
          <div class="diploma-item diploma-5"><img src="/assets/images/diplomas/previews/diploma-5.svg" alt="Диплом вариант 5" loading="lazy" decoding="async"></div>
          <div class="diploma-item diploma-6"><img src="/assets/images/diplomas/previews/diploma-6.svg" alt="Диплом вариант 6" loading="lazy" decoding="async"></div>
        </div>
      </div>
      <div class="rd-float-card rd-fc-cat-1">
        <div class="rd-fc-icon">⚡</div>
        <div class="rd-fc-text"><div class="rd-fc-t">Онлайн-тест</div><div class="rd-fc-s">по выбранной теме</div></div>
      </div>
      <div class="rd-float-card rd-fc-cat-2">
        <div class="rd-fc-icon">🎓</div>
        <div class="rd-fc-text"><div class="rd-fc-t">Бесплатное участие</div><div class="rd-fc-s">диплом — по желанию</div></div>
      </div>
    </div>
  </div>
</section>

<!-- USP-полоска -->
<div class="rd-usps">
  <div class="rd-wrap rd-usp-grid reveal-stagger">
    <div class="rd-usp"><div class="ic">🎓</div><div><div class="t">Бесплатное участие</div><div class="s">тест без оплаты</div></div></div>
    <div class="rd-usp"><div class="ic">⚡</div><div><div class="t">Результат сразу</div><div class="s">по завершении теста</div></div></div>
    <div class="rd-usp"><div class="ic">📜</div><div><div class="t">Диплом в PDF</div><div class="s">для портфолио</div></div></div>
    <div class="rd-usp"><div class="ic">🔒</div><div><div class="t">Безопасная оплата</div><div class="s">ЮКасса · PCI DSS</div></div></div>
  </div>
</div>

<?php if (!$pmSubscriptionOnly): ?>

<div class="rd-wrap">
  <div class="ol-promo-2plus1 reveal">
    <div class="ol-promo-ic">🎁</div>
    <div class="ol-promo-txt">
      <div class="ol-promo-t">Акция «2+1» для индивидуальных заявок</div>
      <div class="ol-promo-s"><?= competitionPromotionText() ?></div>
    </div>
    <a href="#catalog" class="rd-btn rd-btn-primary">Выбрать&nbsp;3&nbsp;олимпиады
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14m-6-6 6 6-6 6"/></svg>
    </a>
  </div>
</div>

<?php endif; ?>

<!-- Каталог -->
<section class="rd-section" id="catalog">
  <div class="rd-wrap">
    <div class="rd-section-head reveal">
      <div>
        <div class="rd-eyebrow">Каталог олимпиад</div>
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
      <div class="rd-comp-search" style="margin-bottom:16px;">
        <div style="position:relative;">
          <svg style="position:absolute;left:16px;top:50%;transform:translateY(-50%);color:var(--ink-400);pointer-events:none;" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
          <input type="search" id="olympiadSearchInput" placeholder="Поиск по олимпиадам — например, «математика» или «логопедия»" autocomplete="off" style="width:100%;padding:14px 44px 14px 46px;font-size:15px;border:1.5px solid var(--ink-200,#e5e7eb);border-radius:12px;background:#fff;outline:none;transition:border-color .15s, box-shadow .15s;" onfocus="this.style.borderColor='var(--indigo-500,#6366f1)';this.style.boxShadow='0 0 0 4px rgba(99,102,241,.12)';" onblur="this.style.borderColor='var(--ink-200,#e5e7eb)';this.style.boxShadow='none';">
          <button type="button" id="olympiadSearchClear" aria-label="Очистить" style="display:none;position:absolute;right:10px;top:50%;transform:translateY(-50%);background:transparent;border:0;cursor:pointer;padding:8px;color:var(--ink-400);line-height:0;">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18M6 6l12 12"/></svg>
          </button>
        </div>
        <div id="olympiadSearchStatus" style="display:none;margin-top:10px;font-size:14px;color:var(--ink-500,#6b7280);"></div>
      </div>

      <!-- Sidebar фильтры -->
      <aside class="rd-filters" id="rdFiltersPanel">

        <?php if (!empty($audienceCategories)): ?>
        <?php // Аудитория — верхний уровень, всегда раскрыт ?>
        <div class="rd-facet is-open" data-facet="audience">
          <button type="button" class="rd-facet-head" aria-expanded="true">
            <span>Аудитория</span>
            <svg class="rd-facet-caret" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
          </button>
          <div class="rd-facet-body">
            <div class="rd-chip-list">
              <div class="rd-chip-row<?php echo empty($selectedCategory) ? ' active' : ''; ?>">
                <label>
                  <a href="/olimpiady/" style="text-decoration:none;color:inherit;">Все олимпиады</a>
                </label>
              </div>
              <?php foreach ($audienceCategories as $ac): ?>
              <div class="rd-chip-row<?php echo $selectedCategory === $ac['slug'] ? ' active' : ''; ?>">
                <label>
                  <a href="<?php echo buildSeoUrl('olimpiady', ['ac' => $ac['slug']]); ?>" style="text-decoration:none;color:inherit;"><?php echo htmlspecialchars($ac['name'], ENT_QUOTES, 'UTF-8'); ?></a>
                </label>
              </div>
              <?php endforeach; ?>
            </div>
          </div>
        </div>
        <?php endif; ?>

        <?php // Дополнительные параметры доступны после выбора аудитории (напр. «Педагог»). ?>
        <?php if (!empty($specSubjects)): ?>
        <?php $subjOpen = ($selectedSpecType === 'subject'); ?>
        <div class="rd-facet<?php echo $subjOpen ? ' is-open' : ''; ?>" data-facet="subject">
          <button type="button" class="rd-facet-head" aria-expanded="<?php echo $subjOpen ? 'true' : 'false'; ?>">
            <span>Предмет</span>
            <svg class="rd-facet-caret" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
          </button>
          <div class="rd-facet-body">
            <div class="rd-chip-list">
              <?php foreach ($specSubjects as $as): ?>
              <div class="rd-chip-row<?php echo $selectedSpec === $as['slug'] ? ' active' : ''; ?>">
                <label>
                  <a href="<?php echo buildSeoUrl('olimpiady', ['ac' => $selectedCategory, 'as' => $as['slug'], 'at' => $selectedType]); ?>" style="text-decoration:none;color:inherit;"><?php echo htmlspecialchars($as['name'], ENT_QUOTES, 'UTF-8'); ?></a>
                </label>
              </div>
              <?php endforeach; ?>
            </div>
          </div>
        </div>
        <?php endif; ?>

        <?php if (!empty($specRoles)): ?>
        <?php $roleOpen = ($selectedSpecType === 'role'); ?>
        <div class="rd-facet<?php echo $roleOpen ? ' is-open' : ''; ?>" data-facet="role">
          <button type="button" class="rd-facet-head" aria-expanded="<?php echo $roleOpen ? 'true' : 'false'; ?>">
            <span>Специализация</span>
            <svg class="rd-facet-caret" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
          </button>
          <div class="rd-facet-body">
            <div class="rd-chip-list">
              <?php foreach ($specRoles as $as): ?>
              <div class="rd-chip-row<?php echo $selectedSpec === $as['slug'] ? ' active' : ''; ?>">
                <label>
                  <a href="<?php echo buildSeoUrl('olimpiady', ['ac' => $selectedCategory, 'as' => $as['slug'], 'at' => $selectedType]); ?>" style="text-decoration:none;color:inherit;"><?php echo htmlspecialchars($as['name'], ENT_QUOTES, 'UTF-8'); ?></a>
                </label>
              </div>
              <?php endforeach; ?>
            </div>
          </div>
        </div>
        <?php endif; ?>

        <?php if (!empty($audienceTypes)): ?>
        <?php $lvlOpen = !empty($selectedType); ?>
        <div class="rd-facet<?php echo $lvlOpen ? ' is-open' : ''; ?>" data-facet="level">
          <button type="button" class="rd-facet-head" aria-expanded="<?php echo $lvlOpen ? 'true' : 'false'; ?>">
            <span>Уровень</span>
            <svg class="rd-facet-caret" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
          </button>
          <div class="rd-facet-body">
            <div class="rd-chip-list">
              <?php foreach ($audienceTypes as $at): ?>
              <div class="rd-chip-row<?php echo $selectedType === $at['slug'] ? ' active' : ''; ?>">
                <label>
                  <a href="<?php echo buildSeoUrl('olimpiady', ['ac' => $selectedCategory, 'as' => $selectedSpec, 'at' => $at['slug']]); ?>" style="text-decoration:none;color:inherit;"><?php echo htmlspecialchars($at['name'], ENT_QUOTES, 'UTF-8'); ?></a>
                </label>
              </div>
              <?php endforeach; ?>
            </div>
          </div>
        </div>
        <?php endif; ?>

        <a href="/olimpiady/" class="rd-reset-btn">Сбросить фильтры</a>
      </aside>

      <!-- Каталог + карточки -->
      <div class="rd-catalog-main">
        <?php if (empty($olympiads)): ?>
          <div id="olympiadsGrid" class="rd-grid"></div>
          <?= renderCatalogPagination($catalogRequest, $totalOlympiads) ?>
          <div style="text-align:center;padding:60px 0;color:var(--ink-500);">
            <p style="font-size:18px;margin-bottom:16px;">Олимпиады не найдены</p>
            <p>Попробуйте выбрать другую аудиторию или <a href="/olimpiady/" style="color:var(--indigo-600);">сбросить фильтры</a>.</p>
          </div>
        <?php else: ?>
          <div class="rd-grid reveal-stagger" id="olympiadsGrid">
            <?= renderCatalogCards('olimpiady', $olympiads) ?>
          </div>

          <?= renderCatalogPagination($catalogRequest, $totalOlympiads) ?>
        <?php endif; ?>
      </div>
    </div>
  </div>
</section>

<!-- 4 шага -->
<section class="rd-path rd-section">
  <div class="rd-wrap">
    <div class="rd-section-head reveal">
      <div>
        <div class="rd-eyebrow">Как это работает</div>
        <h2 class="rd-section-title">Четыре шага до диплома</h2>
      </div>
      <p class="rd-section-sub">Завершите тест и решите, нужен ли вам диплом.</p>
    </div>
    <div class="rd-steps four reveal-stagger">
      <div class="rd-step">
        <div class="rd-step-n">1</div>
        <h4>Выберите олимпиаду</h4>
        <p>Используйте фильтры по аудитории и предмету.</p>
      </div>
      <div class="rd-step">
        <div class="rd-step-n">2</div>
        <h4>Пройдите тест</h4>
        <p>Ответьте на вопросы теста в удобном темпе. Оплачивать прохождение не нужно.</p>
      </div>
      <div class="rd-step">
        <div class="rd-step-n">3</div>
        <h4>Узнайте результат</h4>
        <p>Сразу после теста — место и количество правильных ответов.</p>
      </div>
      <div class="rd-step">
        <div class="rd-step-n">4</div>
        <h4>Оформите диплом</h4>
        <p><?= htmlspecialchars($diplomaText, ENT_QUOTES, 'UTF-8') ?> <?= competitionDiplomaAvailabilityText() ?></p>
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
          <div class="rd-eyebrow">Документы организатора</div>
          <h2>Как использовать диплом олимпиады</h2>
          <p><?= competitionPortfolioText(['pedagogi']) ?></p>
        </div>
        <div class="rd-tc-grid">
          <div class="rd-tc"><div class="badge">📜</div><h5>Лицензия</h5><p>№ Л035-01212-59 от 17.12.2021</p></div>
          <div class="rd-tc"><div class="badge">📰</div><h5>СМИ</h5><p>Эл. №ФС 77-74524 от 24.12.2018</p></div>
          <div class="rd-tc"><div class="badge">⚡</div><h5>Сколково</h5><p>Резидент №1127165 от 18.02.2025</p></div>
          <div class="rd-tc"><div class="badge">✓</div><h5>Реквизиты</h5><p><a href="/svedeniya/dokumenty/">Документы организатора</a></p></div>
        </div>
      </div>
    </div>
  </div>
</section>

<?php if (!empty($landingReviews)):
    $lrTitle = ($hasAnyFilter && $audienceSeoPhrase !== '')
        ? 'Отзывы об олимпиадах ' . $audienceSeoPhrase
        : 'Отзывы об олимпиадах';
    renderLandingReviews($landingReviews, $lrTitle);
endif; ?>

<?php if (!empty($landingSeoHtml)): ?>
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
      <div class="rd-section-head reveal">
        <div>
          <div class="rd-eyebrow">FAQ</div>
          <h2 class="rd-section-title">Вопросы об олимпиадах</h2>
        </div>
        <p class="rd-section-sub">Не нашли ответ? Напишите <a href="mailto:info@fgos.pro" style="color:var(--indigo-600)">info@fgos.pro</a> или позвоните <a href="tel:+79223044413" style="color:var(--indigo-600)">+7 (922) 304-44-13</a>.</p>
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
        <div class="rd-eyebrow">Готовы попробовать?</div>
        <h2>Выберите олимпиаду и пройдите тест прямо сейчас</h2>
        <p><?php echo $totalOlympiads; ?>+ активных олимпиад. Тест бесплатный — диплом по желанию.</p>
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



<?php include __DIR__ . '/includes/footer-redesign.php'; ?>
