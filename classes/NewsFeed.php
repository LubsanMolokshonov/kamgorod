<?php
declare(strict_types=1);

require_once __DIR__ . '/News.php';

/** Открытые каналы новостей. Окно определяется первым выходом на портале. */
final class NewsFeed
{
    private const NAME = 'ФГОС-практикум';
    private const DAYS = ['news' => 2, 'yandex' => 8, 'dzen' => 7];

    public static function render(PDO $db, string $type, string $siteUrl, ?int $now = null): string
    {
        if (!isset(self::DAYS[$type])) throw new InvalidArgumentException('Неизвестный тип ленты');
        $now ??= time();
        $since = $now - self::DAYS[$type] * 86400;
        $stmt = $db->prepare("SELECT slug, title, category, `lead`, body, published_at, cover_url
            FROM news_articles WHERE status = 'published' AND published_at BETWEEN ? AND ?
            ORDER BY published_at DESC, id DESC LIMIT 1000");
        $stmt->execute([gmdate('Y-m-d H:i:s', $since), gmdate('Y-m-d H:i:s', $now)]);

        $base = rtrim($siteUrl, '/');
        $xml = new XMLWriter();
        $xml->openMemory();
        $xml->startDocument('1.0', 'UTF-8');
        if ($type === 'news') {
            $xml->startElement('urlset');
            $xml->writeAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');
            $xml->writeAttribute('xmlns:news', 'http://www.google.com/schemas/sitemap-news/0.9');
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $xml->startElement('url');
                $xml->writeElement('loc', $base . News::url($row));
                $xml->startElement('news:news');
                $xml->startElement('news:publication');
                $xml->writeElement('news:name', self::NAME);
                $xml->writeElement('news:language', 'ru');
                $xml->endElement();
                $xml->writeElement('news:publication_date', News::date($row['published_at'])->format(DATE_ATOM));
                $xml->writeElement('news:title', self::clean($row['title']));
                $xml->endElement();
                $xml->endElement();
            }
            $xml->endElement();
        } else {
            $xml->startElement('rss');
            $xml->writeAttribute('version', '2.0');
            if ($type === 'dzen') {
                $xml->writeAttribute('xmlns:content', 'https://purl.org/rss/1.0/modules/content/');
            } else {
                $xml->writeAttribute('xmlns:yandex', 'http://news.yandex.ru');
            }
            $xml->startElement('channel');
            $xml->writeElement('title', self::NAME . ': Новости образования');
            $xml->writeElement('link', $base . '/');
            $xml->writeElement('description', 'Федеральные новости образования для педагогов России.');
            $xml->writeElement('language', 'ru');
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                self::item($xml, $row, $base, $type);
            }
            $xml->endElement();
            $xml->endElement();
        }
        $xml->endDocument();
        return $xml->outputMemory();
    }

    /** Фрагмент основной карты без ограничения по давности публикации. */
    public static function archive(PDO $db, string $siteUrl, ?int $now = null): string
    {
        $stmt = $db->prepare("SELECT slug, published_at, modified_at FROM news_articles
            WHERE status = 'published' AND published_at <= ? ORDER BY published_at DESC, id DESC");
        $stmt->execute([gmdate('Y-m-d H:i:s', $now ?? time())]);
        $base = rtrim($siteUrl, '/');
        $xml = new XMLWriter();
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->startElement('url');
        $xml->writeElement('loc', $base . '/novosti/redakciya/');
        $xml->endElement();
        $hasNews = false;
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            // До первого выпуска у архива стоит noindex.
            if (!$hasNews) {
                $xml->startElement('url');
                $xml->writeElement('loc', $base . '/novosti/');
                $xml->endElement();
                $hasNews = true;
            }
            $xml->startElement('url');
            $xml->writeElement('loc', $base . News::url($row));
            $xml->writeElement('lastmod', News::date($row['modified_at'])->format(DATE_ATOM));
            $xml->endElement();
        }
        return $xml->outputMemory();
    }

    private static function item(XMLWriter $xml, array $row, string $base, string $type): void
    {
        $url = $base . News::url($row);
        $paragraphs = array_map([self::class, 'clean'], [$row['lead'], ...News::paragraphs($row)]);
        $xml->startElement('item');
        $xml->writeElement('title', self::clean($row['title']));
        $xml->writeElement('link', $url);
        $xml->writeElement('guid', $url);
        $xml->writeElement('pubDate', News::date($row['published_at'])->format(DATE_RSS));
        $xml->writeElement('category', News::CATEGORIES[$row['category']]);
        $xml->writeElement('description', $paragraphs[0]);
        $cover = $row['cover_url'];
        if (preg_match('~^/uploads/news/[a-zA-Z0-9_-]+\.jpg$~D', $cover)) {
            $file = dirname(__DIR__) . $cover;
            if (is_file($file) && is_readable($file) && ($length = filesize($file)) > 0) {
                $xml->startElement('enclosure');
                $xml->writeAttribute('url', $base . $cover);
                $xml->writeAttribute('length', (string)$length);
                $xml->writeAttribute('type', 'image/jpeg');
                $xml->endElement();
            }
        }
        if ($type === 'dzen') {
            $xml->writeElement('contentType', 'news_only');
            $html = '';
            foreach ($paragraphs as $paragraph) {
                $html .= '<p>' . htmlspecialchars($paragraph, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>';
            }
            $xml->startElement('content:encoded');
            $xml->writeCdata($html);
            $xml->endElement();
        } else {
            $xml->writeElement('yandex:full-text', implode("\n\n", $paragraphs));
        }
        $xml->endElement();
    }

    private static function clean(string $value): string
    {
        // Управляющие знаки из первоисточника могут повредить весь XML 1.0.
        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x{FFFE}\x{FFFF}]/u', '', $value) ?? '';
    }
}
