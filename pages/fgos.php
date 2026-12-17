<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/fgos-guide.php';
$guidePath = (string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
$guidePages = fgosGuidePages();
if (!isset($guidePages[$guidePath])) {
    if (isset($guidePages[$guidePath . '/']) && in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
        $query = $_SERVER['QUERY_STRING'] ?? '';
        header('Location: ' . $guidePath . '/' . ($query !== '' ? '?' . $query : ''), true, 301);
        exit;
    }
    require __DIR__ . '/404.php';
    return;
}

require_once __DIR__ . '/../config/config.php';
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/session.php';
$guide = $guidePages[$guidePath];
$home = $guide['file'] === 'home';
$program = $guide['file'] === 'program';
$career = $guide['file'] === 'career';
$fgosGuideActive = $useRedesignBody = true;
$rdActivePage = 'fgos';
$canonicalUrl = rtrim(SITE_URL, '/') . $guidePath;
$pageTitle = $guide['title'] . ' | ФГОС-практикум';
$pageDescription = $guide['description'];
$additionalCSS = ['/assets/css/fgos-guide.css'];
$additionalJS = ['/assets/js/fgos-guide.js'];
$offer = fgosCourse($db, $guide['course']);
$related = array_keys(fgosBlogLinks(), $guidePath, true);
$relatedArticle = null;
if ($related) {
    $stmt = $db->prepare("SELECT slug, title FROM publications WHERE slug = ? AND source = 'blog'
        AND status = 'published' AND noindex = 0 AND indexable_at <= DATE_ADD(UTC_TIMESTAMP(), INTERVAL 3 HOUR)
        AND COALESCE(redirect_to_slug,'') = '' AND published_at <= DATE_ADD(UTC_TIMESTAMP(), INTERVAL 3 HOUR)");
    $stmt->execute([$related[0]]);
    $relatedArticle = $stmt->fetch();
}

$ogType = $home ? 'website' : 'article';
$schema = [
    '@context' => 'https://schema.org', '@type' => $home ? 'CollectionPage' : 'Article',
    'url' => $canonicalUrl, 'inLanguage' => 'ru-RU', 'description' => $pageDescription,
    'name' => $guide['h1'], 'dateModified' => $guide['updated'],
    'author' => ['@type'=>'Organization', 'name'=>FGOS_GUIDE_EDITOR],
    'publisher' => ['@type'=>'Organization', 'name'=>'ФГОС-практикум', 'url'=>SITE_URL],
    'citation' => array_merge(array_column(FGOS_GUIDE_DOCS, 'url'), array_values($guide['sources'] ?? [])),
];
if ($home) {
    foreach ($guidePages as $path => $entry) {
        if ($path === $guidePath) continue;
        $schema['hasPart'][] = ['@type'=>'Article', 'name'=>$entry['h1'], 'url'=>rtrim(SITE_URL, '/') . $path];
    }
} else {
    $schema['headline'] = $guide['h1'];
    $schema['mainEntityOfPage'] = $canonicalUrl;
}
$jsonLdArray = [$schema];

// Оглавление и ссылки в нём строятся из тех же разделов, которые видит читатель.
ob_start();
if ($program) require __DIR__ . '/../includes/fgos-content/age-picker.php';
require __DIR__ . '/../includes/fgos-content/' . $guide['file'] . '.php';
$bodyHtml = ob_get_clean();
preg_match_all('~<section\b[^>]*\bid="([a-z0-9-]+)"[^>]*>\s*<h2>(.*?)</h2>~su', $bodyHtml, $sections, PREG_SET_ORDER);
require __DIR__ . '/../includes/header.php';
?>
<div class="fg-wrap rd-wrap" data-guide="<?= fgosEscape($guidePath) ?>">
    <header class="fg-banner <?= $home ? 'fg-cover' : '' ?>">
        <div>
            <span class="fg-kicker"><?= fgosIcon($career ? 'career' : 'book') ?> <?= $career ? 'Профессия воспитателя' : ($home ? 'Дошкольное образование' : fgosEscape($guide['label'])) ?></span>
            <h1><?= fgosEscape($guide['h1']) ?></h1>
            <p><?= fgosEscape($guide['lead']) ?></p>
            <div class="fg-actions">
                <?php if ($career): ?>
                    <a class="fg-button" href="#retraining">Нужна ли мне переподготовка?</a>
                    <?php if ($offer): ?><a class="fg-button fg-secondary" href="#course">Программа на 620 часов</a><?php endif; ?>
                    <a class="fg-link" href="#print">Список документов ↓</a>
                <?php else: ?>
                    <a class="fg-button fg-js" href="#assistant" data-mode="ask"><?= fgosIcon('ask') ?> Спросить ИИ</a>
                    <a class="fg-button fg-secondary fg-js" href="#assistant" data-mode="search"><?= fgosIcon('search') ?> Найти пункт</a>
                    <?php if (!empty($guide['tool'])): ?><a class="fg-link" href="#print">К листу для печати ↓</a><?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
        <?php if ($home): ?><img src="/assets/images/fgos-books.svg" width="510" height="330" alt=""><?php endif; ?>
    </header>

    <?php if ($home): ?>
        <?= $bodyHtml ?>
    <?php else: ?>
        <div class="fg-layout">
            <nav class="fg-toc" aria-label="На этой странице">
                <details open>
                    <summary>На этой странице</summary>
                    <?php foreach ($sections as [, $anchor, $heading]): ?>
                        <a href="#<?= $anchor ?>"><?= strip_tags($heading) ?></a>
                    <?php endforeach; ?>
                    <a href="#assistant" data-mode="ask" class="fg-js">ИИ-помощник</a>
                    <a href="#sources">Первоисточники</a>
                </details>
            </nav>
            <article class="fg-article"><?= $bodyHtml ?></article>
        </div>
    <?php endif; ?>

    <?php require __DIR__ . '/../includes/fgos-content/assistant.php'; ?>

    <section class="fg-shelf">
        <h2><?= $home ? 'Для работы в группе' : 'Ещё в справочнике' ?></h2>
        <div class="fg-tiles">
            <?php foreach ($guidePages as $path => $entry):
                if ($guidePath === $path || $path === '/fgos/' || ($home && (empty($entry['tool']) || $entry['file'] === 'career'))) continue; ?>
                <a href="<?= $path ?>">
                    <?= fgosIcon(isset($entry['tool']) ? $entry['file'] : 'book') ?>
                    <div><h3><?= fgosEscape($entry['label']) ?></h3>
                        <span><?= fgosEscape($entry['tool'] ?? $entry['h1']) ?></span></div>
                    <?= fgosIcon('arrow') ?>
                </a>
            <?php endforeach; ?>
        </div>
        <?php if ($relatedArticle): ?>
            <p>В блоге — <a class="fg-link" href="/blog/<?= rawurlencode($relatedArticle['slug']) ?>/"><?= fgosEscape($relatedArticle['title']) ?></a></p>
        <?php endif; ?>
    </section>

    <?php if ($offer && !$career) require __DIR__ . '/../includes/fgos-content/course.php'; ?>

    <section id="sources" class="fg-sources">
        <h2>Документы и проверка материала</h2>
        <?php foreach (FGOS_GUIDE_DOCS as $document): ?>
            <p><a href="<?= $document['url'] ?>" target="_blank" rel="noopener noreferrer"><?= $document['name'] ?> <?= fgosIcon('external') ?></a>
                <?= fgosEscape($document['order']) ?>
                <?php if (isset($document['backup'])): ?>
                    <a href="<?= fgosEscape($document['backup']) ?>" target="_blank" rel="noopener noreferrer">Копия в Минюсте <?= fgosIcon('external') ?></a>
                <?php endif; ?></p>
        <?php endforeach; ?>
        <?php foreach ($guide['sources'] ?? [] as $label => $url): ?>
            <p><a href="<?= fgosEscape($url) ?>" target="_blank" rel="noopener noreferrer"><?= fgosEscape($label) ?> <?= fgosIcon('external') ?></a></p>
        <?php endforeach; ?>
        <p><?= FGOS_GUIDE_EDITOR ?> · Сверено <time datetime="<?= FGOS_GUIDE_CHECKED ?>"><?= date('d.m.Y', strtotime(FGOS_GUIDE_CHECKED)) ?></time></p>
        <details><summary>Как мы готовим справочник</summary>
            <p>Это редакционное пособие. При подготовке примеров и систематизации документов мы использовали ИИ. Ссылки на пункты ведут к источникам. Идеи для группы и листы для печати можно менять под свою программу.</p>
            <p>14 декабря 2026 года. Первая версия по дошкольному образованию. Об ошибке можно <a href="/pages/contacts.php">сообщить редакции</a>.</p>
        </details>
    </section>
</div>
<?php require __DIR__ . '/../includes/footer-redesign.php'; ?>
