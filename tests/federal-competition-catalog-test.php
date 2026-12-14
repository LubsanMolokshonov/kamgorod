<?php
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

define('COMPETITION_CATALOG_FACTS_ENABLED', false);
require_once __DIR__ . '/../classes/CatalogListing.php';
require_once __DIR__ . '/../includes/catalog-cards.php';
require_once __DIR__ . '/../includes/catalog-seo.php';

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->sqliteCreateFunction('CONCAT_WS', static fn($separator, ...$values) => implode($separator, $values));
$db->sqliteCreateFunction('LOWER', 'mb_strtolower', 1);
$db->sqliteCreateFunction('JSON_CONTAINS', static fn($data, $value) => (int)in_array(json_decode($value), json_decode($data, true), true), 2);
$db->sqliteCreateFunction('JSON_LENGTH', static fn($data) => count(json_decode($data, true)), 1);
$db->exec("CREATE TABLE competitions (
    id INTEGER PRIMARY KEY, slug TEXT, title TEXT, description TEXT, category TEXT, price INTEGER,
    is_active INTEGER, redirect_to_slug TEXT, display_order INTEGER, created_at TEXT
);
CREATE TABLE audience_categories (id INTEGER, slug TEXT, is_active INTEGER);
CREATE TABLE audience_types (id INTEGER, slug TEXT, is_active INTEGER, category_id INTEGER);
CREATE TABLE audience_specializations (id INTEGER, slug TEXT, is_active INTEGER, audience_type_id INTEGER);
CREATE TABLE competition_audience_categories (competition_id INTEGER, category_id INTEGER);
CREATE TABLE competition_audience_types (competition_id INTEGER, audience_type_id INTEGER);
CREATE TABLE competition_catalog_facts (competition_id INTEGER, participant_roles TEXT);
INSERT INTO audience_categories VALUES (1, 'pedagogi', 1), (2, 'doshkolnikam', 1);
INSERT INTO audience_types VALUES (1, 'dou', 1, 1), (2, 'nachalnaya-shkola', 1, 1);
INSERT INTO audience_specializations VALUES (1, 'vospitatelnaya-rabota', 1, 2);");
$insert = $db->prepare("INSERT INTO competitions VALUES (?, ?, ?, '', 'methodology', ?, ?, ?, ?, '2026-01-01')");
for ($id = 1; $id <= 60; ++$id) {
    $insert->execute([$id, 'portal-' . $id, 'Конкурс портала ' . $id, $id === 1 ? 149 : 199, 1, null, $id]);
}
$insert->execute([61, 'inactive', 'Неактивный конкурс', 0, 0, null, 0]);
$insert->execute([62, 'obsolete', 'Переадресованный конкурс', 0, 1, 'portal-1', 0]);
$db->exec('INSERT INTO competition_audience_categories VALUES (1, 1), (2, 2);
INSERT INTO competition_audience_types VALUES (1, 1);');

$check = static function (bool $valid, string $message): void {
    if (!$valid) throw new RuntimeException($message);
};
$slugs = array_keys(federalCompetitions());
$catalog = static fn(array $options = [], string $q = '') => CatalogListing::competitionCatalog($db, $options, $q);
$merged = array_merge(array_map(static fn($id) => 'portal-' . $id, range(1, 12)), $slugs,
    array_map(static fn($id) => 'portal-' . $id, range(13, 60)));
$all = $catalog();
$check(count($slugs) === 8 && $all->count() === 68 && $all->portalCompetitionCount() === 60, 'Неверный общий счётчик');
$check(array_column($all->all(), 'slug') === $merged, 'Полная выдача нарушает порядок');
$check(array_column($all->page(1), 'slug') === array_slice($merged, 0, 50), 'Первая страница отличается от полной выдачи');
$check(array_column($all->page(2), 'slug') === array_slice($merged, 50), 'На следующей странице потерялись или повторились карточки');
foreach ([11, 12, 13, 19, 20, 49, 67, 75] as $offset) {
    $check(array_column($all->slice(3, $offset), 'slug') === array_slice($merged, $offset, 3), 'Неверный срез: ' . $offset);
}
$check($all->minimumCompetitionPrice() === 149.0, 'Цена включает справочные конкурсы');
$check($catalog(['organizer' => 'portal'])->count() === 60, 'В выдачу портала попали справочные конкурсы');
$check((new CatalogListing($db, 'konkursy'))->count() === 60, 'Справочные карточки попали в товарную выборку');
$federal = $catalog(['organizer' => 'minpros']);
$check(array_column($federal->page(1), 'slug') === $slugs && $federal->minimumCompetitionPrice() === 0.0, 'Неверная выдача Минпросвещения');
$check($catalog(['category' => 'professional_mastery'])->count() === 8, 'Категория профмастерства потеряла федеральные карточки');
$check($catalog(['category' => 'methodology'])->count() === 60, 'Штатная категория содержит федеральные карточки');
$check(!$catalog(['organizer' => 'portal', 'category' => 'professional_mastery'])->hasResults(), 'Профмастерство попало в платную выдачу');
$check($catalog(['ac' => 'doshkolnikam'])->count() === 1, 'Детская выдача включает конкурсы педагогов');
$check($catalog(['ac' => 'pedagogi', 'at' => 'dou'])->count() === 6, 'Неверный общий счётчик ДОО');
$check($catalog(['organizer' => 'minpros', 'ac' => 'pedagogi', 'at' => 'dou'])->count() === 5, 'Неверный федеральный счётчик ДОО');
$check($catalog(['organizer' => 'minpros', 'ac' => 'pedagogi', 'at' => 'nachalnaya-shkola'])->count() === 6, 'Неверный федеральный счётчик начальной школы');
$check($catalog(['organizer' => 'minpros', 'ac' => 'pedagogi', 'at' => 'dou', 'as' => 'logopediya'])->count() === 1, 'Неверное пересечение ДОО и логопедии');
$federalPair = ['ac' => 'pedagogi', 'at' => 'dou', 'as' => 'vospitatelnaya-rabota'];
$check(catalogOptionsExist($db, $federalPair, true), 'Подтверждённая федеральная связка отсутствует в фильтрах');
$check(!catalogOptionsExist($db, $federalPair + ['organizer' => 'portal'], true), 'Федеральная связка попала в товарный фильтр');
$search = $catalog([], '«ВОСПИТАТЕЛЬ ГОДА РОССИИ»');
$check($search->count() === 1 && $search->page(1)[0]['slug'] === 'otbor-vospitateley-detskih-sadov', 'Поиск по официальному названию не нашёл справочную карточку');
$check($search->page(1)[0]['title'] === 'Федеральный отбор для воспитателей детских садов', 'Результат поиска потерял описательный заголовок');
$check(!$catalog(['organizer' => 'portal'], 'Воспитатель года')->hasResults(), 'Поиск по порталу вернул федеральную карточку');
$check(!$catalog([], '«—»')->hasResults(), 'Запрос из знаков препинания вернул федеральные карточки');
$check($catalog([], 'конкурс портала 60')->page(1)[0]['id'] === 60, 'Поиск по собственным конкурсам ограничен первой страницей');
$html = renderCatalogCards('konkursy', $federal->page(1));
$check(substr_count($html, 'data-federal-competition=') === 8 && !str_contains($html, 'data-product-id') && !str_contains($html, '₽'), 'Федеральные карточки размечены как платные товары');
$check(str_contains($html, 'Подробнее') && str_contains($html, '/konkursy/federalnye/otbor-vospitateley-detskih-sadov/'), 'Карточка не ведёт на справочную страницу');
foreach (federalCompetitions() as $row) {
    $check(federalCompetitionMatches($row, [], $row['official_title']), 'Поиск по официальному названию потерял карточку: ' . $row['slug']);
    $check(!str_contains($html, $row['official_title']), 'Официальное название вынесено в витрину: ' . $row['slug']);
}

echo "PASS: объединение, порядок, пагинация, пересечения фильтров, поиск и разметка федеральных конкурсов\n";
