<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/catalog-seo.php';
require_once __DIR__ . '/../includes/catalog-choice-content.php';
$pageTitle = 'Начальная школа — конкурсы, олимпиады и курсы для педагогов';
$pageDescription = 'Выберите конкурсы, олимпиады и программы повышения квалификации для начальной школы. Отдельные разделы для педагогов и учащихся 1–4 классов.';
$canonicalUrl = rtrim(SITE_URL, '/') . '/nachalnaya-shkola/';
$catalogChoice = catalogChoiceContent('/nachalnaya-shkola/');
include __DIR__ . '/../includes/header-redesign.php';
?>
<div class="seo-landing"><h1><?= catalogChoiceEscape($catalogChoice['h1'] ?? 'Начальная школа: материалы и мероприятия для педагогов и учеников') ?></h1>
<div class="catalog-choice">
    <p><?= catalogChoiceEscape($catalogChoice['intro']) ?></p>
    <?php renderCatalogChoiceContent($catalogChoice); ?>
</div>
<h2 id="pedagogi">Для педагогов начальных классов</h2><nav class="seo-actions" aria-labelledby="pedagogi">
<a href="/konkursy/pedagogi/nachalnaya-shkola/">Конкурсы работ учителей начальных классов</a>
<a href="/olimpiady/pedagogi/nachalnaya-shkola/">Олимпиады для педагогов</a>
<a href="/vebinary/pedagogi/nachalnaya-shkola/">Вебинары для педагогов</a>
<a href="/kursy/povyshenie-kvalifikatsii/nachalnaya-shkola/">Повышение квалификации</a>
<a href="/kursy/perepodgotovka/nachalnaya-shkola/">Профессиональная переподготовка</a>
<a href="/kursy/nachalnaya-shkola/">Все программы: КПК и переподготовка</a></nav>
<h2 id="olimpiady-shkolnikov">Олимпиады для учеников</h2><nav class="seo-actions" aria-labelledby="olimpiady-shkolnikov">
<?php for($grade=1;$grade<=4;$grade++): ?>
<a href="/olimpiady/shkolnikam/<?= $grade ?>-klass/"><?= $grade ?> класс</a>
<?php endfor; ?></nav>
<p>Пройти олимпиаду можно бесплатно. Условия оформления именного диплома указаны в карточке олимпиады.</p>
</div>
<?php include __DIR__.'/../includes/footer-redesign.php'; ?>
