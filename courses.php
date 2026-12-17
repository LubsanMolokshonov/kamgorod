<?php
/**
 * Course Catalog Page (/kursy/) — основной дизайн.
 * Использует header-redesign.php / footer-redesign.php и rd-* классы.
 */

session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/classes/Database.php';
require_once __DIR__ . '/classes/Course.php';
require_once __DIR__ . '/classes/AudienceType.php';
require_once __DIR__ . '/classes/AudienceCategory.php';
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/includes/url-helper.php';
require_once __DIR__ . '/includes/seo-url.php';
require_once __DIR__ . '/includes/catalog-seo.php';
require_once __DIR__ . '/includes/catalog-choice-content.php';
require_once __DIR__ . '/includes/catalog-cards.php';
require_once __DIR__ . '/classes/CoursePriceAB.php';
require_once __DIR__ . '/includes/installment-helper.php';

$abVariant = CoursePriceAB::getVariant();
$discountPercent = CoursePriceAB::getDiscountPercent($abVariant);

// Map ct (URL slug) → program_type
if (isset($_GET['ct'])) {
    $ctMap = defined('COURSE_TYPE_URL_REVERSE') ? COURSE_TYPE_URL_REVERSE : [];
    $_GET['program_type'] = $ctMap[$_GET['ct']] ?? 'all';
}

$programType      = $_GET['program_type'] ?? 'all';
$selectedCategory = $_GET['ac'] ?? '';
$selectedType     = $_GET['at'] ?? '';
$selectedSpec     = $_GET['as'] ?? '';

$catalogOptions = ['ac' => $selectedCategory, 'at' => $selectedType, 'as' => $selectedSpec, 'program_type' => $programType !== 'all' ? $programType : ''];
$catalogRequest = catalogRequest($db, 'kursy', $catalogOptions);
$archiveCatalogCopy = $catalogRequest['page'] === 1 ? (seoCatalogArchive()['a05'][$catalogRequest['base']] ?? []) : [];
$catalogListing = new CatalogListing($db, 'kursy', $catalogOptions, $catalogRequest['q']);

redirectToSeoUrl('kursy', [
    'program_type' => $programType !== 'all' ? $programType : '',
    'ac' => $selectedCategory,
    'at' => $selectedType,
    'as' => $selectedSpec,
]);

$perPage = CatalogListing::PAGE_SIZE;

$audienceCatObj = new AudienceCategory($db);
$audienceTypeObj = new AudienceType($db);
$audienceCategories = $audienceCatObj->getAllWithProducts('course');

$selectedCategoryData    = null;
$audienceTypes           = [];
$selectedTypeData        = null;
$audienceSpecializations = [];

if ($selectedCategory) {
    // getBySlug отдаёт false для деактивированного/несуществующего слага (напр. типы,
    // выключенные миграцией 162) — нормализуем в null, иначе false уходит в
    // buildAudiencePhrase(?array) → TypeError 500 на старых проиндексированных URL.
    $selectedCategoryData = $audienceCatObj->getBySlug($selectedCategory) ?: null;
    if ($selectedCategoryData) {
        $audienceTypes = $audienceCatObj->getAudienceTypes($selectedCategoryData['id']);
    }
} else {
    // Аудитория в курсах скрыта — по умолчанию показываем уровни для «Педагогам»
    $defaultCategoryData = $audienceCatObj->getBySlug('pedagogi');
    if ($defaultCategoryData) {
        $audienceTypes = $audienceCatObj->getAudienceTypes($defaultCategoryData['id']);
    }
}
if ($selectedType) {
    $selectedTypeData = $audienceTypeObj->getBySlug($selectedType) ?: null;
    if ($selectedTypeData) {
        $audienceSpecializations = $audienceTypeObj->getSpecializations($selectedTypeData['id']);
    }
} elseif ($programType !== 'all') {
    // Уровень не выбран — показываем все специализации, к которым реально привязан хотя бы один курс данного program_type
    require_once __DIR__ . '/classes/AudienceSpecialization.php';
    $specObjList = new AudienceSpecialization($db);
    $audienceSpecializations = $specObjList->getActiveByCoursesProgramType($programType);
}

$selectedSpecData = null;
if (!empty($selectedSpec)) {
    require_once __DIR__ . '/classes/AudienceSpecialization.php';
    $specObj = new AudienceSpecialization($db);
    $selectedSpecData = $specObj->getBySlug($selectedSpec) ?: null;
}

$courseObj = new Course($db);
$filters = [];
if ($selectedCategoryData)  $filters['audience_category'] = $selectedCategoryData['id'];
if (!empty($selectedType))  $filters['audience_type']     = $selectedType;
if (!empty($selectedSpec))  $filters['specialization']    = $selectedSpec;
if ($programType !== 'all') $filters['program_type']      = $programType;

$totalCourses = $catalogListing->count();
if ($catalogRequest['page'] > max(1, (int)ceil($totalCourses / CatalogListing::PAGE_SIZE))) catalogNotFound();
$courses = $catalogListing->page($catalogRequest['page']);
$courseMetadata = $catalogListing->courseMetadata();
$courseIdsAll = array_column($courseMetadata, 'id');
$hasMore = $totalCourses > $catalogRequest['page'] * CatalogListing::PAGE_SIZE;

// Преподаватели курсов из текущей выборки (только с реальной фотографией)
$categoryExperts = [];
if (!empty($courseIdsAll)) {
    $courseIds = $courseIdsAll;
    $placeholders = implode(',', array_fill(0, count($courseIds), '?'));
    $stmt = $db->prepare(
        "SELECT DISTINCT ce.id, ce.full_name, ce.slug, ce.credentials, ce.photo_url, ce.display_order
         FROM course_experts ce
         JOIN course_expert_assignments cea ON ce.id = cea.expert_id
         WHERE cea.course_id IN ($placeholders)
           AND ce.is_active = 1
           AND ce.photo_url IS NOT NULL
           AND ce.photo_url <> ''
           AND ce.photo_url NOT LIKE '%placeholder%'
         ORDER BY ce.display_order ASC, ce.full_name ASC"
    );
    $stmt->execute($courseIds);
    $categoryExperts = $stmt->fetchAll();
}

// Counts per filter (для скрытия пустых)
$programTypeCounts = [];
foreach (COURSE_PROGRAM_TYPES as $pt => $label) {
    $programTypeCounts[$pt] = (new CatalogListing($db, 'kursy', array_replace($catalogOptions, ['program_type' => $pt])))->count();
}

$audienceCategoryCounts = [];
$catBaseFilters = [];
if ($programType !== 'all') $catBaseFilters['program_type'] = $programType;
foreach ($audienceCategories as $cat) {
    $acFilters = $catBaseFilters;
    $acFilters['audience_category'] = $cat['id'];
    $audienceCategoryCounts[$cat['slug']] = $courseObj->countByFilters($acFilters);
}

$audienceTypeCounts = [];
if (!empty($audienceTypes)) {
    $typeBaseFilters = $catBaseFilters;
    if ($selectedCategoryData) $typeBaseFilters['audience_category'] = $selectedCategoryData['id'];
    elseif (!empty($defaultCategoryData)) $typeBaseFilters['audience_category'] = $defaultCategoryData['id'];
    foreach ($audienceTypes as $type) {
        $atFilters = $typeBaseFilters;
        $atFilters['audience_type'] = $type['slug'];
        $audienceTypeCounts[$type['slug']] = $courseObj->countByFilters($atFilters);
    }
}

$audienceSpecCounts = [];
if (!empty($audienceSpecializations)) {
    foreach ($audienceSpecializations as $spec) {
        $audienceSpecCounts[$spec['slug']] = (new CatalogListing($db, 'kursy', array_replace($catalogOptions, ['as' => $spec['slug']])))->count();
    }
}

$audienceCategories = array_filter($audienceCategories, function($cat) use ($audienceCategoryCounts) {
    return ($audienceCategoryCounts[$cat['slug']] ?? 0) > 0;
});
$audienceTypes = array_filter($audienceTypes, function($type) use ($audienceTypeCounts) {
    return ($audienceTypeCounts[$type['slug']] ?? 0) > 0;
});
$audienceSpecializations = array_filter($audienceSpecializations, function($spec) use ($audienceSpecCounts) {
    return ($audienceSpecCounts[$spec['slug']] ?? 0) > 0;
});

// Динамический заголовок
if ($programType === 'kpk')      $baseTitle = 'Курсы повышения квалификации';
elseif ($programType === 'pp')   $baseTitle = 'Курсы профессиональной переподготовки';
else                             $baseTitle = 'Курсы повышения квалификации и переподготовки';

$audienceCategoryGenitiveMap = defined('AUDIENCE_CATEGORY_GENITIVE_MAP') ? AUDIENCE_CATEGORY_GENITIVE_MAP : [];
if ($selectedTypeData && !empty($selectedTypeData['target_participants_genitive'])) {
    $audiencePhrase = $selectedTypeData['target_participants_genitive'];
} elseif ($selectedCategoryData && isset($audienceCategoryGenitiveMap[$selectedCategoryData['slug']])) {
    $audiencePhrase = $audienceCategoryGenitiveMap[$selectedCategoryData['slug']];
} else {
    $audiencePhrase = 'педагогов';
}

// Специализация выбрана → «Курсы ... по <спец в дательном>» (без «для педагогов»/«дистанционно»);
// иначе — прежний формат «Курсы ... для <аудитории>».
if (!empty($selectedSpecData)) {
    $specDative = !empty($selectedSpecData['name_dative'])
        ? $selectedSpecData['name_dative']
        : mb_strtolower($selectedSpecData['name'], 'UTF-8');
    $h1Text = $baseTitle . ' по ' . $specDative;
    if ($selectedTypeData) $h1Text .= ' — для ' . $audiencePhrase;
} else {
    $h1Text = $baseTitle . ' для ' . $audiencePhrase;
}
$courseBase = $catalogRequest['base'];
$courseLandingHeading = match ($courseBase) {
    '/kursy/pedagogi/dou/' => 'Курсы для педагогов дошкольного образования',
    '/kursy/pedagogi/nachalnaya-shkola/' => 'Курсы для педагогов начальной школы',
    '/kursy/perepodgotovka/matematika/', '/kursy/perepodgotovka/matematika-algebra-geometriya/' =>
        'Профессиональная переподготовка учителей математики',
    '/kursy/perepodgotovka/dopolnitelnoe-obrazovanie/' => 'Переподготовка для работы в организациях дополнительного образования',
    '/kursy/povyshenie-kvalifikatsii/dopolnitelnoe-obrazovanie/' => 'Повышение квалификации для специалистов организаций дополнительного образования',
    default => null,
};
$h1Text = $courseLandingHeading ?? $h1Text;
$catalogChoice = $catalogRequest['page'] === 1 && $catalogRequest['q'] === '' && $totalCourses > 0
    ? catalogChoiceContent($courseBase)
    : null;
$h1Text = $catalogChoice['h1'] ?? $h1Text;

// Адаптация hero под тип программы
if ($programType === 'kpk') {
    $heroSubText   = 'Курсы повышения квалификации для педагогов. Удостоверение о повышении квалификации установленного образца. Сведения о выданном документе вносятся в ФИС ФРДО.';
    $heroDocPill   = 'Удостоверение в ФИС ФРДО';
    $heroDocBullet = 'Удостоверение о повышении квалификации — сведения в ФИС ФРДО';
    $heroFcTitle   = 'Удостоверение';
} elseif ($programType === 'pp') {
    $heroSubText   = 'Курсы профессиональной переподготовки для педагогов. Диплом о профессиональной переподготовке установленного образца. Сведения о выданном документе вносятся в ФИС ФРДО.';
    $heroDocPill   = 'Диплом в ФИС ФРДО';
    $heroDocBullet = 'Диплом о профессиональной переподготовке — сведения в ФИС ФРДО';
    $heroFcTitle   = 'Диплом о ПП';
} else {
    $heroSubText   = 'Курсы повышения квалификации и профессиональной переподготовки. Удостоверение или диплом установленного образца. Сведения о выданном документе вносятся в ФИС ФРДО.';
    $heroDocPill   = 'Удостоверение / Диплом в ФИС ФРДО';
    $heroDocBullet = 'Удостоверение или диплом — сведения в ФИС ФРДО';
    $heroFcTitle   = 'ФИС ФРДО';
}

$pageTitle = $h1Text . ' | ' . PUBLIC_SITE_NAME;
if ($catalogRequest['base'] === '/kursy/pedagogi/dou/') {
    $onlyProfessionalDevelopment = $totalCourses > 0
        && (int)($programTypeCounts['kpk'] ?? 0) === $totalCourses
        && empty($programTypeCounts['pp']);
    $pageTitle = $onlyProfessionalDevelopment
        ? 'Повышение квалификации педагогов ДОУ — работа с дошкольниками'
        : 'Курсы для педагогов ДОУ — работа с дошкольниками';
}
$pageDescription = $h1Text . '. Дистанционное обучение. ' . $heroDocBullet . '.';
if (in_array($courseBase, ['/kursy/perepodgotovka/matematika/', '/kursy/perepodgotovka/matematika-algebra-geometriya/'], true)) {
    $pageDescription = 'Дистанционная профессиональная переподготовка для преподавания математики, алгебры и геометрии в основной и средней школе. Изучите программу и условия получения диплома.';
}
$pageTitle = $catalogChoice['title'] ?? $pageTitle;
$pageDescription = $catalogChoice['description'] ?? $pageDescription;

$courseTypeUrlMap = defined('COURSE_TYPE_URL_MAP') ? COURSE_TYPE_URL_MAP : [];
$ogImage = SITE_URL . '/assets/images/og-courses.jpg';
$rdActivePage = 'kursy';

// --- Уникализация посадочной: seed страницы, перемешивание преподавателей, цены ---
require_once __DIR__ . '/includes/seeded-shuffle.php';
require_once __DIR__ . '/includes/landing-content-helper.php';

$pageKey = landingPageKey($courseBase);

// Преподаватели — детерминированно перемешиваем по seed страницы и ограничиваем набор,
// чтобы на каждой специализации был свой (но стабильный) состав.
// Реальное число экспертов запоминаем ДО среза — для честного счётчика в тексте.
$expertsTotal = count($categoryExperts);
if (!empty($categoryExperts)) {
    $categoryExperts = array_slice(seededShuffle($categoryExperts, $pageKey), 0, 12);
}

// Пустой фильтр → noindex (любая комбинация фильтров без результата)
$hasAnyFilter = $programType !== 'all' || !empty($selectedCategory) || !empty($selectedType) || !empty($selectedSpec);
if ($totalCourses === 0 && $hasAnyFilter) {
    $noindex = true;
}

// Builder ссылок для /kursy/
function buildKursyUrl($params) {
    global $courseTypeUrlMap;
    $url = '/kursy/';
    $pt  = $params['program_type'] ?? '';
    $ac  = $params['ac'] ?? '';
    $at  = $params['at'] ?? '';
    $as  = $params['as'] ?? '';
    if ($pt && !empty($courseTypeUrlMap[$pt])) $url .= $courseTypeUrlMap[$pt] . '/';
    if ($ac) $url .= $ac . '/';
    if ($at) $url .= $at . '/';
    if ($as) $url .= $as . '/';
    return $url === '/kursy/perepodgotovka/matematika-algebra-geometriya/' ? courseCatalogCanonicalBase($url) : $url;
}

$additionalCSS = [
    '/assets/css/courses.css?v=' . filemtime(__DIR__ . '/assets/css/courses.css'),
    '/assets/css/landing-seo.css?v=' . filemtime(__DIR__ . '/assets/css/landing-seo.css'),
];
$additionalJS = ['/assets/js/landing-seo.js?v=' . filemtime(__DIR__ . '/assets/js/landing-seo.js')];
$earlyHeadScripts = ['<script>' . file_get_contents(__DIR__ . '/assets/js/catalog-scroll.js') . '</script>'];

// FAQ-блок + микроразметка Schema.org/FAQPage
require_once __DIR__ . '/includes/faq-helper.php';
require_once __DIR__ . '/includes/commercial-answers.php';
$courseFacts = courseSelectionFacts($courseMetadata, $abVariant);
$faqItems = $catalogChoice === null ? courseSelectionFaq($courseFacts, $programType) : [];
if ($catalogChoice === null && $programType !== 'all') {
    $document = $programType === 'pp' ? 'диплом о профессиональной переподготовке' : 'удостоверение о повышении квалификации';
    $faqItems[] = ['q' => 'Какой документ я получу?', 'a' => 'После успешного завершения обучения вы получите ' . $document . '. Сведения о выданном документе вносятся в ФИС ФРДО.'];
}
$faqItems = $archiveCatalogCopy['faq'] ?? $faqItems;
$jsonLdArray = $faqItems ? [buildFaqJsonLd($faqItems)] : [];

// Витрина отзывов каталоговой страницы: пользовательские отзывы курсов среза,
// затем дополнение отзывами landing_reviews до 12.
require_once __DIR__ . '/classes/Review.php';
$reviewObj = new Review($db);

$realCourseReviews = !empty($courseIdsAll)
    ? $reviewObj->getApprovedForEntities('course', $courseIdsAll, 24)
    : [];

// Нормализация ключей под renderLandingReviews.
$landingReviews = array_map(fn($r) => [
    'author_name' => $r['author_name'],
    'rating'      => (int)$r['rating'],
    'review_text' => $r['review_text'],
    'review_date' => $r['created_at'],
    'author_role' => $r['author_role'] ?? null,
    'content_source' => $r['content_source'] ?? 'user',
], $realCourseReviews);

if (count($landingReviews) < 12) {
    $seedPool = getLandingReviews($db, $pageKey, 12);
    $seen = [];
    foreach ($landingReviews as $r) {
        $seen[mb_strtolower(trim($r['author_name'] . '|' . $r['review_text']))] = true;
    }
    foreach ($seedPool as $s) {
        if (count($landingReviews) >= 12) break;
        $k = mb_strtolower(trim(($s['author_name'] ?? '') . '|' . ($s['review_text'] ?? '')));
        if (isset($seen[$k])) continue;
        $landingReviews[] = $s;
        $seen[$k] = true;
    }
}

// Уникальный SEO-текст посадочной (если сгенерирован под этот page_key).
$landingSeoHtml = $catalogChoice === null ? getLandingSeoHtml($db, $pageKey) : '';

$catalogPolicy = catalogPolicy($db, 'kursy', $catalogOptions, $totalCourses, $catalogRequest['page']);
$canonicalUrl = $catalogPolicy['canonical'];
$robotsContent = $catalogRequest['q'] !== '' ? 'noindex,follow' : $catalogPolicy['robots'];
if ($catalogRequest['page'] > 1) $pageTitle .= ' — страница ' . $catalogRequest['page'];
require_once __DIR__ . '/includes/listing-schema-helper.php';
$jsonLdArray[] = buildCollectionJsonLd($canonicalUrl, $pageTitle, $pageDescription, $courses,
    static fn(array $item) => getCourseUrl($item['slug'], $item['id']),
    ($catalogRequest['page'] - 1) * CatalogListing::PAGE_SIZE, $totalCourses);
$additionalJS[] = '/assets/js/catalog-pagination.js';
$additionalCSS[] = '/assets/css/catalog-pagination.css';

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
        <span class="rd-pill"><span class="dot"></span><?php echo $totalCourses; ?>+ программ обучения</span>
        <span class="rd-pill indigo"><?php echo htmlspecialchars($heroDocPill); ?></span>
      </div>
      <h1 class="rd-hero-title rd-hero-title-sm"><?= htmlspecialchars($catalogChoice['h1'] ?? seoHeading($h1Text), ENT_QUOTES, 'UTF-8') ?><?php if (empty($selectedSpecData) && empty($catalogChoice['h1']) && empty($seoPage['seo_h1']) && $courseLandingHeading === null): ?> — <span class="accent">дистанционно</span><?php endif; ?></h1>
      <div class="rd-hero-cta">
        <a href="#catalog" class="rd-btn rd-btn-primary"><?= htmlspecialchars($archiveCatalogCopy['primary_cta']['text'] ?? 'Выбрать курс', ENT_QUOTES, 'UTF-8') ?>
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14m-6-6 6 6-6 6"/></svg>
        </a>
        <button type="button" class="rd-btn rd-btn-ghost" onclick="openConsultationModal()">Получить консультацию</button>
      </div>
      <?= renderSeoEditorial($seoPage ?? []) ?>
      <?php if (!empty($catalogChoice['intro'])): ?><p class="rd-hero-sub"><?= htmlspecialchars($catalogChoice['intro'], ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
      <?php if ($courseFacts['price'] !== '' && $courseFacts['hours'] !== ''): ?>
      <p>Объём программ — <?= htmlspecialchars($courseFacts['hours'], ENT_QUOTES, 'UTF-8') ?> Стоимость — <?= htmlspecialchars($courseFacts['price'], ENT_QUOTES, 'UTF-8') ?>.</p>
      <?php endif; ?>
      <nav class="seo-actions" aria-label="Подборки курсов">
        <?= courseDocumentSamples($programType) ?>
        <a href="/kursy/povyshenie-kvalifikatsii/dlya-uchiteley/">Повышение квалификации для учителей</a>
      <?php if ($catalogRequest['base']==='/kursy/' && $catalogRequest['page']===1): ?>
      <?php foreach ((new Database($db))->query("SELECT id,name,slug,category_id FROM audience_types WHERE is_active=1 AND slug IN ('dou','nachalnaya-shkola','srednyaya-starshaya-shkola','spo','dopolnitelnoe-obrazovanie')") as $level):
          foreach (['', 'pedagogi'] as $audience):
              $linkOptions=['at'=>$level['slug'],'ac'=>$audience];
              if (!catalogOptionsExist($db,$linkOptions) || !catalogPolicy($db,'kursy',$linkOptions)['sitemap']) continue; ?>
          <a href="<?= htmlspecialchars(buildSeoUrl('kursy',$linkOptions),ENT_QUOTES,'UTF-8') ?>"><?= htmlspecialchars($level['name'].($audience ? ' — педагогам' : ''),ENT_QUOTES,'UTF-8') ?></a>
          <?php endforeach; endforeach; ?>
      <?php endif; ?>
      </nav>

      <p class="rd-hero-sub"><?php if ($archiveCatalogCopy): ?>
          <?= htmlspecialchars($archiveCatalogCopy['hero'], ENT_QUOTES, 'UTF-8') ?>
        <?php else: ?><?php echo htmlspecialchars($heroSubText); ?><?php endif; ?></p>
      <div class="rd-hero-bullets reveal-stagger">
        <div class="rd-hb"><span class="check"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></span><?php echo htmlspecialchars($heroDocBullet); ?></div>
        <div class="rd-hb"><span class="check"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></span>Дистанционно — учитесь в удобном темпе</div>
        <div class="rd-hb"><span class="check"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></span>Методист объяснит, как получить доступ</div>
        <div class="rd-hb"><span class="check"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></span>Оплата для физ. и юр. лиц</div>
      </div>

    </div>

    <div class="rd-hero-art rd-hero-art-cat reveal">
      <div class="rd-blob"></div>
      <?php if ($programType === 'pp'): ?>
      <a class="rd-skolkovo-doc" href="/svedeniya/platnye-obrazovatelnye-uslugi/">
        <span class="rd-skolkovo-badge">Условия обучения и выдачи диплома</span>
      </a>
      <?php else: ?>
      <div class="rd-skolkovo-doc" data-lightbox="/assets/images/razreshenie-skolkovo-068.png" data-lightbox-group="hero-skolkovo" tabindex="0" role="button" aria-label="Увеличить разрешение Сколково № 068">
        <span class="rd-skolkovo-badge"><img src="/assets/images/skolkovo.webp" alt="" width="20" height="20">Разрешение № 068 · программы из приложения</span>
        <img class="rd-skolkovo-img" src="/assets/images/razreshenie-skolkovo-068.png" alt="Разрешение Фонда «Сколково» № 068 на образовательную деятельность" loading="eager" fetchpriority="high">
        <span class="rd-skolkovo-caption">Нажмите, чтобы увеличить</span>
      </div>
      <?php endif; ?>
      <div class="rd-float-card rd-fc-cat-2">
        <div class="rd-fc-icon">✓</div>
        <div class="rd-fc-text"><div class="rd-fc-t"><?php echo htmlspecialchars($heroFcTitle); ?></div><div class="rd-fc-s">данные в ФИС ФРДО</div></div>
      </div>
    </div>
  </div>
</section>

<!-- USP-полоска -->
<div class="rd-usps">
  <div class="rd-wrap rd-usp-grid reveal-stagger">
    <div class="rd-usp"><div class="ic">📜</div><div><div class="t">Установленный образец</div><div class="s">данные в ФИС ФРДО</div></div></div>
    <div class="rd-usp"><div class="ic">💻</div><div><div class="t">Дистанционно</div><div class="s">материалы 24/7</div></div></div>
    <div class="rd-usp"><div class="ic">⚡</div><div><div class="t">Помощь методиста</div><div class="s">после оплаты</div></div></div>
    <div class="rd-usp"><div class="ic">🏛️</div><div><div class="t">Для юр. лиц</div><div class="s">оплата по счёту</div></div></div>
  </div>
</div>

<?php if ($archiveCatalogCopy): ?>
  <?php renderArchiveCatalogInfo($archiveCatalogCopy); ?>
<?php else: ?>
<!-- Документы и условия ДПО -->
<section class="rd-section rd-section-skolkovo">
  <div class="rd-wrap">
    <div class="rd-trust-band reveal">
      <div class="rd-trust-grid">
        <div>
          <h2>Документы и условия дополнительного профессионального образования</h2>
          <p>Для ДПО педагогов, работающих по основным общеобразовательным программам, и лиц, готовящихся к такой деятельности, перечень организаций установлен <a href="https://www.consultant.ru/document/cons_doc_LAW_140174/72466f2c8cc0866b7dab921ae53b3ff96887e713/">частью 5.2 статьи 47 Закона об образовании</a>. В числе предусмотренных законом организаций есть организации, которые ведут образовательную деятельность на территории инновационного центра «Сколково». <a href="/assets/docs/razreshenie-skolkovo-068.pdf">Приложение к разрешению № 068</a> перечисляет программы повышения квалификации.</p>
          <div class="rd-skolkovo-cta">
            <a href="#catalog" class="rd-btn rd-btn-primary"><?= htmlspecialchars($archiveCatalogCopy['primary_cta']['text'] ?? 'Выбрать курс', ENT_QUOTES, 'UTF-8') ?>
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14m-6-6 6 6-6 6"/></svg>
            </a>
            <button type="button" class="rd-btn rd-btn-ghost" onclick="openConsultationModal()">Получить консультацию</button>
          </div>
        </div>
        <div class="rd-tc-grid">
          <div class="rd-tc"><div class="badge">📜</div><h5>Сколково № 068</h5><p>Программы повышения квалификации из приложения</p></div>
          <div class="rd-tc"><div class="badge">🏛️</div><h5>ФИС ФРДО</h5><p>Сведения о выданных документах о квалификации</p></div>
          <div class="rd-tc"><div class="badge">✓</div><h5>Документы ДПО</h5><p>Удостоверение после КПК, диплом после переподготовки</p></div>
          <div class="rd-tc"><div class="badge">⭐</div><h5>Документы организации</h5><p><a href="/svedeniya/dokumenty/">Посмотреть документы</a></p></div>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- Каталог -->
<?php endif; ?>
<section class="rd-section" id="catalog">
  <div class="rd-wrap">
    <div class="rd-section-head reveal">
      <div>
        <div class="rd-eyebrow">Каталог курсов</div>
        <h2 class="rd-section-title"><?= htmlspecialchars($archiveCatalogCopy['catalog_h2'] ?? 'Выберите программу под свой уровень и предмет', ENT_QUOTES, 'UTF-8') ?></h2>
      </div>
      <p class="rd-section-sub">Найдено: <strong><?php echo $totalCourses; ?></strong> программ. <?php echo htmlspecialchars($heroDocBullet, ENT_QUOTES, 'UTF-8'); ?>.</p>
      <button class="rd-filter-toggle" id="rdFilterToggle" type="button" aria-controls="rdFiltersPanel" aria-expanded="false">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 6h18M6 12h12M10 18h4"/></svg>
        Фильтры
      </button>
    </div>

    <?php if ($catalogRequest['page'] === 1 && $catalogRequest['q'] === '' && in_array($catalogRequest['base'], ['/kursy/', '/kursy/perepodgotovka/'], true)): ?>
      <a class="course-professions" href="/professii/">
        <img src="/assets/images/professions-compass.svg" alt="" width="90" height="55">
        <span><strong>Какой курс подойдёт для новой работы?</strong>Сравните обязанности и требования к образованию в навигаторе педагогических профессий.</span>
        <b>Подобрать профессию →</b>
      </a>
    <?php endif; ?>
    <div class="rd-catalog">
      <!-- Поиск (на мобильных — над фильтрами) -->
      <div class="rd-course-search" style="margin-bottom:16px;">
        <div style="position:relative;">
          <svg style="position:absolute;left:16px;top:50%;transform:translateY(-50%);color:var(--ink-400);pointer-events:none;" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
          <input type="search" id="courseSearchInput" placeholder="Поиск по программам — например, «дошкольное образование» или «математика»" autocomplete="off" style="width:100%;padding:14px 44px 14px 46px;font-size:15px;border:1.5px solid var(--ink-200,#e5e7eb);border-radius:12px;background:#fff;outline:none;transition:border-color .15s, box-shadow .15s;" onfocus="this.style.borderColor='var(--indigo-500,#6366f1)';this.style.boxShadow='0 0 0 4px rgba(99,102,241,.12)';" onblur="this.style.borderColor='var(--ink-200,#e5e7eb)';this.style.boxShadow='none';">
          <button type="button" id="courseSearchClear" aria-label="Очистить" style="display:none;position:absolute;right:10px;top:50%;transform:translateY(-50%);background:transparent;border:0;cursor:pointer;padding:8px;color:var(--ink-400);line-height:0;">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18M6 6l12 12"/></svg>
          </button>
        </div>
        <div id="courseSearchStatus" style="display:none;margin-top:10px;font-size:14px;color:var(--ink-500,#6b7280);"></div>
      </div>

      <!-- Sidebar фильтры -->
      <aside class="rd-filters" id="rdFiltersPanel">

        <!-- Тип программы -->
        <h4>Тип программы</h4>
        <div class="rd-chip-list">
          <div class="rd-chip-row<?php echo $programType === 'all' ? ' active' : ''; ?>">
            <label>
              <a href="/kursy/" style="text-decoration:none;color:inherit;">Все курсы</a>
            </label>
          </div>
          <?php foreach (COURSE_PROGRAM_TYPES as $pt => $label): ?>
            <?php if (($programTypeCounts[$pt] ?? 0) === 0) continue; ?>
            <div class="rd-chip-row<?php echo $programType === $pt ? ' active' : ''; ?>">
              <label>
                <a href="<?php echo buildKursyUrl(['program_type' => $pt, 'ac' => $selectedCategory, 'at' => $selectedType, 'as' => $selectedSpec]); ?>" style="text-decoration:none;color:inherit;">
                  <?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?>
                </a>
              </label>
            </div>
          <?php endforeach; ?>
        </div>

        <!-- Аудитория скрыта: все курсы для педагогов, фильтр был лишним шагом -->

        <!-- Уровень -->
        <?php if (!empty($audienceTypes)): ?>
        <h4>Уровень</h4>
        <div class="rd-chip-list">
          <?php foreach ($audienceTypes as $at): ?>
          <div class="rd-chip-row<?php echo $selectedType === $at['slug'] ? ' active' : ''; ?>">
            <label>
              <a href="<?php echo buildKursyUrl(['program_type' => $programType !== 'all' ? $programType : '', 'ac' => $selectedCategory, 'at' => $at['slug']]); ?>" style="text-decoration:none;color:inherit;"><?php echo htmlspecialchars($at['name'], ENT_QUOTES, 'UTF-8'); ?></a>
            </label>
          </div>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <!-- Специализации -->
        <?php if (!empty($audienceSpecializations)): ?>
        <h4>Специализация</h4>
        <div class="rd-chip-list">
          <?php $specializationUrls = []; ?>
          <?php foreach ($audienceSpecializations as $as):
              $specUrl = buildKursyUrl(['program_type' => $programType !== 'all' ? $programType : '', 'ac' => $selectedCategory, 'at' => $selectedType, 'as' => $as['slug']]);
              if (isset($specializationUrls[$specUrl])) continue;
              $specializationUrls[$specUrl] = true;
          ?>
          <div class="rd-chip-row<?= $specUrl === courseCatalogCanonicalBase($courseBase) ? ' active' : '' ?>">
            <label>
              <a href="<?= htmlspecialchars($specUrl, ENT_QUOTES, 'UTF-8') ?>" style="text-decoration:none;color:inherit;"><?= htmlspecialchars($as['name'], ENT_QUOTES, 'UTF-8') ?></a>
            </label>
          </div>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <a href="/kursy/" class="rd-reset-btn">Сбросить фильтры</a>
      </aside>

      <!-- Каталог + карточки -->
      <div class="rd-catalog-main">
        <?php if ($programType !== 'all' || $selectedTypeData): ?>
        <div class="rd-catalog-toolbar">
          <div class="rd-applied-tags">
            <?php if ($programType !== 'all'): ?>
              <a class="rd-applied-tag" href="/kursy/">
                <?php echo htmlspecialchars(COURSE_PROGRAM_TYPES[$programType] ?? $programType, ENT_QUOTES, 'UTF-8'); ?> ×
              </a>
            <?php endif; ?>
            <?php if ($selectedTypeData): ?>
              <a class="rd-applied-tag" href="<?php echo buildKursyUrl(['program_type' => $programType !== 'all' ? $programType : '', 'ac' => $selectedCategory]); ?>">
                <?php echo htmlspecialchars($selectedTypeData['name'], ENT_QUOTES, 'UTF-8'); ?> ×
              </a>
            <?php endif; ?>
          </div>
        </div>
        <?php endif; ?>

        <?php if (empty($courses)): ?>
          <div id="coursesGrid" class="rd-grid"></div>
          <?= renderCatalogPagination($catalogRequest, $totalCourses) ?>
          <div style="text-align:center;padding:60px 0;color:var(--ink-500);">
            <p style="font-size:18px;margin-bottom:16px;">Курсы не найдены</p>
            <p>Попробуйте выбрать другую категорию или <a href="/kursy/" style="color:var(--indigo-600);">сбросить фильтры</a>.</p>
          </div>
        <?php else: ?>
          <div class="rd-grid reveal-stagger" id="coursesGrid">
            <?= renderCatalogCards('kursy', $courses) ?>
          </div>

          <?= renderCatalogPagination($catalogRequest, $totalCourses) ?>
        <?php endif; ?>
      </div>
    </div>
  </div>
</section>
<?php renderArchiveCatalogLinks($archiveCatalogCopy); ?>

<?php if (!empty($categoryExperts) && count($categoryExperts) >= 3): ?>
<!-- Преподаватели -->
<section class="rd-section tight courses-experts-section">
  <div class="rd-wrap">
    <div class="rd-section-head reveal">
      <div>
        <div class="rd-eyebrow">Преподаватели</div>
        <h2 class="rd-section-title">Наши преподаватели</h2>
      </div>
      <p class="rd-section-sub">
        Эксперты-практики ведут наши курсы. Всего в команде —
        <?= (int)$expertsTotal ?>.
      </p>
    </div>

    <div class="courses-experts-scroll" data-experts-scroll>
      <?php foreach ($categoryExperts as $expert): ?>
        <article class="courses-expert-card">
          <div class="photo">
            <img src="<?= htmlspecialchars($expert['photo_url']) ?>"
                 alt="<?= htmlspecialchars($expert['full_name']) ?>"
                 loading="lazy">
          </div>
          <div class="name"><?= htmlspecialchars($expert['full_name']) ?></div>
          <?php if (!empty($expert['credentials'])): ?>
            <div class="credentials"><?= htmlspecialchars(mb_strimwidth($expert['credentials'], 0, 90, '…', 'UTF-8')) ?></div>
          <?php endif; ?>
        </article>
      <?php endforeach; ?>
    </div>
  </div>
</section>
<?php endif; ?>

<!-- 4 шага -->
<section class="rd-path rd-section">
  <div class="rd-wrap">
    <div class="rd-section-head reveal">
      <div>
        <div class="rd-eyebrow">Как это работает</div>
        <h2 class="rd-section-title"><?php echo match ($programType) {
            'pp' => 'Четыре шага до диплома',
            'kpk' => 'Четыре шага до удостоверения',
            default => 'Как проходит обучение',
        }; ?></h2>
      </div>
      <p class="rd-section-sub">Проверьте условия зачисления и итоговый документ до оплаты.</p>
    </div>
    <div class="rd-steps four reveal-stagger">
      <div class="rd-step">
        <div class="rd-step-n">1</div>
        <h4>Выберите курс</h4>
        <p>Используйте фильтры по уровню и специализации — подберём за секунды.</p>
      </div>
      <div class="rd-step">
        <div class="rd-step-n">2</div>
        <h4>Подайте заявку</h4>
        <p>Оставьте контактные данные в форме на странице курса.</p>
      </div>
      <div class="rd-step">
        <div class="rd-step-n">3</div>
        <h4>Оплатите обучение</h4>
        <p>Картой через ЮКассу или по счёту для юр. лиц. <?= htmlspecialchars(Course::ACCESS_AFTER_PAYMENT_TEXT, ENT_QUOTES, 'UTF-8') ?></p>
      </div>
      <div class="rd-step">
        <div class="rd-step-n">4</div>
        <h4><?php echo match ($programType) {
            'pp' => 'Получите диплом',
            'kpk' => 'Получите удостоверение',
            default => 'Получите итоговый документ',
        }; ?></h4>
        <p><?php echo htmlspecialchars($heroDocBullet, ENT_QUOTES, 'UTF-8'); ?>.</p>
      </div>
    </div>
  </div>
</section>

<!-- Социальные доказательства -->
<section class="rd-section">
  <div class="rd-wrap">
    <div class="rd-social-proof reveal">
      <h2 class="rd-social-proof__title">Нам доверяют тысячи педагогов по всей России</h2>
      <div class="rd-sp-grid">
        <!-- 1. Лицензия -->
        <div class="rd-sp-card rd-sp-card--license">
          <span class="rd-sp-badge">Лицензия</span>
          <h3 class="rd-sp-title">Образовательная лицензия<br>№ Л035-01212-59/00203856</h3>
          <p class="rd-sp-desc">от 17.12.2021 г.</p>
          <div class="rd-sp-license-grid">
            <picture>
              <source srcset="/assets/images/social-proof/thumb/license-1.webp" type="image/webp">
              <img src="/assets/images/social-proof/thumb/license-1.jpg" alt="Выписка из реестра лицензий — страница 1" loading="lazy" data-lightbox="/assets/images/social-proof/full/license-1.webp" data-lightbox-group="license">
            </picture>
            <picture>
              <source srcset="/assets/images/social-proof/thumb/license-2.webp" type="image/webp">
              <img src="/assets/images/social-proof/thumb/license-2.jpg" alt="Выписка из реестра лицензий — страница 2" loading="lazy" data-lightbox="/assets/images/social-proof/full/license-2.webp" data-lightbox-group="license">
            </picture>
          </div>
          <div class="rd-sp-links">
            <a href="https://islod.obrnadzor.gov.ru/rlic/details/c197b78b-ee10-1b2e-3837-6f0b1295bc1f/" target="_blank" rel="noopener nofollow" class="rd-sp-link">Проверить на Рособрнадзор
              <svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor"><path d="M14 3v2h3.59l-9.3 9.29 1.42 1.42L19 6.41V10h2V3h-7zM5 5c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2v-7h-2v7H5V7h7V5H5z"/></svg>
            </a>
          </div>
        </div>

        <!-- 2. РБК -->
        <div class="rd-sp-card rd-sp-card--rbc">
          <span class="rd-sp-badge">Рейтинг РБК</span>
          <h3 class="rd-sp-title"><span class="rd-sp-highlight">28 место</span> среди крупнейших компаний на рынке онлайн-образования в сегменте ДПО</h3>
          <p class="rd-sp-desc">ФГОС-практикум входит в состав ГК «Каменный город». Рейтинг составлен аналитическим центром РБК совместно с EdTechs.ru.</p>
          <picture>
            <source srcset="/assets/images/social-proof/thumb/rbc.webp" type="image/webp">
            <img class="rd-sp-img" src="/assets/images/social-proof/thumb/rbc.jpg" alt="28 место в рейтинге РБК — ГК Каменный город" loading="lazy" data-lightbox="/assets/images/social-proof/full/rbc.webp" data-lightbox-group="rbc">
          </picture>
          <div class="rd-sp-links">
            <a href="https://edtechs.ru/prof/" target="_blank" rel="noopener" class="rd-sp-link">Рейтинг на EdTechs.ru
              <svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor"><path d="M14 3v2h3.59l-9.3 9.29 1.42 1.42L19 6.41V10h2V3h-7zM5 5c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2v-7h-2v7H5V7h7V5H5z"/></svg>
            </a>
          </div>
        </div>
      </div>

      <div class="rd-sp-grid-bottom">
        <!-- 3. hh.ru -->
        <div class="rd-sp-card rd-sp-card--hhru">
          <span class="rd-sp-badge">hh.ru 2024</span>
          <h3 class="rd-sp-title">Финалисты рейтинга работодателей hh.ru</h3>
          <p class="rd-sp-desc">339 место среди компаний с численностью от 100 до 250 сотрудников</p>
          <picture>
            <source srcset="/assets/images/social-proof/thumb/hhru.webp" type="image/webp">
            <img class="rd-sp-img" src="/assets/images/social-proof/thumb/hhru.jpg" alt="Рейтинг работодателей hh.ru 2024 — Каменный город" loading="lazy" data-lightbox="/assets/images/social-proof/full/hhru.webp" data-lightbox-group="hhru">
          </picture>
          <div class="rd-sp-links">
            <a href="https://rating.hh.ru/history/rating2024/summary?tab=small&name=%D0%BA%D0%B0%D0%BC%D0%B5%D0%BD%D0%BD%D1%8B%D0%B9+%D0%B3%D0%BE%D1%80%D0%BE%D0%B4" target="_blank" rel="noopener" class="rd-sp-link">Рейтинг hh.ru
              <svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor"><path d="M14 3v2h3.59l-9.3 9.29 1.42 1.42L19 6.41V10h2V3h-7zM5 5c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2v-7h-2v7H5V7h7V5H5z"/></svg>
            </a>
            <a href="https://perm.rbc.ru/perm/freenews/67a1e04d9a79479f7dce2610" target="_blank" rel="noopener" class="rd-sp-link">Статья РБК
              <svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor"><path d="M14 3v2h3.59l-9.3 9.29 1.42 1.42L19 6.41V10h2V3h-7zM5 5c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2v-7h-2v7H5V7h7V5H5z"/></svg>
            </a>
          </div>
        </div>

        <!-- 4. Благодарности школ -->
        <div class="rd-sp-card rd-sp-card--schools">
          <span class="rd-sp-badge">Доверие</span>
          <h3 class="rd-sp-title">Нам доверились более 70 школ, лицеев и детских садов</h3>
          <div class="rd-sp-thanks-grid">
            <?php for ($i = 1; $i <= 13; $i++): ?>
              <?php $num = str_pad($i, 2, '0', STR_PAD_LEFT); ?>
              <picture>
                <source srcset="/assets/images/social-proof/thumb/thanks-<?= $num ?>.webp" type="image/webp">
                <img src="/assets/images/social-proof/thumb/thanks-<?= $num ?>.jpg" alt="Благодарственное письмо <?= $i ?>" loading="lazy" data-lightbox="/assets/images/social-proof/full/thanks-<?= $num ?>.webp" data-lightbox-group="thanks">
              </picture>
            <?php endfor; ?>
          </div>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- Лайтбокс изображений -->
<div class="rd-lightbox" id="rdImageLightbox">
  <div class="rd-lightbox__overlay"></div>
  <div class="rd-lightbox__container">
    <button class="rd-lightbox__close" aria-label="Закрыть">&times;</button>
    <button class="rd-lightbox__prev" aria-label="Предыдущее">&#8249;</button>
    <button class="rd-lightbox__next" aria-label="Следующее">&#8250;</button>
    <img class="rd-lightbox__img" src="" alt="">
    <div class="rd-lightbox__counter"></div>
  </div>
</div>
<script>
(function() {
  var lb = document.getElementById('rdImageLightbox');
  if (!lb) return;
  var overlay = lb.querySelector('.rd-lightbox__overlay');
  var img = lb.querySelector('.rd-lightbox__img');
  var counter = lb.querySelector('.rd-lightbox__counter');
  var prevBtn = lb.querySelector('.rd-lightbox__prev');
  var nextBtn = lb.querySelector('.rd-lightbox__next');
  var closeBtn = lb.querySelector('.rd-lightbox__close');
  var gallery = [], currentIndex = 0;
  function showImage() {
    img.src = gallery[currentIndex];
    if (gallery.length > 1) {
      counter.textContent = (currentIndex + 1) + ' / ' + gallery.length;
      lb.classList.remove('rd-lightbox--single');
    } else {
      counter.textContent = '';
      lb.classList.add('rd-lightbox--single');
    }
  }
  function openLightbox(src, group) {
    if (group) {
      gallery = [];
      document.querySelectorAll('[data-lightbox-group="' + group + '"]').forEach(function(el) { gallery.push(el.getAttribute('data-lightbox')); });
      currentIndex = gallery.indexOf(src);
      if (currentIndex < 0) currentIndex = 0;
    } else { gallery = [src]; currentIndex = 0; }
    showImage();
    lb.classList.add('active');
    document.body.style.overflow = 'hidden';
  }
  function closeLightbox() {
    lb.classList.remove('active');
    document.body.style.overflow = '';
    img.src = '';
  }
  function prev() { if (gallery.length <= 1) return; currentIndex = (currentIndex - 1 + gallery.length) % gallery.length; showImage(); }
  function next() { if (gallery.length <= 1) return; currentIndex = (currentIndex + 1) % gallery.length; showImage(); }
  document.addEventListener('click', function(e) {
    var el = e.target.closest('[data-lightbox]');
    if (el) { e.preventDefault(); openLightbox(el.getAttribute('data-lightbox'), el.getAttribute('data-lightbox-group')); }
  });
  document.addEventListener('keydown', function(e) {
    if (e.key === 'Enter' || e.key === ' ') {
      var el = document.activeElement;
      if (el && el.hasAttribute && el.hasAttribute('data-lightbox')) { e.preventDefault(); openLightbox(el.getAttribute('data-lightbox'), el.getAttribute('data-lightbox-group')); }
    }
  });
  closeBtn.addEventListener('click', closeLightbox);
  overlay.addEventListener('click', closeLightbox);
  var container = lb.querySelector('.rd-lightbox__container');
  container.addEventListener('click', function(e) { if (e.target === container) closeLightbox(); });
  lb.addEventListener('click', function(e) { if (e.target === lb) closeLightbox(); });
  prevBtn.addEventListener('click', prev);
  nextBtn.addEventListener('click', next);
  document.addEventListener('keydown', function(e) {
    if (!lb.classList.contains('active')) return;
    if (e.key === 'Escape') closeLightbox();
    if (e.key === 'ArrowLeft') prev();
    if (e.key === 'ArrowRight') next();
  });
})();
</script>

<?php if (!empty($landingReviews)):
    $lrTitle = !empty($selectedSpecData)
        ? 'Отзывы о курсах по ' . (($selectedSpecData['name_dative'] ?? '') ?: mb_strtolower($selectedSpecData['name'], 'UTF-8'))
        : 'Отзывы о курсах';
    renderLandingReviews($landingReviews, $lrTitle);
endif; ?>

<?php if ($catalogChoice !== null): ?>
<section class="rd-section"><div class="rd-wrap"><div class="catalog-choice">
    <?php renderCatalogChoiceContent($catalogChoice, $courses); ?>
</div></div></section>
<?php elseif (!empty($landingSeoHtml)): ?>
<!-- Уникальный SEO-текст посадочной -->
<section class="rd-section landing-seo-text">
  <div class="rd-wrap">
    <div class="landing-seo-inner"><?php echo $landingSeoHtml; ?></div>
  </div>
</section>
<?php endif; ?>

<!-- FAQ -->
<?php if ($faqItems): ?>
<section class="rd-section">
  <div class="rd-wrap">
    <div class="rd-faq">
      <div class="rd-section-head reveal">
        <div>
          <div class="rd-eyebrow">FAQ</div>
          <h2 class="rd-section-title"><?= htmlspecialchars($archiveCatalogCopy['faq_h2'] ?? 'Вопросы о курсах', ENT_QUOTES, 'UTF-8') ?></h2>
        </div>
        <p class="rd-section-sub">Не нашли ответ? Напишите <a href="mailto:info@fgos.pro" style="color:var(--indigo-600)">info@fgos.pro</a> или позвоните <a href="tel:+79223044413" style="color:var(--indigo-600)">+7 (922) 304-44-13</a>. Ежедневно 9:00–21:00.</p>
      </div>
      <?php renderFaqList($faqItems); ?>
    </div>
  </div>
</section>
<?php endif; ?>

<!-- Final CTA -->
<section class="rd-section" style="padding-bottom:64px;">
  <div class="rd-wrap">
    <div class="rd-final-cta reveal">
      <div>
        <div class="rd-eyebrow">Готовы учиться?</div>
        <?php if ($archiveCatalogCopy): ?>
          <h2><?= htmlspecialchars($archiveCatalogCopy['bottom_h2'], ENT_QUOTES, 'UTF-8') ?></h2>
          <p><?= htmlspecialchars($archiveCatalogCopy['bottom_text'], ENT_QUOTES, 'UTF-8') ?></p>
        <?php else: ?>
        <h2>Выберите программу и начните обучение сегодня</h2>
        <p><?php echo $totalCourses; ?>+ программ в этом разделе. <?php echo htmlspecialchars($heroDocBullet, ENT_QUOTES, 'UTF-8'); ?>.</p>
        <?php endif; ?>
      </div>
      <div class="actions">
        <a href="#catalog" class="rd-btn rd-btn-primary">К каталогу
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14m-6-6 6 6-6 6"/></svg>
        </a>
        <button type="button" class="rd-btn rd-btn-ghost" onclick="openConsultationModal()">Получить консультацию</button>
      </div>
    </div>
  </div>
</section>

<!-- Consultation Modal -->
<div class="consultation-modal-overlay" id="consultationModal">
    <div class="consultation-modal">
        <button class="close-modal" onclick="closeConsultationModal()">&times;</button>

        <div id="consultationForm">
            <div style="text-align: center; margin-bottom: 24px;">
                <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="#667eea" stroke-width="1.5">
                    <path d="M22 16.92v3a2 2 0 01-2.18 2 19.79 19.79 0 01-8.63-3.07 19.5 19.5 0 01-6-6 19.79 19.79 0 01-3.07-8.67A2 2 0 014.11 2h3a2 2 0 012 1.72 12.84 12.84 0 00.7 2.81 2 2 0 01-.45 2.11L8.09 9.91a16 16 0 006 6l1.27-1.27a2 2 0 012.11-.45 12.84 12.84 0 002.81.7A2 2 0 0122 16.92z"/>
                </svg>
            </div>
            <h2 style="text-align: center; margin: 0 0 8px;">Бесплатная консультация</h2>
            <p class="modal-subtitle" style="text-align: center;">Оставьте номер — мы перезвоним и поможем подобрать программу обучения</p>

            <form class="enrollment-form" onsubmit="submitConsultation(event)">
                <div class="form-group">
                    <label for="consult_phone">Телефон</label>
                    <input type="tel" id="consult_phone" name="phone" required placeholder="+7 (___) ___-__-__">
                </div>

                <button type="submit" class="btn-submit" id="consultSubmitBtn">Перезвоните мне</button>
            </form>
        </div>

        <div class="consultation-success" id="consultationSuccess" style="display: none; text-align: center;">
            <div style="font-size: 48px; margin-bottom: 16px;">
                <svg width="56" height="56" viewBox="0 0 24 24" fill="none" stroke="#4ade80" stroke-width="2"><path d="M9 12l2 2 4-4"/><circle cx="12" cy="12" r="10"/></svg>
            </div>
            <h3>Заявка отправлена!</h3>
            <p style="color: #6b7280;">Мы перезвоним вам в ближайшее время.</p>
            <button class="btn-submit" onclick="closeConsultationModal()" style="margin-top: 16px;">Закрыть</button>
        </div>
    </div>
</div>

<!-- E-commerce: Impressions -->
<script>
window.dataLayer = window.dataLayer || [];
<?php if (!empty($courses)): ?>
window.dataLayer.push({
  ecommerce: {
    currencyCode: 'RUB',
    impressions: [
      <?php foreach ($courses as $i => $c): ?>
      {
        id: 'course-<?php echo $c['id']; ?>',
        name: <?php echo json_encode($c['title'], JSON_UNESCAPED_UNICODE); ?>,
        category: 'Курсы',
        brand: 'Педпортал',
        price: <?php echo (float)$c['price']; ?>,
        position: <?php echo $i + 1; ?>,
        list: 'Каталог курсов (B)'
      }<?php echo $i < count($courses) - 1 ? ',' : ''; ?>
      <?php endforeach; ?>
    ]
  }
});
<?php endif; ?>
</script>

<script>
// Modal helpers
function openConsultationModal() {
    document.getElementById('consultationModal').classList.add('active');
    document.body.style.overflow = 'hidden';
}
function closeConsultationModal() {
    document.getElementById('consultationModal').classList.remove('active');
    document.body.style.overflow = '';
    document.getElementById('consultationForm').style.display = '';
    document.getElementById('consultationSuccess').style.display = 'none';
}
document.getElementById('consultationModal').addEventListener('click', function(e) {
    if (e.target === this) closeConsultationModal();
});
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') closeConsultationModal();
});

// Phone mask
function formatPhone(digits) {
    var f = '';
    if (digits.length > 0) f = '+7';
    if (digits.length > 1) f += ' (' + digits.substring(1, 4);
    if (digits.length >= 4) f += ') ' + digits.substring(4, 7);
    if (digits.length >= 7) f += '-' + digits.substring(7, 9);
    if (digits.length >= 9) f += '-' + digits.substring(9, 11);
    return f;
}
document.querySelectorAll('input[type="tel"]').forEach(function(input) {
    input.addEventListener('keydown', function(e) {
        if (e.key === 'Backspace') {
            e.preventDefault();
            var digits = input.value.replace(/\D/g, '');
            if (digits.length <= 1) { input.value = '+7'; return; }
            digits = digits.substring(0, digits.length - 1);
            input.value = formatPhone(digits);
        }
    });
    input.addEventListener('input', function() {
        var digits = input.value.replace(/\D/g, '');
        if (digits.length > 0 && digits[0] === '8') digits = '7' + digits.substring(1);
        if (digits.length > 0 && digits[0] !== '7') digits = '7' + digits;
        if (digits.length > 11) digits = digits.substring(0, 11);
        input.value = formatPhone(digits);
    });
    input.addEventListener('focus', function() {
        if (!input.value) input.value = '+7';
    });
});

function appendTrackingData(formData) {
    var urlParams = new URLSearchParams(window.location.search);
    ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'].forEach(function(key) {
        var val = urlParams.get(key) || sessionStorage.getItem('_fgos_' + key);
        if (val) formData.append(key, val);
    });
    var visitId = sessionStorage.getItem('_fgos_visit_id');
    if (visitId) formData.append('visit_id', visitId);
    var ymUid = document.cookie.match(/_ym_uid=(\d+)/);
    if (ymUid) formData.append('ym_uid', ymUid[1]);
    formData.append('source_page', window.location.pathname);
}

function submitConsultation(e) {
    e.preventDefault();
    var form = e.target;
    var btn = document.getElementById('consultSubmitBtn');
    btn.disabled = true;
    btn.textContent = 'Отправка...';

    var formData = new FormData(form);
    appendTrackingData(formData);
    fetch('/ajax/course-consultation.php', {
        method: 'POST',
        body: formData
    }).then(function(r) { return r.json(); }).then(function(data) {
        if (data.success) {
            document.getElementById('consultationForm').style.display = 'none';
            document.getElementById('consultationSuccess').style.display = 'block';
        } else {
            alert(data.message || 'Произошла ошибка');
            btn.disabled = false;
            btn.textContent = 'Перезвоните мне';
        }
    }).catch(function() {
        alert('Произошла ошибка. Попробуйте позже.');
        btn.disabled = false;
        btn.textContent = 'Перезвоните мне';
    });
}

</script>

<?php include __DIR__ . '/includes/footer-redesign.php'; ?>
