<?php
declare(strict_types=1);

/** Загрузка только с четырёх разрешённых сайтов. Ссылки внутри текста не запрашиваем. */
final class NewsSources
{
    private const SOURCES = [
        'edu.gov.ru' => ['Минпросвещения России', '/press/_rss/', '~^/press/\d+/[\w%-]+/$~D'],
        'edsoo.ru' => ['ИСМО им. В. С. Леднева', '/feed/', '~^/\d{4}/\d\d/\d\d/[\w%-]+/$~D'],
        'ikp-rao.ru' => ['Институт коррекционной педагогики', '/feed/', '~^/[\w%-]+/$~D'],
        'fmc-spo.firpo.ru' => ['Федеральный методический центр по инклюзивному образованию', '/news/', '~^/news/news_\d+\.html$~D'],
    ];
    private const AGENT = 'FGOS-Praktikum-News';
    private const CA_HASH = 'd26d2d0231b7c39f92cc738512ba54103519e4405d68b5bd703e9788ca8ecf31';

    public function __construct(private ?string $eduCaPath = null, private ?Closure $reader = null) {}

    /** $reader служит для тестов без сети. Сбои одного ведомства не останавливают другие. */
    public function collect(int $sinceUnix, callable $log, int $limitPerSource = 12, array $knownUrls = []): array
    {
        $rows = [];
        foreach (self::SOURCES as $host => [$name, $path, $pattern]) {
            $count = $errors = 0;
            $error = '';
            try {
                $robots = $this->get($host, '/robots.txt');
                if (!$this->allowed($robots, $path)) {
                    throw new RuntimeException('Обход ленты закрыт в robots.txt');
                }
                $feed = $this->get($host, $path);
                $items = $path === '/news/' ? $this->cards($feed, $host) : $this->rss($feed);
                if (!$items) {
                    throw new RuntimeException('Не распознана структура ленты');
                }
                foreach ($items as [$url, $title, $date, $content]) {
                    if ($count + $errors >= min($limitPerSource, 50)) {
                        break;
                    }
                    try {
                        $published = $this->timestamp($date);
                        if ($published < $sinceUnix || $published > time()) {
                            continue;
                        }
                        $prefix = 'https://' . $host;
                        $article = substr($url, strlen($prefix));
                        if (strlen($url) > 2048 || !str_starts_with($url, $prefix) || !preg_match($pattern, $article)
                            || preg_match('/%(?![0-9a-f]{2})|%(?:2[ef]|5c|25|00)/i', $article)
                            || !$this->allowed($robots, $article)) {
                            throw new RuntimeException('Недопустимый адрес материала или запрет обхода');
                        }
                        if (isset($rows[$url]) || isset($knownUrls[$url])) {
                            continue;
                        }
                        $title = $this->clean($title);
                        if (mb_strlen($title) < 5 || mb_strlen($title) > 500) {
                            throw new RuntimeException('Не распознан заголовок');
                        }
                        // WordPress передаёт полный HTML прямо в RSS. Анонсы description не используем.
                        $embedded = $content !== '' && in_array($host, ['ikp-rao.ru', 'edsoo.ru'], true);
                        $html = $embedded ? $content : $this->get($host, $article);
                        [$text, $links] = $this->extract($host, $html, $embedded);
                        $rows[$url] = [
                            'source_name' => $name, 'source_url' => $url,
                            'source_date' => gmdate('Y-m-d H:i:s', $published),
                            'source_title' => $title, 'source_text' => $text, 'source_links' => $links,
                        ];
                        $count++;
                    } catch (RuntimeException $e) {
                        $errors++;
                        $error = $e->getMessage();
                    }
                }
            } catch (RuntimeException $e) {
                $errors++;
                $error = $e->getMessage();
            }
            $log($name, $errors ? 'error' : 'ok', "Получено: $count" . ($errors ? ". Ошибок: $errors. $error" : ''));
        }
        usort($rows, static fn($a, $b) => strcmp($b['source_date'], $a['source_date']));
        return $rows;
    }

    private function get(string $host, string $path): string
    {
        $url = 'https://' . $host . $path;
        if ($this->reader) {
            return ($this->reader)($url);
        }
        $limit = $path === '/robots.txt' ? 512000 : 3000000;
        $buffer = '';
        $ch = curl_init($url);
        if ($host === 'edu.gov.ru' && $this->eduCaPath !== null) {
            $pem = @file_get_contents($this->eduCaPath);
            if (!$pem || substr_count($pem, 'BEGIN CERTIFICATE') !== 1
                || @openssl_x509_fingerprint($pem, 'sha256') !== self::CA_HASH) {
                throw new RuntimeException('Не подтверждён корневой сертификат Минпросвещения');
            }
            curl_setopt($ch, CURLOPT_CAINFO, $this->eduCaPath);
        }
        curl_setopt_array($ch, [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15, CURLOPT_ENCODING => '',
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => self::AGENT . '/1.0 (+https://fgos.pro/novosti/redakciya/)',
            CURLOPT_WRITEFUNCTION => static function ($ch, string $bytes) use (&$buffer, $limit): int {
                if (strlen($buffer) + strlen($bytes) > $limit) {
                    return 0;
                }
                $buffer .= $bytes;
                return strlen($bytes);
            },
        ]);
        if (!curl_exec($ch)) {
            throw new RuntimeException('Ошибка HTTPS, код cURL ' . curl_errno($ch));
        }
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($path === '/robots.txt' && $code === 404) {
            return '';
        }
        if ($code !== 200 || !mb_check_encoding($buffer, 'UTF-8')) {
            throw new RuntimeException("Некорректный ответ, HTTP $code");
        }
        if ($path === '/robots.txt' && preg_match('~<(!doctype|html)~i', $buffer)) {
            throw new RuntimeException('Вместо robots.txt получен HTML');
        }
        return $buffer;
    }

    /** Объединяем группы одного робота, самая длинная маска имеет приоритет. */
    private function allowed(string $robots, string $path): bool
    {
        $rules = $agents = [];
        $hasRules = false;
        foreach (preg_split('/\R/u', $robots) as $line) {
            $pair = explode(':', explode('#', $line, 2)[0], 2);
            $field = strtolower(trim($pair[0]));
            $value = trim($pair[1] ?? '');
            if ($field === 'user-agent') {
                if ($hasRules) {
                    $agents = [];
                    $hasRules = false;
                }
                $agents[] = strtolower($value);
                $rules[strtolower($value)] ??= [];
            } elseif ($field === 'disallow' || $field === 'allow') {
                $hasRules = true;
                if ($value !== '') {
                    foreach ($agents as $agent) {
                        $rules[$agent][] = [$value, $field === 'allow'];
                    }
                }
            }
        }
        $best = -1;
        $allow = true;
        foreach ($rules[strtolower(self::AGENT)] ?? $rules['*'] ?? [] as [$mask, $permit]) {
            $regex = str_replace('\*', '.*', preg_quote($mask, '~'));
            if (str_ends_with($mask, '$')) {
                $regex = substr($regex, 0, -2) . '$';
            }
            if (preg_match('~^' . $regex . '~', $path) && (strlen($mask) > $best || (strlen($mask) === $best && $permit))) {
                $best = strlen($mask);
                $allow = $permit;
            }
        }
        return $allow;
    }

    private function rss(string $xml): array
    {
        $doc = new DOMDocument();
        if (stripos($xml, '<!DOCTYPE') !== false || !@$doc->loadXML($xml, LIBXML_NONET)) {
            throw new RuntimeException('Ошибка формата RSS');
        }
        $items = [];
        foreach ((new DOMXPath($doc))->query('/rss/channel/item') as $item) {
            $read = static fn($tag) => trim($item->getElementsByTagName($tag)->item(0)?->textContent ?? '');
            $full = $item->getElementsByTagNameNS('http://purl.org/rss/1.0/modules/content/', 'encoded');
            $items[] = [$read('link'), $read('title'), $read('pubDate'), trim($full->item(0)?->textContent ?? '')];
        }
        return $items;
    }

    private function html(string $html): DOMXPath
    {
        $doc = new DOMDocument();
        if ($html === '' || !@$doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET)) {
            throw new RuntimeException('Ошибка формата HTML');
        }
        return new DOMXPath($doc);
    }

    private function cards(string $html, string $host): array
    {
        $x = $this->html($html);
        $items = [];
        foreach ($x->query('//*[contains(@class,"news-card__content")]') as $card) {
            $a = $x->query('.//h3/a[@href]', $card)->item(0);
            $date = $x->query('.//time[@datetime]', $card)->item(0);
            if ($a && $date) {
                $href = $a->getAttribute('href');
                $url = str_starts_with($href, '/') ? 'https://' . $host . $href : $href;
                $items[] = [$url, $a->textContent, $date->getAttribute('datetime'), ''];
            }
        }
        return $items;
    }

    private function timestamp(string $date): int
    {
        $localDate = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date);
        // День недели из RSS проверяем отдельно. Иначе PHP может сдвинуть дату к следующему понедельнику.
        $time = $localDate
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('Europe/Moscow'))
            : DateTimeImmutable::createFromFormat('j M Y H:i:s O', substr($date, 5));
        if (!$time || DateTimeImmutable::getLastErrors() || (!$localDate && $time->format('D, ') !== substr($date, 0, 5))) {
            throw new RuntimeException('Не распознана дата');
        }
        return $time->getTimestamp();
    }

    private function clean(string $s): string
    {
        return trim(preg_replace('/[\s\p{Z}\p{C}]+/u', ' ', $s));
    }

    private function extract(string $host, string $html, bool $embedded): array
    {
        $x = $this->html($html);
        $selector = match ($host) {
            'edu.gov.ru' => '//*[contains(@class,"page-press__item-anounce") or contains(@class,"page-press__item-body")]',
            'edsoo.ru' => $embedded ? '//*[@data-elementor-type="wp-post"]' : '//article//*[contains(@class,"entry-content")]',
            'ikp-rao.ru' => '//*[contains(@class,"news-article-text")]',
            'fmc-spo.firpo.ru' => '//*[contains(@class,"article__text")]',
        };
        $links = $parts = [];
        foreach ($x->query($selector) as $root) {
            foreach ($x->query('.//script|.//style|.//nav|.//footer|.//form|.//figure|.//iframe|.//noscript|.//*[@hidden]', $root) as $node) {
                $node->parentNode->removeChild($node);
            }
            foreach ($x->query('.//a[@href]', $root) as $a) {
                $href = trim($a->getAttribute('href'));
                if (preg_match('~^/[^/]~', $href)) {
                    $href = 'https://' . $host . $href;
                }
                if (count($links) < 20 && str_starts_with($href, 'https://') && !str_contains($href, '@') && strlen($href) <= 1024
                    && filter_var($href, FILTER_VALIDATE_URL)) {
                    $links[$href] = $href;
                }
            }
            foreach ($x->query('.//p|.//li|.//br|.//div|.//h2|.//h3|.//blockquote|.//td', $root) as $node) {
                $node->appendChild($node->ownerDocument->createTextNode("\n"));
            }
            $parts[] = $root->textContent;
        }
        $lines = array_map([$this, 'clean'], explode("\n", implode("\n", $parts)));
        $text = implode("\n", array_filter($lines, 'strlen'));
        if (mb_strlen($text) < 160 || strlen($text) > 62000) {
            throw new RuntimeException('Недостаточный или слишком большой текст новости');
        }
        return [$text, array_values($links)];
    }
}
