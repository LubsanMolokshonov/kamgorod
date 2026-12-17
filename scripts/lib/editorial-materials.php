<?php
declare(strict_types=1);

if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/../../classes/Database.php';
require_once __DIR__ . '/../../classes/Material.php';
require_once __DIR__ . '/../../classes/renderers/MaterialHtmlRenderer.php';

/** Упаковка для существующего каталога. Никаких запросов к сервисам генерации. */
function editorialMaterialPackages(): array
{
    $tags = [
        'Математика' => 'matematika', 'Русский язык' => 'russkiy-yazyk',
        'Литературное чтение' => 'literaturnoe-chtenie', 'Развитие речи' => 'razvitie-rechi',
        'Познавательное развитие' => 'poznavatelnoe-razvitie',
    ];
    $renderer = new MaterialHtmlRenderer();
    $packages = [];
    foreach (glob(__DIR__ . '/../../editorial/materials/*.json') as $path) {
        $slug = basename($path, '.json');
        $item = json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
        $body = $item['body'] ?? [];
        $source = $item['source'] ?? [];
        $subject = $item['subject'] ?? '';
        $stage = match ($item['class'] ?? '') {
            'Старшая группа', 'Подготовительная группа' => 'dou',
            '2 класс', '3 класс' => 'nachalnaya-shkola',
            default => throw new InvalidArgumentException("Проверьте аудиторию $slug"),
        };
        $format = match ($item['type'] ?? '') {
            'rabochiy-list' => 'pdf',
            'tehkarta-uroka', 'konspekt-uroka' => 'docx',
            default => throw new InvalidArgumentException("Проверьте тип $slug"),
        };
        if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug)
            || !isset($tags[$subject]) || empty($item['description']) || empty($source['title'])
            || !filter_var($source['url'] ?? '', FILTER_VALIDATE_URL) || !str_starts_with($source['url'], 'https://')
            || empty($body['title']) || empty($body['intro']) || empty($body['instructions']) || empty($body['criteria'])
            || ($format === 'docx' && (empty($body['goal']) || empty($body['stages']) || empty($body['equipment'])))
            || ($format === 'pdf' && (empty($body['tasks']) || empty($body['answer_key'])
                || array_column($body['tasks'], 'number') !== array_column($body['answer_key'], 'number')))) {
            throw new InvalidArgumentException("Неполная разработка $slug");
        }
        $body['_preschool'] = $stage === 'dou';
        $body['_sourceName'] = $source['title'];
        $params = [
            'subject' => $subject, 'class' => $item['class'],
            'editorial' => [
                'author_name' => 'Редакция ФГОС-практикума', 'author_type' => 'Organization',
                'author_url' => '/redakciya/', 'sources' => [$source['url']],
                'source_titles' => [$source['url'] => $source['title']],
            ],
        ];
        $packages[$slug] = [
            'type' => $item['type'], 'stage' => $stage, 'tag' => $tags[$subject],
            'record' => [
                'title' => $body['title'], 'slug' => $slug, 'description' => $item['description'],
                'content' => $renderer->render($body), 'file_format' => $format,
                'ai_params' => $params, 'ai_output' => $body,
                'program_compliance' => $stage === 'dou' ? 'fop_do' : 'fop_noo',
                'meta_title' => $body['title'] . ' (' . strtoupper($format) . ')',
                'meta_description' => $item['description'],
                'is_generated' => 0, 'is_unlocked' => 1, 'token_cost' => 0, 'status' => 'review',
            ],
        ];
    }
    if (!$packages) throw new RuntimeException('Каталог редакционных разработок пуст');
    return $packages;
}

/** Добавляет только новые материалы. Чужой slug или несовпадение останавливают весь пакет. */
function importEditorialMaterials(PDO $pdo, array $packages): array
{
    $db = new Database($pdo);
    $materials = new Material($pdo);
    $results = [];
    $pdo->beginTransaction();
    try {
        foreach ($packages as $slug => $package) {
            $data = $package['record'];
            $type = $db->queryOne('SELECT id, output_format FROM material_types WHERE slug=? AND is_active=1', [$package['type']]);
            $audience = $db->queryOne(
                "SELECT t.id, t.category_id FROM audience_types t JOIN audience_categories c ON c.id=t.category_id
                 WHERE t.slug=? AND c.slug='pedagogi' AND c.is_active=1 AND t.is_active=1", [$package['stage']]
            );
            if (!$audience || !$type || $type['output_format'] !== $data['file_format']) {
                throw new RuntimeException("Проверьте активную аудиторию, тип и формат для $slug");
            }
            $data['material_type_id'] = (int)$type['id'];
            $existing = $materials->getBySlug($slug);
            if ($existing) {
                if ($existing['user_id'] !== null || $existing['funnel_session_id'] !== null
                    || (int)$existing['is_generated'] || !(int)$existing['is_unlocked'] || (int)$existing['token_cost']
                    || (int)$existing['material_type_id'] !== $data['material_type_id']
                    || $existing['title'] !== $data['title'] || $existing['description'] !== $data['description']
                    || $existing['content'] !== $data['content'] || $existing['file_format'] !== $data['file_format']
                    || json_decode((string)$existing['ai_output_json'], true) != $data['ai_output']
                    || json_decode((string)$existing['ai_params_json'], true) != $data['ai_params']) {
                    throw new RuntimeException("Конфликт существующей записи $slug");
                }
                $results[$slug] = 'уже в каталоге, статус сохранён';
                continue;
            }

            $subject = $data['ai_params']['subject'];
            $tag = $db->queryOne('SELECT id, name, is_active FROM material_tags WHERE slug=?', [$package['tag']]);
            if ($tag && (!$tag['is_active'] || $tag['name'] !== $subject)) {
                throw new RuntimeException("Проверьте тег для $slug");
            }
            if (!$tag) {
                $tag = $db->queryOne('SELECT id FROM material_tags WHERE name=? AND is_active=1 ORDER BY id LIMIT 1', [$subject]);
            }
            $tagId = $tag['id'] ?? $db->insert('material_tags', [
                'slug' => $package['tag'], 'name' => $subject, 'tag_type' => 'subject', 'is_active' => 1,
            ]);
            $id = $materials->create($data);
            $db->insert('material_tag_relations', ['material_id' => $id, 'tag_id' => $tagId]);
            $db->insert('material_audience_categories', ['material_id' => $id, 'category_id' => $audience['category_id']]);
            $db->insert('material_audience_types', ['material_id' => $id, 'audience_type_id' => $audience['id']]);
            $results[$slug] = 'добавлен на модерацию';
        }
        $pdo->commit();
        return $results;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
