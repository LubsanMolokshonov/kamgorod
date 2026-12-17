<?php
if (php_sapi_name() !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(403); die('CLI only'); }

/** Независимые SEO-поля: исходные названия и данные документов не изменяются. */
function seoPageData(PDO $pdo, ?string $path = null): array {
    static $cache = [];
    $path = $path ?? (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
    $key = spl_object_id($pdo) . ':' . $path;
    if (!array_key_exists($key, $cache)) {
        try {
            $q = $pdo->prepare('SELECT * FROM seo_page_overrides WHERE path = ?');
            $q->execute([$path]);
            $cache[$key] = $q->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (PDOException $e) {
            // Совместимость до выкладки миграции; другие ошибки не скрываем.
            if ($e->getCode() !== '42S02') throw $e;
            $cache[$key] = [];
        }
    }
    // Явная запись в админке, в том числе пустая, заменяет исходную отметку.
    return $cache[$key] ?: seoInitialReview($path);
}

function seoHeading(string $fallback): string {
    global $seoPage;
    return (string)($seoPage['seo_h1'] ?? '') !== '' ? $seoPage['seo_h1'] : $fallback;
}

/** Сверены только шесть цитат в каждой опубликованной версии, без именной экспертизы. */
function seoInitialReview(string $path): array {
    $sha = match ($path) {
        '/blog/poslovicy-o-trude/' => 'c80b45ee6132e236c5076e35aedbff6f7e61606ca67e14463ed7f22dbd198829',
        '/blog/poslovicy-o-vremenah-goda/' => 'a3226f8279e4c5f91782e07fb86c2c9eacb12bea38b99c9c7c77644f99659f45',
        default => null,
    };
    if (!$sha) return [];
    return ['editorial_json' => json_encode([
        'editor_name' => 'Редакция ФГОС-практикума',
        'editor_url' => '/redakciya/',
        'editor_type' => 'Organization',
        'reviewed_at' => '2026-12-14',
        'review_scope' => 'Формулировки шести пословиц сверены со сборником В. И. Даля «Пословицы русского народа».',
        'review_sha256' => $sha,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)];
}

function seoReviewHash(array $document): string {
    return hash('sha256', implode("\0", [
        $document['title'] ?? '',
        $document['annotation'] ?? $document['description'] ?? '',
        $document['content'] ?? '',
    ]));
}

/** В БД published_at записана по московским часам. Технический updated_at в UTC не является датой редактуры. */
function seoPublicationTime(?string $raw): ?string {
    if (!$raw) return null;
    $zone = new DateTimeZone('Europe/Moscow');
    $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $raw, $zone);
    return $date && $date->format('Y-m-d H:i:s') === $raw && $date <= new DateTimeImmutable('now', $zone)
        ? $date->format(DATE_ATOM) : null;
}

function seoEditorialDate($value, ?string $publishedAt = null): ?string {
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) return null;
    if (!seoPublicationTime($value . ' 00:00:00')) return null;
    // У даты правки нет времени. В день публикации отдельную дату не выводим.
    if ($publishedAt !== null && (!seoPublicationTime($publishedAt) || $value <= substr($publishedAt, 0, 10))) return null;
    return $value;
}

function seoReadableDate(string $iso): string {
    $months = ['января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
    $date = new DateTimeImmutable($iso);
    return $date->format('j') . ' ' . $months[$date->format('n') - 1] . ' ' . $date->format('Y');
}

function seoEditorialForm(array $input): array {
    $data = [];
    foreach ($input as $key => $value) {
        if (!is_string($value)) throw new InvalidArgumentException('Некорректное редакционное поле');
        $value = trim($value);
        if ($value === '') continue;
        $data[$key] = $key === 'sources'
            ? array_values(array_unique(preg_split('/\s+/u', $value, -1, PREG_SPLIT_NO_EMPTY)))
            : $value;
    }
    foreach (['author', 'editor'] as $role) {
        if (empty($data[$role . '_name'])) {
            unset($data[$role . '_type']);
            if (!empty($data[$role . '_role'])) throw new InvalidArgumentException('Для должности заполните имя и профиль');
        }
    }
    return $data;
}

function seoPublicSource($url): bool {
    if (!is_string($url) || !filter_var($url, FILTER_VALIDATE_URL)) return false;
    $parts = parse_url($url);
    if (!$parts || !in_array($parts['scheme'], ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass'])) return false;
    $host = strtolower(rtrim($parts['host'] ?? '', '.'));
    if (!str_contains($host, '.') || filter_var($host, FILTER_VALIDATE_IP)
        || str_starts_with($host, '[') || preg_match('~(?:^|\.)(?:localhost|local|internal|drive\.google\.com|docs\.google\.com)$~D', $host)) return false;
    $path = rawurldecode($parts['path'] ?? '/');
    return !preg_match('~^/(?:editorial|admin|scripts|api|ajax|m|r|c)(?:/|$)~i', $path);
}

function seoEditorial(array $page, ?array $document = null, array $defaults = []): array {
    $data = json_decode($page['editorial_json'] ?? '{}', true);
    if (!is_array($data)) return [];
    $publishedAt = $document === null ? null : ($document['published_at'] ?? '');
    if (!seoEditorialDate($data['content_updated_at'] ?? null, $publishedAt)) {
        unset($data['content_updated_at']);
        if ($verifiedDate = seoEditorialDate($defaults['content_updated_at'] ?? null, $publishedAt)) {
            $data['content_updated_at'] = $verifiedDate;
        }
    }
    // Сведения комплекта не подтверждают факт проверки текста редактором.
    $data += array_intersect_key($defaults, array_flip(['author_name', 'author_url', 'author_type', 'source_titles', 'sources']));
    if (isset($data['sources'])) {
        $data['sources'] = array_values(array_unique(array_filter((array)$data['sources'], 'seoPublicSource')));
    }

    $reviewed = seoEditorialDate($data['reviewed_at'] ?? null);
    if ($document === null || !$reviewed || empty($data['editor_name']) || empty($data['editor_url'])
        || empty($data['review_scope']) || !is_string($data['review_sha256'] ?? null)
        || !hash_equals(seoReviewHash($document), $data['review_sha256'])
        || $reviewed < ($data['content_updated_at'] ?? '')) {
        // Без подтверждения текущей версии не приписываем проверку человеку или организации.
        unset($data['reviewed_at'], $data['review_scope'], $data['review_sha256'], $data['editor_name'], $data['editor_url'], $data['editor_role'], $data['editor_type']);
    }
    return $data;
}

function seoBlogAuthor(array $editorial = []): array {
    if (!empty($editorial['author_name']) && !empty($editorial['author_url'])) {
        $author = [
            '@type' => ($editorial['author_type'] ?? '') === 'Organization' ? 'Organization' : 'Person',
            'name' => $editorial['author_name'],
            'url' => rtrim(SITE_URL, '/') . $editorial['author_url'],
        ];
        if ($author['@type'] === 'Person' && !empty($editorial['author_role'])) {
            $author['jobTitle'] = $editorial['author_role'];
        }
        return $author;
    }
    return ['@type' => 'Organization', 'name' => 'Редакция ФГОС-практикума', 'url' => rtrim(SITE_URL, '/') . '/redakciya/'];
}

function seoEditorialSchema(array $schema, array $editorial): array {
    if (($schema['@type'] ?? '') === 'BlogPosting') {
        $schema['author'] = seoBlogAuthor($editorial);
    } elseif (($schema['@type'] ?? '') !== 'Article' && !empty($editorial['author_name']) && !empty($editorial['author_url'])) {
        $schema['author'] = seoBlogAuthor($editorial);
    }
    // schema.org/editor принимает только Person. Редакцию-организацию указываем в видимой подписи.
    if (!empty($editorial['editor_name']) && !empty($editorial['editor_url']) && ($editorial['editor_type'] ?? 'Person') === 'Person') {
        $schema['editor'] = ['@type' => 'Person', 'name' => $editorial['editor_name'], 'url' => rtrim(SITE_URL, '/') . $editorial['editor_url']];
        if (!empty($editorial['editor_role'])) $schema['editor']['jobTitle'] = $editorial['editor_role'];
    }
    if (!empty($editorial['content_updated_at'])) $schema['dateModified'] = $editorial['content_updated_at'];
    if (!empty($editorial['sources'])) $schema['citation'] = array_values($editorial['sources']);
    return $schema;
}

function renderSeoEditorial(array $page, ?array $fields = null, ?string $bylineUrl = null): string {
    $e = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $d = $fields ?? seoEditorial($page);
    $html = '';
    if ($bylineUrl === null && !empty($d['author_name']) && !empty($d['author_url'])) {
        $html .= '<p>Автор материала — <a href="' . $e($d['author_url']) . '">' . $e($d['author_name']) . '</a>';
        if (!empty($d['author_role'])) $html .= ' — ' . $e($d['author_role']);
        $html .= '</p>';
    }
    if (!empty($d['content_updated_at'])) {
        $html .= '<p>Обновлено <time datetime="' . $e($d['content_updated_at']) . '">' . seoReadableDate($d['content_updated_at']) . '</time></p>';
    }
    if (!empty($d['reviewed_at'])) {
        $byEditorialTeam = $d['editor_url'] === '/redakciya/' && $d['editor_url'] === $bylineUrl;
        $label = $byEditorialTeam ? 'Редакционная проверка' : 'Проверка материала';
        $html .= '<p class="editorial-review"><strong>' . $label . '</strong> <time datetime="' . $e($d['reviewed_at']) . '">' . seoReadableDate($d['reviewed_at']) . '</time>';
        if (!$byEditorialTeam) {
            $html .= '<br><a href="' . $e($d['editor_url']) . '">' . $e($d['editor_name']) . '</a>';
            if (!empty($d['editor_role'])) $html .= ', ' . $e($d['editor_role']);
        }
        $html .= '</p><p>' . $e($d['review_scope']) . '</p>';
    }
    if (!empty($d['sources'])) {
        $html .= '<p>Первоисточники</p><ul>';
        foreach ($d['sources'] as $source) $html .= '<li><a href="' . $e($source) . '" rel="noopener">' . $e($d['source_titles'][$source] ?? $source) . '</a></li>';
        $html .= '</ul>';
    }
    if (!empty($page['intro_text'])) $html = '<p>' . nl2br($e($page['intro_text'])) . '</p>' . $html;
    return $html !== '' ? '<section class="seo-editorial" aria-label="Сведения о материале">' . $html . '</section>' : '';
}

/** Админка сверяет хеш с исходным текстом без вставок шаблона, рекламы и комментариев. */
function seoReviewDocument(PDO $db, string $path): ?array {
    if (!preg_match('~^/(blog|publikaciya|material)/([a-z0-9-]+)/$~D', $path, $parts)) return null;
    $sql = match ($parts[1]) {
        'material' => "SELECT title, description, content, published_at FROM materials WHERE status = 'published' AND slug = ?",
        'blog' => "SELECT title, annotation, content, published_at FROM publications WHERE source = 'blog' AND status = 'published' AND slug = ?",
        'publikaciya' => "SELECT title, annotation, content, published_at FROM publications WHERE source <> 'blog' AND status = 'published' AND slug = ?",
    };
    $query = $db->prepare($sql);
    $query->execute([$parts[2]]);
    return $query->fetch(PDO::FETCH_ASSOC) ?: null;
}

function seoValidateReview(array $data, ?array $document): void {
    if ($document && isset($data['content_updated_at']) && !seoEditorialDate($data['content_updated_at'], $document['published_at'] ?? '')) {
        throw new InvalidArgumentException('Укажите дату содержательной правки после дня публикации.');
    }
    if (!array_intersect(['reviewed_at', 'review_scope', 'review_sha256', 'editor_name', 'editor_url'], array_keys($data))) return;
    if (!$document) throw new InvalidArgumentException('Подтвердить проверку можно на странице статьи, публикации или учебного материала.');
    if (trim($data['editor_name'] ?? '') === '' || empty($data['editor_url']) || trim($data['review_scope'] ?? '') === '' || !seoEditorialDate($data['reviewed_at'] ?? null)) {
        throw new InvalidArgumentException('Для отметки нужны имя или редакция, ссылка, дата и описание проверки.');
    }
    if ($data['reviewed_at'] < ($data['content_updated_at'] ?? '')) {
        throw new InvalidArgumentException('Дата проверки предшествует правке текста. Снимите отметку или проверьте новую версию.');
    }
    if (!hash_equals(seoReviewHash($document), $data['review_sha256'] ?? '')) {
        throw new InvalidArgumentException('Хеш не соответствует текущей версии. Снимите отметку или повторно сверьте текст.');
    }
}
