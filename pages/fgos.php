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

$guide = $guidePages[$guidePath];
$school = $guide['file'] === 'school';
if ($school) require __DIR__ . '/../includes/fgos-school/context.php';

require_once __DIR__ . '/../config/config.php';
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/session.php';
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
if ($school || $home) $additionalCSS[] = '/assets/css/fgos-school.css';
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

$collection = $home || ($school && in_array($schoolView, ['school','library','program'], true));
$ogType = $collection ? 'website' : 'article';
$schema = [
    '@context' => 'https://schema.org', '@type' => $collection ? 'CollectionPage' : 'Article',
    'url' => $canonicalUrl, 'inLanguage' => 'ru-RU', 'description' => $pageDescription,
    'name' => $guide['h1'], 'dateModified' => $guide['updated'],
    'author' => ['@type'=>'Organization', 'name'=>FGOS_GUIDE_EDITOR],
    'publisher' => ['@type'=>'Organization', 'name'=>'ФГОС-практикум', 'url'=>SITE_URL],
    'citation' => array_merge(array_column($school ? $schoolDocs : FGOS_GUIDE_DOCS, 'url'), array_values($guide['sources'] ?? [])),
];
if ($collection) {
    foreach ($guidePages as $path => $entry) {
        if ($path === $guidePath || !str_starts_with($path, $guidePath) || substr_count(substr($path, strlen($guidePath)), '/') !== 1) continue;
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
if ($school) require __DIR__ . '/../includes/fgos-school/view.php';
else require __DIR__ . '/../includes/fgos-content/' . $guide['file'] . '.php';
$bodyHtml = ob_get_clean();
preg_match_all('~<section\b[^>]*\bid="([a-z0-9-]+)"[^>]*>\s*<h2>(.*?)</h2>~su', $bodyHtml, $sections, PREG_SET_ORDER);
require __DIR__ . '/../includes/header.php';
?>
<div class="fg-wrap rd-wrap" data-guide="<?= fgosEscape($guidePath) ?>"<?php if ($school): ?> data-school="<?= fgosEscape(json_encode($schoolContext, JSON_UNESCAPED_UNICODE)) ?>"<?php endif; ?>>
    <header class="fg-banner <?= $home ? 'fg-cover' : ($school && $schoolView === 'school' ? 'school-cover' : '') ?>">
        <div>
            <span class="fg-kicker"><?= fgosIcon($career ? 'career' : 'book') ?> <?= $career ? 'Профессия воспитателя' : ($home ? 'Детский сад и школа' : ($school ? 'Школа · ' . SCHOOL_YEAR . ' учебный год' : fgosEscape($guide['label']))) ?></span>
            <h1><?= fgosEscape($guide['h1']) ?></h1>
            <?php if ($school && $schoolProgram): ?>
                <p><?= $schoolGrade ?> класс · <?= SCHOOL_LEVELS[$schoolLevel] ?> уровень<?= $schoolLesson ? ' · ' . fgosEscape($schoolLesson['title']) : '' ?></p>
            <?php else: ?>
                <p><?= fgosEscape($guide['lead']) ?></p>
            <?php endif; ?>
            <?php if ($school && $schoolView === 'school') require __DIR__ . '/../includes/fgos-school/picker.php'; ?>
            <div class="fg-actions">
                <?php if ($career): ?>
                    <a class="fg-button" href="#retraining">Нужна ли мне переподготовка?</a>
                    <?php if ($offer): ?><a class="fg-button fg-secondary" href="#course">Программа на 620 часов</a><?php endif; ?>
                    <a class="fg-link" href="#print">Список документов ↓</a>
                <?php else: ?>
                    <?php if ($school && $schoolProgram): ?>
                        <?php if ($schoolLesson): ?><a class="fg-button" href="#lesson">Урок и материалы Word ↓</a>
                        <?php else: ?><a class="fg-button" href="#tools">Задание с ответом ↓</a><?php endif; ?>
                        <a class="fg-link" href="#result">К результатам ↓</a>
                    <?php elseif ($school && $schoolView === 'library'): ?>
                        <a class="fg-button" href="<?= SCHOOL_FILES ?>vse-49-komplektov.zip" data-file="all.zip" download>↓ Все 49 комплектов (ZIP)</a>
                    <?php elseif (($guide['method'] ?? '') === 'zavuch'): ?>
                        <a class="fg-button" href="#print">Лист проверки ↓</a>
                    <?php endif; ?>
                    <a class="fg-button fg-js" href="#assistant" data-mode="ask"><?= fgosIcon('ask') ?> Спросить ИИ</a>
                    <a class="fg-button fg-secondary fg-js" href="#assistant" data-mode="search"><?= fgosIcon('search') ?> Найти пункт</a>
                    <?php if ($school && $schoolView === 'school'): ?><a class="fg-link" href="<?= SCHOOL_ROOT ?>zavuch/">Для завуча <?= fgosIcon('arrow') ?></a><?php endif; ?>
                    <?php if (!empty($guide['tool'])): ?><a class="fg-link" href="#print">К листу для печати ↓</a><?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
        <?php if ($home): ?><img src="/assets/images/fgos-books.svg" width="510" height="330" alt=""><?php endif; ?>
    </header>

    <?php if ($home || ($school && in_array($schoolView, ['school','library'],true))): ?>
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

    <?php if ($school): ?>
        <section class="fg-shelf">
            <h2>Ещё в школьном справочнике</h2>
            <?php schoolNextLinks($schoolStage, $guidePath); ?>
    <?php else: ?>
    <section class="fg-shelf">
        <h2><?= $home ? 'Для работы в группе' : 'Ещё в справочнике' ?></h2>
        <div class="fg-tiles">
            <?php foreach ($guidePages as $path => $entry):
                if ($entry['file'] === 'school' || $guidePath === $path || $path === '/fgos/' || ($home && (empty($entry['tool']) || $entry['file'] === 'career'))) continue; ?>
                <a href="<?= $path ?>">
                    <?= fgosIcon(isset($entry['tool']) ? $entry['file'] : 'book') ?>
                    <div><h3><?= fgosEscape($entry['label']) ?></h3>
                        <span><?= fgosEscape($entry['tool'] ?? $entry['h1']) ?></span></div>
                    <?= fgosIcon('arrow') ?>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
        <?php if ($relatedArticle): ?>
            <p>В блоге — <a class="fg-link" href="/blog/<?= rawurlencode($relatedArticle['slug']) ?>/"><?= fgosEscape($relatedArticle['title']) ?></a></p>
        <?php endif; ?>
    </section>

    <?php if ($offer && !$career) require __DIR__ . '/../includes/fgos-content/course.php'; ?>

    <section id="sources" class="fg-sources">
        <h2>Документы и проверка материала</h2>
        <?php foreach (($school ? $schoolDocs : FGOS_GUIDE_DOCS) as $document): ?>
            <p><a href="<?= fgosEscape($document['url']) ?>" target="_blank" rel="noopener noreferrer"><?= fgosEscape($document['name']) ?> <?= fgosIcon('external') ?></a>
                <?= fgosEscape($document['order']) ?>
                <?php if (isset($document['edition'])): ?> · Редакция от <?= fgosEscape($document['edition']) ?>
                    <a href="<?= fgosEscape($document['consolidated']) ?>" rel="noopener noreferrer" target="_blank">Текст с изменениями</a>
                    <?php if ($document['pdfUrl'] !== $document['url']): ?>
                        · <a href="<?= fgosEscape($document['pdfUrl']) ?>" target="_blank" rel="noopener noreferrer">Приказ о поправках</a>
                    <?php endif; ?>
                    <?php if ($document['id'] === 'fgos-soo-414'): ?> · Для 10 класса с 2027/28 года<?php endif; ?>
                <?php endif; ?>
                <?php if (isset($document['backup'])): ?>
                    <a href="<?= fgosEscape($document['backup']) ?>" target="_blank" rel="noopener noreferrer">Копия в Минюсте <?= fgosIcon('external') ?></a>
                <?php endif; ?></p>
        <?php endforeach; ?>
        <?php foreach ($guide['sources'] ?? [] as $label => $url): ?>
            <p><a href="<?= fgosEscape($url) ?>" target="_blank" rel="noopener noreferrer"><?= fgosEscape($label) ?> <?= fgosIcon('external') ?></a></p>
        <?php endforeach; ?>
        <?php if ($school): ?>
            <p><?= FGOS_GUIDE_EDITOR ?> · Материал подготовлен <time datetime="<?= $guide['updated'] ?>"><?= date('d.m.Y', strtotime($guide['updated'])) ?></time></p>
            <details><summary>Откуда взяты тексты и задания</summary>
                <p>Поиск работает по выдержкам из документов. Номер страницы ведёт в PDF. Таблицы, варианты учебного плана и программы родных языков смотрите в полном тексте ФОП.</p>
                <p>Задания и материалы Word мы подготовили с помощью ИИ. Это примеры для урока. Вы можете изменить их под свой класс. <a href="/pages/contacts.php">Сообщить об ошибке</a></p>
            </details>
        <?php else: ?>
        <p><?= FGOS_GUIDE_EDITOR ?> · Сверено <time datetime="<?= FGOS_GUIDE_CHECKED ?>"><?= date('d.m.Y', strtotime(FGOS_GUIDE_CHECKED)) ?></time></p>
        <details><summary>Как мы готовим справочник</summary>
            <p>Это редакционное пособие. При подготовке примеров и систематизации документов мы использовали ИИ. Ссылки на пункты ведут к источникам. Идеи для группы и листы для печати можно менять под свою программу.</p>
            <p>14 декабря 2026 года. Первая версия по дошкольному образованию. Об ошибке можно <a href="/pages/contacts.php">сообщить редакции</a>.</p>
        </details>
        <?php endif; ?>
    </section>
</div>
<?php require __DIR__ . '/../includes/footer-redesign.php'; ?>
