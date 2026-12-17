<?php
if (php_sapi_name() !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(403); die('CLI only'); }
/** Ограниченные выборки каталогов для SSR, поиска и AJAX. */
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/../includes/seo-catalog-archive.php';
require_once __DIR__ . '/../includes/seo-publication-registry.php';

class CatalogListing {
    private Database $db;
    private string $section;
    private string $from;
    private string $where;
    private array $params = [];
    private string $order;
    private string $columns;
    private array $federalCompetitions = [];
    private bool $listStoredRows = true;
    private int $federalInsertAt = 0;
    private ?int $storedCount = null;
    public const PAGE_SIZE = 50;

    public static function usesCompetitionFacts(): bool {
        return defined('COMPETITION_CATALOG_FACTS_ENABLED') && COMPETITION_CATALOG_FACTS_ENABLED;
    }

    /** Публичная витрина: справочные карточки не принадлежат товарному каталогу. */
    public static function competitionCatalog(PDO $pdo, array $options = [], string $search = ''): self {
        $listing = new self($pdo, 'konkursy', $options, $search);
        $organizer = $options['organizer'] ?? '';
        $listing->listStoredRows = $organizer !== 'minpros' && ($options['category'] ?? '') !== 'professional_mastery';
        if ($organizer !== 'portal') {
            require_once __DIR__ . '/../includes/federal-competitions.php';
            foreach (federalCompetitions() as $row) {
                if (federalCompetitionMatches($row, $options, $search)) {
                    $listing->federalCompetitions[] = $row + ['catalog_source' => 'minpros'];
                }
            }
        }
        // В общей витрине сохраняем порядок собственных конкурсов и показываем
        // федеральные на первой странице. В поиске совпадения видны сразу.
        $listing->federalInsertAt = trim($search) === '' ? 12 : 0;
        return $listing;
    }

    public function __construct(PDO $pdo, string $section, array $options = [], string $search = '') {
        $this->db = new Database($pdo);
        $this->section = $section;
        $map = ['kursy' => ['course', 'courses'], 'olimpiady' => ['olympiad', 'olympiads'],
            'publikacii' => ['publication', 'publications'], 'konkursy' => ['competition', 'competitions'],
            'vebinary' => ['webinar', 'webinars']];
        if (!isset($map[$section])) throw new InvalidArgumentException('Неизвестный каталог');
        [$entity, $table] = $map[$section];
        $this->from = "$table p";
        $wheres = [$section === 'publikacii' ? "p.status = 'published'" : 'p.is_active = 1'];
        $this->columns = 'p.id, p.slug, p.title';
        $this->order = 'p.display_order ASC, p.created_at DESC, p.id DESC';
        if ($section === 'publikacii') {
            $this->from .= ' LEFT JOIN publication_types pt ON pt.id = p.publication_type_id LEFT JOIN users u ON u.id = p.user_id';
            $wheres[] = 'p.id NOT IN (' . implode(',', publicationSeoExcludedIds()) . ')';
            $this->columns .= ', p.source, p.annotation, p.cover_image_url, p.published_at, p.created_at, p.views_count, p.rating_count, p.rating_avg, pt.name AS type_name, u.full_name AS author_name';
            $this->order = 'p.published_at DESC, p.id DESC';
            // В публичном каталоге и поиске один и тот же доступный роботам набор.
            $wheres[] = "(p.redirect_to_slug IS NULL OR p.redirect_to_slug = '')";
            $wheres[] = 'p.noindex = 0 AND p.indexable_at IS NOT NULL AND p.indexable_at <= DATE_ADD(UTC_TIMESTAMP(), INTERVAL 3 HOUR)';
        } elseif ($section === 'kursy') {
            $this->columns .= ', p.description, p.price, p.program_type, p.hours';
        } elseif ($section === 'olimpiady') {
            $this->columns .= ', p.description, p.subject, p.target_audience, p.diploma_price';
        } elseif ($section === 'konkursy') {
            $this->columns .= ', p.description, p.category, p.price';
            $wheres[] = "(p.redirect_to_slug IS NULL OR p.redirect_to_slug = '')";
        } elseif ($section === 'vebinary') {
            $this->from .= ' LEFT JOIN speakers sp ON sp.id = p.speaker_id';
            $this->columns = 'p.*, sp.full_name AS speaker_name, sp.photo AS speaker_photo';
            $this->order = 'p.scheduled_at DESC, p.id DESC';
        }
        $selectionKey = null;
        if ($section === 'kursy' && empty($options['ac']) && ($options['at'] ?? '') === 'dou'
            && ($options['as'] ?? '') === 'rabota-s-ovz' && ($options['program_type'] ?? '') === 'kpk') {
            $selectionKey = 'ovz_dou';
        } elseif ($section === 'konkursy' && ($options['archive_selection'] ?? '') === 'dou' && ($options['at'] ?? '') === 'dou') {
            $selectionKey = 'dou';
        }
        if ($selectionKey !== null) {
            $selection = seoCatalogArchive()['selection'][$selectionKey];
            $wheres[] = 'p.slug IN (' . implode(',', array_fill(0, count($selection), '?')) . ')';
            array_push($this->params, ...$selection);
        }
        foreach (['ac' => ['audience_categories', 'category_id', 'audience_categories'],
                  'at' => ['audience_types', 'audience_type_id', 'audience_types'],
                  'as' => ['specializations', 'specialization_id', 'audience_specializations']] as $key => [$junction, $foreign, $lookup]) {
            if ($selectionKey === 'ovz_dou' || ($selectionKey === 'dou' && $key === 'at')) continue;
            if (!empty($options[$key])) {
                if ($section === 'konkursy' && self::usesCompetitionFacts()) continue;
                $slug = $options[$key];
                if ($section === 'kursy' && $key === 'as' && ($options['program_type'] ?? '') === 'pp'
                    && empty($options['ac']) && empty($options['at'])
                    && $slug === 'matematika') {
                    // Общая посадочная ПП ведёт к квалификации учителя математики в ООО и СОО.
                    // Тег matematika в справочнике относится к предмету начальной школы.
                    $slug = 'matematika-algebra-geometriya';
                }
                $wheres[] = "EXISTS (SELECT 1 FROM {$entity}_{$junction} j JOIN $lookup a ON a.id = j.$foreign WHERE j.{$entity}_id = p.id AND a.slug = ? AND a.is_active = 1)";
                $this->params[] = $slug;
            }
        }
        // До полной классификации сохраняем исторические наборы, исключая
        // подтвержденное противоречие роли. Неразобранные карточки не добавляем.
        if ($section === 'konkursy' && !self::usesCompetitionFacts() && !empty($options['ac'])) {
            $wheres[] = 'NOT EXISTS (SELECT 1 FROM competition_catalog_facts role_fact WHERE role_fact.competition_id=p.id AND JSON_LENGTH(role_fact.participant_roles)>0 AND NOT JSON_CONTAINS(role_fact.participant_roles, ?))';
            $this->params[] = json_encode((string)$options['ac'], JSON_THROW_ON_ERROR);
        }
        $factsOptions = $selectionKey === 'dou' ? array_diff_key($options, ['at' => true]) : $options;
        if ($section === 'konkursy' && self::usesCompetitionFacts() && array_filter(array_intersect_key($factsOptions, array_flip(['ac','at','as','category'])), static fn($v) => $v !== '' && $v !== 'all')) {
            $this->from .= ' JOIN competition_catalog_facts cf ON cf.competition_id=p.id';
            foreach (['ac'=>'participant_roles','at'=>'education_stages','as'=>'subject_slugs'] as $key=>$column) {
                if (empty($factsOptions[$key])) continue;
                $wheres[] = "JSON_CONTAINS(cf.$column, ?)";
                $this->params[] = json_encode((string)$factsOptions[$key], JSON_THROW_ON_ERROR);
            }
            if (!empty($options['category']) && $options['category'] !== 'all') {
                $wheres[] = 'cf.work_type=?'; $this->params[] = $options['category'];
            }
        }
        if ($section === 'kursy' && !empty($options['program_type']) && $options['program_type'] !== 'all') {
            $wheres[] = 'p.program_type = ?'; $this->params[] = $options['program_type'];
        }
        if ($section === 'konkursy' && !empty($options['category']) && $options['category'] !== 'all') {
            $wheres[] = 'p.category = ?'; $this->params[] = $options['category'];
        }
        if ($section === 'vebinary') {
            $status = $options['status'] ?? '';
            if ($status === 'upcoming') {
                $wheres[] = "p.status IN ('scheduled', 'live') AND (p.scheduled_at >= DATE_ADD(UTC_TIMESTAMP(), INTERVAL 3 HOUR) OR p.status = 'live')";
            } elseif ($status === 'recordings') $wheres[] = "(p.status = 'videolecture' OR (p.status = 'completed' AND p.video_url IS NOT NULL))";
            elseif ($status === 'videolecture') $wheres[] = "p.status = 'videolecture'";
            else $wheres[] = "p.status IN ('scheduled', 'live', 'completed', 'videolecture')";
        }
        $search = mb_substr(trim($search), 0, 200);
        if ($search !== '') {
            $fields = $section === 'publikacii' ? ["p.title", "p.annotation", "u.full_name", "pt.name"] : ['p.title', 'p.description'];
            $haystack = "LOWER(REPLACE(CONCAT_WS(' ', " . implode(', ', $fields) . "), 'ё', 'е'))";
            foreach (array_slice(preg_split('/\s+/u', mb_strtolower(str_replace('ё', 'е', $search))), 0, 12) as $token) {
                $wheres[] = "$haystack LIKE ? ESCAPE '!'";
                $this->params[] = '%' . strtr($token, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            }
        }
        $this->where = implode(' AND ', $wheres);
    }

    public function count(): int {
        $storedCount = $this->section === 'konkursy' ? $this->portalCompetitionCount() : $this->countStoredRows();
        return $storedCount + count($this->federalCompetitions);
    }
    public function hasResults(): bool {
        return $this->federalCompetitions || ($this->listStoredRows && (bool)$this->db->queryOne(
            "SELECT 1 FROM {$this->from} WHERE {$this->where} LIMIT 1", $this->params
        ));
    }
    public function page(int $page): array {
        if ($page < 1) throw new InvalidArgumentException('Некорректная страница');
        return $this->slice(self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE);
    }
    public function slice(int $limit, int $offset): array {
        if ($limit < 1 || $limit > self::PAGE_SIZE || $offset < 0) throw new InvalidArgumentException('Некорректная граница списка');
        if (!$this->federalCompetitions) return $this->sliceStoredRows($limit, $offset);
        if (!$this->listStoredRows) return array_slice($this->federalCompetitions, $offset, $limit);

        $start = $this->federalPosition();
        $length = count($this->federalCompetitions);
        $federalOffset = min($length, max(0, $offset - $start));
        $federalOnPage = max(0, min($offset + $limit, $start + $length) - max($offset, $start));
        $rows = $this->sliceStoredRows($limit - $federalOnPage, $offset - $federalOffset);
        array_splice($rows, max(0, $start - $offset), 0, array_slice($this->federalCompetitions, $federalOffset, $federalOnPage));
        return $rows;
    }
    private function sliceStoredRows(int $limit, int $offset): array {
        if (!$this->listStoredRows || $limit === 0) return [];
        return $this->db->query("SELECT {$this->columns} FROM {$this->from} WHERE {$this->where} ORDER BY {$this->order} LIMIT ? OFFSET ?", [...$this->params, $limit, $offset]);
    }
    private function countStoredRows(): int {
        return $this->listStoredRows
            ? (int)$this->db->queryOne("SELECT COUNT(*) AS total FROM {$this->from} WHERE {$this->where}", $this->params)['total']
            : 0;
    }
    private function federalPosition(): int {
        return $this->federalInsertAt === 0 ? 0 : min($this->federalInsertAt, $this->portalCompetitionCount());
    }
    public function portalCompetitionCount(): int {
        if ($this->section !== 'konkursy') throw new LogicException('Только конкурсы');
        return $this->storedCount ??= $this->countStoredRows();
    }
    public function all(): array {
        if (!$this->listStoredRows) return $this->federalCompetitions;
        $rows = $this->db->query("SELECT p.* FROM {$this->from} WHERE {$this->where} ORDER BY {$this->order}", $this->params);
        if ($this->federalCompetitions) array_splice($rows, $this->federalInsertAt, 0, $this->federalCompetitions);
        return $rows;
    }
    /** Небольшие метаданные для преподавателей, отзывов и диапазона цен. Без тел программ. */
    public function courseMetadata(): array {
        if ($this->section !== 'kursy') return [];
        return $this->db->query("SELECT p.id, p.price, p.program_type, p.hours FROM {$this->from} WHERE {$this->where}", $this->params);
    }
    /** Стоимость для текущего набора до разбиения на страницы. Для курсов цену меняет вариант показа. */
    public function priceSummary(): array {
        if (!$this->listStoredRows) return ['count' => 0, 'min' => null, 'max' => null];
        $column = match ($this->section) {
            'konkursy' => 'p.price',
            'olimpiady' => 'p.diploma_price',
            'vebinary' => 'p.certificate_price',
            default => throw new LogicException('Для этого каталога нет общей цены'),
        };
        $row = $this->db->queryOne(
            "SELECT COUNT(*) AS total, MIN($column) AS low, MAX($column) AS high FROM {$this->from} WHERE {$this->where}",
            $this->params
        );
        return [
            'count' => (int)$row['total'],
            'min' => $row['low'] === null ? null : (float)$row['low'],
            'max' => $row['high'] === null ? null : (float)$row['high'],
        ];
    }
    public function minimumOlympiadPrice(): float {
        if ($this->section !== 'olimpiady') throw new LogicException('Только олимпиады');
        return $this->priceSummary()['min'] ?? 0.0;
    }
    public function minimumCompetitionPrice(): float {
        if ($this->section !== 'konkursy') throw new LogicException('Только конкурсы');
        return $this->priceSummary()['min'] ?? 0.0;
    }
}
