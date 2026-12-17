<?php
if (php_sapi_name() !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(403); die('CLI only'); }
// Initialize session for user authentication check
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/asset-helpers.php';
initSession();

// A/B-тест моделей оплаты: резолвим вариант ДО любого вывода (нужно для setcookie).
require_once __DIR__ . '/../classes/PricingMode.php';
$pricingVariant = PricingMode::getVariant();   // 'A' | 'B'
$pricingLabel   = PricingMode::label();        // 'control' | 'subscription'

// Метаданные отделены от названий, используемых в документах.
require_once __DIR__ . '/seo-editorial.php';
$seoPage = $blogSeoPage ?? (isset($db) && http_response_code() < 400 ? seoPageData($db) : []);
$seoLandingDefinitions = json_decode(file_get_contents(__DIR__ . '/seo-landing-data.json'), true);
$seoLandingPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (http_response_code() < 400 && isset($seoLandingDefinitions[$seoLandingPath])) {
    if (empty($seoPage['meta_title'])) $seoPage['meta_title'] = $seoLandingDefinitions[$seoLandingPath]['title'];
    if (empty($seoPage['seo_h1'])) $seoPage['seo_h1'] = $seoLandingDefinitions[$seoLandingPath]['h1'];
    if (empty($seoPage['meta_description'])) $seoPage['meta_description'] = $seoLandingDefinitions[$seoLandingPath]['description'];
}

if (!empty($skipSeoPageMetadata)) $seoPage = [];
if (!empty($publicationSeoMetadata)) $seoPage = array_replace($seoPage, $publicationSeoMetadata);
if (!empty($archiveCatalogCopy)) {
    $seoPage['meta_title'] = $archiveCatalogCopy['title'];
    $seoPage['meta_description'] = $archiveCatalogCopy['description'];
    $seoPage['seo_h1'] = $archiveCatalogCopy['h1'];
}
if (!empty($seoPage['meta_title'])) $pageTitle = $seoPage['meta_title'];
if (!empty($seoPage['meta_description'])) $pageDescription = $seoPage['meta_description'];
if (!empty($catalogChoice)) {
    $pageTitle = $catalogChoice['title'] ?? $pageTitle;
    $pageDescription = $catalogChoice['description'] ?? $pageDescription;
    $additionalCSS[] = '/assets/css/catalog-choice.css';
}
require_once __DIR__ . '/public-brand.php';
$pageTitle = portalTitle($pageTitle ?? PUBLIC_SITE_NAME);
$pageEditorial ??= seoEditorial($seoPage);
if (!empty($jsonLd) && in_array($jsonLd['@type'] ?? '', ['Article','BlogPosting','Course','LearningResource'],true)) $jsonLd = seoEditorialSchema($jsonLd, $pageEditorial);
if (!empty($archiveCatalogCopy) && ($jsonLd['@type'] ?? '') === 'CollectionPage') {
    $jsonLd['name'] = $pageTitle;
    $jsonLd['description'] = $pageDescription;
    $jsonLd['url'] = $canonicalUrl;
}
if (!empty($jsonLdArray)) {
    foreach ($jsonLdArray as &$seoSchema) {
        if (($seoSchema['@type'] ?? '') === 'BlogPosting' && !empty($seoPage['seo_h1'])) $seoSchema['headline'] = $seoPage['seo_h1'];
        if (($seoSchema['@type'] ?? '') === 'CollectionPage' && (!empty($catalogChoice) || ($seoLandingPath ?? '') === '/blog/' || str_starts_with($seoLandingPath ?? '', '/konkursy/'))) {
            $seoSchema['name'] = $pageTitle;
            $seoSchema['description'] = $pageDescription;
        }
        if (!empty($archiveCatalogCopy) && ($seoSchema['@type'] ?? '') === 'CollectionPage') {
            $seoSchema['name'] = $pageTitle;
            $seoSchema['description'] = $pageDescription;
            $seoSchema['url'] = $canonicalUrl;
        }
        if (is_array($seoSchema) && in_array($seoSchema['@type'] ?? '', ['Article','BlogPosting','Course','LearningResource'], true)) {
            $seoSchema = seoEditorialSchema($seoSchema, $pageEditorial);
        }
    }
    unset($seoSchema);
}
$additionalCSS[] = '/assets/css/seo-accessibility.css';

// Флаг редизайн-страницы: если true, к <body> добавляется класс rd-page
// (включает типографику и сбросы редизайна). По умолчанию false — чтобы
// легаси-страницы сохраняли свой вид и получили только новый хедер сверху.
$useRedesignBody = $useRedesignBody ?? false;
$rdActivePage    = $rdActivePage ?? '';
// Одна цепочка служит источником и HTML, и JSON-LD на публичных шаблонах.
$canonicalUrl = $canonicalUrl ?? (rtrim(SITE_URL, '/') . (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH)));
$breadcrumbPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$pageBreadcrumbs = [];
$useSharedBreadcrumbs = isset($db) && http_response_code() < 400 && (
    preg_match('~^/(fgos|kursy|konkursy|olimpiady|vebinary|vebinar|publikaciya|publikacii|zhurnal|blog|novosti|material|materialy|material-generator|material-adapter|opublikovat|podpiska|team|redakciya|o-portale|svedeniya|dou|spo|nachalnaya-shkola|srednyaya-starshaya-shkola)(/|$)~', $breadcrumbPath)
    || $breadcrumbPath === '/pages/contacts.php');
if ($useSharedBreadcrumbs) {
    require_once __DIR__ . '/breadcrumb-jsonld-helper.php';
    $crumbLabel = $material['title'] ?? $publication['title'] ?? $course['title'] ?? $competition['title'] ?? $olympiad['title'] ?? $webinar['title'] ?? null;
    // Переменная карточки могла остаться после foreach в каталоге: для него берём заголовок страницы.
    if (isset($catalogOptions) || $crumbLabel === null) $crumbLabel = trim(explode('|', html_entity_decode(strip_tags($pageTitle ?? ''), ENT_QUOTES, 'UTF-8'))[0]);
    $pageBreadcrumbs = pageBreadcrumbs($db, $breadcrumbPath, $canonicalUrl, $crumbLabel, isset($catalogOptions) ? null : ($course['program_type'] ?? null));
    $breadcrumbJsonLd = buildBreadcrumbJsonLd($pageBreadcrumbs, $canonicalUrl);
    $additionalCSS[] = '/assets/css/seo-breadcrumbs.css';
}

?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= htmlspecialchars(generateCSRFToken(), ENT_QUOTES, 'UTF-8') ?>">
    <title><?php echo htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8'); ?></title>
    <meta name="description" content="<?php echo htmlspecialchars($pageDescription ?? 'Всероссийские конкурсы для педагогов и школьников', ENT_QUOTES, 'UTF-8'); ?>">
<?php $resolvedRobots = $robotsContent ?? (!empty($noindex) ? 'noindex, nofollow' : null); ?>
<?php if ($resolvedRobots): ?>
    <meta name="robots" content="<?= htmlspecialchars($resolvedRobots, ENT_QUOTES, 'UTF-8') ?>">
<?php endif; ?>
<?php $canonicalUrl = $canonicalUrl ?? (SITE_URL . strtok($_SERVER['REQUEST_URI'], '?')); ?>
    <link rel="canonical" href="<?php echo htmlspecialchars($canonicalUrl, ENT_QUOTES, 'UTF-8'); ?>">

<?php if ($rdActivePage === 'novosti'): ?>
    <link rel="alternate" type="application/rss+xml" title="Новости для педагогов — ФГОС-практикум" href="<?= htmlspecialchars(rtrim(SITE_URL, '/') . '/novosti/rss.xml', ENT_QUOTES, 'UTF-8') ?>">
<?php endif; ?>

    <!-- Open Graph -->
<?php if (empty($ogImage)) $ogImage = SITE_URL . '/assets/images/og-home.jpg'; ?>
    <meta property="og:title" content="<?php echo htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8'); ?>">
    <meta property="og:description" content="<?php echo htmlspecialchars($pageDescription ?? '', ENT_QUOTES, 'UTF-8'); ?>">
    <meta property="og:url" content="<?php echo htmlspecialchars($canonicalUrl, ENT_QUOTES, 'UTF-8'); ?>">
    <meta property="og:type" content="<?php echo $ogType ?? 'website'; ?>">
    <meta property="og:site_name" content="<?php echo PUBLIC_SITE_NAME; ?>">
    <meta property="og:locale" content="ru_RU">
    <meta property="og:image" content="<?= htmlspecialchars($ogImage, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="<?= (int)($ogImageHeight ?? 630) ?>">

<?php if (!empty($articlePublishedTime)): ?>
    <meta property="article:published_time" content="<?= htmlspecialchars($articlePublishedTime, ENT_QUOTES, 'UTF-8') ?>">
<?php if (!empty($articleModifiedTime)): ?>
    <meta property="article:modified_time" content="<?= htmlspecialchars($articleModifiedTime, ENT_QUOTES, 'UTF-8') ?>">
<?php endif; ?>
<?php endif; ?>
    <!-- Twitter Card -->
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="<?php echo htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8'); ?>">
    <meta name="twitter:description" content="<?php echo htmlspecialchars($pageDescription ?? '', ENT_QUOTES, 'UTF-8'); ?>">
    <meta name="twitter:image" content="<?= htmlspecialchars($ogImage, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">

    <!-- Preconnect -->
    <link rel="preconnect" href="https://mc.yandex.ru" crossorigin>
    <link rel="dns-prefetch" href="https://mc.yandex.ru">

    <!-- Preload критичных шрифтов (Inter 400 — текст, Onest 700 — заголовки).
         crossorigin обязателен даже для same-origin, иначе браузер скачает дважды. -->
    <link rel="preload" href="/assets/fonts/inter/inter-400-cyrillic.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="preload" href="/assets/fonts/onest/onest-400-cyrillic.woff2" as="font" type="font/woff2" crossorigin>

    <link rel="icon" href="/favicon.ico" sizes="any">
    <link rel="icon" type="image/svg+xml" href="/favicon.svg">

    <!-- Стили: шрифты + легаси + редизайн, склеены в bundle.min.css
         (сборка: php scripts/build-assets.php, артефакт коммитится в git).
         Если бандл отсутствует или старее исходников — fallback на отдельные файлы. -->
<?php
    $cssRoot     = __DIR__ . '/../assets/css';
    $cssSources  = ['fonts.css', 'main.css', 'search.css', 'redesign.css', 'redesign-info.css'];
    $bundleFile  = $cssRoot . '/bundle.min.css';
    $bundleTime  = is_file($bundleFile) ? filemtime($bundleFile) : 0;
    $bundleFresh = $bundleTime > 0;
    foreach ($bundleFresh ? $cssSources : [] as $f) {
        if (filemtime($cssRoot . '/' . $f) > $bundleTime) { $bundleFresh = false; break; }
    }
    if ($bundleFresh):
?>
    <link rel="stylesheet" href="/assets/css/bundle.min.css?v=<?php echo $bundleTime; ?>">
<?php else: foreach ($cssSources as $f): ?>
    <link rel="stylesheet" href="/assets/css/<?php echo $f; ?>?v=<?php echo filemtime($cssRoot . '/' . $f); ?>">
<?php endforeach; endif; ?>

    <!-- Yandex.Metrika counter -->
    <script type="text/javascript">
       (function(m,e,t,r,i,k,a){m[i]=m[i]||function(){(m[i].a=m[i].a||[]).push(arguments)};
       m[i].l=1*new Date();
       for (var j = 0; j < document.scripts.length; j++) {if (document.scripts[j].src === r) { return; }}
       k=e.createElement(t),a=e.getElementsByTagName(t)[0],k.async=1,k.src=r,a.parentNode.insertBefore(k,a)})
       (window, document, "script", "https://mc.yandex.ru/metrika/tag.js", "ym");

       ym(106465857, "init", {
            clickmap:true,
            trackLinks:true,
            accurateTrackBounce:true,
            webvisor:<?= !empty($fgosGuideActive) ? 'false' : 'true' ?>,
            ecommerce:"dataLayer"
       });
       // A/B-тест моделей оплаты: помечаем визит вариантом для сегментации отчётов.
       ym(106465857, 'params', { pricing_ab: <?php echo json_encode($pricingLabel, JSON_UNESCAPED_UNICODE); ?> });
    </script>
    <noscript><div><img src="https://mc.yandex.ru/watch/106465857" style="position:absolute; left:-9999px;" alt="" /></div></noscript>
    <!-- /Yandex.Metrika counter -->

    <!-- Varioqub experiments -->
    <script type="text/javascript">
    (function(e, x, pe, r, i, me, nt){
    e[i]=e[i]||function(){(e[i].a=e[i].a||[]).push(arguments)},
    me=x.createElement(pe),me.async=1,me.src=r,nt=x.getElementsByTagName(pe)[0],me.addEventListener('error',(function(){function cb(t){t=t[t.length-1],'function'==typeof t&&t({flags:{}})};Array.isArray(e[i].a)&&e[i].a.forEach(cb);e[i]=function(){cb(arguments)}})),nt.parentNode.insertBefore(me,nt)})
    (window, document, 'script', 'https://abt.s3.yandex.net/expjs/latest/exp.js', 'ymab');
    ymab('metrika.106465857', 'init'/*,{clientFeatures},{callback}*/);
    </script>

    <?php if (isset($earlyHeadScripts)): ?>
        <?php foreach ($earlyHeadScripts as $script): ?>
            <?php echo $script; ?>
        <?php endforeach; ?>
    <?php endif; ?>

    <?php if (isset($additionalCSS)): ?>
        <?php
        // Не дублируем то, что уже подключили выше (точное совпадение basename).
        $rdAlreadyLoaded = ['redesign.css', 'redesign-info.css', 'main.css', 'search.css', 'fonts.css', 'bundle.min.css'];
        ?>
        <?php foreach ($additionalCSS as $css): ?>
            <?php
            $cssBase = basename(parse_url($css, PHP_URL_PATH) ?: $css);
            if (!in_array($cssBase, $rdAlreadyLoaded, true)):
            ?>
            <link rel="stylesheet" href="<?php echo htmlspecialchars(assetUrl($css), ENT_QUOTES, 'UTF-8'); ?>">
            <?php endif; ?>
        <?php endforeach; ?>
    <?php endif; ?>

<?php
// Поддержка нескольких JSON-LD блоков: $jsonLdArray (массив), $jsonLd (одиночный), $breadcrumbJsonLd
$allJsonLd = [];
if (!empty($jsonLdArray)) {
    $allJsonLd = $jsonLdArray;
} elseif (!empty($jsonLd)) {
    $allJsonLd = [$jsonLd];
}
if ($useSharedBreadcrumbs) {
    $allJsonLd = array_values(array_filter($allJsonLd, static fn($node) => ($node['@type'] ?? '') !== 'BreadcrumbList'));
}
if (!empty($breadcrumbJsonLd)) {
    $allJsonLd[] = $breadcrumbJsonLd;
}
foreach ($allJsonLd as $ld):
?>
    <script type="application/ld+json">
<?php echo json_encode(portalSchemaBrand($ld), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_PRETTY_PRINT); ?>
    </script>
<?php endforeach; ?>

    <!-- Visit Tracker -->
    <script src="<?= assetUrl('/assets/js/visit-tracker.js') ?>" defer></script>
    <!-- E-commerce Replay: догоняющая отправка purchase в Метрику для оплат, где пользователь не дошёл до success-страницы -->
    <script src="<?= assetUrl('/assets/js/ecommerce-replay.js') ?>" defer></script>
    <!-- Redesign JS (хедер: мобильное меню + поиск) -->
    <script src="<?= assetUrl('/assets/js/redesign.js') ?>" defer></script>
</head>
<body<?php echo $useRedesignBody ? ' class="rd-page"' : ''; ?>>

<?php
$isLoggedIn = isset($_SESSION['user_email']);
?>

<!-- Sticky хедер (редизайн) -->
<div class="rd-topbar">
  <div class="rd-wrap rd-nav">
    <a class="rd-logo" href="/" aria-label="<?php echo htmlspecialchars(PUBLIC_SITE_NAME, ENT_QUOTES, 'UTF-8'); ?>">
      <img src="/assets/images/logo.svg" alt="<?= htmlspecialchars(PUBLIC_SITE_NAME, ENT_QUOTES, 'UTF-8') ?>">
    </a>

    <nav class="rd-nav-links" aria-label="Основная навигация">
      <a class="rd-nav-link<?php echo $rdActivePage === 'konkursy' ? ' active' : ''; ?>" href="/konkursy/">Конкурсы</a>
      <a class="rd-nav-link<?php echo $rdActivePage === 'olimpiady' ? ' active' : ''; ?>" href="/olimpiady/">Олимпиады</a>
      <a class="rd-nav-link<?php echo $rdActivePage === 'vebinary' ? ' active' : ''; ?>" href="/vebinary/">Вебинары</a>
      <div class="rd-nav-item rd-has-dd">
        <a class="rd-nav-link<?php echo $rdActivePage === 'kursy' ? ' active' : ''; ?>" href="/kursy/">Курсы</a>
        <div class="rd-nav-dd">
          <a class="rd-sd-item" href="/kursy/povyshenie-kvalifikatsii/"><div class="ico">📚</div><div><div class="t">Курсы повышения квалификации</div><div class="s">КПК · удостоверение установленного образца</div></div></a>
          <a class="rd-sd-item" href="/kursy/perepodgotovka/"><div class="ico">🎓</div><div><div class="t">Курсы переподготовки</div><div class="s">Профпереподготовка · диплом</div></div></a>
          <a class="rd-sd-item" href="/professii/"><div class="ico">🧭</div><div><div class="t">Навигатор профессий</div><div class="s">Сравнить профессии и выбрать обучение</div></div></a>
        </div>
      </div>
      <div class="rd-nav-item rd-has-dd">
        <a class="rd-nav-link<?php echo $rdActivePage === 'zhurnal' ? ' active' : ''; ?>" href="/zhurnal/">Журнал</a>
        <div class="rd-nav-dd">
          <a class="rd-sd-item" href="/publikaciya-dlya-pedagogov/"><div class="ico">📰</div><div><div class="t">Условия публикации в журнале</div></div></a>
          <a class="rd-sd-item" href="/publikacii/"><div class="ico">📚</div><div><div class="t">Работы педагогов</div></div></a>
          <a class="rd-sd-item" href="/blog/"><div class="ico">🗂️</div><div><div class="t">Редакционный блог</div></div></a>
          <a class="rd-sd-item" href="/opublikovat/"><div class="ico">📝</div><div><div class="t">Опубликовать материал</div></div></a>
        </div>
      </div>
      <div class="rd-nav-item rd-has-dd">
        <a class="rd-nav-link<?php echo in_array($rdActivePage, ['materialy', 'fgos'], true) ? ' active' : ''; ?>" href="/fgos/">ФГОС и ФОП</a>
        <div class="rd-nav-dd">
          <a class="rd-sd-item" href="/fgos/"><div class="ico">📖</div><div><div class="t">Справочник ФГОС и ФОП</div><div class="s">Детский сад, школа и ИИ-помощник</div></div></a>
          <a class="rd-sd-item" href="/fgos/shkola/"><div class="ico">🎒</div><div><div class="t">Школа, 1–11 классы</div><div class="s">Программы и материалы к урокам в Word</div></div></a>
          <a class="rd-sd-item" href="/materialy/"><div class="ico">📑</div><div><div class="t">Материалы ФОП</div><div class="s">Все инструменты для педагога</div></div></a>
          <a class="rd-sd-item" href="/material-generator/"><div class="ico">⚡</div><div><div class="t">ИИ-генератор материалов</div><div class="s">Бесплатный предпросмотр перед скачиванием</div></div></a>
          <a class="rd-sd-item" href="/material-adapter/"><div class="ico">🔄</div><div><div class="t">Адаптировать материал</div><div class="s">Подогнать под ОВЗ / другой класс</div></div></a>
          <a class="rd-sd-item" href="/materialy/katalog/"><div class="ico">🗂️</div><div><div class="t">Каталог материалов</div><div class="s">Готовые техкарты, конспекты, тесты, презентации</div></div></a>
          <a class="rd-sd-item" href="/materialy/fop-do/"><div class="ico" aria-hidden="true">📅</div><div><div class="t">ФОП ДО для воспитателя</div><div class="s">Календарь, режим дня, чтение и программа</div></div></a>
        </div>
      </div>
    </nav>

    <div class="rd-nav-right">
      <button type="button" class="rd-search-trigger" id="rdSearchToggle" aria-label="Поиск по сайту" aria-controls="rdGlobalSearch" aria-expanded="false">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
      </button>
      <div class="rd-search-wrap" id="rdGlobalSearch" role="search" aria-label="Поиск по сайту">
        <label class="rd-search-pill" for="rdSearchInput">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
          <input id="rdSearchInput" placeholder="Найти курс, конкурс, олимпиаду" autocomplete="off" maxlength="200" enterkeyhint="go"
                 role="combobox" aria-label="Поиск по сайту" aria-autocomplete="list" aria-expanded="false" aria-controls="rdSearchOptions">
        </label>
        <div class="rd-search-dd" id="rdSearchDd" hidden>
          <div id="rdSearchHeading" class="rd-search-dd-section">Быстрые переходы</div>
          <div id="rdSearchStatus" class="rd-search-status" role="status" aria-atomic="true"></div>
          <div id="rdSearchOptions" role="listbox" aria-labelledby="rdSearchHeading">
            <a class="rd-sd-item" id="rdSearchQuick0" role="option" aria-selected="false" tabindex="-1" href="/konkursy/?organizer=portal"><span class="ico" aria-hidden="true">🏆</span><span><span class="t">Конкурсы «ФГОС-практикума»</span><span class="s">Цена и условия в карточке</span></span></a>
            <a class="rd-sd-item" id="rdSearchQuick1" role="option" aria-selected="false" tabindex="-1" href="/olimpiady/"><span class="ico" aria-hidden="true">🎓</span><span><span class="t">Всероссийские олимпиады</span><span class="s">Бесплатный тест · диплом по желанию</span></span></a>
            <a class="rd-sd-item" id="rdSearchQuick2" role="option" aria-selected="false" tabindex="-1" href="/kursy/"><span class="ico" aria-hidden="true">📚</span><span><span class="t">Повышение квалификации и переподготовка</span><span class="s">Удостоверение КПК или диплом ПП</span></span></a>
            <a class="rd-sd-item" id="rdSearchQuick3" role="option" aria-selected="false" tabindex="-1" href="/opublikovat/"><span class="ico" aria-hidden="true">📝</span><span><span class="t">Опубликовать материал</span><span class="s">Бесплатное размещение · свидетельство отдельно</span></span></a>
          </div>
          <button type="button" id="rdSearchRetry" class="rd-search-retry" hidden>Повторить поиск</button>
        </div>
      </div>

      <?php $rdCartCount = getCartCount(); ?>
      <a href="/korzina/" class="rd-cart-btn<?php echo $rdCartCount > 0 ? ' has-items' : ''; ?>" aria-label="Корзина<?php echo $rdCartCount > 0 ? ' (' . $rdCartCount . ')' : ''; ?>">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
          <path d="M7 18C5.9 18 5.01 18.9 5.01 20C5.01 21.1 5.9 22 7 22C8.1 22 9 21.1 9 20C9 18.9 8.1 18 7 18ZM1 2V4H3L6.6 11.59L5.25 14.04C5.09 14.32 5 14.65 5 15C5 16.1 5.9 17 7 17H19V15H7.42C7.28 15 7.17 14.89 7.17 14.75L7.2 14.63L8.1 13H15.55C16.3 13 16.96 12.59 17.3 11.97L20.88 5.48C20.96 5.34 21 5.17 21 5C21 4.45 20.55 4 20 4H5.21L4.27 2H1ZM17 18C15.9 18 15.01 18.9 15.01 20C15.01 21.1 15.9 22 17 22C18.1 22 19 21.1 19 20C19 18.9 18.1 18 17 18Z" fill="currentColor"/>
        </svg>
        <?php if ($rdCartCount > 0): ?>
          <span class="rd-cart-badge"><?php echo $rdCartCount; ?></span>
        <?php endif; ?>
      </a>

      <?php if ($isLoggedIn): ?>
        <a href="/kabinet/" class="rd-login-btn">Кабинет</a>
      <?php else: ?>
        <a href="/vhod/" class="rd-login-btn">Войти</a>
      <?php endif; ?>

      <button type="button" class="rd-menu-btn" id="rdMenuBtn" aria-label="Меню сайта" aria-haspopup="dialog" aria-controls="rdMobileMenu" aria-expanded="false">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg>
      </button>
    </div>
  </div>
</div>

<!-- Мобильное меню -->
<dialog class="rd-mobile-menu" id="rdMobileMenu" aria-label="Меню сайта">
  <div class="rd-mobile-menu-panel">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;">
      <a class="rd-logo" href="/" aria-label="<?php echo htmlspecialchars(PUBLIC_SITE_NAME, ENT_QUOTES, 'UTF-8'); ?>">
        <img src="/assets/images/logo.svg" alt="<?= htmlspecialchars(PUBLIC_SITE_NAME, ENT_QUOTES, 'UTF-8') ?>">
      </a>
      <button type="button" class="rd-menu-btn" id="rdMenuClose" aria-label="Закрыть меню" autofocus>
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>
      </button>
    </div>
    <a class="rd-mm-link" href="/konkursy/">Конкурсы</a>
    <a class="rd-mm-link" href="/olimpiady/">Олимпиады</a>
    <a class="rd-mm-link" href="/vebinary/">Вебинары</a>
    <a class="rd-mm-link" href="/kursy/">Курсы</a>
    <a class="rd-mm-link rd-mm-sub" href="/kursy/povyshenie-kvalifikatsii/">— Повышение квалификации</a>
    <a class="rd-mm-link rd-mm-sub" href="/kursy/perepodgotovka/">— Переподготовка</a>
    <a class="rd-mm-link rd-mm-sub" href="/professii/">— Навигатор профессий</a>
    <a class="rd-mm-link" href="/zhurnal/">Журнал</a>
    <a class="rd-mm-link rd-mm-sub" href="/publikaciya-dlya-pedagogov/">— Условия публикации</a>
    <a class="rd-mm-link rd-mm-sub" href="/publikacii/">— Работы педагогов</a>
    <a class="rd-mm-link rd-mm-sub" href="/blog/">— Редакционный блог</a>
    <a class="rd-mm-link rd-mm-sub" href="/opublikovat/">— Опубликовать материал</a>
    <a class="rd-mm-link" href="/fgos/">ФГОС и ФОП — справочник и ИИ-помощник</a>
    <a class="rd-mm-link" href="/fgos/shkola/">Школа — программы и материалы к урокам</a>
    <a class="rd-mm-link" href="/materialy/">Материалы ФОП</a>
    <a class="rd-mm-link rd-mm-sub" href="/materialy/fop-do/">— ФОП ДО для воспитателя</a>
    <a class="rd-mm-link rd-mm-sub" href="/material-generator/">— ИИ-генератор</a>
    <a class="rd-mm-link rd-mm-sub" href="/material-adapter/">— Адаптировать материал</a>
    <a class="rd-mm-link rd-mm-sub" href="/materialy/katalog/">— Каталог материалов</a>
    <a class="rd-mm-link" href="/o-portale/">О портале</a>
    <a class="rd-mm-link" href="/korzina/">Корзина<?php if ($rdCartCount > 0): ?> <span class="rd-mm-badge"><?php echo $rdCartCount; ?></span><?php endif; ?></a>
    <?php if ($isLoggedIn): ?>
      <a class="rd-mm-link" href="/kabinet/">Личный кабинет</a>
      <a class="rd-mm-link" href="/vyhod/">Выйти</a>
    <?php else: ?>
      <a href="/vhod/" class="rd-btn rd-btn-primary" style="width:100%;margin-top:16px;justify-content:center;display:flex;">Войти</a>
    <?php endif; ?>
  </div>
</dialog>

<main>
<?php if ($pageBreadcrumbs): ?><div class="rd-wrap seo-page-breadcrumbs"><?= renderBreadcrumbs($pageBreadcrumbs) ?></div><?php endif; ?>
