<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/../classes/NewsSources.php';

function newsAssert(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function newsFeed(array $items): string
{
    $xml = '<rss xmlns:content="http://purl.org/rss/1.0/modules/content/"><channel>';
    foreach ($items as [$url, $date, $content]) {
        $xml .= '<item><title>Сообщение для педагогов</title><link>' . $url . '</link>'
            . '<description>Анонс не заменяет текст новости</description><pubDate>' . $date . '</pubDate>'
            . '<content:encoded><![CDATA[' . $content . ']]></content:encoded></item>';
    }
    return $xml . '</channel></rss>';
}

// Изолированные ответы. Любой запрос вне явного списка завершает тест.
$date = 'Mon, 14 Dec 2020 10:11:12 +0300';
$edu = 'https://edu.gov.ru/press/125/novost/';
$edsoo = 'https://edsoo.ru/2020/12/14/%f0%9f%8e%84-test/';
$ikp = 'https://ikp-rao.ru/report/';
$spo = 'https://fmc-spo.firpo.ru/news/news_52.html';
$body = '<p>' . str_repeat('Сведения об экзамене. ', 12) . '</p><p>Место проведения и дата.</p>';
$links = '<a href="/docs/2020.pdf">Условия</a><a href="/docs/2020.pdf">Подробнее</a>'
    . '<a href="javascript:alert(0)"></a><a href="https://login@example.com/"></a>';
$noise = '<nav>Меню</nav><div hidden>Скрыто</div><script>window.location=1</script><style>body{}</style>'
    . '<figure><figcaption>Фото</figcaption></figure>';
$mock = [
    'https://edu.gov.ru/robots.txt' => "User-agent: *\nDisallow: /press/124/\nUser-agent: YandexNews\nDisallow: /",
    'https://edu.gov.ru/press/_rss/' => newsFeed([[$edu, $date, ''], [$edu, $date, '']]),
    $edu => '<a href="https://other.ru/">Меню</a><div class="page-press__item-anounce"><p>Введение</p></div>'
        . '<div class="page-press__item-body">' . $noise . $body . $links . '</div><footer>Реклама</footer>',
    'https://edsoo.ru/robots.txt' => "User-agent: *\nDisallow: /2020/\nUser-agent: *\nAllow: /2020/12/14/",
    'https://edsoo.ru/feed/' => newsFeed([[$edsoo, $date, '<div data-elementor-type="wp-post">' . $body . '</div>']]),
    'https://ikp-rao.ru/robots.txt' => "User-agent: *\nDisallow: /\nUser-agent: FGOS-Praktikum-News\nAllow: /",
    'https://ikp-rao.ru/feed/' => newsFeed([[$ikp, $date, '<div class="news-article-text">' . $body . '</div>Реклама']]),
    'https://fmc-spo.firpo.ru/robots.txt' => "User-agent: *\nDisallow: /*.pdf$\n",
    'https://fmc-spo.firpo.ru/news/' => '<div class="news-card__content"><time datetime="2020-12-14"></time>'
        . '<h3><a href="/news/news_52.html">Новая программа СПО</a></h3></div>',
    $spo => '<div class="article__text">' . $body . '</div>',
];
$messages = $calls = [];
$log = static function (string $name, string $status, string $details) use (&$messages): void {
    $messages[$name] = $status;
};
$source = new NewsSources(null, static function (string $url) use (&$mock, &$calls): string {
    $calls[] = $url;
    newsAssert(isset($mock[$url]), "Неожиданный адрес $url");
    return $mock[$url];
});
$since = strtotime('2020-12-13 UTC');
$rows = array_column($source->collect($since, $log), null, 'source_url');
newsAssert(count($messages) === 4 && !in_array('error', $messages, true), 'Проверка всех источников');
newsAssert(count($rows) === 4 && array_count_values($calls)[$edu] === 1, 'Исключение совпадающих адресов');
newsAssert($rows[$edu]['source_date'] === '2020-12-14 07:11:12', 'Время RSS в UTC');
newsAssert($rows[$spo]['source_date'] === '2020-12-13 21:00:00', 'Дата СПО в Москве');
newsAssert($rows[$edu]['source_links'] === ['https://edu.gov.ru/docs/2020.pdf'], 'Ссылки из текста без дублей');
newsAssert(str_starts_with($rows[$edu]['source_text'], "Введение\n"), 'Захвачен вводный абзац');
foreach ($rows as $item) {
    newsAssert(str_contains($item['source_text'], 'Место проведения и дата.'), 'Захвачен полный текст');
    newsAssert(!preg_match('/Анонс|Меню|Реклама|Фото|Скрыто|window|body|</', $item['source_text']), 'Служебные блоки исключены');
}
$calls = [];
newsAssert($source->collect($since, $log, 12, array_fill_keys(array_keys($rows), true)) === [], 'Повторный обход известных URL пропущен');
newsAssert($source->collect(strtotime('2020-12-15 UTC'), $log) === [], 'Ограничение давности');
newsAssert(!in_array($edu, $calls, true) && !in_array($spo, $calls, true), 'Старые статьи не скачиваются');

$mock['https://edu.gov.ru/press/_rss/'] = newsFeed([
    ['https://edu.gov.ru.example.org/press/123/fake/', $date, ''],
    ['https://edu.gov.ru@other.ru/press/123/fake/', $date, ''],
    ['http://edu.gov.ru/press/123/fake/', $date, ''],
    ['https://edu.gov.ru/press/125/%2e%2e/', $date, ''],
    ['https://edu.gov.ru/press/124/denied/', $date, ''],
    [$edu, 'Tue, 14 Dec 2020 10:11:12 +0300', ''],
    [$edu, gmdate(DATE_RSS, time() + 600), ''],
]);
$mock['https://ikp-rao.ru/feed/'] = '<!DOCTYPE rss SYSTEM "file:///example"><rss/>';
$mock['https://edsoo.ru/robots.txt'] = "User-agent: *\nDisallow: /feed/*";
$calls = [];
$rows = $source->collect($since, $log);
newsAssert(count($rows) === 1 && $rows[0]['source_url'] === $spo, 'Проблемный источник не мешает остальным');
newsAssert(!in_array($edu, $calls, true) && !in_array('https://edsoo.ru/feed/', $calls, true), 'Проверка до запроса');
newsAssert(array_count_values($messages) === ['error' => 3, 'ok' => 1], 'Ошибки записаны отдельно по источникам');
echo "OK: сбор новостей из четырёх источников, даты, фильтрация, очистка и изоляция ошибок.\n";
