<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/../includes/professions/data.php';

function professionCheck(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function professionTexts(array $entry, array $fields, string $where): void
{
    foreach ($fields as $field) {
        professionCheck(is_string($entry[$field] ?? null) && trim($entry[$field]) !== '', "Нет текста $field ($where)");
    }
}

$guide = professionGuide();
$profiles = $guide['profiles'];
$routes = $guide['routes'];
professionCheck(count($profiles) === 42 && count($guide['groups']) === 7 && count($routes) === 10,
    'Ожидаются 42 карточки, 7 направлений и 10 маршрутов');
foreach ($guide['sources'] as $key => $source) {
    professionTexts($source, ['label', 'url'], "документ $key");
    $url = $source['url'];
    professionCheck(filter_var($url, FILTER_VALIDATE_URL) && parse_url($url, PHP_URL_SCHEME) === 'https'
        && !empty(parse_url($url, PHP_URL_PATH)), "Некорректная ссылка на документ $key");
}

$anchors = [];
foreach (array_merge($profiles, $routes) as $entry) {
    $slug = $entry['slug'] ?? '';
    professionCheck(preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug) && !isset($anchors[$slug]),
        "Неверный или повторный якорь $slug");
    $anchors[$slug] = true;
    professionCheck(!empty($entry['sources']), "Не указаны источники для $slug");
    foreach ($entry['sources'] as $key) {
        professionCheck(isset($guide['sources'][$key]), "Отсутствует документ $key для $slug");
    }
}

$byId = array_column($profiles, null, 'id');
professionCheck(count($byId) === count($profiles), 'Повторяется ID переподготовки');
professionCheck(!array_diff(array_keys($guide['groups']), array_column($profiles, 'group')), 'Направление без профессий');
$types = professionCourseTypes($profiles);
$texts = [];
foreach ($profiles as $profile) {
    $id = $profile['id'];
    professionTexts($profile, ['name','work','education','transition','skill','question'], $profile['slug']);
    foreach (['work','skill'] as $field) {
        $text = preg_replace('/\s+/u', ' ', trim($profile[$field]));
        professionCheck(!isset($texts[$text]), "Повтор текста $field в карточке $id");
        $texts[$text] = true;
    }
    professionCheck(isset($guide['groups'][$profile['group']]), "Нет направления для $id");
    foreach (['ages','paths'] as $filter) {
        professionCheck(!empty($profile[$filter]) && !array_diff($profile[$filter], array_keys($guide[$filter])),
            "Ошибочный фильтр $filter для $id");
    }
    professionCheck(is_int($id) && $id > 0 && ($types[$id] ?? null) === 'pp', "Неверная переподготовка $id");
    $kpk = $profile['kpk'];
    professionCheck($kpk && $kpk === array_unique($kpk), "Нет КПК или есть повтор в карточке $id");
    foreach ($kpk as $course) {
        professionCheck(is_int($course) && $course > 0 && ($types[$course] ?? null) === 'kpk', "Неверный КПК $course у $id");
    }
}

foreach ($routes as $route) {
    $slug = $route['slug'];
    professionTexts($route, ['title','summary','question'], $slug);
    professionCheck(!empty($route['steps']) && !empty($route['profiles']), "Нет шагов или профессий у $slug");
    foreach ($route['steps'] as $step) professionTexts($step, ['title','text'], $slug);
    $related = [];
    foreach ($route['profiles'] as $id) {
        professionCheck(isset($byId[$id]), "Нет карточки $id для маршрута $slug");
        $related[] = $byId[$id];
    }
    $allowed = professionCourseTypes($related);
    $seen = [];
    foreach ($route['offers'] as $offer) {
        $id = $offer['id'];
        professionTexts($offer, ['why'], "предложение $id в $slug");
        professionCheck(isset($allowed[$id]) && !isset($seen[$id]), "Посторонний или повторный курс $id в $slug");
        $seen[$id] = $allowed[$id];
    }
    professionCheck(!array_diff(['pp', 'kpk'], $seen), "Нужны и переподготовка, и повышение квалификации в $slug");
}

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
professionCheck(professionCourses($db, [], 'A', 0) === [], 'Пустой список не должен обращаться к таблице');
$db->exec('CREATE TABLE courses(id INTEGER PRIMARY KEY, title TEXT, slug TEXT, hours INTEGER,
    price INTEGER, program_type TEXT, is_active INTEGER)');
$db->exec("INSERT INTO courses VALUES
    (1, ' Первая\n  программа ', 'pedagog', 520, 20000, 'pp', 1),
    (2, 'Методика', 'metodika', 72, 3002, 'kpk', 1),
    (3, 'Архив', 'archive', 36, 1000, 'kpk', 0),
    (4, 'Сменил тип', 'changed', 36, 1000, 'kpk', 1),
    (5, 'Сломанная ссылка', '../other', 520, 20000, 'pp', 1),
    (6, 'Не выбран', 'other', 72, 1000, 'kpk', 1),
    (8, '  ', 'blank', 72, 1000, 'kpk', 1),
    (9, 'Ноль часов', 'no-hours', 0, 1000, 'kpk', 1),
    (10, 'Отрицательная цена', 'negative', 72, -1, 'kpk', 1),
    (11, 'Бесплатный курс', 'free', 72, 0, 'kpk', 1),
    (12, 'Без цены', 'unknown', 72, NULL, 'kpk', 1)");
$wanted = [1=>'pp', 2=>'kpk', 3=>'kpk', 4=>'pp', 5=>'pp', 7=>'pp', 8=>'kpk', 9=>'kpk', 10=>'kpk', 11=>'kpk', 12=>'kpk'];
// Для ID=5 getCourseUrl штатно записывает предупреждение о некорректном slug.
$offers = professionCourses($db, $wanted, 'A', 0);
professionCheck(count($offers) === 3 && isset($offers[1], $offers[2], $offers[11]) && $offers[11]['amount'] === 0.0,
    'Состав доступных курсов, включая бесплатный');
professionCheck($offers[1]['url'] === '/kursy/pedagog/' && $offers[1]['title'] === 'Первая · программа'
    && $offers[1]['amount'] === 20000.0 && $offers[2]['amount'] === 3002.0, 'Ссылка, название и базовые цены');
$wanted = [1=>'pp', 2=>'kpk'];
$offers = professionCourses($db, $wanted, 'B', 0);
professionCheck($offers[1]['amount'] === 10000.0 && $offers[2]['amount'] === 1501.0, 'Вариант цены B');
$offers = professionCourses($db, $wanted, 'B', 15);
professionCheck($offers[1]['amount'] === 8500.0 && $offers[2]['amount'] === 1275.85, 'Скидка подписки после A/B');
define('COURSE_FIXED_DISCOUNT_PP', 30);
define('COURSE_FIXED_DISCOUNT_KPK', 50);
$offers = professionCourses($db, $wanted, 'D', 0);
professionCheck($offers[1]['amount'] === 14000.0 && $offers[2]['amount'] === 1501.0, 'Скидки по типу программы');
$db->exec("UPDATE courses SET slug = 'novaya-programma', price = 24000, hours = 620 WHERE id = 1");
$db->exec('UPDATE courses SET is_active = 0 WHERE id = 2');
$offers = professionCourses($db, $wanted, 'A', 0);
professionCheck(array_keys($offers) === [1] && $offers[1]['url'] === '/kursy/novaya-programma/'
    && $offers[1]['amount'] === 24000.0 && (int)$offers[1]['hours'] === 620, 'Изменения каталога должны быть видны сразу');

echo 'Проверены 42 карточки, 7 направлений, 10 маршрутов и ' . count($types) . " программ. Проверка цен и ссылок пройдена.\n";
