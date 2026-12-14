<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/catalog-seo.php';
require_once __DIR__ . '/../includes/federal-competitions.php';

$competition = federalCompetitions()[$federalSlug ?? ''] ?? null;
if ($competition === null) catalogNotFound();

$path = federalCompetitionUrl($competition['slug']);
if (parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) !== $path) {
    header('Location: ' . $path, true, 301);
    exit;
}

$heading = $competition['title'];
$pageTitle = $heading . ' — условия участия и этапы';
$pageDescription = $competition['description'];
$canonicalUrl = rtrim(SITE_URL, '/') . $path;
$skipSeoPageMetadata = true;
$rdActivePage = 'konkursy';
$additionalCSS = ['/assets/css/competition-detail.css'];
$escape = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
$verifiedDate = new DateTimeImmutable($competition['verified_date']);

require __DIR__ . '/../includes/header-redesign.php';
?>
<section class="cd-hero">
    <div class="rd-wrap">
        <div class="rd-pill-row">
            <span class="rd-pill indigo">Справочная карточка</span>
            <span class="rd-pill">Сезон <?= $escape($competition['season']) ?> · <?= $escape($competition['status']) ?></span>
        </div>
        <h1 class="cd-hero-title"><?= $escape($heading) ?></h1>
        <p>Организатор — <?= $escape($competition['organizer']) ?>. Порядок подачи заявки указан в положении конкурса.</p>
        <p class="rd-hero-sub"><?= $escape($competition['description']) ?></p>
        <div class="cd-hero-cta">
            <a class="rd-btn rd-btn-primary" href="<?= $escape($competition['official_url']) ?>">Перейти к организатору</a>
            <a class="rd-btn rd-btn-ghost" href="<?= $escape($competition['regulation_url']) ?>">Открыть положение</a>
        </div>
    </div>
</section>

<div class="rd-section tight">
    <div class="rd-wrap cd-about-grid">
        <div class="rd-prose">
            <?php foreach ($competition['sections'] as $section): ?>
                <section style="margin-bottom:24px">
                    <h2 style="margin-bottom:8px"><?= $escape($section['heading']) ?></h2>
                    <p><?= $escape($section['text']) ?></p>
                </section>
            <?php endforeach; ?>
        </div>
        <aside class="cd-info-card rd-prose" aria-labelledby="official-sources">
            <h2 id="official-sources">Официальные источники</h2>
            <p>Название в положении — «<?= $escape($competition['official_title']) ?>».</p>
            <ul>
                <li><a href="<?= $escape($competition['evidence_url']) ?>">Публикация Минпросвещения</a></li>
                <?php foreach ($competition['sources'] ?? [] as $source): ?>
                    <li><a href="<?= $escape($source['url']) ?>"><?= $escape($source['label']) ?></a></li>
                <?php endforeach; ?>
            </ul>
            <p>Источники проверены <time datetime="<?= $escape($competition['verified_date']) ?>"><?= $verifiedDate->format('d.m.Y') ?></time></p>
            <a href="/konkursy/federalnye/">Все федеральные конкурсы</a>
        </aside>
    </div>
</div>
<?php require __DIR__ . '/../includes/footer-redesign.php'; ?>
