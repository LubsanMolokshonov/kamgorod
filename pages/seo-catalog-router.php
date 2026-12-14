<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/catalog-seo.php';
try {
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    $route = parseCatalogPath($path);
    if (!$route && preg_match('~^/konkursy/federalnye/([a-z0-9-]+)/?$~D', $path, $matches)) {
        $federalSlug = $matches[1];
        require __DIR__ . '/federal-competition-detail.php';
        return;
    }
    if (!$route || !in_array($route['section'], ['konkursy', 'vebinary'], true)) catalogNotFound();
    if ($route['section'] === 'konkursy' && isFederalCompetitionCatalog($route['options'])) {
        // В новых ЧПУ фасеты задаёт путь. Параметры поиска остаются в query string.
        unset($_GET['category'], $_GET['cc'], $_GET['ac'], $_GET['at'], $_GET['as']);
    }
    foreach ($route['options'] as $key => $value) $_GET[$key] = $value;
    if (str_contains($path, '/page/')) $_GET['page'] = $route['page'];
    if ($route['section'] === 'konkursy') require __DIR__ . '/../competitions.php';
    else require __DIR__ . '/webinars.php';
} catch (InvalidArgumentException $e) { catalogNotFound(); }
