<?php
/**
 * Dynamic Sitemap Generator
 * Generates sitemap.xml with all public URLs
 * Route: /sitemap.xml → sitemap.php (via .htaccess)
 */

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/catalog-seo.php';
require_once __DIR__ . '/includes/federal-competitions.php';
require_once __DIR__ . '/includes/blog-editorial.php';
require_once __DIR__ . '/includes/url-helper.php';
require_once __DIR__ . '/classes/Publication.php';
require_once __DIR__ . '/classes/NewsFeed.php';
require_once __DIR__ . '/includes/fgos-guide.php';

header('Content-Type: application/xml; charset=UTF-8');

$baseUrl = rtrim(SITE_URL, '/');
$rootDir = __DIR__;

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">

<?php
function sitemapUrl($loc, $priority = '0.5', $changefreq = 'monthly', $lastmod = null, ?string $publishedAt = null, ?string $verifiedUpdate = null) {
    global $db;
    static $seen = [], $contentDates = null;
    if ($contentDates === null) {
        $contentDates = [];
        try {
            foreach ($db->query('SELECT path,editorial_json FROM seo_page_overrides WHERE editorial_json IS NOT NULL') as $page) {
                $date = json_decode($page['editorial_json'], true)['content_updated_at'] ?? null;
                if ($date) $contentDates[$page['path']] = $date;
            }
        } catch (PDOException $e) { if ($e->getCode() !== '42S02') throw $e; }
    }
    if (isset($seen[$loc])) return;
    $seen[$loc] = true;
    $path = parse_url($loc, PHP_URL_PATH);
    $publicationRule = publicationSeoRegistry()['pages'][$path] ?? [];
    if (isset($publicationRule['redirect']) || in_array($publicationRule['action'] ?? '', ['CANONICAL_ALIAS', 'HIDE_PENDING_ORIGINAL'], true)) return;
    if ($path === '/kursy/pedagogi/dou/vospitatel/') return;
    $landings = json_decode(file_get_contents(__DIR__ . '/includes/seo-landing-data.json'), true);
    $specialLanding = isset($landings[$path]) && $path !== '/kursy/povyshenie-kvalifikatsii/nachalnaya-shkola/';
    if ($specialLanding && str_starts_with($path, '/konkursy/')) {
        $override = seoPageData($db, $path);
        if (empty($override['index_catalog']) || !competitionClassificationReady($db, ['ac'=>'pedagogi']) || (new CatalogListing($db,'konkursy',['ac'=>'pedagogi']))->count() === 0) return;
    }
    if ($specialLanding && str_starts_with($path, '/kursy/') && (new CatalogListing($db,'kursy',['ac'=>'pedagogi','program_type'=>'kpk']))->count() === 0) return;
    $route = $specialLanding ? null : parseCatalogPath($path);
    if ($route && (!catalogOptionsExist($db, $route['options']) || !catalogPolicy($db, $route['section'], $route['options'])['sitemap'])) return;
    echo "    <url>\n";
    echo "        <loc>" . htmlspecialchars($loc) . "</loc>\n";
    // Технический updated_at не доказывает содержательное изменение.
    $lastmod = seoEditorialDate($contentDates[$path] ?? fgosGuidePages()[$path]['updated'] ?? null, $publishedAt);
    if (!$lastmod && $verifiedUpdate) $lastmod = seoEditorialDate($verifiedUpdate, $publishedAt);
    if ($lastmod) {
        echo "        <lastmod>" . $lastmod . "</lastmod>\n";
    }
    echo "        <changefreq>{$changefreq}</changefreq>\n";
    echo "        <priority>{$priority}</priority>\n";
    echo "    </url>\n";
}

function fileLastmod($absPath) {
    // mtime меняется при checkout/deploy и не доказывает изменение содержания.
    return null;
}

foreach (array_keys(fgosGuidePages()) as $guidePath) {
    sitemapUrl($baseUrl . $guidePath);
}
foreach (array_keys(seoCatalogArchive()['landings']) as $archivePath) {
    sitemapUrl($baseUrl . $archivePath, '0.6', 'weekly');
}
foreach (seoCatalogArchive()['journal_empty'] as $archivePath => $unused) {
    [, $category, $type, $specialization] = explode('/', trim($archivePath, '/'));
    $filters = [];
    foreach ([
        'category_id' => ['audience_categories', $category],
        'audience_type_id' => ['audience_types', $type],
        'specialization_id' => ['audience_specializations', $specialization],
    ] as $key => [$table, $slug]) {
        $statement = $db->prepare("SELECT id FROM $table WHERE slug = ? AND is_active = 1");
        $statement->execute([$slug]);
        $id = $statement->fetchColumn();
        if ($id === false) continue 2;
        $filters[$key] = (int)$id;
    }
    if ((new Publication($db))->countPublished($filters) > 0) {
        sitemapUrl($baseUrl . $archivePath, '0.6', 'weekly');
    }
}
$primaryPublication = $db->prepare("SELECT published_at FROM publications WHERE id = ? AND slug = ? AND status = 'published'");
foreach (publicationSeoRegistry()['pages'] as $archivePath => $rule) {
    if (($rule['action'] ?? '') !== 'PRIMARY') continue;
    $primaryPublication->execute([$rule['id'], basename($archivePath)]);
    $primaryDate = $primaryPublication->fetchColumn();
    if ($primaryDate !== false) sitemapUrl($baseUrl . $archivePath, '0.7', 'monthly', null, $primaryDate ?? '');
}

// Префетч MAX(updated_at) по основным таблицам — для каталогов и главной
function fetchMax(PDO $db, $sql) {
    $row = $db->query($sql)->fetch(PDO::FETCH_ASSOC);
    return $row['m'] ?? null;
}
$maxCompetitions = fetchMax($db, "SELECT MAX(updated_at) AS m FROM competitions WHERE is_active = 1");
$maxOlympiads    = fetchMax($db, "SELECT MAX(updated_at) AS m FROM olympiads WHERE is_active = 1");
$maxWebinars     = fetchMax($db, "SELECT MAX(updated_at) AS m FROM webinars WHERE is_active = 1 AND status IN ('scheduled','completed','videolecture')");
$maxCourses      = fetchMax($db, "SELECT MAX(updated_at) AS m FROM courses WHERE is_active = 1");
$maxPublications = fetchMax($db, "SELECT MAX(updated_at) AS m FROM publications WHERE status = 'published'");
$maxMaterials    = fetchMax($db, "SELECT MAX(updated_at) AS m FROM materials WHERE status = 'published'");

$maxWebUpcoming  = fetchMax($db, "SELECT MAX(updated_at) AS m FROM webinars WHERE is_active = 1 AND status IN ('scheduled','live')");
$maxWebRecord    = fetchMax($db, "SELECT MAX(updated_at) AS m FROM webinars WHERE is_active = 1 AND status = 'completed'");
$maxWebVideo     = fetchMax($db, "SELECT MAX(updated_at) AS m FROM webinars WHERE is_active = 1 AND status = 'videolecture'");

$maxCoursesKPK   = fetchMax($db, "SELECT MAX(updated_at) AS m FROM courses WHERE is_active = 1 AND program_type = 'kpk'");
$maxCoursesPP    = fetchMax($db, "SELECT MAX(updated_at) AS m FROM courses WHERE is_active = 1 AND program_type = 'pp'");

// Самая свежая дата по любой сущности — для главной
$siteWideLastmod = max(
    strtotime($maxCompetitions ?: '1970-01-01'),
    strtotime($maxOlympiads    ?: '1970-01-01'),
    strtotime($maxWebinars     ?: '1970-01-01'),
    strtotime($maxCourses      ?: '1970-01-01'),
    strtotime($maxPublications ?: '1970-01-01'),
    strtotime($maxMaterials    ?: '1970-01-01')
);

// ========================================
// 1. СТАТИЧЕСКИЕ СТРАНИЦЫ
// ========================================

// Главная (priority 0.9 по рекомендации SEO; Google priority всё равно игнорирует)
sitemapUrl($baseUrl . '/', '0.9', 'daily', $siteWideLastmod ?: fileLastmod($rootDir . '/index.php'));

// Листинги (changefreq weekly — реально обновляются при добавлении сущности, не каждый день)
sitemapUrl($baseUrl . '/konkursy/', '0.9', 'weekly', $maxCompetitions);
foreach (federalCompetitionLandingPaths() as $path) {
    sitemapUrl($baseUrl . $path, '0.8', 'weekly');
}
sitemapUrl($baseUrl . '/olimpiady/', '0.9', 'weekly', $maxOlympiads);
sitemapUrl($baseUrl . '/olimpiady/pedagogi/', '0.8', 'weekly', $maxOlympiads);
sitemapUrl($baseUrl . '/vebinary/', '0.9', 'weekly', $maxWebinars);
sitemapUrl($baseUrl . '/zhurnal/', '0.9', 'weekly', $maxPublications);
$maxBlog = $db->query("SELECT MAX(updated_at) FROM publications WHERE status = 'published' AND source = 'blog' AND noindex = 0 AND (redirect_to_slug IS NULL OR redirect_to_slug = '') AND indexable_at IS NOT NULL AND indexable_at <= DATE_ADD(UTC_TIMESTAMP(), INTERVAL 3 HOUR)")->fetchColumn();
sitemapUrl($baseUrl . '/blog/', '0.9', 'weekly', $maxBlog ?: fileLastmod($rootDir . '/pages/blog.php'));
sitemapUrl($baseUrl . '/publikacii/', '0.9', 'weekly', $maxPublications);
sitemapUrl($baseUrl . '/professii/', '0.8', 'weekly');
sitemapUrl($baseUrl . '/materialy/', '0.8', 'monthly', fileLastmod($rootDir . '/pages/materials-landing.php'));
require_once __DIR__ . '/includes/fop-do/tools.php';
foreach (FOP_TOOLS as $slug => $tool) {
    sitemapUrl($baseUrl . fopPath($slug), '0.7', 'monthly');
}
sitemapUrl($baseUrl . '/materialy/katalog/', '0.9', 'weekly', $maxMaterials);

// Посадочные с полным содержимым и редакционно подтверждённые каталоги.
foreach (array_keys(json_decode(file_get_contents(__DIR__ . '/includes/seo-landing-data.json'),true)) as $path) sitemapUrl($baseUrl.$path,'0.8','weekly');
try {
    foreach ($db->query("SELECT path FROM seo_page_overrides WHERE index_catalog=1 AND intro_text IS NOT NULL AND intro_text<>''") as $row) {
        $route = parseCatalogPath($row['path']);
        if ($route) sitemapUrl($baseUrl.$row['path'],'0.7','weekly');
    }
} catch(PDOException $e) { if($e->getCode()!=='42S02') throw $e; }

// Категории конкурсов — lastmod от таблицы competitions
foreach (competitionRegistry()['categories'] as $path=>$entry) {
    if (in_array('ADD_SITEMAP', $entry['actions'], true)) sitemapUrl($baseUrl . $path, '0.7', 'weekly');
}
foreach (thematicCompetitionLandingPaths() as $path) {
    sitemapUrl($baseUrl . $path, '0.8', 'weekly', $maxCompetitions);
}

// Статусы вебинаров — точный lastmod по статусу
sitemapUrl($baseUrl . '/vebinary/predstoyashchie/', '0.8', 'weekly', $maxWebUpcoming);
sitemapUrl($baseUrl . '/vebinary/zapisi/', '0.8', 'weekly', $maxWebRecord);
sitemapUrl($baseUrl . '/vebinary/videolektsii/', '0.8', 'weekly', $maxWebVideo);

// Аудиторные лендинги — все через pages/audience.php
$audienceLastmod = fileLastmod($rootDir . '/pages/audience.php');
foreach (['dou', 'nachalnaya-shkola', 'srednyaya-starshaya-shkola', 'spo'] as $aud) {
    if (!(new Database($db))->queryOne('SELECT id FROM audience_types WHERE slug = ? AND is_active = 1', [$aud])) continue;
    sitemapUrl($baseUrl . '/' . $aud . '/', '0.7', 'weekly', $audienceLastmod);
}

// Сведения об организации — lastmod от соответствующего PHP-файла
$svedMap = [
    'svedeniya'                                  => 'pages/svedeniya/index.php',
    'svedeniya/osnovnye-svedeniya'               => 'pages/svedeniya/osnovnye-svedeniya.php',
    'svedeniya/struktura-i-organy-upravleniya'   => 'pages/svedeniya/struktura.php',
    'svedeniya/dokumenty'                        => 'pages/svedeniya/dokumenty.php',
    'svedeniya/obrazovanie'                      => 'pages/svedeniya/obrazovanie.php',
    'svedeniya/obrazovatelnye-standarty'         => 'pages/svedeniya/obrazovatelnye-standarty.php',
    'svedeniya/rukovodstvo'                      => 'pages/svedeniya/rukovodstvo.php',
    'svedeniya/materialno-tehnicheskoe-obespechenie' => 'pages/svedeniya/materialno-tehnicheskoe-obespechenie.php',
    'svedeniya/stipendii'                        => 'pages/svedeniya/stipendii.php',
    'svedeniya/platnye-obrazovatelnye-uslugi'    => 'pages/svedeniya/platnye-uslugi.php',
    'svedeniya/fin-hoz-deyatelnost'              => 'pages/svedeniya/fin-hoz-deyatelnost.php',
    'svedeniya/vakantnye-mesta'                  => 'pages/svedeniya/vakantnye-mesta.php',
    'svedeniya/mezhdunarodnoe-sotrudnichestvo'   => 'pages/svedeniya/mezhdunarodnoe-sotrudnichestvo.php',
    'svedeniya/dostupnaya-sreda'                 => 'pages/svedeniya/dostupnaya-sreda.php',
];
foreach ($svedMap as $urlPath => $file) {
    sitemapUrl($baseUrl . '/' . $urlPath . '/', '0.5', 'yearly', fileLastmod($rootDir . '/' . $file));
}

// Служебные страницы
sitemapUrl($baseUrl . '/redakciya/', '0.6', 'monthly');
sitemapUrl($baseUrl . '/o-portale/', '0.6', 'monthly', fileLastmod($rootDir . '/pages/about.php'));
sitemapUrl($baseUrl . '/polzovatelskoe-soglashenie/', '0.3', 'yearly', fileLastmod($rootDir . '/pages/terms.php'));
sitemapUrl($baseUrl . '/politika-konfidencialnosti/', '0.3', 'yearly', fileLastmod($rootDir . '/pages/privacy.php'));

// SEO-кластеры: /konkursy|olimpiady|vebinary/{ac}/{as}/ — по предметам/специализациям
// Новый порядок: ac → as (специализация). Генерируем только пары, где есть продукты.
$audienceProductMap = [
    'konkursy' => [
        'junction_specs' => 'competition_specializations',
        'junction_cat'   => 'competition_audience_categories',
        'product_table'  => 'competitions',
        'product_col'    => 'competition_id',
        'product_where'  => 'is_active = 1',
    ],
    'olimpiady' => [
        'junction_specs' => 'olympiad_specializations',
        'junction_cat'   => 'olympiad_audience_categories',
        'product_table'  => 'olympiads',
        'product_col'    => 'olympiad_id',
        'product_where'  => 'is_active = 1',
    ],
    'vebinary' => [
        'junction_specs' => 'webinar_specializations',
        'junction_cat'   => 'webinar_audience_categories',
        'product_table'  => 'webinars',
        'product_col'    => 'webinar_id',
        'product_where'  => 'is_active = 1',
    ],
];
foreach ($audienceProductMap as $section => $cfg) {
    $sql = "SELECT DISTINCT ac.slug AS cat_slug, s.slug AS spec_slug, MAX(p.updated_at) AS lastmod
            FROM {$cfg['product_table']} p
            JOIN {$cfg['junction_specs']} jps ON p.id = jps.{$cfg['product_col']}
            JOIN audience_specializations s ON jps.specialization_id = s.id
            JOIN {$cfg['junction_cat']} jpc ON p.id = jpc.{$cfg['product_col']}
            JOIN audience_categories ac ON jpc.category_id = ac.id
            WHERE p.{$cfg['product_where']} AND s.is_active = 1 AND ac.is_active = 1
            GROUP BY ac.slug, s.slug";
    try {
        $stmt = $db->query($sql);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            sitemapUrl(
                $baseUrl . '/' . $section . '/' . $row['cat_slug'] . '/' . $row['spec_slug'] . '/',
                '0.6',
                'weekly',
                $row['lastmod']
            );
        }
    } catch (Exception $e) {
        // Не блокируем sitemap при отсутствии junction-таблиц на старых средах
    }
}

// ========================================
// 2. КОНКУРСЫ
// ========================================

$stmt = $db->query("SELECT slug, updated_at FROM competitions WHERE is_active = 1 AND (redirect_to_slug IS NULL OR redirect_to_slug = '') ORDER BY display_order, created_at DESC");
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    sitemapUrl($baseUrl . '/konkursy/' . $row['slug'] . '/', '0.7', 'monthly', $row['updated_at']);
}
foreach (array_keys(federalCompetitions()) as $slug) {
    sitemapUrl($baseUrl . federalCompetitionUrl($slug), '0.7', 'monthly');
}

// ========================================
// 3. ОЛИМПИАДЫ
// ========================================

$stmt = $db->query("SELECT slug, updated_at FROM olympiads WHERE is_active = 1 ORDER BY display_order, created_at DESC");
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    sitemapUrl($baseUrl . '/olimpiady/' . $row['slug'] . '/', '0.7', 'monthly', $row['updated_at']);
}

// ========================================
// 4. ВЕБИНАРЫ
// ========================================

$stmt = $db->query("SELECT slug, updated_at FROM webinars WHERE is_active = 1 AND status IN ('scheduled', 'completed', 'videolecture') ORDER BY scheduled_at DESC");
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    sitemapUrl($baseUrl . '/vebinar/' . $row['slug'] . '/', '0.7', 'monthly', $row['updated_at']);
}

// ========================================
// 5. КУРСЫ
// ========================================

sitemapUrl($baseUrl . '/kursy/', '0.9', 'weekly', $maxCourses);
sitemapUrl($baseUrl . '/kursy/povyshenie-kvalifikatsii/', '0.8', 'weekly', $maxCoursesKPK);
sitemapUrl($baseUrl . '/kursy/perepodgotovka/', '0.8', 'weekly', $maxCoursesPP);
sitemapUrl($baseUrl . '/kursy/perepodgotovka/matematika/', '0.6', 'weekly');

// Аудиторные страницы курсов.
// «pedagogi» намеренно исключена: срез для педагогов дублирует корень (/kursy/)
// и типовые страницы по H1/description — эти URL каноникалятся на родителя (см. courses.php).
$courseAudienceSlugs = ['doshkolnikam', 'shkolnikam', 'studentam-spo'];
foreach ($courseAudienceSlugs as $acSlug) {
    sitemapUrl($baseUrl . '/kursy/' . $acSlug . '/', '0.7', 'weekly', $maxCourses);
    sitemapUrl($baseUrl . '/kursy/povyshenie-kvalifikatsii/' . $acSlug . '/', '0.6', 'weekly', $maxCoursesKPK);
    sitemapUrl($baseUrl . '/kursy/perepodgotovka/' . $acSlug . '/', '0.6', 'weekly', $maxCoursesPP);
}

// Аудиторные страницы 2-го уровня — только с реальными курсами
$stmt = $db->query("
    SELECT DISTINCT ac.slug AS cat_slug, at2.slug AS type_slug, MAX(c.updated_at) AS lastmod
    FROM audience_categories ac
    JOIN audience_types at2 ON at2.category_id = ac.id
    JOIN course_audience_types cat ON cat.audience_type_id = at2.id
    JOIN courses c ON c.id = cat.course_id AND c.is_active = 1
    WHERE ac.is_active = 1 AND at2.is_active = 1
    GROUP BY ac.slug, at2.slug
");
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    sitemapUrl($baseUrl . '/kursy/' . $row['cat_slug'] . '/' . $row['type_slug'] . '/', '0.6', 'weekly', $row['lastmod']);
}

// Уровень × тип программы: только существующие непустые комбинации.
sitemapUrl($baseUrl . '/kursy/dou/vospitatel/', '0.7', 'weekly', $maxCourses);
foreach ($db->query("SELECT DISTINCT at2.slug, c.program_type FROM audience_types at2 JOIN course_audience_types ca ON ca.audience_type_id=at2.id JOIN courses c ON c.id=ca.course_id WHERE at2.is_active=1 AND c.is_active=1") as $row) {
    if(!in_array($row['slug'],['dou','nachalnaya-shkola','srednyaya-starshaya-shkola','spo','dopolnitelnoe-obrazovanie'],true)) continue;
    sitemapUrl($baseUrl.buildSeoUrl('kursy',['at'=>$row['slug']]),'0.6','weekly');
    sitemapUrl($baseUrl.buildSeoUrl('kursy',['at'=>$row['slug'],'program_type'=>$row['program_type']]),'0.6','weekly');
}

// Специализация (предмет) × тип программы — /kursy/{тип}/{spec}/ (правило .htaccess «ct+as»).
// Только пары, где есть активные курсы. Исключаем слаги, совпадающие с enum
// категории/уровня аудитории — для них в роутинге приоритет у правил ac/at, а не «специализация».
$reservedCourseSlugs = [
    'pedagogi', 'doshkolnikam', 'shkolnikam', 'studentam-spo',
    'dou', 'nachalnaya-shkola', 'srednyaya-starshaya-shkola', 'spo', 'dopolnitelnoe-obrazovanie',
];
$courseTypeSlugMap = ['kpk' => 'povyshenie-kvalifikatsii', 'pp' => 'perepodgotovka'];
try {
    $stmt = $db->query("
        SELECT c.program_type AS pt, s.slug AS spec_slug, MAX(c.updated_at) AS lastmod
        FROM courses c
        JOIN course_specializations cs ON cs.course_id = c.id
        JOIN audience_specializations s ON s.id = cs.specialization_id
        WHERE c.is_active = 1 AND s.is_active = 1 AND c.program_type IN ('kpk', 'pp')
        GROUP BY c.program_type, s.slug
    ");
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $typeSlug = $courseTypeSlugMap[$row['pt']] ?? null;
        if (!$typeSlug || in_array($row['spec_slug'], $reservedCourseSlugs, true)) {
            continue;
        }
        sitemapUrl($baseUrl . '/kursy/' . $typeSlug . '/' . $row['spec_slug'] . '/', '0.6', 'weekly', $row['lastmod']);
    }
} catch (Exception $e) {
    // Не блокируем sitemap при отсутствии junction-таблиц на старых средах
}

// Отдельные курсы
$stmt = $db->query("SELECT slug, updated_at FROM courses WHERE is_active = 1 ORDER BY display_order, created_at DESC");
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    sitemapUrl($baseUrl . '/kursy/' . $row['slug'] . '/', '0.7', 'monthly', $row['updated_at']);
}

// ========================================
// 6. ПУБЛИКАЦИИ
// ========================================

$stmt = $db->query("SELECT slug, published_at FROM publications WHERE status = 'published' AND (redirect_to_slug IS NULL OR redirect_to_slug = '') AND source IN ('upload', 'generator') AND noindex = 0 AND indexable_at IS NOT NULL AND indexable_at <= DATE_ADD(UTC_TIMESTAMP(), INTERVAL 3 HOUR) ORDER BY published_at DESC");
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    sitemapUrl($baseUrl . '/publikaciya/' . $row['slug'] . '/', '0.7', 'monthly', null, $row['published_at'] ?? '');
}

// Статьи блога — отдельный префикс /blog/, не /publikaciya/
$stmt = $db->query("SELECT slug, published_at, SHA2(content, 256) AS body_hash FROM publications WHERE status = 'published' AND (redirect_to_slug IS NULL OR redirect_to_slug = '') AND source = 'blog' AND noindex = 0 AND indexable_at IS NOT NULL AND indexable_at <= DATE_ADD(UTC_TIMESTAMP(), INTERVAL 3 HOUR) ORDER BY published_at DESC");
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $note = blogVerifiedNotes($row['slug'], $row['body_hash'] ?? '');
    sitemapUrl($baseUrl . '/blog/' . $row['slug'] . '/', '0.7', 'weekly', null, $row['published_at'] ?? '', $note['updated'] ?? null);
}

// У новостей есть собственная дата содержательной правки с точностью до секунды.
try {
    echo NewsFeed::archive($db, $baseUrl);
} catch (PDOException $e) {
    // Старая схема до миграции новостей не должна блокировать основную карту.
    if ($e->getCode() !== '42S02') throw $e;
}

// ========================================
// 7. МАТЕРИАЛЫ ФОП (ИИ-генератор)
// ========================================

// Посадочные каталога по типу материала — только типы с опубликованными материалами
try {
    $stmt = $db->query("
        SELECT mt.slug, MAX(m.updated_at) AS lastmod
        FROM material_types mt
        JOIN materials m ON m.material_type_id = mt.id AND m.status = 'published'
        GROUP BY mt.slug
    ");
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        sitemapUrl($baseUrl . '/materialy/katalog/tip/' . $row['slug'] . '/', '0.7', 'weekly', $row['lastmod']);
    }
} catch (Exception $e) {
    // Не блокируем sitemap при отсутствии таблиц на старых средах
}

// Аудиторные посадочные каталога (1-й уровень) — только с материалами
try {
    $stmt = $db->query("
        SELECT ac.slug, MAX(m.updated_at) AS lastmod
        FROM materials m
        JOIN material_audience_categories mac ON mac.material_id = m.id
        JOIN audience_categories ac ON ac.id = mac.category_id
        WHERE m.status = 'published' AND ac.is_active = 1
        GROUP BY ac.slug
    ");
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        sitemapUrl($baseUrl . '/materialy/katalog/' . $row['slug'] . '/', '0.6', 'weekly', $row['lastmod']);
    }
} catch (Exception $e) {
}

// Аудиторные посадочные 2-го уровня ({ac}/{at}/) — только с материалами
try {
    $stmt = $db->query("
        SELECT ac.slug AS cat_slug, at2.slug AS type_slug, MAX(m.updated_at) AS lastmod
        FROM materials m
        JOIN material_audience_types mat2 ON mat2.material_id = m.id
        JOIN audience_types at2 ON at2.id = mat2.audience_type_id
        JOIN audience_categories ac ON ac.id = at2.category_id
        WHERE m.status = 'published' AND at2.is_active = 1 AND ac.is_active = 1
        GROUP BY ac.slug, at2.slug
    ");
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        sitemapUrl($baseUrl . '/materialy/katalog/' . $row['cat_slug'] . '/' . $row['type_slug'] . '/', '0.5', 'weekly', $row['lastmod']);
    }
} catch (Exception $e) {
}

// Страницы ИИ-генератора и адаптера
$generatorLastmod = fileLastmod($rootDir . '/pages/material-generator-form.php');
sitemapUrl($baseUrl . '/material-generator/', '0.7', 'monthly', fileLastmod($rootDir . '/pages/material-generator.php'));
try {
    $stmt = $db->query("SELECT slug FROM material_types ORDER BY id");
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        sitemapUrl($baseUrl . '/material-generator/' . $row['slug'] . '/', '0.6', 'monthly', $generatorLastmod);
    }
} catch (Exception $e) {
}
sitemapUrl($baseUrl . '/material-adapter/', '0.6', 'monthly', fileLastmod($rootDir . '/pages/material-adapter.php'));

// Детальные страницы материалов
$stmt = $db->query("SELECT slug, published_at FROM materials WHERE status = 'published' ORDER BY published_at DESC");
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    sitemapUrl($baseUrl . '/material/' . $row['slug'] . '/', '0.7', 'monthly', null, $row['published_at'] ?? '');
}
?>
</urlset>
