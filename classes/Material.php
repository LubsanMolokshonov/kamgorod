<?php

require_once __DIR__ . '/../includes/school-grade.php';

/**
 * Material — каталог учебных материалов ФОП.
 *
 * Скелет по образцу Publication.php: CRUD, листинг с фильтрами по 3-уровневой
 * аудитории (category_id / audience_type_id / specialization_id), тегам и
 * программе (program_compliance). ИИ-генерация подключается в MaterialGenerator.
 */

class Material
{
    private $db;

    public function __construct($pdo)
    {
        $this->db = new Database($pdo);
    }

    public static function downloadFormat(array $material, mixed $structuredContent): string
    {
        $format = strtolower((string)($material['type_format'] ?? $material['file_format'] ?? 'pdf'));
        if (in_array($format, ['docx', 'pptx'], true) && is_array($structuredContent) && $structuredContent !== []) {
            return $format;
        }
        return 'pdf';
    }

    /** @return array{title:string,description:string,grade:?string} */
    public static function buildMetadata(array $material, array $tags, string $format, string $brand): array
    {
        $plainText = static function (string $text): string {
            return trim(preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'))) ?? '');
        };
        $params = json_decode((string)($material['ai_params_json'] ?? ''), true);
        $grade = schoolGradeLabel($params['class'] ?? null);
        $type = $plainText((string)($material['type_name'] ?? '')) ?: 'Учебный материал';
        $topic = $plainText((string)(($material['meta_title'] ?? '') ?: $material['title']));
        $lowerTopic = mb_strtolower($topic);
        $labels = [];
        foreach ([$type, $grade] as $label) {
            if ($label !== null && !str_contains($lowerTopic, mb_strtolower($label))) {
                $labels[] = $label;
            }
        }
        $prefix = $labels === [] ? '' : implode(', ', $labels) . ' — ';
        $suffix = ' | ' . $brand;
        $available = max(40, 100 - mb_strlen($prefix . $suffix));
        if (mb_strlen($topic) > $available) {
            $excerpt = mb_substr($topic, 0, $available - 1);
            $end = mb_strrpos($excerpt, ' ');
            $topic = rtrim($end === false ? $excerpt : mb_substr($excerpt, 0, $end), ' ,;:') . '…';
        }

        $subjects = [];
        foreach ($tags as $tag) {
            if (($tag['tag_type'] ?? '') === 'subject' && !empty($tag['name'])) {
                $subjects[] = $plainText((string)$tag['name']);
            }
        }
        $subject = is_string($params['subject'] ?? null) ? $plainText($params['subject']) : '';
        $subject = $subject !== '' ? $subject : implode(', ', array_unique($subjects));
        $description = $type . ($grade === null ? '' : ', ' . $grade) . '. ';
        $description .= 'Формат файла — ' . strtoupper($format) . '.';
        if ($subject !== '') {
            $description .= ' Предмет: ' . $subject . '.';
        }
        $summary = $plainText((string)(($material['meta_description'] ?? '') ?: ($material['description'] ?? '')));
        if ($summary !== '') {
            $description .= ' ' . $summary;
        }
        if (mb_strlen($description) > 200) {
            $description = rtrim(mb_substr($description, 0, 199), ' ,;:') . '…';
        }
        return ['title' => $prefix . $topic . $suffix, 'description' => $description, 'grade' => $grade];
    }

    public function create(array $data): int
    {
        return $this->db->insert('materials', [
            'user_id' => $data['user_id'] ?? null,
            'funnel_session_id' => $data['funnel_session_id'] ?? null,
            'title' => $data['title'],
            'description' => $data['description'] ?? '',
            'content' => $data['content'] ?? '',
            'material_type_id' => $data['material_type_id'] ?? null,
            'file_path' => $data['file_path'] ?? null,
            'file_original_name' => $data['file_original_name'] ?? null,
            'file_size' => $data['file_size'] ?? null,
            'file_format' => $data['file_format'] ?? null,
            'preview_image_url' => $data['preview_image_url'] ?? null,
            'is_generated' => !empty($data['is_generated']) ? 1 : 0,
            'ai_model_used' => $data['ai_model_used'] ?? null,
            'ai_prompt' => $data['ai_prompt'] ?? null,
            'ai_params_json' => isset($data['ai_params']) ? json_encode($data['ai_params'], JSON_UNESCAPED_UNICODE) : null,
            'ai_output_json' => isset($data['ai_output']) ? json_encode($data['ai_output'], JSON_UNESCAPED_UNICODE) : null,
            'program_compliance' => $data['program_compliance'] ?? null,
            'token_cost' => $data['token_cost'] ?? 0,
            'is_unlocked' => array_key_exists('is_unlocked', $data) ? (int)(bool)$data['is_unlocked'] : 1,
            'unlock_token_cost' => $data['unlock_token_cost'] ?? 0,
            'slug' => $data['slug'] ?? $this->generateSlug($data['title']),
            'meta_title' => $data['meta_title'] ?? null,
            'meta_description' => $data['meta_description'] ?? null,
            'status' => $data['status'] ?? 'draft',
            'published_at' => ($data['status'] ?? 'draft') === 'published' ? date('Y-m-d H:i:s') : null,
        ]);
    }

    public function update(int $id, array $data): int
    {
        $allowed = [
            'title', 'description', 'content', 'material_type_id',
            'file_path', 'file_original_name', 'file_size', 'file_format', 'preview_image_url',
            'is_generated', 'ai_model_used', 'ai_prompt',
            'program_compliance', 'token_cost', 'is_unlocked', 'unlock_token_cost',
            'funnel_session_id',
            'slug', 'meta_title', 'meta_description',
            'status', 'moderation_comment', 'published_at',
        ];
        $update = [];
        foreach ($allowed as $f) {
            if (array_key_exists($f, $data)) {
                $update[$f] = $data[$f];
            }
        }
        if (isset($data['ai_params'])) {
            $update['ai_params_json'] = json_encode($data['ai_params'], JSON_UNESCAPED_UNICODE);
        }
        if (empty($update)) {
            return 0;
        }
        return $this->db->update('materials', $update, 'id = ?', [$id]);
    }

    public function delete(int $id): int
    {
        return $this->db->delete('materials', 'id = ?', [$id]);
    }

    public function getById(int $id): ?array
    {
        $row = $this->db->queryOne(
            "SELECT m.*, mt.name AS type_name, mt.slug AS type_slug, mt.output_format AS type_format
             FROM materials m
             LEFT JOIN material_types mt ON m.material_type_id = mt.id
             WHERE m.id = ?",
            [$id]
        );
        return $row ?: null;
    }

    public function getBySlug(string $slug): ?array
    {
        $row = $this->db->queryOne(
            "SELECT m.*, mt.name AS type_name, mt.slug AS type_slug, mt.output_format AS type_format
             FROM materials m
             LEFT JOIN material_types mt ON m.material_type_id = mt.id
             WHERE m.slug = ?",
            [$slug]
        );
        return $row ?: null;
    }

    /**
     * Каталог опубликованных материалов с фильтрами.
     * Поддерживаемые фильтры: type_id, tag_id, category_id, audience_type_id,
     * specialization_id, program (одно из значений SET program_compliance),
     * is_generated, sort=date|popular|downloads.
     */
    public function getPublished(int $limit = 20, int $offset = 0, array $filters = []): array
    {
        $sql = "SELECT m.*, mt.name AS type_name, mt.slug AS type_slug, mt.output_format AS type_format
                FROM materials m
                LEFT JOIN material_types mt ON m.material_type_id = mt.id";
        $wheres = ["m.status = 'published'"];
        $params = [];

        if (!empty($filters['tag_id'])) {
            $sql .= " JOIN material_tag_relations mtr ON m.id = mtr.material_id";
            $wheres[] = "mtr.tag_id = ?";
            $params[] = $filters['tag_id'];
        }
        if (!empty($filters['type_id'])) {
            $wheres[] = "m.material_type_id = ?";
            $params[] = $filters['type_id'];
        }
        if (!empty($filters['category_id'])) {
            $sql .= " JOIN material_audience_categories mac ON m.id = mac.material_id";
            $wheres[] = "mac.category_id = ?";
            $params[] = $filters['category_id'];
        }
        if (!empty($filters['audience_type_id'])) {
            $sql .= " JOIN material_audience_types mat ON m.id = mat.material_id";
            $wheres[] = "mat.audience_type_id = ?";
            $params[] = $filters['audience_type_id'];
        }
        if (!empty($filters['specialization_id'])) {
            $sql .= " JOIN material_specializations msp ON m.id = msp.material_id";
            $wheres[] = "msp.specialization_id = ?";
            $params[] = $filters['specialization_id'];
        }
        if (!empty($filters['program'])) {
            $wheres[] = "FIND_IN_SET(?, m.program_compliance) > 0";
            $params[] = $filters['program'];
        }
        if (isset($filters['is_generated'])) {
            $wheres[] = "m.is_generated = ?";
            $params[] = (int)(bool)$filters['is_generated'];
        }

        $sql .= " WHERE " . implode(" AND ", $wheres);

        $sort = $filters['sort'] ?? 'date';
        if ($sort === 'popular') {
            $sql .= " ORDER BY m.views_count DESC, m.published_at DESC";
        } elseif ($sort === 'downloads') {
            $sql .= " ORDER BY m.downloads_count DESC, m.published_at DESC";
        } else {
            $sql .= " ORDER BY m.published_at DESC";
        }

        $sql .= " LIMIT ? OFFSET ?";
        $params[] = $limit;
        $params[] = $offset;

        return $this->db->query($sql, $params);
    }

    public function countPublished(array $filters = []): int
    {
        $sql = "SELECT COUNT(DISTINCT m.id) AS cnt FROM materials m";
        $wheres = ["m.status = 'published'"];
        $params = [];

        if (!empty($filters['tag_id'])) {
            $sql .= " JOIN material_tag_relations mtr ON m.id = mtr.material_id";
            $wheres[] = "mtr.tag_id = ?";
            $params[] = $filters['tag_id'];
        }
        if (!empty($filters['type_id'])) {
            $wheres[] = "m.material_type_id = ?";
            $params[] = $filters['type_id'];
        }
        if (!empty($filters['category_id'])) {
            $sql .= " JOIN material_audience_categories mac ON m.id = mac.material_id";
            $wheres[] = "mac.category_id = ?";
            $params[] = $filters['category_id'];
        }
        if (!empty($filters['audience_type_id'])) {
            $sql .= " JOIN material_audience_types mat ON m.id = mat.material_id";
            $wheres[] = "mat.audience_type_id = ?";
            $params[] = $filters['audience_type_id'];
        }
        if (!empty($filters['specialization_id'])) {
            $sql .= " JOIN material_specializations msp ON m.id = msp.material_id";
            $wheres[] = "msp.specialization_id = ?";
            $params[] = $filters['specialization_id'];
        }
        if (!empty($filters['program'])) {
            $wheres[] = "FIND_IN_SET(?, m.program_compliance) > 0";
            $params[] = $filters['program'];
        }

        $sql .= " WHERE " . implode(" AND ", $wheres);
        $row = $this->db->queryOne($sql, $params);
        return (int)($row['cnt'] ?? 0);
    }

    public function search(string $query, array $filters = [], int $limit = 20, int $offset = 0): array
    {
        $sql = "SELECT m.*, mt.name AS type_name, mt.slug AS type_slug,
                       MATCH(m.title, m.description) AGAINST(? IN NATURAL LANGUAGE MODE) AS relevance
                FROM materials m
                LEFT JOIN material_types mt ON m.material_type_id = mt.id
                WHERE m.status = 'published'
                  AND MATCH(m.title, m.description) AGAINST(? IN NATURAL LANGUAGE MODE)
                ORDER BY relevance DESC, m.published_at DESC
                LIMIT ? OFFSET ?";
        return $this->db->query($sql, [$query, $query, $limit, $offset]);
    }

    public function getByUser(int $userId, ?string $status = null): array
    {
        $sql = "SELECT m.*, mt.name AS type_name, mt.slug AS type_slug, mt.output_format
                FROM materials m
                LEFT JOIN material_types mt ON m.material_type_id = mt.id
                WHERE m.user_id = ?";
        $params = [$userId];
        if ($status !== null) {
            $sql .= " AND m.status = ?";
            $params[] = $status;
        }
        $sql .= " ORDER BY m.created_at DESC";
        return $this->db->query($sql, $params);
    }

    /**
     * Автоклассификация материала по параметрам генерации (ai_params_json):
     * заполняет пустой program_compliance и привязывает аудиторию
     * (категория pedagogi + ступень). Идемпотентна: заполненные вручную
     * program_compliance и существующие аудиторные связи не трогает.
     *
     * @return array{programs: string[], audience_type: ?string, updated: bool}
     */
    public function syncClassification(int $materialId): array
    {
        require_once __DIR__ . '/MaterialClassifier.php';

        $row = $this->db->queryOne(
            "SELECT id, ai_params_json, program_compliance FROM materials WHERE id = ?",
            [$materialId]
        );
        $result = ['programs' => [], 'audience_type' => null, 'updated' => false];
        if (!$row) {
            return $result;
        }
        $params = json_decode((string)$row['ai_params_json'], true);
        if (!is_array($params)) {
            return $result;
        }

        // program_compliance — только если ещё не заполнен
        $programs = MaterialClassifier::derivePrograms($params);
        if (!empty($programs) && trim((string)$row['program_compliance']) === '') {
            $this->db->update('materials', ['program_compliance' => implode(',', $programs)], 'id = ?', [$materialId]);
            $result['programs'] = $programs;
            $result['updated'] = true;
        }

        // Аудитория — только если связей ещё нет (не затираем ручную разметку)
        $hasAudience = (int)($this->db->queryOne(
            "SELECT COUNT(*) c FROM material_audience_categories WHERE material_id = ?",
            [$materialId]
        )['c'] ?? 0) > 0;
        if (!$hasAudience) {
            $catRow = $this->db->queryOne("SELECT id FROM audience_categories WHERE slug = 'pedagogi' AND is_active = 1");
            if ($catRow) {
                $typeIds = [];
                $typeSlug = MaterialClassifier::audienceTypeSlug($params);
                if ($typeSlug !== null) {
                    $typeRow = $this->db->queryOne(
                        "SELECT id FROM audience_types WHERE slug = ? AND category_id = ? AND is_active = 1",
                        [$typeSlug, $catRow['id']]
                    );
                    if ($typeRow) {
                        $typeIds[] = (int)$typeRow['id'];
                        $result['audience_type'] = $typeSlug;
                    }
                }
                $this->attachAudience($materialId, [(int)$catRow['id']], $typeIds, []);
                $result['updated'] = true;
            }
        }

        return $result;
    }

    /**
     * Опубликованные материалы по ступеням (audience_types категории pedagogi) —
     * для чипсов-ссылок на аудиторные посадочные каталога.
     *
     * @return array<int, array{slug: string, name: string, cnt: int}>
     */
    public function getAudienceStageCounts(): array
    {
        return $this->db->query(
            "SELECT at2.slug, at2.name, COUNT(DISTINCT m.id) AS cnt
             FROM materials m
             JOIN material_audience_types mat2 ON mat2.material_id = m.id
             JOIN audience_types at2 ON at2.id = mat2.audience_type_id
             JOIN audience_categories ac ON ac.id = at2.category_id
             WHERE m.status = 'published' AND at2.is_active = 1 AND ac.slug = 'pedagogi'
             GROUP BY at2.id, at2.slug, at2.name
             ORDER BY at2.id"
        );
    }

    /**
     * Похожие материалы для блока перелинковки на детальной странице:
     * тот же тип — в приоритете, добор самыми свежими опубликованными.
     */
    public function getRelated(int $materialId, int $typeId = 0, int $limit = 4): array
    {
        return $this->db->query(
            "SELECT m.slug, m.title, m.description, m.file_format, m.downloads_count, m.token_cost,
                    mt.name AS type_name
             FROM materials m
             LEFT JOIN material_types mt ON m.material_type_id = mt.id
             WHERE m.status = 'published' AND m.id != ?
             ORDER BY (m.material_type_id = ?) DESC, m.published_at DESC
             LIMIT ?",
            [$materialId, $typeId, $limit]
        );
    }

    /**
     * Курсы, релевантные материалу, для блоков рекомендаций в теле и под ним.
     * Сигналы — аудиторные связи материала (их проставляет MaterialClassifier).
     * Категорию аудитории не учитываем: парной таблицы у courses нет.
     *
     * @return array Курсы (id, slug, title, course_group, hours, price, program_type)
     */
    public function getRecommendedCourses(int $materialId, int $limit = 2): array
    {
        require_once __DIR__ . '/../includes/course-scoring.php';

        $specIds = array_column(
            $this->db->query("SELECT specialization_id FROM material_specializations WHERE material_id = ?", [$materialId]),
            'specialization_id'
        );
        $typeIds = array_column(
            $this->db->query("SELECT audience_type_id FROM material_audience_types WHERE material_id = ?", [$materialId]),
            'audience_type_id'
        );

        return scoreCoursesByAudience($this->db, $specIds, $typeIds, [], $limit);
    }

    public function incrementViews(int $id): void
    {
        $this->db->execute("UPDATE materials SET views_count = views_count + 1, updated_at = updated_at WHERE id = ?", [$id]);
    }

    public function incrementDownloads(int $id): void
    {
        $this->db->execute("UPDATE materials SET downloads_count = downloads_count + 1, updated_at = updated_at WHERE id = ?", [$id]);
    }

    public function attachTags(int $materialId, array $tagIds): void
    {
        $this->db->execute("DELETE FROM material_tag_relations WHERE material_id = ?", [$materialId]);
        foreach (array_unique(array_map('intval', $tagIds)) as $tagId) {
            if ($tagId > 0) {
                $this->db->execute(
                    "INSERT IGNORE INTO material_tag_relations (material_id, tag_id) VALUES (?, ?)",
                    [$materialId, $tagId]
                );
            }
        }
    }

    public function attachAudience(int $materialId, array $categoryIds = [], array $typeIds = [], array $specIds = []): void
    {
        $this->db->execute("DELETE FROM material_audience_categories WHERE material_id = ?", [$materialId]);
        $this->db->execute("DELETE FROM material_audience_types WHERE material_id = ?", [$materialId]);
        $this->db->execute("DELETE FROM material_specializations WHERE material_id = ?", [$materialId]);

        foreach (array_unique(array_map('intval', $categoryIds)) as $cid) {
            if ($cid > 0) {
                $this->db->execute("INSERT IGNORE INTO material_audience_categories (material_id, category_id) VALUES (?, ?)", [$materialId, $cid]);
            }
        }
        foreach (array_unique(array_map('intval', $typeIds)) as $tid) {
            if ($tid > 0) {
                $this->db->execute("INSERT IGNORE INTO material_audience_types (material_id, audience_type_id) VALUES (?, ?)", [$materialId, $tid]);
            }
        }
        foreach (array_unique(array_map('intval', $specIds)) as $sid) {
            if ($sid > 0) {
                $this->db->execute("INSERT IGNORE INTO material_specializations (material_id, specialization_id) VALUES (?, ?)", [$materialId, $sid]);
            }
        }
    }

    public function getTags(int $materialId): array
    {
        return $this->db->query(
            "SELECT t.* FROM material_tags t
             JOIN material_tag_relations r ON t.id = r.tag_id
             WHERE r.material_id = ?
             ORDER BY t.tag_type, t.display_order",
            [$materialId]
        );
    }

    public function generateSlug(string $title): string
    {
        $slug = mb_strtolower($title, 'UTF-8');
        $map = [
            'а' => 'a','б' => 'b','в' => 'v','г' => 'g','д' => 'd','е' => 'e','ё' => 'e',
            'ж' => 'zh','з' => 'z','и' => 'i','й' => 'y','к' => 'k','л' => 'l','м' => 'm',
            'н' => 'n','о' => 'o','п' => 'p','р' => 'r','с' => 's','т' => 't','у' => 'u',
            'ф' => 'f','х' => 'h','ц' => 'c','ч' => 'ch','ш' => 'sh','щ' => 'shch','ъ' => '',
            'ы' => 'y','ь' => '','э' => 'e','ю' => 'yu','я' => 'ya',
        ];
        $slug = strtr($slug, $map);
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
        $slug = trim($slug, '-');
        $slug = substr($slug, 0, 200);

        $base = $slug;
        $i = 2;
        while ($this->slugExists($slug)) {
            $slug = $base . '-' . $i;
            $i++;
        }
        return $slug;
    }

    private function slugExists(string $slug): bool
    {
        // Database::queryOne под капотом — PDOStatement::fetch(), который
        // возвращает false при отсутствии строки (не null). Используем !empty().
        $row = $this->db->queryOne("SELECT id FROM materials WHERE slug = ? LIMIT 1", [$slug]);
        return !empty($row);
    }

    public function publish(int $id): int
    {
        return $this->db->update(
            'materials',
            ['status' => 'published', 'published_at' => date('Y-m-d H:i:s')],
            'id = ?',
            [$id]
        );
    }
}
