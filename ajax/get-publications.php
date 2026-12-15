<?php
/**
 * Get Publications API
 * Returns publications list in JSON format
 */

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/Publication.php';
require_once __DIR__ . '/../classes/PublicationTag.php';
require_once __DIR__ . '/../classes/PublicationType.php';
require_once __DIR__ . '/../includes/url-helper.php';

$publicationObj = new Publication($db);
$tagObj = new PublicationTag($db);
$typeObj = new PublicationType($db);

// Get parameters
$tagId = intval($_GET['tag_id'] ?? 0);
$typeId = intval($_GET['type_id'] ?? 0);
$search = $_GET['q'] ?? '';
$sort = $_GET['sort'] ?? 'date';
$page = max(1, intval($_GET['page'] ?? 1));
$limit = min(50, max(1, intval($_GET['limit'] ?? 12)));
$offset = ($page - 1) * $limit;

// Build filters
$filters = ['sort' => $sort];
if ($tagId) $filters['tag_id'] = $tagId;
if ($typeId) $filters['type_id'] = $typeId;

try {
    // Get publications
    if ($search) {
        $publications = $publicationObj->search($search, $filters, $limit, $offset);
        $total = count($publicationObj->search($search, $filters, 1000, 0));
    } else {
        $publications = $publicationObj->getPublished($limit, $offset, $filters);
        $total = $publicationObj->countPublished($filters);
    }

    // Из p.* и t.* отдаём только публичные данные карточки. Оригиналы,
    // сведения о файлах и служебные поля проверки остаются на сервере.
    $cardFields = array_flip([
        'id', 'slug', 'source', 'title', 'annotation', 'cover_image_url', 'published_at',
        'type_name', 'type_slug', 'publication_type_id', 'author_name', 'views_count',
        'rating_count', 'rating_avg',
    ]);
    $tagFields = array_flip(['id', 'name', 'slug', 'tag_type']);
    foreach ($publications as &$pub) {
        $pub = array_intersect_key($pub, $cardFields);
        $pub['cover_image_url'] = getPublicationCoverUrl($pub);
        $pub['tags'] = array_map(
            static fn(array $tag): array => array_intersect_key($tag, $tagFields),
            $publicationObj->getTags($pub['id'])
        );
        $pub['url'] = getPublicationUrl($pub) ?? '/zhurnal/';

        // Format date
        if ($pub['published_at']) {
            $date = new DateTime($pub['published_at']);
            $pub['formatted_date'] = $date->format('d.m.Y');
        }
    }
    unset($pub);

    echo json_encode([
        'success' => true,
        'data' => $publications,
        'pagination' => [
            'page' => $page,
            'limit' => $limit,
            'total' => $total,
            'total_pages' => ceil($total / $limit)
        ]
    ], JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    error_log("Get publications error: " . $e->getMessage());
    echo json_encode([
        'success' => false,
        'message' => 'Ошибка получения публикаций'
    ]);
}
