<?php
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/url-helper.php';
require_once __DIR__ . '/../includes/catalog-seo.php';
require_once __DIR__ . '/../includes/breadcrumb-jsonld-helper.php';
require_once __DIR__ . '/../includes/webinar-schema-helper.php';
$checks = 0;
function same($actual, $expected, string $message): void {
    global $checks; $checks++;
    if ($actual !== $expected) throw new RuntimeException($message . ': ' . var_export($actual, true));
}
same(getCourseUrl('primer'), '/kursy/primer/', 'Обычный slug');
same(getCourseUrl('пример'), '/kursy/' . rawurlencode('пример') . '/', 'Кириллица');
same(getCourseUrl('два слова'), '/kursy/' . rawurlencode('два слова') . '/', 'Пробел');
same(getCourseUrl(rawurlencode('пример')), getCourseUrl('пример'), 'Однократное кодирование');
foreach (['', ' x', 'x/y', 'x%2Fy', 'x%252Fy', 'x\\y', "x'y", 'x"y', 'x?y', 'x#y', '<script>', 'encodeURIComponent'] as $bad) same(getCourseUrl($bad, 123), null, 'Невалидный slug');
same(normalizeInternalUrl('/kursy'), '/kursy/', 'Слеш');
same(normalizeInternalUrl('/zhurnal?tag=x#foo'), '/zhurnal/?tag=x#foo', 'Query и hash');
same(normalizeInternalUrl('http://www.fgos.pro/kursy?q=x#foo'), 'https://fgos.pro/kursy/?q=x#foo', 'Host и protocol');
foreach (['/api/test', '/ajax/catalog.php', '/test.pdf', '/test.docx', '/test.css', '/test.js', '/test.xml', '/pages/test.php', 'https://example.com/x', '//example.com/x', 'mailto:test@example.com', 'tel:+123', '#x', '/%22/material-generator//%22'] as $unchanged) same(normalizeInternalUrl($unchanged), $unchanged, 'Исключение');
$html = '<h1 class="x">Название</h1><h1 id="section">Раздел</h1><h2>Подраздел</h2><a href="/kursy?x=1#p">Курс</a><script>var s=\'<a href="/wrong">\';</script>';
$normalized = normalizeContentHtml($html, 'Название');
same(substr_count($normalized, '<h1'), 0, 'Удаление дополнительных H1');
same(str_contains($normalized, '<p class="x material-content-heading">Название</p>'), true, 'Повтор названия');
same(str_contains($normalized, '<h2 id="section"'), true, 'Самостоятельный раздел');
same(str_contains($normalized, '/kursy/?x=1#p'), true, 'Ссылка в контенте');
same(str_contains($normalized, '<a href="/wrong">'), true, 'JS не является ссылкой');
$tableHtml = normalizeContentHtml('<table><tr><td>Данные</td></tr></table>');
same(substr_count($tableHtml, 'class="seo-table-scroll"'), 1, 'Прокручиваемая таблица');
same(normalizeContentHtml($tableHtml), $tableHtml, 'Обёртка таблицы идемпотентна');
for ($i=0;$i<100;$i++) {
    $out=normalizeContentHtml('<h1>Материал '.$i.'</h1><p>Текст &amp; ссылка <a href="/kursy">курсы</a></p><h1>Раздел</h1>', 'Материал '.$i);
    same(substr_count($out, '<h1'), 0, 'Материал '.$i);
    same(str_contains($out, 'Текст &amp; ссылка'), true, 'Сохранность текста '.$i);
}
foreach (['/kursy/','/kursy/povyshenie-kvalifikatsii/','/kursy/perepodgotovka/logopediya/','/kursy/pedagogi/dou/logopediya/', '/olimpiady/pedagogi/matematika/nachalnaya-shkola/', '/publikacii/pedagogi/dou/'] as $base) {
    $r=parseCatalogPath($base.'page/2/');same($r['base'], $base, 'Маршрут');same($r['page'], 2, 'Номер');
}
foreach (['0','-1','01','abc','10000000',[]] as $bad) {
    try { catalogPageNumber($bad); throw new RuntimeException('Принят неверный номер'); }
    catch (InvalidArgumentException $e) { $checks++; }
}
foreach (['/blog/', '/zhurnal/', '/zhurnal/article/', '/zhurnal/pedagogi/dou/'] as $archive) {
    same(archivePageRequest($archive, $archive), ['page' => 1, 'redirect' => null], 'Первая страница архива');
    same(archivePageRequest($archive, $archive . 'page/2/'), ['page' => 2, 'redirect' => null], 'Чистая страница архива');
    same(archivePageRequest($archive, $archive . 'page/1/'), ['page' => 1, 'redirect' => $archive], 'Первая страница без номера');
    same(archivePageRequest($archive, $archive . '?page=3&sort=popular'),
        ['page' => 3, 'redirect' => $archive . 'page/3/?sort=popular'], 'Архив сохраняет сортировку при редиректе');
    same(archivePageRequest($archive, $archive . 'page/2/?page=5'),
        ['page' => 2, 'redirect' => $archive . 'page/2/'], 'Номер страницы из пути имеет приоритет');
}
same(archivePageRequest('/zhurnal/article/', '/zhurnal/?type=article&page=2', ['type']),
    ['page' => 2, 'redirect' => '/zhurnal/article/page/2/'], 'Тип журнала и номер нормализуются одним редиректом');
same(buildSeoUrl('blog', ['page' => 2]), '/blog/page/2/', 'HTML-ссылка на следующую страницу блога');
same(buildSeoUrl('zhurnal', ['type' => 'article', 'page' => 2]), '/zhurnal/article/page/2/', 'HTML-ссылка на страницу по типу журнала');
same(buildSeoUrl('kursy', ['ac' => 'pedagogi', 'at' => 'dou', 'as' => 'vospitatel']), '/kursy/dou/vospitatel/', 'Единая общая подборка воспитателей');
same(buildSeoUrl('kursy', ['program_type' => 'kpk', 'ac' => 'pedagogi', 'at' => 'dou', 'as' => 'vospitatel']),
    '/kursy/povyshenie-kvalifikatsii/pedagogi/dou/vospitatel/', 'Адрес отдельного фильтра КПК сохранён');
$policy=catalogIndexPolicy('konkursy',['ac'=>'pedagogi','as'=>'matematika'],10,false);
same($policy['sitemap'],false,'Спорный фасет вне sitemap');same($policy['canonical'],rtrim(SITE_URL,'/').'/konkursy/','Canonical сохранён');
$fixture = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$fixture->exec("
    CREATE TABLE seo_page_overrides (path TEXT);
    CREATE TABLE courses (id INTEGER, slug TEXT, title TEXT, description TEXT, price REAL, program_type TEXT,
                          hours INTEGER, is_active INTEGER, display_order INTEGER, created_at TEXT);
    CREATE TABLE audience_types (id INTEGER, slug TEXT, is_active INTEGER);
    CREATE TABLE audience_specializations (id INTEGER, slug TEXT, is_active INTEGER);
    CREATE TABLE course_audience_types (course_id INTEGER, audience_type_id INTEGER);
    CREATE TABLE course_specializations (course_id INTEGER, specialization_id INTEGER);
    INSERT INTO courses VALUES
        (1, 'primary', 'Начальные классы', '', 100, 'pp', 500, 1, 0, '2026-01-01'),
        (2, 'math', 'Учитель математики', '', 100, 'pp', 500, 1, 0, '2026-01-01'),
        (3, 'math-kpk', 'Методика математики', '', 100, 'kpk', 18, 1, 0, '2026-01-01');
    INSERT INTO audience_types VALUES (1, 'nachalnaya-shkola', 1);
    INSERT INTO audience_specializations VALUES (1, 'matematika', 1), (2, 'matematika-algebra-geometriya', 1);
    INSERT INTO course_audience_types VALUES (1, 1);
    INSERT INTO course_specializations VALUES (1, 1), (2, 2), (3, 1);
");
foreach (thematicCompetitionLandingPaths() as $path) {
    $options = parseCatalogPath($path)['options'];
    $policy = catalogPolicy($fixture, 'konkursy', $options, 10);
    same($policy['canonical'], rtrim(SITE_URL, '/') . $path, 'Тематическая подборка конкурсов имеет свой canonical');
    same($policy['sitemap'], true, 'Тематическая подборка конкурсов в sitemap');
    same(catalogPolicy($fixture, 'konkursy', $options, 0)['robots'], 'noindex,follow', 'Пустая тематика конкурсов закрыта');
    $scoped = $options + ['ac' => 'pedagogi'];
    same(catalogIndexPolicy('konkursy', $scoped, 10, false)['sitemap'], false, 'Тематика не открывает случайное сочетание фильтров');
}
$mathBase = '/kursy/perepodgotovka/matematika/';
$mathAlias = '/kursy/perepodgotovka/matematika-algebra-geometriya/';
foreach ([$mathBase, $mathAlias] as $path) {
    $options = parseCatalogPath($path)['options'];
    same(array_column((new CatalogListing($fixture, 'kursy', $options))->page(1), 'slug'), ['math'], 'Предметная подборка ПП содержит математика');
    $policy = catalogIndexPolicy('kursy', $options, 1, false);
    same($policy['canonical'], rtrim(SITE_URL, '/') . $mathBase, 'Основной адрес математической подборки');
    same($policy['sitemap'], $path === $mathBase, 'В sitemap только основной математический адрес');
}
$primaryOptions = ['program_type' => 'pp', 'at' => 'nachalnaya-shkola', 'as' => 'matematika'];
same(array_column((new CatalogListing($fixture, 'kursy', $primaryOptions))->page(1), 'slug'), ['primary'], 'Предметный фильтр начальной школы сохраняется');
same(array_column((new CatalogListing($fixture, 'kursy', ['program_type' => 'kpk', 'as' => 'matematika']))->page(1), 'slug'), ['math-kpk'], 'КПК по математике сохраняет исходный фильтр');
foreach (['dou', 'nachalnaya-shkola'] as $level) {
    $policy = catalogIndexPolicy('kursy', ['ac' => 'pedagogi', 'at' => $level], 10, false);
    same($policy['canonical'], rtrim(SITE_URL, '/') . '/kursy/' . $level . '/', 'Основной адрес общего уровня курсов');
    same($policy['sitemap'], false, 'Альтернативный адрес уровня вне sitemap');
}

require_once __DIR__ . '/../classes/Publication.php';
$fixture->exec("
    CREATE TABLE publications (id INTEGER, status TEXT, redirect_to_slug TEXT, publication_type_id INTEGER);
    CREATE TABLE publication_audience_categories (publication_id INTEGER, category_id INTEGER);
    CREATE TABLE publication_audience_types (publication_id INTEGER, audience_type_id INTEGER);
    CREATE TABLE publication_specializations (publication_id INTEGER, specialization_id INTEGER);
    CREATE TABLE publication_tag_relations (publication_id INTEGER, tag_id INTEGER);
    INSERT INTO publications VALUES
        (1, 'published', '', 10), (2, 'published', '', 10), (3, 'draft', '', 10), (4, 'published', 'redirect', 10);
    INSERT INTO publication_audience_categories VALUES (1, 51), (2, 52), (3, 51), (4, 51);
    INSERT INTO publication_audience_types VALUES (1, 60), (2, 61), (3, 62), (4, 63);
    INSERT INTO publication_specializations VALUES (1, 71), (2, 73), (3, 72), (4, 74);
    INSERT INTO publication_tag_relations VALUES (1, 94), (2, 95), (3, 94), (4, 94);
");
$journal = new Publication($fixture);
same((int)$journal->countPublished(['category_id' => 51, 'audience_type_id' => 62]), 0, 'Черновик не наполняет пустой фильтр журнала');
same($journal->getPublishedAudienceFacetIds('audience_type_id', ['category_id' => 51, 'tag_id' => 94]), [60], 'Уровни журнала учитывают публикацию, аудиторию и тег');
same($journal->getPublishedAudienceFacetIds('specialization_id', ['category_id' => 51, 'audience_type_id' => 60]), [71], 'Журнал предлагает только специализации выбранного уровня с публикациями');
$policy=catalogIndexPolicy('vebinary',['status'=>'upcoming'],0,false);
same($policy['robots'],'noindex,follow','Пустые предстоящие');same($policy['sitemap'],false,'Пустые вне sitemap');
same(catalogIndexPolicy('vebinary',['status'=>'upcoming'],1,false)['sitemap'],true,'Непустые предстоящие');
same(catalogIndexPolicy('kursy',['ac'=>'studentam-spo'],10,false)['robots'],'noindex,follow','Ограничение СПО');
same(catalogIndexPolicy('kursy',[],50,false,2)['canonical'],rtrim(SITE_URL,'/').'/kursy/page/2/','Self-canonical страницы 2');
same(catalogIndexPolicy('konkursy',['ac'=>'pedagogi'],50,false,2)['robots'],'noindex,follow','Пагинация не открывает спорный фасет');
$federalHub = '/konkursy/federalnye/';
$federalPreschool = $federalHub . 'pedagogi/dou/';
$federalFacets = $federalHub . 'profmasterstvo/pedagogi/logopediya/dou/';
same(parseCatalogPath($federalHub)['options'], ['organizer' => 'minpros'], 'Федеральный каталог');
same(parseCatalogPath($federalPreschool)['options'], ['organizer' => 'minpros', 'ac' => 'pedagogi', 'at' => 'dou'], 'Федеральный каталог ДОО');
same(parseCatalogPath($federalFacets)['options'], ['organizer' => 'minpros', 'category' => 'professional_mastery', 'ac' => 'pedagogi', 'as' => 'logopediya', 'at' => 'dou'], 'Комбинация федеральных фильтров');
same(parseCatalogPath($federalHub . 'otbor-vospitateley-detskih-sadov/'), null, 'Карточка федерального конкурса вне маршрутов фильтров');
same(parseCatalogPath('/konkursy/pedagogi/pedagogam-4-klass/')['options'], ['ac' => 'pedagogi', 'at' => 'pedagogam-4-klass'], 'Класс педагога относится к уровню');
foreach ([$federalHub, $federalPreschool] as $path) {
    $options = parseCatalogPath($path)['options'];
    $policy = catalogIndexPolicy('konkursy', $options, 4, false);
    same($policy['canonical'], rtrim(SITE_URL, '/') . $path, 'Подборка имеет свой canonical');
    same($policy['sitemap'], true, 'Подборка в sitemap');
    same(catalogIndexPolicy('konkursy', $options, 0, false)['sitemap'], false, 'Пустая подборка вне sitemap');
}
$policy = catalogIndexPolicy('konkursy', parseCatalogPath($federalFacets)['options'], 2, true);
same($policy['robots'], 'noindex,follow', 'Комбинация федеральных фильтров закрыта от индексации');
same($policy['canonical'], rtrim(SITE_URL, '/') . $federalHub, 'Комбинация фильтров ведёт к федеральной подборке');
$portalOptions = ['organizer' => 'portal', 'ac' => 'pedagogi', 'at' => 'dou'];
same(buildSeoUrl('konkursy', $portalOptions), '/konkursy/pedagogi/dou/?organizer=portal', 'Ссылка фильтра конкурсов портала');
$policy = catalogIndexPolicy('konkursy', $portalOptions, 100, true, 2);
same($policy['robots'], 'noindex,follow', 'Фильтр конкурсов портала закрыт от индексации');
same($policy['canonical'], rtrim(SITE_URL, '/') . '/konkursy/pedagogi/dou/page/2/', 'Фильтр портала ссылается на чистый адрес');
$pagination = renderCatalogPagination(['base' => '/konkursy/pedagogi/dou/', 'page' => 1, 'q' => 'игра', 'options' => $portalOptions, 'query' => ['organizer' => 'portal']], 100);
same(str_contains($pagination, 'page/2/?organizer=portal&amp;q=' . rawurlencode('игра') . '#catalog'), true, 'Пагинация сохраняет поиск и организатора');
$crumbs=[['label'=>'Главная','url'=>'/'],['label'=>'Курсы','url'=>'/kursy/'],['label'=>'Программа']];
$ld=buildBreadcrumbJsonLd($crumbs,rtrim(SITE_URL,'/').'/kursy/primer/');
same($ld['itemListElement'][2]['item'],rtrim(SITE_URL,'/').'/kursy/primer/','URL текущей крошки');
same(substr_count(renderBreadcrumbs($crumbs),'<a '),2,'Текущая крошка без ссылки');
$now = new DateTimeImmutable('2026-12-08T12:00:00+03:00');
$webinarUrl = SITE_URL . '/vebinar/seo-test/';
$webinar = ['title' => 'Вебинар', 'scheduled_at' => '2026-12-08 13:15:00', 'status' => 'scheduled',
    'duration_minutes' => 60, 'is_free' => 1, 'short_description' => 'Учебный эфир'];
$schema = buildWebinarJsonLd($webinar, $webinarUrl, SITE_URL . '/image.webp', $now);
same($schema['@type'], 'Event', 'Запланированный эфир — Event');
same($schema['startDate'], '2026-12-08T13:15:00+03:00', 'Дата эфира совпадает с видимым московским временем');
same($schema['endDate'], '2026-12-08T14:15:00+03:00', 'Конец эфира учитывает длительность');
same($schema['offers']['price'], 0, 'Цена участия в бесплатном эфире');
same($schema['location']['url'], $webinarUrl . '#registration-form', 'Виртуальное событие с публичной страницей регистрации');
$live = buildWebinarJsonLd(array_replace($webinar, ['status' => 'live', 'scheduled_at' => '2026-12-08 11:30:00']),
    $webinarUrl, SITE_URL . '/image.webp', $now);
same($live['@type'], 'Event', 'Идущий эфир остаётся событием');
foreach (['completed' => 'Запись вебинара', 'videolecture' => 'Видеолекция'] as $status => $resourceType) {
    $schema = buildWebinarJsonLd(array_replace($webinar, ['status' => $status, 'video_url' => 'https://example.test/gated/recording']),
        $webinarUrl, SITE_URL . '/image.webp', $now);
    same($schema['@type'], 'LearningResource', 'Материал для просмотра размечен как учебный ресурс');
    same($schema['learningResourceType'], $resourceType, 'Тип материала совпадает с форматом');
    same(isset($schema['startDate']), false, 'У записи нет даты предстоящего события');
    same(isset($schema['video']), false, 'Закрытая запись не размечается как публичное видео');
}
$past = buildWebinarJsonLd(array_replace($webinar, ['scheduled_at' => '2026-12-06 09:00:00']), $webinarUrl, SITE_URL . '/image.webp', $now);
same($past['@type'], 'WebPage', 'Просроченная дата запланированного эфира не объявляется событием');
echo "OK: $checks проверок\n";
