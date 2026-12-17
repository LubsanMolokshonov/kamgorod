<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/catalog-seo.php';
require_once __DIR__ . '/../includes/catalog-cards.php';
require_once __DIR__ . '/../includes/commercial-answers.php';
require_once __DIR__ . '/../includes/document-terms.php';
require_once __DIR__ . '/../includes/faq-helper.php';
initSession();
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$definitions = json_decode(file_get_contents(__DIR__ . '/../includes/seo-landing-data.json'), true);
$base = preg_replace('~page/[^/]+/$~', '', $path);
if (!isset($definitions[$base]) || $base === '/kursy/povyshenie-kvalifikatsii/nachalnaya-shkola/') catalogNotFound();
$entry = $definitions[$base];
$isPublication = str_starts_with($base, '/publikaciya-dlya-pedagogov/');
$isMethod = str_contains($base, 'metodicheskaya-razrabotka');
$section = str_starts_with($base, '/konkursy/') ? 'konkursy' : 'kursy';
$options = ['ac' => 'pedagogi'];
if ($section === 'kursy') $options['program_type'] = 'kpk';
try { $page = catalogPageNumber($_GET['page'] ?? 1); } catch (InvalidArgumentException $e) { catalogNotFound(); }
if (preg_match('~page/([^/]+)/$~', $path, $match)) { try { $page = catalogPageNumber($match[1]); } catch (InvalidArgumentException $e) { catalogNotFound(); } }
if ($isPublication && $page !== 1) catalogNotFound();
if ($page === 1 && $path !== $base) { header('Location: ' . $base, true, 301); exit; }
$items = []; $total = 0;
if ($section === 'konkursy') {
    $override = seoPageData($db, $base);
    if (empty($override['index_catalog']) || !competitionClassificationReady($db, $options)) $robotsContent = 'noindex,follow';
}
if (!$isPublication) {
    $listing = new CatalogListing($db, $section, $options);
    $total = $listing->count();
    if ($page > max(1,(int)ceil($total/CatalogListing::PAGE_SIZE))) catalogNotFound();
    $items = $listing->page($page);
    if ($total === 0) $robotsContent = 'noindex,follow';
}
$pageTitle = $entry['title'] . ($page > 1 ? ' — страница ' . $page : '');
$pageDescription = $entry['description'];
$canonicalUrl = rtrim(SITE_URL, '/') . catalogPageUrl($base,$page);
$rdActivePage = $isPublication ? 'zhurnal' : $section;
if ($isPublication) {
    $publicationTerms = publicationTerms(currentDocumentOffer($db, (float)PUBLICATION_CERTIFICATE_PRICE));
    $moderationText = 'Сначала материал проходит автоматическую проверку. При необходимости его проверяет редактор. Срок зависит от результата проверки и объёма доработок.';
    $faqItems = [
        ['q' => 'Где можно бесплатно опубликовать материал педагога?', 'a' => 'В нашем электронном журнале. Укажите автора, название и тему, затем <a href="/opublikovat/">отправьте файл на проверку</a>.'],
        ['q' => 'Сколько стоит свидетельство о публикации?', 'a' => $publicationTerms],
        ['q' => 'Сколько времени занимает проверка?', 'a' => $moderationText],
        ['q' => 'Можно ли приложить свидетельство к портфолио?', 'a' => 'Да. Уточните требования к типу публикации и подтверждающим документам у своей аттестационной комиссии.'],
        ['q' => 'Где прочитать опубликованные работы?', 'a' => 'Откройте <a href="/publikacii/">каталог опубликованных материалов</a>.'],
    ];
} elseif ($section === 'konkursy') {
    $subscriptionOnly = commercialSubscriptionOnly($db);
    $paymentText = competitionPaymentText($listing->priceSummary(), $subscriptionOnly);
    $faqItems = competitionCatalogFaq(competitionCatalogIntro('pedagogi'), $paymentText, $subscriptionOnly, true);
} else {
    $courseFacts = courseSelectionFacts($listing->courseMetadata(), CoursePriceAB::getVariant());
    $faqItems = courseSelectionFaq($courseFacts, 'kpk');
    $faqItems[] = ['q' => 'Какой документ я получу?', 'a' => 'После успешного завершения программы вы получите удостоверение о повышении квалификации.'];
}
$jsonLdArray = [buildFaqJsonLd($faqItems)];
include __DIR__ . '/../includes/header-redesign.php';
$e = static fn($v) => htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
?>
<div class="seo-landing">
<nav aria-label="Путь к странице"><a href="/">Главная</a> / <a href="<?= $isPublication ? '/zhurnal/' : '/'.$section.'/' ?>"><?= $isPublication ? 'Журнал' : ($section === 'kursy' ? 'Курсы' : 'Конкурсы') ?></a></nav>
<h1><?= $e(seoHeading($entry['h1'])) ?></h1>
<?= renderSeoEditorial($seoPage ?? []) ?>
<?php if ($isPublication): ?>
<section><h2>Условия публикации</h2><p>Размещайте собственные педагогические материалы с указанием автора. После успешной проверки материал размещается бесплатно. Свидетельство можно оформить отдельно по желанию.</p>
<?php if($isMethod): ?><p>Этот раздел предназначен для методических разработок: опишите образовательную задачу, аудиторию, цели, ход работы и ожидаемые результаты. Общие условия доступны на <a href="/publikaciya-dlya-pedagogov/">странице публикации для педагогов</a>.</p><?php endif; ?></section>
<section><h2>Этапы размещения</h2><ol><li>Подготовьте авторский материал и проверьте цитаты и ссылки.</li><li>Укажите название и данные автора, загрузите файл.</li><li>Проверьте статус после отправки. Позже статус будет доступен в личном кабинете.</li><li>После публикации при необходимости оформите свидетельство со страницы результата или из личного кабинета.</li></ol></section>
<section><h2>Стоимость</h2><p><?= $e($publicationTerms) ?> <a href="/podpiska/">Условия подписки</a></p></section>
<section><h2>Проверка и сроки модерации</h2><p><?= $e($moderationText) ?></p></section>
<section id="pravila"><h2>Требования к материалу</h2><p>Укажите автора, понятное название, педагогическую тему и аудиторию. Текст должен быть связан с образовательной практикой; заимствования оформляйте с указанием первоисточников. Не включайте персональные данные детей и чужие материалы без разрешения.</p>
<?php if($isMethod): ?><h3>Пример структуры методической разработки</h3><ol><li>Название, автор, предмет и возраст обучающихся.</li><li>Цель, задачи и планируемые результаты.</li><li>Оборудование и материалы.</li><li>Этапы занятия с действиями педагога и обучающихся.</li><li>Оценка результатов и список источников.</li></ol><p>При проверке важны соответствие заявленной теме, понятная последовательность работы и пригодность разработки для указанной аудитории.</p><?php endif; ?></section>
<section><h2>Допустимые форматы</h2><p>PDF, DOC или DOCX. Максимальный размер файла — 10 МБ. Проверьте читаемость текста, таблиц и иллюстраций перед отправкой.</p></section>
<section><h2>Образец свидетельства</h2><figure><img src="/assets/images/certificates/previews/cert-preview-1.svg" alt="Образец свидетельства о публикации педагогического материала" width="595" height="842" loading="eager"><figcaption>Образец оформления. В документе указываются сведения автора и опубликованного материала. Доступные варианты выбираются при оформлении.</figcaption></figure></section>
<section><h2>Сведения об издании</h2><p>Материалы размещаются в электронном педагогическом журнале. <a href="/svedeniya/">Сведения об организации</a>, <a href="/svedeniya/dokumenty/">документы и реквизиты</a> доступны на сайте.</p></section>
<section><h2>Редакция и эксперты</h2><p>Информация о специалистах размещена в разделе <a href="/team/">«Команда»</a>. Автоматическая проверка не означает, что материал проверен конкретным экспертом: имя редактора указывается только при подтверждённой проверке.</p></section>
<div class="seo-actions"><a href="/opublikovat/">Отправить материал на публикацию</a><?php if(!$isMethod): ?><a href="/publikaciya-dlya-pedagogov/metodicheskaya-razrabotka/">Опубликовать методическую разработку</a><?php endif; ?></div>
<?php else: ?>
<?php if($section === 'konkursy'): ?>
<p>Диплом можно включить в портфолио. Зачёт зависит от критериев вашей аттестационной комиссии. <?= $e($paymentText) ?></p>
<h2>Как выбрать конкурс для аттестации?</h2>
<ol>
  <li>Сверьте с критериями комиссии уровень мероприятия, срок проведения и требования к оценке работы.</li>
  <li>Проверьте роль участника. Для собственной разработки выбирайте конкурс для педагогов. Диплом ученика подтверждает его участие.</li>
  <li><?= $e(competitionProcessText()) ?> Если нужна независимая оценка, заранее проверьте, подходит ли такой формат.</li>
</ol>
<p><a href="#catalog">Подобрать конкурс</a> · <a href="/assets/images/diplomas/previews/diploma-1.svg">Посмотреть образец диплома</a></p>
<h2>Условия участия и документы</h2><p>Перед регистрацией проверьте тему, аудиторию, срок приёма заявок и формат работы в карточке конкурса. Если срок не указан, уточните его у организатора. После подтверждения оплаты или оформления по подписке скачайте электронный диплом в личном кабинете.</p>
<p><a href="/konkursy/pedagogi/">Все конкурсы для педагогов</a> · <a href="/svedeniya/dokumenty/">Документы и реквизиты организации</a></p>
<h2>Актуальные конкурсы</h2>
<?php else: ?>
<p>Программы повышения квалификации для педагогов проходят дистанционно. После успешного завершения вы получите удостоверение.</p>
<?php if ($courseFacts['hours'] !== '' && $courseFacts['price'] !== ''): ?>
<p>Объём программ — <?= $e($courseFacts['hours']) ?> Стоимость — <?= $e($courseFacts['price']) ?>.</p>
<?php endif; ?>
<p><a href="#catalog">Подобрать программу</a> · <?= courseDocumentSamples('kpk') ?> · <a href="/kursy/perepodgotovka/">Профессиональная переподготовка</a></p>
<h2>Подберите программу по предмету</h2>
<?php
require_once __DIR__.'/../classes/AudienceSpecialization.php';
$subjects=(new AudienceSpecialization($db))->getActiveByCoursesProgramType('kpk');
?><nav class="seo-actions" aria-label="Курсы по предметам"><?php foreach($subjects as $subject): ?><a href="<?= $e(buildSeoUrl('kursy',['program_type'=>'kpk','as'=>$subject['slug']])) ?>"><?= $e($subject['name']) ?></a><?php endforeach; ?></nav>
<h2>Формат, зачисление и итоговый документ</h2><p>Обучение проходит дистанционно. В карточке программы указаны часы, стоимость, преподаватели, содержание и итоговый документ. Условия начала обучения, ближайший старт и необходимые документы уточните при зачислении.</p><p>Выберите программу, ознакомьтесь с условиями, отправьте заявку и следуйте порядку оформления и оплаты. <a href="/svedeniya/dokumenty/">Основания образовательной деятельности</a> и <a href="/team/">сведения о преподавателях</a> доступны отдельно.</p>
<h2>Программы повышения квалификации</h2>
<?php endif; ?>
<div id="catalog" class="rd-grid"><?= renderCatalogCards($section,$items) ?></div>
<?= renderCatalogPagination(['base'=>$base,'page'=>$page,'q'=>''],$total) ?>
<?php endif; ?>
<section>
<h2>Вопросы и ответы</h2>
<?php foreach ($faqItems as $item): ?>
<details><summary><?= $item['q'] ?></summary><p><?= $item['a'] ?></p></details>
<?php endforeach; ?>
</section>
<?php if ($section === 'konkursy') { require_once __DIR__.'/../includes/competition-presentation.php'; echo competitionRelatedLinks($base); } ?>
</div>
<?php include __DIR__.'/../includes/footer-redesign.php'; ?>
