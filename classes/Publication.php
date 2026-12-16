<?php
/**
 * Publication Class
 * Handles publication CRUD operations for the journal section
 */

require_once __DIR__ . '/../includes/seo-publication-registry.php';

class Publication {
    private $db;

    public function __construct($pdo) {
        $this->db = new Database($pdo);
    }

    /**
     * Create a new publication
     * @param array $data Publication data
     * @return int Publication ID
     */
    public function create($data) {
        $source = $data['source'] ?? 'upload';
        $status = $data['status'] ?? 'published';
        $publishedAt = date('Y-m-d H:i:s');

        $insertData = [
            'user_id' => $data['user_id'],
            'title' => $data['title'],
            'annotation' => $data['annotation'] ?? '',
            'content' => $data['content'] ?? null,
            'file_path' => $data['file_path'] ?? null,
            'file_original_name' => $data['file_original_name'] ?? null,
            'file_size' => $data['file_size'] ?? null,
            'file_type' => $data['file_type'] ?? null,
            'publication_type_id' => $data['publication_type_id'] ?? null,
            'slug' => $data['slug'] ?? $this->generateSlug($data['title']),
            'meta_title' => $data['meta_title'] ?? null,
            'meta_description' => $data['meta_description'] ?? null,
            'noindex' => $data['noindex'] ?? 0,
            'source' => $source,
            'status' => $status, // Auto-publish publications
            'certificate_status' => $data['certificate_status'] ?? 'none',
            'published_at' => $status === 'published' ? $publishedAt : null,
            'indexable_at' => $status === 'published'
                ? $this->calculateIndexableAt($source, $publishedAt)
                : null,
        ];

        $publicationId = $this->db->insert('publications', $insertData);

        // Attach tags if provided
        if (!empty($data['tag_ids']) && is_array($data['tag_ids'])) {
            $this->attachTags($publicationId, $data['tag_ids']);
        }

        // Update user publications count
        $this->updateUserPublicationsCount($data['user_id']);

        return $publicationId;
    }

    /**
     * Update publication
     * @param int $id Publication ID
     * @param array $data Update data
     * @return int Affected rows
     */
    public function update($id, $data) {
        $allowedFields = [
            'title', 'annotation', 'content', 'file_path', 'file_original_name',
            'file_size', 'file_type', 'publication_type_id', 'slug', 'source', 'status',
            'moderation_comment', 'moderation_type', 'moderated_at', 'gpt_confidence',
            'certificate_status', 'meta_title', 'meta_description'
        ];

        $updateData = [];
        foreach ($allowedFields as $field) {
            if (isset($data[$field])) {
                $updateData[$field] = $data[$field];
            }
        }

        if (empty($updateData)) {
            return 0;
        }

        // Назначаем дату первой публикации только при фактическом переходе в published.
        // Последующие правки и перегенерации не должны сдвигать окно индексации.
        if (isset($data['status']) && $data['status'] === 'published') {
            $current = $this->getById($id);
            if ($current && $current['status'] !== 'published' && empty($current['indexable_at'])) {
                $publishedAt = date('Y-m-d H:i:s');
                $source = $updateData['source'] ?? $current['source'] ?? 'upload';
                $updateData['published_at'] = $publishedAt;
                $updateData['indexable_at'] = $this->calculateIndexableAt($source, $publishedAt);
            }
        }

        $result = $this->db->update('publications', $updateData, 'id = ?', [$id]);

        // Update tags if provided
        if (isset($data['tag_ids']) && is_array($data['tag_ids'])) {
            $this->attachTags($id, $data['tag_ids']);
        }

        return $result;
    }

    /**
     * Delete publication
     * @param int $id Publication ID
     * @return int Affected rows
     */
    public function delete($id) {
        $publication = $this->getById($id);
        if ($publication) {
            // Delete file if exists
            if ($publication['file_path']) {
                $filePath = __DIR__ . '/../uploads/publications/' . $publication['file_path'];
                if (file_exists($filePath)) {
                    unlink($filePath);
                }
            }

            // Update user count
            $this->updateUserPublicationsCount($publication['user_id']);
        }

        return $this->db->delete('publications', 'id = ?', [$id]);
    }

    /**
     * Get publication by ID
     * @param int $id Publication ID
     * @return array|null Publication data
     */
    public function getById($id) {
        return $this->db->queryOne(
            "SELECT p.*, pt.name as type_name, pt.slug as type_slug,
                    u.full_name as author_name, u.organization as author_organization
             FROM publications p
             LEFT JOIN publication_types pt ON p.publication_type_id = pt.id
             LEFT JOIN users u ON p.user_id = u.id
             WHERE p.id = ?",
            [$id]
        );
    }

    /**
     * Get publication by slug
     * @param string $slug Publication slug
     * @return array|null Publication data
     */
    public function getBySlug($slug) {
        return $this->db->queryOne(
            "SELECT p.*, pt.name as type_name, pt.slug as type_slug,
                    u.full_name as author_name, u.organization as author_organization
             FROM publications p
             LEFT JOIN publication_types pt ON p.publication_type_id = pt.id
             LEFT JOIN users u ON p.user_id = u.id
             WHERE p.slug = ? AND p.status = 'published'",
            [$slug]
        );
    }

    /**
     * Whether a publication may be exposed to search engines and internal search.
     * Manual noindex always takes precedence over the automatic opening date.
     */
    public function isIndexable(array $publication, ?DateTimeInterface $now = null): bool {
        if (($publication['status'] ?? null) !== 'published' || !empty($publication['noindex'])) {
            return false;
        }

        if (empty($publication['indexable_at'])) {
            return false;
        }

        $now = $now ?? new DateTimeImmutable();
        return new DateTimeImmutable($publication['indexable_at']) <= $now;
    }

    /**
     * Get published publications with pagination
     * @param int $limit Limit
     * @param int $offset Offset
     * @param array $filters Optional filters
     * @return array Publications
     */
    public function getPublished($limit = 20, $offset = 0, $filters = []) {
        $sql = "SELECT DISTINCT p.*, pt.name as type_name, pt.slug as type_slug,
                       u.full_name as author_name, u.organization as author_organization
                FROM publications p
                LEFT JOIN publication_types pt ON p.publication_type_id = pt.id
                LEFT JOIN users u ON p.user_id = u.id";

        $wheres = [self::publicVisibilitySql('p'), "p.status = 'published'", "(p.redirect_to_slug IS NULL OR p.redirect_to_slug = '')"];
        $params = [];

        if (!empty($filters['indexable_only'])) {
            $wheres[] = $this->indexableSql('p');
        }

        // Filter by tag
        if (!empty($filters['tag_id'])) {
            $sql .= " JOIN publication_tag_relations ptr ON p.id = ptr.publication_id";
            $wheres[] = "ptr.tag_id = ?";
            $params[] = $filters['tag_id'];
        }

        // Filter by type
        if (!empty($filters['type_id'])) {
            $wheres[] = "p.publication_type_id = ?";
            $params[] = $filters['type_id'];
        }

        // Filter by user
        if (!empty($filters['user_id'])) {
            $wheres[] = "p.user_id = ?";
            $params[] = $filters['user_id'];
        }

        // Filter by source (e.g. 'blog' for editorial posts vs 'upload'/'generator' for UGC)
        if (!empty($filters['source'])) {
            $wheres[] = "p.source = ?";
            $params[] = $filters['source'];
        }

        // Audience filters (v2)
        if (!empty($filters['category_id'])) {
            $sql .= " JOIN publication_audience_categories pac ON p.id = pac.publication_id";
            $wheres[] = "pac.category_id = ?";
            $params[] = $filters['category_id'];
        }
        if (!empty($filters['audience_type_id'])) {
            $sql .= " JOIN publication_audience_types pat ON p.id = pat.publication_id";
            $wheres[] = "pat.audience_type_id = ?";
            $params[] = $filters['audience_type_id'];
        }
        if (!empty($filters['specialization_id'])) {
            $sql .= " JOIN publication_specializations ps ON p.id = ps.publication_id";
            $wheres[] = "ps.specialization_id = ?";
            $params[] = $filters['specialization_id'];
        }

        self::appendCatalogSearch($filters['q'] ?? '', $wheres, $params);
        $sql .= " WHERE " . implode(" AND ", $wheres);

        // Sorting
        $sortBy = $filters['sort'] ?? 'date';
        if ($sortBy === 'popular') {
            $sql .= " ORDER BY p.views_count DESC, p.published_at DESC, p.id DESC";
        } else {
            $sql .= " ORDER BY p.published_at DESC, p.id DESC";
        }

        $sql .= " LIMIT ? OFFSET ?";
        $params[] = $limit;
        $params[] = $offset;

        return $this->db->query($sql, $params);
    }

    /**
     * Get publications by tag slug
     * @param string $tagSlug Tag slug
     * @param int $limit Limit
     * @param int $offset Offset
     * @return array Publications
     */
    public function getByTagSlug($tagSlug, $limit = 20, $offset = 0) {
        return $this->db->query(
            "SELECT p.*, pt.name as type_name, pt.slug as type_slug,
                    u.full_name as author_name
             FROM publications p
             LEFT JOIN publication_types pt ON p.publication_type_id = pt.id
             LEFT JOIN users u ON p.user_id = u.id
             JOIN publication_tag_relations ptr ON p.id = ptr.publication_id
             JOIN publication_tags t ON ptr.tag_id = t.id
             WHERE t.slug = ? AND p.status = 'published' AND " . self::publicVisibilitySql('p') . "
             ORDER BY p.published_at DESC
             LIMIT ? OFFSET ?",
            [$tagSlug, $limit, $offset]
        );
    }

    /**
     * Get publications by type slug
     * @param string $typeSlug Type slug
     * @param int $limit Limit
     * @param int $offset Offset
     * @return array Publications
     */
    public function getByTypeSlug($typeSlug, $limit = 20, $offset = 0) {
        return $this->db->query(
            "SELECT p.*, pt.name as type_name, pt.slug as type_slug,
                    u.full_name as author_name
             FROM publications p
             JOIN publication_types pt ON p.publication_type_id = pt.id
             LEFT JOIN users u ON p.user_id = u.id
             WHERE pt.slug = ? AND p.status = 'published' AND " . self::publicVisibilitySql('p') . "
             ORDER BY p.published_at DESC
             LIMIT ? OFFSET ?",
            [$typeSlug, $limit, $offset]
        );
    }

    /**
     * Get publications by user
     * @param int $userId User ID
     * @param string|null $status Filter by status (null = all)
     * @return array Publications
     */
    public function getByUser($userId, $status = null) {
        $sql = "SELECT p.*, pt.name as type_name, pt.slug as type_slug
                FROM publications p
                LEFT JOIN publication_types pt ON p.publication_type_id = pt.id
                WHERE p.user_id = ?";
        $params = [$userId];

        if ($status !== null) {
            $sql .= " AND p.status = ?";
            $params[] = $status;
        }

        $sql .= " ORDER BY p.created_at DESC";

        return $this->db->query($sql, $params);
    }

    /**
     * Get recent publications
     * @param int $limit Limit
     * @return array Publications
     */
    public function getRecent($limit = 10) {
        return $this->db->query(
            "SELECT p.*, pt.name as type_name, u.full_name as author_name
             FROM publications p
             LEFT JOIN publication_types pt ON p.publication_type_id = pt.id
             LEFT JOIN users u ON p.user_id = u.id
             WHERE p.status = 'published' AND " . self::publicVisibilitySql('p') . " AND (p.redirect_to_slug IS NULL OR p.redirect_to_slug = '')
             ORDER BY p.published_at DESC
             LIMIT ?",
            [$limit]
        );
    }

    /**
     * Get popular publications
     * @param int $limit Limit
     * @return array Publications
     */
    public function getPopular($limit = 10) {
        return $this->db->query(
            "SELECT p.*, pt.name as type_name, u.full_name as author_name
             FROM publications p
             LEFT JOIN publication_types pt ON p.publication_type_id = pt.id
             LEFT JOIN users u ON p.user_id = u.id
             WHERE p.status = 'published' AND " . self::publicVisibilitySql('p') . " AND (p.redirect_to_slug IS NULL OR p.redirect_to_slug = '')
             ORDER BY p.views_count DESC
             LIMIT ?",
            [$limit]
        );
    }

    /**
     * Search publications
     * @param string $query Search query
     * @param array $filters Optional filters
     * @param int $limit Limit
     * @param int $offset Offset
     * @return array Publications
     */
    public function search($query, $filters = [], $limit = 20, $offset = 0) {
        $sql = "SELECT DISTINCT p.*, pt.name as type_name, u.full_name as author_name,
                       MATCH(p.title, p.annotation) AGAINST(? IN NATURAL LANGUAGE MODE) as relevance
                FROM publications p
                LEFT JOIN publication_types pt ON p.publication_type_id = pt.id
                LEFT JOIN users u ON p.user_id = u.id";

        $wheres = [
            self::publicVisibilitySql('p'),
            "p.status = 'published'",
            $this->indexableSql('p'),
            "MATCH(p.title, p.annotation) AGAINST(? IN NATURAL LANGUAGE MODE)",
        ];
        $params = [$query, $query];

        // Apply filters
        if (!empty($filters['tag_id'])) {
            $sql .= " JOIN publication_tag_relations ptr ON p.id = ptr.publication_id";
            $wheres[] = "ptr.tag_id = ?";
            $params[] = $filters['tag_id'];
        }

        if (!empty($filters['type_id'])) {
            $wheres[] = "p.publication_type_id = ?";
            $params[] = $filters['type_id'];
        }

        if (!empty($filters['source'])) {
            $wheres[] = "p.source = ?";
            $params[] = $filters['source'];
        }

        // Audience filters (v2)
        if (!empty($filters['category_id'])) {
            $sql .= " JOIN publication_audience_categories pac ON p.id = pac.publication_id";
            $wheres[] = "pac.category_id = ?";
            $params[] = $filters['category_id'];
        }
        if (!empty($filters['audience_type_id'])) {
            $sql .= " JOIN publication_audience_types pat ON p.id = pat.publication_id";
            $wheres[] = "pat.audience_type_id = ?";
            $params[] = $filters['audience_type_id'];
        }
        if (!empty($filters['specialization_id'])) {
            $sql .= " JOIN publication_specializations ps ON p.id = ps.publication_id";
            $wheres[] = "ps.specialization_id = ?";
            $params[] = $filters['specialization_id'];
        }

        $sql .= " WHERE " . implode(" AND ", $wheres);
        $sql .= " ORDER BY relevance DESC LIMIT ? OFFSET ?";
        $params[] = $limit;
        $params[] = $offset;

        return $this->db->query($sql, $params);
    }

    /**
     * Get pending publications for moderation
     * @return array Publications
     */
    public function getPending() {
        return $this->db->query(
            "SELECT p.*, pt.name as type_name, u.full_name as author_name, u.email as author_email
             FROM publications p
             LEFT JOIN publication_types pt ON p.publication_type_id = pt.id
             LEFT JOIN users u ON p.user_id = u.id
             WHERE p.status = 'pending'
             ORDER BY p.created_at ASC"
        );
    }

    /**
     * Approve publication
     * @param int $id Publication ID
     * @return bool Success
     */
    public function approve($id) {
        $publication = $this->getById($id);
        if (!$publication) {
            return false;
        }
        if ($publication['status'] === 'published') {
            return true;
        }

        $updateData = ['status' => 'published'];
        if (empty($publication['indexable_at'])) {
            $publishedAt = date('Y-m-d H:i:s');
            $updateData['published_at'] = $publishedAt;
            $updateData['indexable_at'] = $this->calculateIndexableAt(
                $publication['source'] ?? 'upload',
                $publishedAt
            );
        }

        $result = $this->db->update(
            'publications',
            $updateData,
            'id = ?',
            [$id]
        );

        if ($result) {
            // Update tag counts
            $this->updateTagCounts($id);
            $this->updateUserPublicationsCount($publication['user_id']);
        }

        return $result > 0;
    }

    /**
     * Reject publication
     * @param int $id Publication ID
     * @param string $reason Rejection reason
     * @return bool Success
     */
    public function reject($id, $reason) {
        return $this->db->update(
            'publications',
            ['status' => 'rejected', 'moderation_comment' => $reason],
            'id = ?',
            [$id]
        ) > 0;
    }

    /**
     * Increment view count
     * @param int $id Publication ID
     */
    public function incrementViews($id) {
        $this->db->execute(
            "UPDATE publications SET views_count = views_count + 1, updated_at = updated_at WHERE id = ?",
            [$id]
        );
    }

    /**
     * Increment download count
     * @param int $id Publication ID
     */
    public function incrementDownloads($id) {
        $this->db->execute(
            "UPDATE publications SET downloads_count = downloads_count + 1, updated_at = updated_at WHERE id = ?",
            [$id]
        );
    }

    /**
     * Attach tags to publication
     * @param int $publicationId Publication ID
     * @param array $tagIds Tag IDs
     * @return bool Success
     */
    public function attachTags($publicationId, $tagIds) {
        // Remove existing tags
        $this->db->delete('publication_tag_relations', 'publication_id = ?', [$publicationId]);

        // Add new tags
        foreach ($tagIds as $tagId) {
            $this->db->insert('publication_tag_relations', [
                'publication_id' => $publicationId,
                'tag_id' => $tagId
            ]);
        }

        return true;
    }

    /**
     * Get tags for publication
     * @param int $publicationId Publication ID
     * @return array Tags
     */
    public function getTags($publicationId) {
        return $this->db->query(
            "SELECT t.* FROM publication_tags t
             JOIN publication_tag_relations ptr ON t.id = ptr.tag_id
             WHERE ptr.publication_id = ?
             ORDER BY t.display_order ASC",
            [$publicationId]
        );
    }

    /** Повтор той же отправки. Новая версия документа с тем же названием не считается дублем. */
    public function sameUpload(array $candidate, string $temporaryPath, array $tagIds): bool {
        $base = realpath(__DIR__ . '/../uploads/publications');
        if (!$base || empty($candidate['file_path'])) return false;
        $path = realpath($base . '/' . $candidate['file_path']);
        if (!$path || !str_starts_with($path, $base . '/') || !is_file($path) || !is_readable($path)) return false;
        $savedTags = array_map('intval', array_column($this->getTags((int)$candidate['id']), 'id'));
        sort($savedTags);
        $digest = hash_file('sha256', $path);
        return $tagIds === $savedTags && $digest !== false && $digest === hash_file('sha256', $temporaryPath);
    }

    /**
     * Generate URL-friendly slug from title
     * @param string $title Title
     * @return string Slug
     */
    public function generateSlug($title) {
        $slug = mb_strtolower($title, 'UTF-8');

        // Transliterate Cyrillic
        $transliteration = [
            'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd',
            'е' => 'e', 'ё' => 'yo', 'ж' => 'zh', 'з' => 'z', 'и' => 'i',
            'й' => 'y', 'к' => 'k', 'л' => 'l', 'м' => 'm', 'н' => 'n',
            'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't',
            'у' => 'u', 'ф' => 'f', 'х' => 'h', 'ц' => 'ts', 'ч' => 'ch',
            'ш' => 'sh', 'щ' => 'sch', 'ъ' => '', 'ы' => 'y', 'ь' => '',
            'э' => 'e', 'ю' => 'yu', 'я' => 'ya'
        ];

        $slug = strtr($slug, $transliteration);
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
        // В БД slug ограничен 255 символами. Транслитерация увеличивает длину.
        $slug = rtrim(substr(trim($slug, '-'), 0, 255), '-');
        if ($slug === '') $slug = 'publikaciya';

        // Ensure uniqueness
        $originalSlug = $slug;
        $counter = 1;

        while ($this->slugExists($slug)) {
            $suffix = '-' . $counter;
            $slug = rtrim(substr($originalSlug, 0, 255 - strlen($suffix)), '-') . $suffix;
            $counter++;
        }

        return $slug;
    }

    /**
     * Check if slug exists
     * @param string $slug Slug
     * @return bool Exists
     */
    private function slugExists($slug) {
        $result = $this->db->queryOne(
            "SELECT id FROM publications WHERE slug = ?",
            [$slug]
        );
        return !empty($result);
    }

    /**
     * Update user publications count
     * @param int $userId User ID
     */
    private function updateUserPublicationsCount($userId) {
        $this->db->execute(
            "UPDATE users SET publications_count = (
                SELECT COUNT(*) FROM publications WHERE user_id = ? AND status = 'published'
            ) WHERE id = ?",
            [$userId, $userId]
        );
    }

    /**
     * Update tag publication counts
     * @param int $publicationId Publication ID
     */
    private function updateTagCounts($publicationId) {
        $tags = $this->getTags($publicationId);
        foreach ($tags as $tag) {
            $this->db->execute(
                "UPDATE publication_tags SET publications_count = (
                    SELECT COUNT(*) FROM publication_tag_relations ptr
                    JOIN publications p ON ptr.publication_id = p.id
                    WHERE ptr.tag_id = ? AND p.status = 'published'
                ) WHERE id = ?",
                [$tag['id'], $tag['id']]
            );
        }
    }

    /**
     * Count published publications
     * @param array $filters Optional filters
     * @return int Count
     */
    public function countPublished($filters = []) {
        [$joins, $where, $params] = $this->publishedCountFilters($filters);
        $result = $this->db->queryOne("SELECT COUNT(DISTINCT p.id) as total FROM publications p {$joins} WHERE {$where}", $params);
        return $result['total'] ?? 0;
    }

    public function getPublishedAudienceFacetIds(string $key, array $filters): array {
        [$table, $column] = match ($key) {
            'category_id' => ['publication_audience_categories', 'category_id'],
            'audience_type_id' => ['publication_audience_types', 'audience_type_id'],
            'specialization_id' => ['publication_specializations', 'specialization_id'],
            default => throw new InvalidArgumentException('Неизвестный фильтр публикаций'),
        };
        unset($filters[$key]);
        [$joins, $where, $params] = $this->publishedCountFilters($filters);
        $rows = $this->db->query(
            "SELECT DISTINCT facet.{$column} AS id FROM publications p
             JOIN {$table} facet ON facet.publication_id = p.id {$joins} WHERE {$where}",
            $params
        );
        return array_map('intval', array_column($rows, 'id'));
    }

    private function publishedCountFilters(array $filters): array {
        $joins = '';
        $wheres = [self::publicVisibilitySql('p'), "p.status = 'published'", "(p.redirect_to_slug IS NULL OR p.redirect_to_slug = '')"];
        $params = [];
        if (($filters['q'] ?? '') !== '') {
            $joins .= ' LEFT JOIN publication_types pt ON pt.id = p.publication_type_id LEFT JOIN users u ON u.id = p.user_id';
        }

        if (!empty($filters['indexable_only'])) {
            $wheres[] = $this->indexableSql('p');
        }

        if (!empty($filters['tag_id'])) {
            $joins .= " JOIN publication_tag_relations ptr ON p.id = ptr.publication_id";
            $wheres[] = "ptr.tag_id = ?";
            $params[] = $filters['tag_id'];
        }

        if (!empty($filters['type_id'])) {
            $wheres[] = "p.publication_type_id = ?";
            $params[] = $filters['type_id'];
        }

        if (!empty($filters['source'])) {
            $wheres[] = "p.source = ?";
            $params[] = $filters['source'];
        }

        // Audience filters (v2)
        if (!empty($filters['category_id'])) {
            $joins .= " JOIN publication_audience_categories pac ON p.id = pac.publication_id";
            $wheres[] = "pac.category_id = ?";
            $params[] = $filters['category_id'];
        }
        if (!empty($filters['audience_type_id'])) {
            $joins .= " JOIN publication_audience_types pat ON p.id = pat.publication_id";
            $wheres[] = "pat.audience_type_id = ?";
            $params[] = $filters['audience_type_id'];
        }
        if (!empty($filters['specialization_id'])) {
            $joins .= " JOIN publication_specializations ps ON p.id = ps.publication_id";
            $wheres[] = "ps.specialization_id = ?";
            $params[] = $filters['specialization_id'];
        }

        self::appendCatalogSearch($filters['q'] ?? '', $wheres, $params);
        return [$joins, implode(' AND ', $wheres), $params];
    }

    private function calculateIndexableAt(string $source, string $publishedAt): string {
        if ($source === 'blog') {
            return $publishedAt;
        }

        return (new DateTimeImmutable($publishedAt))->modify('+35 days')->format('Y-m-d H:i:s');
    }

    private static function appendCatalogSearch(string $query, array &$wheres, array &$params): void {
        $query = mb_strtolower(str_replace(['ё', 'Ё'], ['е', 'е'], trim($query)));
        if ($query === '') return;
        $text = "REPLACE(LOWER(CONCAT_WS(' ', p.title, p.annotation, u.full_name, pt.name)), 'ё', 'е')";
        foreach (array_slice(preg_split('/\s+/u', $query), 0, 12) as $word) {
            $wheres[] = "$text LIKE ? ESCAPE '!'";
            $params[] = '%' . strtr($word, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        }
    }

    public static function publicVisibilitySql(string $alias): string {
        // ID проверены против реестра. Фильтр не применяется к кабинетам и админке.
        return "{$alias}.id NOT IN (" . implode(',', publicationSeoExcludedIds()) . ')';
    }

    private function indexableSql(string $alias): string {
        // DATETIME в проекте записывается в Europe/Moscow, а MySQL на production работает в UTC.
        return "({$alias}.redirect_to_slug IS NULL OR {$alias}.redirect_to_slug = '') AND {$alias}.noindex = 0 AND {$alias}.indexable_at IS NOT NULL "
            . "AND {$alias}.indexable_at <= DATE_ADD(UTC_TIMESTAMP(), INTERVAL 3 HOUR)";
    }

    /**
     * Получить публикации с общими тегами. Для редакционных статей учитываем предмет и направление.
     * @param int $publicationId Publication ID
     * @param int $limit Limit
     * @param string|null $source Если задан, берём только публикации из этого источника без добора свежими
     * @return array Related publications
     */
    public function getRelated($publicationId, $limit = 5, ?string $source = null) {
        $tags = $this->getTags($publicationId);
        if ($source === 'blog') {
            $map = defined('PUBLICATION_TAG_AUDIENCE_MAP') ? PUBLICATION_TAG_AUDIENCE_MAP : [];
            $tags = array_filter($tags, static fn(array $tag): bool =>
                ($tag['tag_type'] ?? '') === 'subject' || isset($map[$tag['slug']]) || $tag['slug'] === 'preschool-education'
            );
        }
        if (empty($tags)) {
            return $source === null ? $this->getRecent($limit) : [];
        }

        $tagIds = array_column($tags, 'id');
        $placeholders = implode(',', array_fill(0, count($tagIds), '?'));

        $sourceFilter = $source === null ? '' : ' AND p.source = ?';
        $params = array_merge($tagIds, [$publicationId], $source === null ? [] : [$source], [(int)$limit]);

        return $this->db->query(
            "SELECT p.*, pt.name as type_name, u.full_name as author_name,
                    COUNT(ptr.tag_id) as tag_matches
             FROM publications p
             LEFT JOIN publication_types pt ON p.publication_type_id = pt.id
             LEFT JOIN users u ON p.user_id = u.id
             JOIN publication_tag_relations ptr ON p.id = ptr.publication_id
             WHERE ptr.tag_id IN ($placeholders)
             AND p.id != ? AND p.status = 'published' AND " . self::publicVisibilitySql('p') . " AND (p.redirect_to_slug IS NULL OR p.redirect_to_slug = '')$sourceFilter
             GROUP BY p.id
             ORDER BY tag_matches DESC, p.views_count DESC
             LIMIT ?",
            $params
        );
    }

    /** Возвращает действующие редакционные ссылки в заданном редакцией порядке. */
    public function getPublishedBlogBySlugs(array $slugs): array {
        if (!$slugs) return [];

        $placeholders = implode(',', array_fill(0, count($slugs), '?'));
        $rows = $this->db->query(
            "SELECT slug, title
             FROM publications p
             WHERE source = 'blog' AND status = 'published'
               AND " . self::publicVisibilitySql('p') . "
               AND (redirect_to_slug IS NULL OR redirect_to_slug = '')
               AND slug IN ($placeholders)",
            array_values($slugs)
        );
        $bySlug = array_column($rows, null, 'slug');
        $result = [];
        foreach ($slugs as $slug) {
            if (isset($bySlug[$slug])) $result[] = $bySlug[$slug];
        }
        return $result;
    }

    /**
     * Подобрать релевантные курсы для публикации по её тегам.
     * Скоринг: специализация (предмет) +3, тип аудитории (ступень) +2,
     * совпадение course_group +1. Добор популярными курсами можно отключить.
     * @param int $publicationId
     * @param int $limit
     * @param bool $allowPopularFallback
     * @return array Курсы (id, slug, title, course_group, hours, price, program_type)
     */
    public function getRecommendedCourses($publicationId, $limit = 3, bool $allowPopularFallback = true) {
        $limit = max(1, (int)$limit);
        $map = defined('PUBLICATION_TAG_AUDIENCE_MAP') ? PUBLICATION_TAG_AUDIENCE_MAP : [];

        $specIds = [];
        $typeIds = [];
        $groups  = [];
        foreach ($this->getTags($publicationId) as $tag) {
            $slug = !$allowPopularFallback && $tag['slug'] === 'preschool-education' ? 'preschool' : $tag['slug'];
            $entry = $map[$slug] ?? null;
            if (!$entry) {
                continue;
            }
            if (!empty($entry['spec']))  { $specIds = array_merge($specIds, $entry['spec']); }
            if (!empty($entry['type']))  { $typeIds = array_merge($typeIds, $entry['type']); }
            if (!empty($entry['group'])) { $groups[] = $entry['group']; }
        }
        require_once __DIR__ . '/../includes/course-scoring.php';
        return scoreCoursesByAudience($this->db, $specIds, $typeIds, $groups, $limit, $allowPopularFallback);
    }

    /**
     * Get count of published publications
     * @return int
     */
    public function getPublishedCount() {
        $result = $this->db->queryOne(
            "SELECT COUNT(*) as count FROM publications WHERE status = 'published'"
        );
        return $result['count'] ?? 0;
    }

    /**
     * Get all publications with filters
     * @param array $filters - Array of filters ['status' => 'published']
     * @param int $limit - Number of results to return
     * @return array
     */
    public function getAll($filters = [], $limit = 50) {
        $sql = "SELECT p.*, pt.name as type_name, u.full_name as author_name
                FROM publications p
                LEFT JOIN publication_types pt ON p.publication_type_id = pt.id
                LEFT JOIN users u ON p.user_id = u.id
                WHERE 1=1";
        $params = [];

        if (isset($filters['status'])) {
            $sql .= " AND p.status = ?";
            $params[] = $filters['status'];
        }

        if (isset($filters['type_id'])) {
            $sql .= " AND p.publication_type_id = ?";
            $params[] = $filters['type_id'];
        }

        $sql .= " ORDER BY p.published_at DESC LIMIT ?";
        $params[] = (int)$limit;

        return $this->db->query($sql, $params);
    }
}
