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
require_once __DIR__ . '/includes/catalog-choice-content.php';
require_once __DIR__ . '/includes/competition-presentation.php';
require_once __DIR__ . '/includes/competition-catalog-filters.php';

// A/B-тест: в варианте B (не-подписчик) цены в каталоге скрыты — дипломы доступны только по подписке.
require_once __DIR__ . '/includes/document-terms.php';
$pmUserId = $_SESSION['user_id'] ?? null;
$pmIsSubscriber = $pmUserId ? (new SubscriptionService($db))->coversCertificates((int)$pmUserId) : false;
$pmSubscriptionOnly = PricingMode::isSubscriptionOnly() || $pmIsSubscriber;

// Маппинг cc (URL slug) → category (internal key) для SEO URL из .htaccess
if (isset($_GET['cc'])) {
    if (!is_string($_GET['cc'])) catalogNotFound();
    $ccMap = array_flip(competitionCategoryPaths());
    $_GET['category'] = $ccMap[$_GET['cc']] ?? 'all';
}

$category         = $_GET['category'] ?? 'all';
$selectedCategory = $_GET['ac'] ?? '';
$selectedType     = $_GET['at'] ?? '';
$selectedSpec     = $_GET['as'] ?? '';
$selectedOrganizer = $_GET['organizer'] ?? '';
if ($selectedOrganizer === 'all') $selectedOrganizer = '';

$catalogOptions = ['ac' => $selectedCategory, 'at' => $selectedType, 'as' => $selectedSpec,
    'category' => $category !== 'all' ? $category : '', 'organizer' => $selectedOrganizer];
$catalogRequest = catalogRequest($db, 'konkursy', $catalogOptions);
$catalogListing = CatalogListing::competitionCatalog($db, $catalogOptions, $catalogRequest['q']);
require_once __DIR__ . '/includes/catalog-cards.php';

redirectToSeoUrl('konkursy', $catalogOptions);
$federalCatalog = isFederalCompetitionCatalog($catalogOptions);

// $pageTitle/$pageDescription/$h1 формируются динамически ниже — после загрузки фильтров.
$canonicalUrl    = SITE_URL . '/konkursy/';
$rdActivePage    = 'konkursy';
$additionalCSS   = ['/assets/css/competition-detail.css'];
$earlyHeadScripts = ['<script>' . file_get_contents(__DIR__ . '/assets/js/catalog-scroll.js') . '</script>'];

$perPage = CatalogListing::PAGE_SIZE;

$audienceCatObj = new AudienceCategory($db);
$audienceTypeObj = new AudienceType($db);

$selectedCategoryData   = null;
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

$totalCompetitions = $catalogListing->count();
if ($catalogRequest['page'] > max(1, (int)ceil($totalCompetitions / $perPage))) catalogNotFound();
$competitions = $catalogListing->page($catalogRequest['page']);
$portalCount = $catalogListing->portalCompetitionCount();
if (!$federalCatalog && $totalCompetitions === $portalCount) {
    $ogImage = SITE_URL . '/assets/images/og-competitions.jpg';
}
$portalCompetitions = array_filter($competitions, static fn(array $item): bool => ($item['catalog_source'] ?? '') !== 'minpros');

// Динамические H1/title/description/тексты
$h2Title   = 'Выберите конкурс под свой уровень и предмет';

if ($hasAnyFilter && $audienceSeoPhrase !== '') {
    $seo = buildCatalogSeoBlocks([
        'phrase'         => $audienceSeoPhrase,
        'count'          => $totalCompetitions,
        'titleTpl'       => 'Конкурсы {phrase} | ' . PUBLIC_SITE_NAME,
        'descriptionTpl' => 'Конкурсы {phrase}: выберите организатора, тему и вид работы. Условия участия и документы указаны в карточках.',
        'h1Tpl'          => 'Конкурсы {phrase}',
        'h2Tpl'          => 'Выберите конкурс {phrase} под свой уровень',
    ]);
    $pageTitle       = $seo['title'];
    $pageDescription = $seo['description'];
    $h1Html          = $seo['h1_html'];
    $h2Title         = $seo['h2'];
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
        'descriptionTpl'   => '{h1}. Выберите конкурс по организатору, участнику, предмету и типу работы. Сравните условия и документы.',
        'h1FallbackPrefix' => 'Конкурсы для педагогов ',
        'h1FallbackAccent' => 'и детей',
    ]);
    $pageTitle       = $meta['title'];
    $pageDescription = $meta['description'];
    $h1Html          = $meta['h1_html'];
}

require_once __DIR__ . '/includes/faq-helper.php';
require_once __DIR__ . '/includes/faq-pool-helper.php';
require_once __DIR__ . '/includes/landing-content-helper.php';

$competitionPath = $catalogRequest['base'];
$pageKey = landingPageKey($competitionPath);
$archiveCatalogCopy = !$federalCatalog && $portalCount > 0 && $catalogRequest['page'] === 1 && $catalogRequest['q'] === ''
    ? seoCatalogArchiveLanding($competitionPath) : [];
$competitionGuide = $archiveCatalogCopy['guide'] ?? [];
$catalogChoice = !$competitionGuide && !$federalCatalog && $catalogRequest['page'] === 1 && $catalogRequest['q'] === '' && $totalCompetitions > 0
    ? catalogChoiceContent($competitionPath)
    : null;

$skipSeoPageMetadata = true;
$competitionRoleIntro = competitionCatalogIntro($selectedCategory);
$h1Subtext = $selectedOrganizer === 'portal' ? $competitionRoleIntro
    : 'Сравните условия конкурса по организатору, аудитории и направлению. Положения и порядок участия указаны в карточках.';
$landingReviews = [];
$landingSeoHtml = '';
$faqItems = [];
$jsonLdArray = [];
$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
if ($federalCatalog) {
    $preschool = $selectedCategory === 'pedagogi' && $selectedType === 'dou';
    $heading = $preschool ? 'Федеральные конкурсы для воспитателей и специалистов детских садов'
        : ($audienceSeoPhrase !== '' ? 'Федеральные конкурсы ' . $audienceSeoPhrase : 'Федеральные конкурсы для педагогов и воспитателей');
    $h1Html = $escape($heading);
    $pageTitle = $heading . ' | ' . PUBLIC_SITE_NAME;
    $h1Subtext = $preschool
        ? 'Подберите конкурс для воспитателя, педагога-психолога, логопеда или дефектолога ДОО. Условия допуска и порядок отбора зависят от конкурса и должности.'
        : 'Подберите конкурс Минпросвещения России по должности и уровню образования. В карточках собраны требования к участникам, порядок отбора, опубликованные сроки и ссылки на документы организаторов.';
    $pageDescription = $h1Subtext;
    $h2Title = 'Конкурсы Минпросвещения России';
} else {
    $landingSeoHtml = '<h2>Участие в конкурсах «ФГОС-практикума»</h2><p>' . $escape($competitionRoleIntro)
        . '</p><p>' . $escape(competitionProcessText()) . '</p>';

    if ($portalCompetitions) {
        require_once __DIR__ . '/classes/Review.php';
        $landingReviews = (new Review($db))->getApprovedForEntities('competition', array_column($portalCompetitions, 'id'), 12);
        foreach ($landingReviews as &$savedReview) $savedReview['review_date'] = $savedReview['created_at'];
        unset($savedReview);
    }
    $faqItems = buildLandingFaq(competitionsLandingFaqPool(in_array($selectedCategory, ['', 'pedagogi'], true)), $pageKey, [
        'count' => $portalCount,
    ], 5);
    array_unshift($faqItems, ['q' => 'Кто участвует и кто оформляет заявку?', 'a' => $escape($competitionRoleIntro)]);
    if ($catalogChoice !== null) {
        $pageTitle = $catalogChoice['title'] ?? $pageTitle;
        $pageDescription = $catalogChoice['description'] ?? $pageDescription;
        $h1Html = !empty($catalogChoice['h1']) ? $escape($catalogChoice['h1']) : $h1Html;
        $h1Subtext = $catalogChoice['intro'] ?? $h1Subtext;
        $landingSeoHtml = '';
        $faqItems = [];
    }
}

$additionalCSS[] = '/assets/css/landing-seo.css?v=' . filemtime(__DIR__ . '/assets/css/landing-seo.css');
$additionalJS    = array_merge($additionalJS ?? [], ['/assets/js/landing-seo.js?v=' . filemtime(__DIR__ . '/assets/js/landing-seo.js')]);

$paymentText = '';
if (!$federalCatalog && $portalCount > 0) {
    $price = $pmSubscriptionOnly ? 0 : $catalogListing->minimumCompetitionPrice();
    $offer = documentOfferLabel($price, $pmIsSubscriber, $pmSubscriptionOnly);
    $paymentText = $pmSubscriptionOnly ? 'Диплом ' . $offer . '.' : 'Индивидуальное участие — от ' . $offer . '.';
}
if ($paymentText !== '' && $catalogChoice === null) {
    $faqItems[] = ['q' => 'Сколько стоит участие?', 'a' => $paymentText . ' Проверьте условия и итоговую сумму в форме оформления.'];
    if (!$pmSubscriptionOnly) {
        $faqItems[] = ['q' => 'Как действуют акция «2+1» и скидка для группы?', 'a' => htmlspecialchars(competitionDiscountText(), ENT_QUOTES, 'UTF-8')];
    }
}
if ($competitionGuide) {
    $h1Subtext = $archiveCatalogCopy['hero'];
    $additionalCSS[] = '/assets/css/competition-guide.css';
    array_unshift($faqItems, array_map(
        static fn(string $text) => htmlspecialchars($text, ENT_QUOTES, 'UTF-8'),
        $competitionGuide['faq']
    ));
}
if ($faqItems) $jsonLdArray[] = buildFaqJsonLd($faqItems);

$itemList = [];
foreach ($competitions as $index => $item) {
    $url = catalogCompetitionUrl($item);
    if ($url === null) continue;
    $itemList[] = ['@type' => 'ListItem', 'position' => ($catalogRequest['page'] - 1) * $perPage + $index + 1,
        'url' => SITE_URL . $url, 'name' => $item['title']];
}
$jsonLdArray[] = [
    '@context'=>'https://schema.org', '@type'=>'CollectionPage', 'name'=>$pageTitle,
    'url'=>SITE_URL . catalogPageUrl($competitionPath, $catalogRequest['page']),
    'mainEntity'=>['@type'=>'ItemList', 'itemListElement'=>$itemList]
];

$catalogPolicy = catalogPolicy($db, 'konkursy', $catalogOptions, $totalCompetitions, $catalogRequest['page']);
$canonicalUrl = $catalogPolicy['canonical'];
$robotsContent = $catalogRequest['q'] !== '' ? 'noindex,follow' : $catalogPolicy['robots'];
if ($catalogRequest['page'] > 1) $pageTitle .= ' — страница ' . $catalogRequest['page'];
$additionalJS[] = '/assets/js/catalog-pagination.js';

include __DIR__ . '/includes/header-redesign.php';
?>

<!-- HERO каталога -->
<?php if ($federalCatalog): ?>
<section class="rd-hero-catalog">
  <div class="rd-wrap">
    <h1 class="rd-hero-title rd-hero-title-sm"><?= $h1Html ?></h1>
    <p class="rd-hero-sub"><?= $escape($h1Subtext) ?></p>
    <p>Если отбор проходит в регионах, сроки и порядок подачи заявки уточняйте у организатора своего этапа.</p>
    <?php if ($preschool): ?>
      <p><a href="/konkursy/federalnye/">Все федеральные конкурсы</a></p>
    <?php else: ?>
      <p><a href="/konkursy/federalnye/pedagogi/dou/">Федеральные конкурсы для воспитателей и специалистов ДОО</a></p>
    <?php endif; ?>
    <p><a href="https://edu.gov.ru/activity/main_activities/talent_support/competitions_for_educators">Перечень Минпросвещения России</a></p>
  </div>
</section>
<?php else: ?>
<section class="rd-hero-catalog">
  <div class="rd-wrap">

  </div>
  <div class="rd-wrap rd-hero-grid" style="margin-top:24px;">
    <div>
      <div class="rd-pill-row reveal-stagger">
        <?php if ($portalCount > 0): ?><span class="rd-pill"><span class="dot"></span><?= $portalCount ?> конкурсов «ФГОС-практикума»</span><?php endif; ?>
      </div>
      <h1 class="rd-hero-title rd-hero-title-sm reveal"><?php echo !empty($seoPage['seo_h1']) ? htmlspecialchars(seoHeading(''), ENT_QUOTES, 'UTF-8') : $h1Html; ?></h1>
      <?= renderSeoEditorial($seoPage ?? []) ?>
      <?= competitionRelatedLinks($catalogRequest['base']) ?>
      <?php if ($selectedCategory === '' || $selectedCategory === 'pedagogi'): ?>
      <p><a href="<?= $selectedType === 'dou' ? '/konkursy/federalnye/pedagogi/dou/' : '/konkursy/federalnye/' ?>"><?= $selectedType === 'dou' ? 'Федеральные конкурсы для воспитателей и специалистов ДОО' : 'Федеральные конкурсы Минпросвещения' ?></a></p>
      <?php endif; ?>
      <p><a href="/konkursy/dlya-attestacii/">Конкурсы для портфолио и аттестации</a></p>
      <p class="rd-hero-sub reveal"><?= $escape($h1Subtext) ?></p>
      <?php if ($competitionGuide): ?>
        <p><a href="#competition-guide"><?= htmlspecialchars($competitionGuide['heading'], ENT_QUOTES, 'UTF-8') ?></a></p>
      <?php endif; ?>
      <p><strong>Условия конкурсов «ФГОС-практикума»</strong></p>
      <div class="rd-hero-bullets reveal-stagger">
        <div class="rd-hb"><span class="check"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></span>Готовый диплом в личном кабинете</div>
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

<?php endif; ?>

<!-- Каталог -->
<section class="rd-section" id="catalog">
  <div class="rd-wrap">
    <div class="rd-section-head reveal">
      <div>
        <div class="rd-eyebrow">Каталог конкурсов</div>
        <h2 class="rd-section-title"><?php echo htmlspecialchars($h2Title, ENT_QUOTES, 'UTF-8'); ?></h2>
      </div>
      <p class="rd-section-sub" aria-live="polite">Найдено: <strong id="competitionCatalogCount"><?= $totalCompetitions ?></strong></p>
      <button class="rd-filter-toggle" id="rdFilterToggle" type="button">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 6h18M6 12h12M10 18h4"/></svg>
        Фильтры
      </button>
    </div>

    <div class="rd-catalog">
      <!-- Поиск (на мобильных — над фильтрами) -->
      <form method="get" action="<?= htmlspecialchars($catalogRequest['base'], ENT_QUOTES, 'UTF-8') ?>" class="rd-comp-search" style="margin-bottom:16px;">
        <?php if ($selectedOrganizer === 'portal'): ?><input type="hidden" name="organizer" value="portal"><?php endif; ?>
        <div style="position:relative;">
          <svg style="position:absolute;left:16px;top:50%;transform:translateY(-50%);color:var(--ink-400);pointer-events:none;" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
          <input type="search" name="q" value="<?= htmlspecialchars($catalogRequest['q'], ENT_QUOTES, 'UTF-8') ?>" id="competitionSearchInput" placeholder="Поиск по конкурсам — например, «рисунок» или «методическая разработка»" autocomplete="off" style="width:100%;padding:14px 44px 14px 46px;font-size:15px;border:1.5px solid var(--ink-200,#e5e7eb);border-radius:12px;background:#fff;outline:none;transition:border-color .15s, box-shadow .15s;" onfocus="this.style.borderColor='var(--indigo-500,#6366f1)';this.style.boxShadow='0 0 0 4px rgba(99,102,241,.12)';" onblur="this.style.borderColor='var(--ink-200,#e5e7eb)';this.style.boxShadow='none';">
          <button type="button" id="competitionSearchClear" aria-label="Очистить" style="display:none;position:absolute;right:10px;top:50%;transform:translateY(-50%);background:transparent;border:0;cursor:pointer;padding:8px;color:var(--ink-400);line-height:0;">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18M6 6l12 12"/></svg>
          </button>
        </div>
        <div id="competitionSearchStatus" style="display:none;margin-top:10px;font-size:14px;color:var(--ink-500,#6b7280);"></div>
      </form>

      <aside class="rd-filters" id="rdFiltersPanel">
        <?= renderCompetitionCatalogFilters($db, $catalogOptions, $catalogRequest['q']) ?>
      </aside>

      <!-- Каталог + карточки -->
      <div class="rd-catalog-main">
        <!-- Сетка карточек -->
          <div id="competitionCatalogEmpty"<?= $competitions ? ' hidden' : '' ?> style="text-align:center;padding:60px 0;color:var(--ink-500);">
            <p style="font-size:18px;margin-bottom:16px;">Конкурсы не найдены</p>
            <p>Попробуйте выбрать другую категорию или <a href="/konkursy/" style="color:var(--indigo-600);">сбросить фильтры</a>.</p>
          </div>
          <div class="rd-grid reveal-stagger" id="competitionsGrid">
            <?= renderCatalogCards('konkursy', $competitions) ?>
          </div>

          <?= renderCatalogPagination($catalogRequest, $totalCompetitions) ?>
      </div>
    </div>
  </div>
</section>

<?php if ($competitionGuide) renderCompetitionGuide($competitionGuide); ?>

<?php if (!$federalCatalog): ?>
<!-- 4 шага -->
<section class="rd-path rd-section">
  <div class="rd-wrap">
    <div class="rd-section-head reveal">
      <div>
        <div class="rd-eyebrow">Как это работает</div>
        <h2 class="rd-section-title">Как участвовать в конкурсах «ФГОС-практикума»</h2>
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
        ? 'Отзывы о конкурсах «ФГОС-практикума» ' . $audienceSeoPhrase
        : 'Отзывы о конкурсах «ФГОС-практикума»';
    renderLandingReviews($landingReviews, $lrTitle);
endif; ?>

<?php if ($catalogChoice !== null): ?>
<section class="rd-section"><div class="rd-wrap"><div class="catalog-choice">
    <?php renderCatalogChoiceContent($catalogChoice); ?>
</div></div></section>
<?php elseif (!$competitionGuide && !empty($landingSeoHtml)): ?>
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
      <div class="reveal">
        <div class="rd-eyebrow">FAQ</div>
        <h2 class="rd-section-title">Вопросы о конкурсах «ФГОС-практикума»</h2>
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
        <div class="rd-eyebrow">Готовы участвовать?</div>
        <h2>Выберите конкурс «ФГОС-практикума»</h2>
        <p>Участник, номинации, стоимость и документы указаны в карточке.</p>
      </div>
      <div class="actions">
        <a href="/konkursy/?organizer=portal#catalog" class="rd-btn rd-btn-primary">К конкурсам портала
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14m-6-6 6 6-6 6"/></svg>
        </a>
        <a href="/pages/contacts.php" class="rd-btn rd-btn-ghost">Связаться с нами</a>
      </div>
    </div>
  </div>
</section>
<?php endif; ?>

<!-- E-commerce: Impressions -->
<script>
window.dataLayer = window.dataLayer || [];
<?php if ($portalCompetitions): ?>
window.dataLayer.push({
  ecommerce: {
    impressions: [
      <?php foreach ($portalCompetitions as $i => $c): ?>
      {
        id: '<?php echo $c['id']; ?>',
        name: <?php echo json_encode($c['title'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG); ?>,
        category: <?php echo json_encode($c['category'] ?? '', JSON_UNESCAPED_UNICODE | JSON_HEX_TAG); ?>,
        price: <?php echo $c['price']; ?>,
        position: <?php echo $i + 1; ?>,
        list: 'Catalog'
      }<?= $i !== array_key_last($portalCompetitions) ? ',' : '' ?>
      <?php endforeach; ?>
    ]
  }
});
<?php endif; ?>
</script>



<?php include __DIR__ . '/includes/footer-redesign.php'; ?>
