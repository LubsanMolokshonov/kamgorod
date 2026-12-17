<?php
/**
 * Router for `php -S` local development.
 * Emulates the content-serving RewriteRule entries from .htaccess
 * (Apache/.htaccess itself is not read by the PHP built-in server).
 * Not a production artifact — do not deploy.
 */

$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$path = ltrim(rawurldecode($uri), '/');

// Serve existing files/directories as-is (assets, direct .php access, etc.)
$file = __DIR__ . '/' . $path;
$resolvedFile = realpath($file);
if ($resolvedFile && preg_match('~^' . preg_quote(__DIR__, '~') . '/uploads/(?:diplomas|(?:publications|webinars)/certificates)(?:/|$)~i', $resolvedFile)) {
    http_response_code(403);
    exit;
}
if ($resolvedFile && preg_match('~^' . preg_quote(__DIR__, '~') . '/(?:editorial|includes/fgos-content)(?:/|$)~i', $resolvedFile)) {
    http_response_code(403);
    exit;
}
if ($path !== '' && (is_file($file) || is_dir($file))) {
    return false;
}

$auds = 'pedagogi|doshkolnikam|shkolnikam|studentam-spo';
// Порядок важен: более длинные/специфичные альтернативы (pedagogam-1-klass) идут
// раньше коротких (1-klass), иначе `1-klass` матчит «pedagogam-1-klass» частично.
$levels = 'dou|nachalnaya-shkola|srednyaya-starshaya-shkola|spo|dopolnitelnoe-obrazovanie|doshkolniki|1-4-klassy|5-8-klassy|9-11-klassy|pedagogam-1-klass|pedagogam-2-klass|pedagogam-3-klass|pedagogam-4-klass|pedagogam-5-klass|pedagogam-6-klass|pedagogam-7-klass|pedagogam-8-klass|pedagogam-9-klass|pedagogam-10-klass|pedagogam-11-klass|1-klass|2-klass|3-klass|4-klass|5-klass|6-klass|7-klass|8-klass|9-klass|10-klass|11-klass|studenty-spo';
$vebLevels = 'dou|nachalnaya-shkola|srednyaya-starshaya-shkola|spo';
$catsK = 'metodika|vneurochnaya|proekty|tvorchestvo';
$statuses = 'predstoyashchie|zapisi|videolektsii';

// [regex, target, param names in match-group order] — evaluated top to bottom, first match wins.
$routes = [
    // Magic link / recovery / email tracking
    ["#^m/([A-Za-z0-9_-]+)/([A-Za-z0-9_-]+)/?$#", 'pages/magic-auth.php', ['token', 'r']],
    ["#^m/([A-Za-z0-9_-]+)/?$#", 'pages/magic-auth.php', ['token']],
    ["#^r/([A-Za-z0-9_-]+)/?$#", 'pages/cart-restore.php', ['token']],
    ["#^c/([a-f0-9]{32})/([A-Za-z0-9_-]+)/?$#", 'api/email-track/click.php', ['mid', 'u']],

    // Новости
    ["#^news-sitemap\.xml$#", 'news-feed.php', [], ['type'=>'news']],
    ["#^novosti/rss\.xml$#", 'news-feed.php', [], ['type'=>'yandex']],
    ["#^novosti/dzen\.xml$#", 'news-feed.php', [], ['type'=>'dzen']],
    ["#^novosti/redakciya/$#", 'pages/news-editorial.php', []],
    ["#^novosti/$#", 'pages/news.php', []],
    ["#^novosti/page/([1-9][0-9]{0,5})/$#", 'pages/news.php', ['page']],
    ["#^novosti/rubrika/([a-z-]+)/$#", 'pages/news.php', ['category']],
    ["#^novosti/rubrika/([a-z-]+)/page/([1-9][0-9]{0,5})/$#", 'pages/news.php', ['category','page']],
    ["#^novosti/([a-z0-9-]+)/$#", 'pages/news-article.php', ['slug']],

    // SEO files
    ["#^robots\.txt$#", 'robots.php', []],
    ["#^sitemap\.xml$#", 'sitemap.php', []],

    // Пагинация основных каталогов, как в .htaccess.
    ["#^kursy/page/([^/]+)/?$#", 'courses.php', ['page']],
    ["#^olimpiady/page/([^/]+)/?$#", 'olympiads.php', ['page']],
    ["#^publikacii/page/([^/]+)/?$#", 'publications.php', ['page']],
    ["#^vebinary/(.*/)?page/([^/]+)/?$#", 'pages/seo-catalog-router.php', []],
    ["#^materialy/katalog/(.*/)?page/([^/]+)/?$#", 'pages/materials-pagination.php', []],

    // OG images / YML feeds
    ["#^og-image/ad/([a-z]+)/([a-z0-9-]+)\.jpg$#", 'api/og-image.php', ['type', 'slug'], ['mode' => 'ad']],
    ["#^og-image/([a-z]+)/([a-z0-9-]+)\.jpg$#", 'api/og-image.php', ['type', 'slug']],
    ["#^feeds/(competitions-ad|competitions|olympiads-ad|olympiads|courses-ad|courses|retraining-ad|webinars)\.yml$#", 'api/feeds/yml.php', ['type']],

    ["#^fgos(?:/.*)?$#", 'pages/fgos.php', []],

    // Homepage
    ["#^$#", 'index.php', []],

    // Посадочные до общего маршрута карточки, как в .htaccess.
    ["#^publikaciya-dlya-pedagogov/(?:metodicheskaya-razrabotka/)?$#", 'pages/seo-landing.php', []],
    ["#^konkursy/dlya-attestacii/(?:page/[^/]+/)?$#", 'pages/seo-landing.php', []],
    ["#^kursy/povyshenie-kvalifikatsii/dlya-uchiteley/(?:page/[^/]+/)?$#", 'pages/seo-landing.php', []],

    // ---- КОНКУРСЫ ----
    ["#^konkursyb/?$#", 'competitions-b.php', []],
    ["#^konkursy/(federalnye|profmasterstvo)(/.*)?$#", 'pages/seo-catalog-router.php', []],
    ["#^konkursy/(.*/)?page/([^/]+)/?$#", 'pages/seo-catalog-router.php', []],
    ["#^konkursy/metodika/?$#", 'competitions.php', [], ['category' => 'methodology']],
    ["#^konkursy/vneurochnaya/?$#", 'competitions.php', [], ['category' => 'extracurricular']],
    ["#^konkursy/proekty/?$#", 'competitions.php', [], ['category' => 'student_projects']],
    ["#^konkursy/tvorchestvo/?$#", 'competitions.php', [], ['category' => 'creative']],
    ["#^konkursy/($catsK)/($auds)/([a-z0-9-]+)/([a-z0-9-]+)/?$#", 'competitions.php', ['cc', 'ac', 'as', 'at']],
    ["#^konkursy/($catsK)/($auds)/($levels)/?$#", 'competitions.php', ['cc', 'ac', 'at']],
    ["#^konkursy/($catsK)/($auds)/([a-z0-9-]+)/?$#", 'competitions.php', ['cc', 'ac', 'as']],
    ["#^konkursy/($catsK)/($auds)/?$#", 'competitions.php', ['cc', 'ac']],
    ["#^konkursy/($auds)/([a-z0-9-]+)/([a-z0-9-]+)/?$#", 'competitions.php', ['ac', 'as', 'at']],
    ["#^konkursy/($auds)/($levels)/?$#", 'competitions.php', ['ac', 'at']],
    ["#^konkursy/($auds)/([a-z0-9-]+)/?$#", 'competitions.php', ['ac', 'as']],
    ["#^konkursy/($auds)/?$#", 'competitions.php', ['ac']],
    ["#^konkursy/?$#", 'competitions.php', []],
    ["#^konkursy/([a-z0-9-]+)/?$#", 'pages/competition-detail.php', ['slug']],

    // ---- ОЛИМПИАДЫ ----
    ["#^olimpiady/?$#", 'olympiads.php', []],
    // Порядок «класс → предмет» (ac/at/as): пользователь выбрал уровень раньше предмета.
    // Ставим ДО общего ac/as/at, чтобы сегмент-уровень не ушёл в 'as'.
    ["#^olimpiady/($auds)/($levels)/([a-z0-9-]+)/?$#", 'olympiads.php', ['ac', 'at', 'as']],
    ["#^olimpiady/($auds)/([a-z0-9-]+)/([a-z0-9-]+)/?$#", 'olympiads.php', ['ac', 'as', 'at']],
    ["#^olimpiady/($auds)/($levels)/?$#", 'olympiads.php', ['ac', 'at']],
    ["#^olimpiady/($auds)/([a-z0-9-]+)/?$#", 'olympiads.php', ['ac', 'as']],
    ["#^olimpiady/($auds)/?$#", 'olympiads.php', ['ac']],
    ["#^olimpiady/([a-z0-9-]+)/?$#", 'pages/olympiad-detail.php', ['slug']],
    ["#^olimpiada-test/(\d+)/?$#", 'pages/olympiad-test.php', ['olympiad_id']],
    ["#^olimpiada-rezultat/(\d+)/?$#", 'pages/olympiad-result.php', ['result_id']],
    ["#^olimpiada-diplom/(\d+)/?$#", 'pages/olympiad-diploma.php', ['result_id']],

    // ---- ВЕБИНАРЫ ----
    ["#^vebinary/predstoyashchie/?$#", 'pages/webinars.php', [], ['status' => 'upcoming']],
    ["#^vebinary/zapisi/?$#", 'pages/webinars.php', [], ['status' => 'recordings']],
    ["#^vebinary/videolektsii/?$#", 'pages/webinars.php', [], ['status' => 'videolecture']],
    ["#^vebinary/($statuses)/($auds)/([a-z0-9-]+)/([a-z0-9-]+)/?$#", 'pages/webinars.php', ['sc', 'ac', 'as', 'at']],
    ["#^vebinary/($statuses)/($auds)/($vebLevels)/?$#", 'pages/webinars.php', ['sc', 'ac', 'at']],
    ["#^vebinary/($statuses)/($auds)/([a-z0-9-]+)/?$#", 'pages/webinars.php', ['sc', 'ac', 'as']],
    ["#^vebinary/($statuses)/($auds)/?$#", 'pages/webinars.php', ['sc', 'ac']],
    ["#^vebinary/($auds)/([a-z0-9-]+)/([a-z0-9-]+)/?$#", 'pages/webinars.php', ['ac', 'as', 'at']],
    ["#^vebinary/($auds)/($vebLevels)/?$#", 'pages/webinars.php', ['ac', 'at']],
    ["#^vebinary/($auds)/([a-z0-9-]+)/?$#", 'pages/webinars.php', ['ac', 'as']],
    ["#^vebinary/($auds)/?$#", 'pages/webinars.php', ['ac']],
    ["#^vebinary/?$#", 'pages/webinars.php', []],
    ["#^vebinar/([a-z0-9-]+)/?$#", 'pages/webinar.php', ['slug']],

    // ---- ЖУРНАЛ / ПУБЛИКАЦИИ ----
    ["#^publikaciya-dlya-pedagogov/(?:metodicheskaya-razrabotka/)?$#", 'pages/seo-landing.php', []],
    ["#^zhurnal/(methodology|article|research|program|presentation|masterclass|project|experience)(?:/page/[^/]+)?/?$#", 'pages/journal.php', ['type']],
    ["#^zhurnal/($auds)/([a-z0-9-]+)/([a-z0-9-]+)/page/[^/]+/?$#", 'pages/journal.php', ['ac', 'at', 'as']],
    ["#^zhurnal/($auds)/([a-z0-9-]+)/page/[^/]+/?$#", 'pages/journal.php', ['ac', 'at']],
    ["#^zhurnal/($auds)/page/[^/]+/?$#", 'pages/journal.php', ['ac']],
    ["#^zhurnal/($auds)/([a-z0-9-]+)/([a-z0-9-]+)/?$#", 'pages/journal.php', ['ac', 'at', 'as']],
    ["#^zhurnal/($auds)/([a-z0-9-]+)/?$#", 'pages/journal.php', ['ac', 'at']],
    ["#^zhurnal/($auds)/?$#", 'pages/journal.php', ['ac']],
    ["#^zhurnal(?:/page/[^/]+)?/?$#", 'pages/journal.php', []],
    ["#^publikaciya/([a-z0-9-]+)/?$#", 'pages/publication.php', ['slug']],
    ["#^avtor/([0-9]+)/$#", 'pages/author.php', ['id']],
    ["#^opublikovat/?$#", 'pages/submit-publication.php', []],

    // ---- МАТЕРИАЛЫ ФОП ----
    ["#^materialy/fop-do(?:/(?:rezhim-dnya|chtenie|rezultaty|rabochaya-programma))?/?$#", 'pages/fop-do.php', []],
    ["#^materialy/katalog/tip/([a-z0-9-]+)/?$#", 'pages/materials-catalog.php', ['type']],
    ["#^materialy/katalog/($auds)/([a-z0-9-]+)/([a-z0-9-]+)/?$#", 'pages/materials-catalog.php', ['ac', 'at', 'as']],
    ["#^materialy/katalog/($auds)/([a-z0-9-]+)/?$#", 'pages/materials-catalog.php', ['ac', 'at']],
    ["#^materialy/katalog/($auds)/?$#", 'pages/materials-catalog.php', ['ac']],
    ["#^materialy/katalog/?$#", 'pages/materials-catalog.php', []],
    ["#^materialy/?$#", 'pages/materials-landing.php', []],
    ["#^material/([a-z0-9-]+)/$#", 'pages/material-detail.php', ['slug']],
    ["#^material-generator/([a-z0-9-]+)/?$#", 'pages/material-generator-form.php', ['type_slug']],
    ["#^material-generator/?$#", 'pages/material-generator.php', []],
    ["#^material-download\.php$#", 'pages/material-download.php', []],
    ["#^material-balance/?$#", 'pages/material-balance.php', []],
    ["#^podpiska/?$#", 'pages/subscription.php', []],
    ["#^material-adapter/?$#", 'pages/material-adapter.php', []],
    ["#^generator-statej/?$#", 'pages/article-generator.php', []],
    ["#^sertifikat-publikacii/?$#", 'pages/publication-certificate.php', []],
    ["#^publikacii/($auds)/([a-z0-9-]+)/([a-z0-9-]+)/?$#", 'publications.php', ['ac', 'at', 'as']],
    ["#^publikacii/($auds)/([a-z0-9-]+)/?$#", 'publications.php', ['ac', 'at']],
    ["#^publikacii/($auds)/?$#", 'publications.php', ['ac']],
    ["#^publikacii/?$#", 'publications.php', []],

    // ---- КУРСЫ ----
    ["#^kursy/povyshenie-kvalifikatsii/?$#", 'courses.php', [], ['program_type' => 'kpk']],
    ["#^kursy/perepodgotovka/?$#", 'courses.php', [], ['program_type' => 'pp']],
    ["#^kursy/(povyshenie-kvalifikatsii|perepodgotovka)/($auds)/([a-z0-9-]+)/([a-z0-9-]+)/?$#", 'courses.php', ['ct', 'ac', 'at', 'as']],
    ["#^kursy/(povyshenie-kvalifikatsii|perepodgotovka)/($auds)/([a-z0-9-]+)/?$#", 'courses.php', ['ct', 'ac', 'at']],
    ["#^kursy/(povyshenie-kvalifikatsii|perepodgotovka)/($auds)/?$#", 'courses.php', ['ct', 'ac']],
    ["#^kursy/(povyshenie-kvalifikatsii|perepodgotovka)/($levels)/([a-z0-9-]+)/?$#", 'courses.php', ['ct', 'at', 'as']],
    ["#^kursy/(povyshenie-kvalifikatsii|perepodgotovka)/($levels)/?$#", 'courses.php', ['ct', 'at']],
    ["#^kursy/(povyshenie-kvalifikatsii|perepodgotovka)/([a-z0-9-]+)/?$#", 'courses.php', ['ct', 'as']],
    ["#^kursy/($auds)/([a-z0-9-]+)/([a-z0-9-]+)/?$#", 'courses.php', ['ac', 'at', 'as']],
    ["#^kursy/($auds)/([a-z0-9-]+)/?$#", 'courses.php', ['ac', 'at']],
    ["#^kursy/($auds)/?$#", 'courses.php', ['ac']],
    ["#^kursy/($levels)/([a-z0-9-]+)/?$#", 'courses.php', ['at', 'as']],
    ["#^kursy/($levels)/?$#", 'courses.php', ['at']],
    ["#^kursy/?$#", 'courses.php', []],
    ["#^kursy/([a-z0-9-]+)/?$#", 'pages/course-detail.php', ['slug']],

    // ---- АУДИТОРИЯ ----
    ["#^(dou|nachalnaya-shkola|srednyaya-starshaya-shkola|spo|doshkolniki|1-4-klassy|5-8-klassy|9-11-klassy|studenty-spo|dopolnitelnoe-obrazovanie)/?$#", 'pages/audience.php', ['slug']],

    // ---- ЛИЧНЫЙ КАБИНЕТ ----
    ["#^kabinet/videolektsiya/(\d+)/?$#", 'pages/cabinet-autowebinar.php', ['registration_id']],
    ["#^oplata-kursa(?:/[1-9][0-9]{0,9})?/?$#", 'pages/course-checkout.php', []],
    ["#^kabinet/?$#", 'pages/cabinet.php', []],
    ["#^korzina/?$#", 'pages/cart.php', []],
    ["#^vhod/?$#", 'pages/login.php', []],
    ["#^vyhod/?$#", 'pages/logout.php', []],

    // ---- СВЕДЕНИЯ ОБ ОРГАНИЗАЦИИ ----
    ["#^svedeniya/osnovnye-svedeniya/?$#", 'pages/svedeniya/osnovnye-svedeniya.php', []],
    ["#^svedeniya/struktura-i-organy-upravleniya/?$#", 'pages/svedeniya/struktura.php', []],
    ["#^svedeniya/dokumenty/?$#", 'pages/svedeniya/dokumenty.php', []],
    ["#^svedeniya/obrazovanie/?$#", 'pages/svedeniya/obrazovanie.php', []],
    ["#^svedeniya/obrazovatelnye-standarty/?$#", 'pages/svedeniya/obrazovatelnye-standarty.php', []],
    ["#^svedeniya/rukovodstvo/?$#", 'pages/svedeniya/rukovodstvo.php', []],
    ["#^svedeniya/materialno-tehnicheskoe-obespechenie/?$#", 'pages/svedeniya/materialno-tehnicheskoe-obespechenie.php', []],
    ["#^svedeniya/stipendii/?$#", 'pages/svedeniya/stipendii.php', []],
    ["#^svedeniya/platnye-obrazovatelnye-uslugi/?$#", 'pages/svedeniya/platnye-uslugi.php', []],
    ["#^svedeniya/fin-hoz-deyatelnost/?$#", 'pages/svedeniya/fin-hoz-deyatelnost.php', []],
    ["#^svedeniya/vakantnye-mesta/?$#", 'pages/svedeniya/vakantnye-mesta.php', []],
    ["#^svedeniya/mezhdunarodnoe-sotrudnichestvo/?$#", 'pages/svedeniya/mezhdunarodnoe-sotrudnichestvo.php', []],
    ["#^svedeniya/dostupnaya-sreda/?$#", 'pages/svedeniya/dostupnaya-sreda.php', []],
    ["#^svedeniya/?$#", 'pages/svedeniya/index.php', []],

    // ---- СЛУЖЕБНЫЕ СТРАНИЦЫ ----
    ["#^o-portale/?$#", 'pages/about.php', []],
    ["#^redakciya/?$#", 'pages/editorial.php', []],
    ["#^polzovatelskoe-soglashenie/?$#", 'pages/terms.php', []],
    ["#^politika-konfidencialnosti/?$#", 'pages/privacy.php', []],
    ["#^oferta-kursy/?$#", 'pages/oferta-courses.php', []],
    ["#^oferta-meropriyatiya/?$#", 'pages/oferta-events.php', []],
    ["#^oferta-materialy/?$#", 'pages/oferta-materials.php', []],
    ["#^team/?$#", 'pages/team.php', []],

    // ---- БЛОГ ----
    ["#^blog(?:/page/[^/]+)?/?$#", 'pages/blog.php', []],
    ["#^blog/([a-z0-9-]+)/?$#", 'pages/blog-post.php', ['slug']],
];

// Redirect-only rules (301) that are useful to keep locally too.
// Старая подборка КПК ведёт на действующую специализацию с исходными параметрами ссылки.
if (preg_match('#^kursy/povyshenie-kvalifikatsii/srednyaya-starshaya-shkola/socialnaya-pedagogika/?$#D', $path)) {
    $query = $_SERVER['QUERY_STRING'] ?? '';
    $location = '/kursy/povyshenie-kvalifikatsii/socialnaya-pedagogika/';
    header('Location: ' . $location . ($query === '' ? '' : '?' . $query), true, 301);
    exit;
}

if (preg_match('~^novosti(?:/|$)~', $path)) unset($_GET['category'], $_GET['page'], $_GET['slug']);
$redirects = [
    ["#^novosti/(rubrika/[a-z-]+/)?page/1/?$#", '/novosti/$1'],
    ["#^(novosti(?:/[a-z0-9-]+)*)$#", '/$1/'],
    ["#^komanda/?$#", '/team'],
    ["#^kursyb(/.*)?$#", '/kursy$1'],
    ["#^kursy/pedagogi/dou/vospitatel/?$#", '/kursy/dou/vospitatel/', true],
    ["#^kursy/pedagogi/dou/vospitatel/page/([1-9][0-9]{0,6})/?$#", '/kursy/dou/vospitatel/page/$1/', true],
    ["#^konkurs/([a-z0-9-]+)/?$#", '/konkursy/$1'],
    ["#^(dou|nachalnaya-shkola|srednyaya-starshaya-shkola|spo)/konkurs/([a-z0-9-]+)/?$#", '/konkursy/$2'],
    // Конкурсы: старый порядок ac/at/as → канонический ac/as/at (аналог .htaccess строк 119–120).
    // С категорией конкурса (cc) и без. У конкурсов НЕТ правил «архивный уровень → категория»
    // (в отличие от олимпиад) — competitions.php сам игнорирует неактивный уровень (200).
    ["#^konkursy/($catsK)/($auds)/($levels)/([a-z0-9-]+)/?$#", '/konkursy/$1/$2/$4/$3/'],
    ["#^konkursy/($auds)/($levels)/([a-z0-9-]+)/?$#", '/konkursy/$1/$3/$2/'],
    ["#^avtor/([0-9]+)$#", '/avtor/$1/'],
    ["#^material/([a-z0-9-]+)$#", '/material/$1/'],
    ["#^materialy/($auds)(/.*)?$#", '/materialy/katalog/$1$2'],
    ["#^olimpiady/pedagogam-dou/?$#", '/olimpiady/pedagogi/dou/'],
    ["#^olimpiady/pedagogam-shkol/?$#", '/olimpiady/pedagogi/'],
    ["#^olimpiady/pedagogam-ovz/?$#", '/olimpiady/pedagogi/'],
    ["#^olimpiady/logopedy/?$#", '/olimpiady/pedagogi/'],
    // Опустевшие диапазонные уровни олимпиад (nachalnaya-shkola/srednyaya-starshaya-shkola/
    // *-klassy) — после дробления на отдельные классы эти audience_types деактивированы
    // (is_active=0) и олимпиад не содержат. Аналог .htaccess строк 175–183.
    // ВАЖНО: эти два правила — ДО правила нормализации порядка ниже, иначе сегмент
    // архивного уровня в позиции `at` уйдёт в ветку ac/at/as и редирект будет неверным.
    ["#^olimpiady/(pedagogi|shkolnikam)/(nachalnaya-shkola|srednyaya-starshaya-shkola|1-4-klassy|5-8-klassy|9-11-klassy)/?$#", '/olimpiady/$1/'],
    ["#^olimpiady/(pedagogi|shkolnikam)/([a-z0-9-]+)/(nachalnaya-shkola|srednyaya-starshaya-shkola|1-4-klassy|5-8-klassy|9-11-klassy)/?$#", '/olimpiady/$1/$2/'],
    // Старый порядок сегментов ac/at/as → канонический ac/as/at. Аналог .htaccess строки 186.
    ["#^olimpiady/($auds)/($levels)/([a-z0-9-]+)/?$#", '/olimpiady/$1/$3/$2/'],
    ["#^vebinary/avtovebinary/?$#", '/vebinary/videolektsii/'],
    ["#^kabinet/avtovebinar/(\d+)/?$#", '/kabinet/videolektsiya/$1/'],
    ["#^vebinar/leto-bez-stressa-osobye-deti/?$#", '/vebinar/poleznoe-leto-osobyj-rebenok/'],
];

foreach ($redirects as $redirect) {
    [$pattern, $target] = $redirect;
    if (preg_match($pattern, $path, $m)) {
        $location = preg_replace_callback('/\$(\d+)/', fn($g) => $m[$g[1]] ?? '', $target);
        if (!empty($redirect[2]) && !empty($_SERVER['QUERY_STRING'])) $location .= '?' . $_SERVER['QUERY_STRING'];
        header("Location: $location", true, 301);
        exit;
    }
}

foreach ($routes as $route) {
    [$pattern, $target, $paramNames] = $route;
    $extra = $route[3] ?? [];
    if (preg_match($pattern, $path, $m)) {
        foreach ($paramNames as $i => $name) {
            $_GET[$name] = $m[$i + 1] ?? '';
        }
        foreach ($extra as $name => $value) {
            $_GET[$name] = $value;
        }
        $_SERVER['SCRIPT_NAME'] = '/' . $target;
        chdir(__DIR__);
        require __DIR__ . '/' . $target;
        return true;
    }
}

http_response_code(404);
require __DIR__ . '/pages/404.php';
