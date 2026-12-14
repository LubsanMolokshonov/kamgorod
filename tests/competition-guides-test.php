<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

// Запуск с --facts также проверяет отказ от индексации до полной классификации.
define('COMPETITION_CATALOG_FACTS_ENABLED', in_array('--facts', $argv, true));
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/catalog-seo.php';
require_once __DIR__ . '/../includes/competition-presentation.php';

$check = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE seo_page_overrides(path TEXT)');
$pdo->exec('CREATE TABLE competitions(id INTEGER PRIMARY KEY, category TEXT, is_active INTEGER, redirect_to_slug TEXT)');
$pdo->exec('CREATE TABLE competition_catalog_facts(competition_id INTEGER PRIMARY KEY, work_type TEXT)');
$expected = ['metodika' => 2, 'vneurochnaya' => 1, 'proekty' => 2, 'tvorchestvo' => 2];
$guides = array_filter(seoCatalogArchive()['landings'], static fn($copy) => !empty($copy['guide']));
$check(count($guides) === count($expected), 'Неожиданное число тематических страниц');
$headings = [];
foreach ($expected as $slug => $examples) {
    $path = '/konkursy/' . $slug . '/';
    $route = parseCatalogPath($path);
    $options = $route['options'];
    $check($route['base'] === $path, 'Обратное построение адреса ' . $path);
    $pdo->prepare('INSERT INTO competitions(category, is_active) VALUES (?,1)')->execute([$options['category']]);
    $copy = seoCatalogArchiveLanding($path);
    $headings[] = $copy['h1'];
    $check($copy['hero'] && $copy['description'] && $copy['title'], 'Нет вводной или метаданных ' . $path);
    if (CatalogListing::usesCompetitionFacts()) {
        $check(!catalogPolicy($pdo, 'konkursy', $options, 1)['sitemap'], 'Нет классификации ' . $path);
    }
    $pdo->exec('INSERT INTO competition_catalog_facts SELECT id,category FROM competitions WHERE id NOT IN (SELECT competition_id FROM competition_catalog_facts)');
    $actual = catalogPolicy($pdo, 'konkursy', $options);
    $check($actual['sitemap'] && $actual['robots'] === 'index,follow'
        && $actual['canonical'] === rtrim(SITE_URL, '/') . $path, 'Самостоятельный адрес ' . $path);
    $empty = catalogPolicy($pdo, 'konkursy', $options, 0);
    $check(!$empty['sitemap'] && $empty['robots'] === 'noindex,follow', 'Пустая подборка ' . $path);
    $check(!catalogPolicy($pdo, 'konkursy', $options, 55, 2)['sitemap'], 'Лишняя страница в sitemap ' . $path);
    $guide = $copy['guide'];
    $guide['advice'] .= '<script>123</script>';
    ob_start();
    renderCompetitionGuide($guide);
    $html = ob_get_clean();
    $check(!str_contains($html, '<script>') && str_contains($html, '&lt;script&gt;'), 'Не экранирован текст');
    $check(substr_count($html, '<th scope="row">') >= 2 && substr_count($html, '<th scope="col">') === 2, 'Таблица ' . $path);
    $check(count($guide['examples']) === $examples, 'Число примеров ' . $path);
    foreach ($guide['examples'] as $example) {
        $check(str_contains($html, 'href="/konkursy/' . $example['slug'] . '/"'), 'Ссылка на пример ' . $path);
    }
}
$check(count(array_unique($headings)) === 4, 'Повторяющийся H1');
$check(!seoCatalogArchiveLanding('/konkursy/metodika/pedagogi/'), 'Добавлена вложенная подборка');
$check((bool)seoCatalogArchiveLanding('/konkursy/pedagogi/rabota-s-ovz/'), 'Потеряна специализация');
echo 'OK: 4 подборки (' . (CatalogListing::usesCompetitionFacts() ? 'с классификацией' : 'основной режим') . ").\n";
