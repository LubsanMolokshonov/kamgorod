<?php
declare(strict_types=1);

if (php_sapi_name() !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(403);
    die('CLI only');
}

require_once __DIR__ . '/seo-editorial.php';

/** Доказательства относятся только к проверенному варианту текста. */
function blogVerifiedNotes(string $slug, string $hash): array
{
    static $notes;
    $notes ??= json_decode(file_get_contents(__DIR__ . '/../editorial/blog-references.json'), true, 16, JSON_THROW_ON_ERROR);
    $note = $notes[$slug] ?? null;
    return $note && hash_equals($note['sha256'], $hash) ? $note : [];
}

/**
 * Автоматические сведения относятся только к сохранённому HTML.
 * Ручные поля из админки имеют приоритет. Автор по умолчанию задан в seoBlogAuthor().
 */
function blogEditorialFields(array $publication, array $page): array
{
    $note = blogVerifiedNotes($publication['slug'], hash('sha256', (string)$publication['content']));
    return seoEditorial($page, $publication, [
        'content_updated_at' => $note['updated'] ?? null,
        'sources' => array_keys($note['references'] ?? []),
        'source_titles' => $note['references'] ?? [],
    ]);
}

/** Переход на бесплатную разработку появляется только после ручной публикации. */
function blogPracticeMaterial(PDO $db, string $slug): ?array
{
    $links = [
        'samostoyatelnaya-rabota-po-matematike-vo-2-klasse' => 'perimetr-pryamougolnika-2-klass',
        'svoya-igra-matematika-3-klass' => 'perimetr-pryamougolnika-2-klass',
        'kak-sostavit-detskij-krossvord' => 'parnye-soglasnye-2-klass',
        'teksty-dlya-proverki-chteniya-v-3-klasse-s-voprosami-na-ponimanie' => 'pismo-literaturnomu-geroyu-3-klass',
        'narodnaya-skazka-na-novyj-lad' => 'pismo-literaturnomu-geroyu-3-klass',
        'didakticheskie-igry-po-matematike-v-podgotovitelnoy-gruppe' => 'sostav-chisla-5-podgotovitelnaya-gruppa',
        'detskie-schitalki' => 'sostav-chisla-5-podgotovitelnaya-gruppa',
        'utrenniy-krug-v-starshey-gruppe' => 'posledovatelnost-sobytiy-starshaya-gruppa',
        'frazovyy-konstruktor-dlya-doshkolnikov' => 'posledovatelnost-sobytiy-starshaya-gruppa',
        'konstruirovanie-v-starshey-gruppe' => 'gruppirovka-po-dvum-priznakam-starshaya-gruppa',
        'ugolok-eksperimentirovaniya-v-detskom-sadu' => 'gruppirovka-po-dvum-priznakam-starshaya-gruppa',
    ];
    if (!isset($links[$slug])) return null;
    $query = $db->prepare("SELECT slug, title FROM materials WHERE slug = ? AND status = 'published'
        AND token_cost = 0 AND is_unlocked = 1 AND is_generated = 0 AND user_id IS NULL AND (funnel_session_id IS NULL OR funnel_session_id = '')");
    $query->execute([$links[$slug]]);
    return $query->fetch(PDO::FETCH_ASSOC) ?: null;
}
