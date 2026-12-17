<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

define('SITE_URL', 'https://example.test');
require_once __DIR__ . '/../includes/fgos-guide.php';
require_once __DIR__ . '/../includes/breadcrumb-jsonld-helper.php';

function guideCheck(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$allPages = fgosGuidePages();
$pages = array_filter($allPages, static fn($page) => $page['file'] !== 'school');
$careerPath = '/fgos/kak-stat-vospitatelem/';
guideCheck(array_keys(array_filter($pages, static fn($page) => $page['course'] === 64)) === [$careerPath],
    'Переподготовка нужна только на странице о профессии');
foreach (['title', 'h1', 'description'] as $field) {
    $values = array_filter(array_column($pages, $field));
    guideCheck(count(array_unique($values)) === count($pages), "Нужны разные значения $field");
}
$points = [];
$index = json_decode(file_get_contents(__DIR__ . '/../editorial/source-library/fgos/index.json'), true, 512, JSON_THROW_ON_ERROR);
foreach ($index as $chunk) $points[$chunk['doc'] . ':' . $chunk['point']] = true;
$db = new PDO('sqlite::memory:');
$db->exec('CREATE TABLE courses(id INTEGER PRIMARY KEY, slug TEXT, program_type TEXT, is_active INTEGER, price INTEGER, hours INTEGER, title TEXT)');
$db->exec("INSERT INTO courses VALUES (64, 'pedagog', 'pp', 1, 20000, 620, 'Воспитатель'), (17, 'sreda', 'kpk', 1, 5000, 72, 'Среда'),
    (2, 'arhiv', 'kpk', 0, 1000, 72, 'Архив'), (5, 'ne-tot-tip', 'pp', 1, 5000, 620, 'Другая программа')");
guideCheck(fgosCourse($db, 64)['url'] === '/kursy/pedagog/' && fgosCourse($db, 17)['amount'] === 5000.0, 'Ссылка или цена программы');
foreach ([2, 5, 25] as $courseId) guideCheck(fgosCourse($db, $courseId) === null, "Нельзя показывать курс $courseId");

$refs = $sheets = 0;
$anchors = $links = [];
foreach ($pages as $guidePath => $guide) {
    $url = SITE_URL . $guidePath;
    $crumbs = pageBreadcrumbs($db, $guidePath, $url, 'Резервное имя');
    $items = buildBreadcrumbJsonLd($crumbs, $url)['itemListElement'];
    $urls = array_column($items, 'item');
    guideCheck(count($items) === substr_count($guidePath, '/') && count(array_unique($urls)) === count($items)
        && end($urls) === $url && end($items)['name'] === $guide['label'], "Хлебные крошки $guidePath");

    $offer = fgosCourse($db, $guide['course']);
    ob_start();
    if ($guide['file'] === 'program') require __DIR__ . '/../includes/fgos-content/age-picker.php';
    require __DIR__ . '/../includes/fgos-content/' . $guide['file'] . '.php';
    $body = ob_get_clean();
    preg_match_all('~\bid="([^"]+)"~', $body, $ids);
    guideCheck(count($ids[1]) === count(array_unique($ids[1])), "Повтор якоря $guidePath");
    $anchors[$guidePath] = $ids[1];
    if ($guidePath === $careerPath) {
        guideCheck(!array_diff(['education','without-degree','roles','retraining','choice','print','course'], $ids[1]), 'Разделы о профессии');
        guideCheck(str_contains($body, 'href="/kursy/pedagog/"') && str_contains($body, '620 часов')
            && str_contains($body, FGOS_CAREER_PERMIT) && str_contains($body, '/kursy/povyshenie-kvalifikatsii/vospitatel/'),
            'Программа, её основание и отдельный каталог КПК');
    }
    preg_match_all('~href="(/fgos/[^"]*)"~', $body, $matches);
    array_push($links, ...$matches[1]);
    preg_match_all('~data-point="([\d.]+)" data-doc="(fgos|fop)"~', $body, $matches, PREG_SET_ORDER);
    guideCheck(count($matches) > 0, "Нет источников $guidePath");
    foreach ($matches as [, $point, $doc]) {
        guideCheck(isset($points["$doc:$point"]), "Нет пункта $doc $point для $guidePath");
        $refs++;
    }
    $sheet = isset($guide['tool']);
    guideCheck(substr_count($body, 'id="print"') === (int)$sheet && substr_count($body, 'class="fg-print"') === (int)$sheet,
        "Лист для печати $guidePath");
    $sheets += (int)$sheet;
}
foreach ($links as $href) {
    [$path, $target] = array_pad(explode('#', $href, 2), 2, null);
    guideCheck(isset($allPages[$path]) && (!$target || in_array($target, $anchors[$path] ?? [], true)), "Ссылка $href");
}
$examples = [];
foreach (FGOS_GUIDE_AREAS as $area => $areaLabel) {
    foreach (FGOS_GUIDE_AGES as $age => $ageLabel) {
        $row = $matrix[$area][$age];
        guideCheck(in_array("fop-$area-$age", $anchors['/fgos/fop-do/'], true)
            && !empty($row['task']) && !empty($row['content']) && !empty($row['example']), "$areaLabel, $ageLabel");
        $examples[] = $row['example'];
    }
}
guideCheck($sheets === 5 && count(array_unique($examples)) === 35, 'Количество листов и разных примеров');
guideCheck(in_array($careerPath, $links, true), 'Вход на страницу о профессии');
foreach (['hours = 280', "hours = 620, program_type = 'kpk'", "program_type = 'pp', is_active = 0"] as $change) {
    $db->exec("UPDATE courses SET $change WHERE id = 64");
    $offer = fgosCourse($db, 64);
    ob_start();
    require __DIR__ . '/../includes/fgos-content/career.php';
    $body = ob_get_clean();
    guideCheck($offer === null && !str_contains($body, '#course') && !str_contains($body, 'data-course')
        && str_contains($body, 'id="print"'), 'Справочник без неподходящей программы');
}
echo 'Справочник — ' . count($pages) . " страниц, 35 примеров, $sheets листов, ссылок на пункты проверено $refs.\n";
