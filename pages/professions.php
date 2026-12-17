<?php
declare(strict_types=1);

if (parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) !== '/professii/') {
    require __DIR__ . '/404.php';
    return;
}

require_once __DIR__ . '/../config/config.php';
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/professions/data.php';
require_once __DIR__ . '/../includes/breadcrumb-jsonld-helper.php';
require_once __DIR__ . '/../classes/SubscriptionService.php';

$guide = professionGuide();
$types = professionCourseTypes($guide['profiles']);
$discount = (new SubscriptionService($db))->getCourseDiscountPercent(verifiedAccountId($db));
$offers = professionCourses($db, $types, CoursePriceAB::getVariant(), $discount);
$rdActivePage = 'kursy';
$canonicalUrl = rtrim(SITE_URL, '/') . '/professii/';
$pageTitle = 'Навигатор педагогических профессий | ФГОС-практикум';
$pageDescription = 'Сравните работу воспитателя, учителя, логопеда и других специалистов. Какие документы показать работодателю, когда нужна переподготовка и как выбрать курс.';
$additionalCSS = ['/assets/css/seo-breadcrumbs.css', '/assets/css/professions.css'];
$additionalJS = ['/assets/js/professions.js'];
$navCrumbs = [['label'=>'Главная', 'url'=>'/'], ['label'=>'Курсы', 'url'=>'/kursy/'], ['label'=>'Навигатор профессий']];
$breadcrumbJsonLd = buildBreadcrumbJsonLd($navCrumbs, $canonicalUrl);
$items = [];
foreach ($guide['profiles'] as $profile) {
    $items[] = ['@type'=>'ListItem', 'position'=>count($items)+1, 'name'=>$profile['name'],
        'url'=>$canonicalUrl . '#' . $profile['slug']];
}
$jsonLd = [
    '@context'=>'https://schema.org', '@type'=>'CollectionPage', 'url'=>$canonicalUrl,
    'name'=>'Навигатор педагогических профессий', 'description'=>$pageDescription, 'inLanguage'=>'ru-RU',
    'mainEntity'=>['@type'=>'ItemList', 'numberOfItems'=>count($items), 'itemListElement'=>$items],
];

require __DIR__ . '/../includes/header-redesign.php';
echo '<div class="rd-wrap seo-page-breadcrumbs">' . renderBreadcrumbs($navCrumbs) . '</div>';
require __DIR__ . '/../includes/professions/view.php';
require __DIR__ . '/../includes/footer-redesign.php';
