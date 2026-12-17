<?php
declare(strict_types=1);

if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/../scripts/lib/editorial-materials.php';
require_once __DIR__ . '/../classes/renderers/DocxRenderer.php';
require_once __DIR__ . '/../classes/renderers/PdfRenderer.php';

$checks = 0;
$check = static function (bool $ok, string $what) use (&$checks): void {
    if (!$ok) throw new RuntimeException($what);
    ++$checks;
};

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec(<<<'SQL'
CREATE TABLE materials (
    id INTEGER PRIMARY KEY, slug TEXT UNIQUE, user_id, funnel_session_id, title, description, content, material_type_id,
    file_path, file_original_name, file_size, file_format, preview_image_url, is_generated INTEGER, ai_model_used, ai_prompt,
    ai_params_json, ai_output_json, program_compliance, token_cost INTEGER, is_unlocked INTEGER, unlock_token_cost, meta_title,
    meta_description, status, published_at
);
CREATE TABLE material_types (id INTEGER PRIMARY KEY, slug, name, output_format, is_active);
CREATE TABLE audience_categories (id INTEGER PRIMARY KEY, slug, is_active);
CREATE TABLE audience_types (id INTEGER PRIMARY KEY, category_id, slug, is_active);
CREATE TABLE material_tags (id INTEGER PRIMARY KEY, slug TEXT UNIQUE, name, is_active INTEGER DEFAULT 0, tag_type);
CREATE TABLE material_tag_relations (material_id, tag_id INTEGER);
CREATE TABLE material_audience_categories (material_id, category_id);
CREATE TABLE material_audience_types (material_id, audience_type_id INTEGER);
INSERT INTO material_types VALUES (1,'tehkarta-uroka','Технологическая карта','docx',1),
 (2,'konspekt-uroka','Конспект','docx',1), (3,'rabochiy-list','Рабочий лист','pdf',1);
INSERT INTO audience_categories VALUES (1,'pedagogi',1);
INSERT INTO audience_types VALUES (10,1,'dou',1), (11,1,'nachalnaya-shkola',1);
INSERT INTO material_tags VALUES (42,'math','Математика',1,'subject');
SQL);

$packages = editorialMaterialPackages();
$check(count($packages) === 6, 'Ожидалось шесть разработок');
$last = array_key_last($packages);
$pdo->prepare("INSERT INTO materials(slug,user_id,status) VALUES (?,7,'published')")->execute([$last]);
$conflict = false;
try {
    importEditorialMaterials($pdo, $packages);
} catch (RuntimeException $e) {
    $conflict = str_contains($e->getMessage(), 'Конфликт существующей записи');
}
$check($conflict && !$pdo->inTransaction(), 'Чужой материал должен останавливать импорт');
$check((int)$pdo->query('SELECT COUNT(*) FROM materials')->fetchColumn() === 1, 'Неполный откат материалов');
$check((int)$pdo->query('SELECT COUNT(*) FROM material_tags')->fetchColumn() === 1, 'Неполный откат тегов');
$pdo->exec('DELETE FROM materials');
importEditorialMaterials($pdo, $packages);
$check((int)$pdo->query("SELECT COUNT(*) FROM materials WHERE user_id IS NULL AND status='review' AND published_at IS NULL
    AND token_cost=0 AND is_generated=0 AND is_unlocked=1")->fetchColumn() === 6, 'Нужны бесплатные редакционные материалы на модерации');
$catalog = new Material($pdo);
$check(!$catalog->getPublished(), 'До публикации выдача должна быть пустой');
$pdo->exec("UPDATE materials SET status='archived' WHERE id=1");
importEditorialMaterials($pdo, $packages);
$check((int)$pdo->query('SELECT COUNT(*) FROM materials')->fetchColumn() === 6, 'Дубли материалов');
$check($pdo->query('SELECT status FROM materials WHERE id=1')->fetchColumn() === 'archived', 'Перезаписан статус модерации');
$check((int)$pdo->query("SELECT COUNT(*) FROM material_tags WHERE is_active=1 AND tag_type='subject'")->fetchColumn() === 5, 'Дубли или ошибки предметных тегов');
$check((int)$pdo->query("SELECT COUNT(*) FROM material_tag_relations WHERE tag_id=42")->fetchColumn() === 2, 'Прежний тег должен использоваться повторно');
$check((int)$pdo->query("SELECT COUNT(*) FROM material_audience_types WHERE audience_type_id=10")->fetchColumn() === 3, 'Проверьте распределение по аудиториям');

$work = sys_get_temp_dir() . '/material-render-' . bin2hex(random_bytes(6));
$html = new MaterialHtmlRenderer();
$formats = [];
foreach ($packages as $slug => $package) {
    $row = $catalog->getBySlug($slug);
    $body = json_decode($row['ai_output_json'], true, 16, JSON_THROW_ON_ERROR);
    $params = json_decode($row['ai_params_json'], true, 16, JSON_THROW_ON_ERROR);
    $src = $params['editorial']['sources'][0];
    $check($body['_sourceName'] === $params['editorial']['source_titles'][$src], "Подпись источника $slug");
    $check(str_contains($row['content'], $body['intro']) && str_contains($row['content'], $body['_sourceName']), "HTML $slug");
    $formats[] = $row['file_format'];
    if ($row['file_format'] === 'pdf') {
        $row['content'] = $html->renderWorksheet($body);
        [$guide, $worksheet] = explode('class="md-part md-part-student"', $row['content']);
        $check(str_contains($guide, 'Ключи и ответы') && !str_contains($worksheet, 'md-answerkey'), "Ключи $slug");
        $check(str_contains($worksheet, $body['tasks'][0]['instruction']), "Задания $slug");
        $check(str_contains($worksheet, 'Фамилия, имя') === !$body['_preschool'], "Поля для класса $slug");
        $bytes = (new PdfRenderer())->renderPageStyle($row, [$body['_preschool'] ? 'ФОП ДО' : 'ФОП НОО']);
        $check(str_starts_with($bytes, '%PDF-') && preg_match_all('~/Type\s*/Page\b~', $bytes) === 2, "Две страницы PDF $slug");
    } else {
        $minutes = array_sum(array_column($body['stages'], 'duration_min'));
        $check(str_contains($body['intro'], "$minutes минут"), "Хронометраж $slug");
        $result = (new DocxRenderer($work))->render($body, $row['title'], $slug);
        $zip = new ZipArchive();
        try {
            $check($zip->open($result['file_abs']) === true, "Контейнер DOCX $slug");
            $xml = $zip->getFromName('word/document.xml');
            $zip->close();
            $dom = new DOMDocument();
            $check($dom->loadXML($xml, LIBXML_NONET) && str_contains($dom->textContent, $body['title'])
                && str_contains($dom->textContent, $body['_sourceName']), "Содержимое DOCX $slug");
            $check((str_contains($xml, '<w:tbl>')) === ($package['type'] === 'tehkarta-uroka'), "Таблица этапов $slug");
        } finally {
            unlink($result['file_abs']);
            for ($dir = dirname($result['file_abs']); str_starts_with($dir, $work); $dir = dirname($dir)) {
                if (!rmdir($dir)) break;
            }
        }
    }
}
$check(array_count_values($formats) == ['docx' => 4, 'pdf' => 2], 'Ожидались четыре DOCX и два PDF');
echo "Проверок выполнено: $checks. SQLite в памяти, DOCX и PDF.\n";
