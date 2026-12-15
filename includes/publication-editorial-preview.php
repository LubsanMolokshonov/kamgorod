<?php
declare(strict_types=1);

require_once __DIR__ . '/../classes/PublicationEditorial.php';

function editorialPrivateHeaders(): void
{
    header('Cache-Control: private, no-store');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header('X-Content-Type-Options: nosniff');
    header('Cross-Origin-Resource-Policy: same-origin');
    header("Content-Security-Policy: default-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'; style-src 'self'; img-src 'self'; font-src 'self'");
}

function editorialEscape(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function editorialCanPreview(array $job, ?int $ownerId, bool $isAdmin): bool
{
    return $isAdmin || ($ownerId > 0 && $ownerId === (int)$job['user_id']
        && $job['status'] === 'waiting_consent' && !empty($job['package_hash']));
}

/**
 * HTML и изображения получают права заново при каждом запросе.
 * В одной транзакции читаем владельца и содержимое именно его версии.
 * Администратор вызывает функцию только после admin/includes/auth.php.
 */
function editorialLoadPreview(PDO $db, PublicationEditorial $queue, int $id, ?int $ownerId, bool $isAdmin): array
{
    $image = $_GET['image'] ?? null;
    try {
        $db->beginTransaction();
        $job = $queue->getJob($id);
        if (!editorialCanPreview($job, $ownerId, $isAdmin)) {
            throw new DomainException();
        }
        if ($image !== null) {
            if (!in_array($image, ['cover', 'inline'], true)
                || empty($job['package_hash']) || ($_GET['v'] ?? '') !== $job['package_hash']) {
                throw new DomainException();
            }
            $bytes = $queue->image($id, $image);
            $db->commit();
            header('Content-Type: image/webp');
            echo $bytes;
            exit;
        }
        $preview = empty($job['package_hash']) ? null : $queue->preview($id);
        $db->commit();
        return [$job, $preview];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        if (!$e instanceof DomainException) {
            error_log('Предпросмотр редакции #' . $id . ' (' . get_class($e) . ')');
        }
        // Редактор может откатить публикацию из резервной копии даже при повреждении нового комплекта.
        if ($isAdmin && $image === null && isset($job)) return [$job, null];
        http_response_code(404);
        exit('Редакция недоступна. Обновите список публикаций.');
    }
}

/** Для сравнения показываем исходный текст с абзацами, без активной разметки. */
function editorialOriginalText(string $html): string
{
    $html = preg_replace('~</(?:p|li|h[1-6]|tr|div)>|<br\s*/?>~i', "\n", $html);
    $html = preg_replace('~</(?:td|th)>~i', "\t", $html);
    return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}

/** Разрешаем только типографику, таблицы и одну закрытую иллюстрацию. */
function editorialPreviewBody(array $preview, string $imageUrl): string
{
    $doc = new DOMDocument();
    $doc->loadHTML('<?xml encoding="UTF-8"><html><body>' . $preview['html'] . '</body></html>',
        LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $render = static function (DOMNode $element) use (&$render, $preview, $imageUrl): string {
        if ($element instanceof DOMText) return editorialEscape($element->textContent);
        if (!$element instanceof DOMElement) return '';
        $tag = $element->tagName;
        if ($tag === 'img') {
            if ($element->getAttribute('src') !== $preview['inline']) return '';
            return '<img src="' . editorialEscape($imageUrl) . '" alt="' .
                editorialEscape($preview['inline_alt'] ?? $element->getAttribute('alt')) . '" loading="lazy">';
        }
        if ($tag === 'br' || $tag === 'hr') return '<' . $tag . '>';
        $content = '';
        foreach ($element->childNodes as $child) $content .= $render($child);
        if ($tag === 'body') return $content;
        if ($tag === 'a') {
            $href = $element->getAttribute('href');
            if (preg_match('~^(https?://|/(?!/))[^\\\\\s]+$~D', $href)) {
                return '<a href="' . editorialEscape($href) . '" rel="noopener noreferrer" target="_blank">' . $content . '</a>';
            }
            return $content;
        }
        if (!in_array($tag, ['p','h2','h3','h4','ul','ol','li','strong','em','u','table','caption',
            'thead','tbody','tfoot','tr','th','td','blockquote','figure','figcaption','code','pre','sup','sub'], true)) {
            return '';
        }
        $attrs = '';
        if ($tag === 'th' || $tag === 'td') {
            foreach (['colspan','rowspan'] as $name) {
                $span = $element->getAttribute($name);
                if (preg_match('/^[1-9]\d{0,2}$/D', $span)) $attrs .= ' ' . $name . '="' . $span . '"';
            }
        }
        return "<{$tag}{$attrs}>{$content}</{$tag}>";
    };
    return $render($doc->getElementsByTagName('body')->item(0));
}

function editorialRenderPreview(array $job, array $preview, bool $showReport): void
{
    $base = '?id=' . (int)$job['id'] . '&v=' . rawurlencode($job['package_hash']) . '&image=';
    ?>
    <article class="edition-preview">
        <h2><?= editorialEscape($job['title']) ?></h2>
        <details>
            <summary>Сравнить с исходным текстом</summary>
            <div class="edition-original"><?= editorialEscape(editorialOriginalText($preview['original'])) ?></div>
        </details>
        <?php if ($showReport): ?>
            <details open>
                <summary>Отчёт о проверке</summary>
                <div class="edition-original"><?= editorialEscape($preview['review']) ?></div>
            </details>
        <?php endif; ?>
        <img class="edition-cover" src="<?= editorialEscape($base . 'cover') ?>" alt="<?= editorialEscape($preview['cover_alt'] ?? $job['title']) ?>">
        <p class="edition-lead"><?= editorialEscape($preview['annotation']) ?></p>
        <div class="edition-body"><?= editorialPreviewBody($preview, $base . 'inline') ?></div>
    </article>
    <?php
}
