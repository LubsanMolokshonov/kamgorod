<?php
/**
 * Landing Page для типа аудитории (направление конкурсов)
 * URL: /dou, /nachalnaya-shkola, /srednyaya-starshaya-shkola, /spo
 *
 * Дизайн зеркалит листинг конкурсов (/konkursy/, competitions.php) —
 * единая фирменная дизайн-система rd-* (assets/css/redesign.css).
 */

session_start();
header('Content-Type: text/html; charset=UTF-8');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/Competition.php';
require_once __DIR__ . '/../classes/AudienceType.php';
require_once __DIR__ . '/../classes/AudienceSpecialization.php';
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/url-helper.php';
require_once __DIR__ . '/../includes/catalog-seo.php';
require_once __DIR__ . '/../includes/catalog-cards.php';
require_once __DIR__ . '/../includes/competition-presentation.php';

// Как в каталоге: скрываем поштучную цену для подписчиков и в варианте с оформлением только по подписке.
require_once __DIR__ . '/../classes/PricingMode.php';
require_once __DIR__ . '/../classes/SubscriptionService.php';
$pmUserId = $_SESSION['user_id'] ?? null;
$pmIsSubscriber = $pmUserId ? (new SubscriptionService($db))->coversCertificates((int)$pmUserId) : false;
$pmSubscriptionOnly = PricingMode::isSubscriptionOnly() || $pmIsSubscriber;

// Параметры
$audienceSlug   = $_GET['slug'] ?? '';
$category       = $_GET['category'] ?? 'all';
$specialization = $_GET['specialization'] ?? '';

// Инициализация объектов
$audienceTypeObj = new AudienceType($db);
$audienceSpecObj = new AudienceSpecialization($db);
$competitionObj  = new Competition($db);

// Получить тип аудитории
$audienceType = $audienceTypeObj->getBySlug($audienceSlug);
if (!$audienceType) {
    catalogNotFound();
}

// Специализации для данного типа аудитории
$specializations = $audienceTypeObj->getSpecializations($audienceType['id']);

// Валидация категории
$validCategories = array_keys(COMPETITION_CATEGORIES);
if ($category !== 'all' && !in_array($category, $validCategories)) {
    $category = 'all';
}

$catalogOptions = ['at'=>$audienceSlug, 'category'=>$category === 'all' ? '' : $category, 'as'=>$specialization];
if (!catalogOptionsExist($db,$catalogOptions)) catalogNotFound();
try { $currentPage = catalogPageNumber($_GET['page'] ?? 1); } catch (InvalidArgumentException $e) { catalogNotFound(); }
$q = is_string($_GET['q'] ?? '') ? trim($_GET['q'] ?? '') : '';
$catalogRequest = ['base'=>'/'.$audienceSlug.'/','page'=>$currentPage,'q'=>$q,'query'=>array_filter(['category'=>$category === 'all' ? '' : $category,'specialization'=>$specialization])];
if ($audienceSlug === 'dou') $catalogOptions['archive_selection'] = 'dou';
$archiveCatalogCopy = $currentPage === 1 ? (seoCatalogArchive()['a05'][$catalogRequest['base']] ?? []) : [];
$listing = new CatalogListing($db,'konkursy',$catalogOptions,$q);
$perPage = CatalogListing::PAGE_SIZE;
$totalCompetitions=$listing->count();
if($currentPage>max(1,(int)ceil($totalCompetitions/$perPage))) catalogNotFound();
$competitions=$listing->page($currentPage);
$hasMore=$totalCompetitions>$currentPage*$perPage;
$minimumPrice = $totalCompetitions > 0 && !$pmSubscriptionOnly
    ? formatRub($listing->minimumCompetitionPrice())
    : '';
$paymentHint = $pmIsSubscriber ? 'Диплом входит в вашу подписку.' : 'Диплом можно оформить по подписке.';
if (!$pmSubscriptionOnly) {
    $paymentHint = 'Проверьте итоговую стоимость в форме оформления.';
    if ($minimumPrice !== '') {
        $paymentHint = 'Оформление от ' . $minimumPrice . '. ' . $paymentHint;
    }
}

// Генерация H1 с правильным падежом.
// Фоллбэк-словарь на случай, если target_participants_genitive не заполнено.
$genitiveFallbacks = [
    'dou' => 'воспитателей и педагогов дошкольного образования',
    'nachalnaya-shkola' => 'учителей начальных классов',
    'srednyaya-starshaya-shkola' => 'учителей предметников средней и старшей школы',
    'spo' => 'преподавателей колледжей и техникумов'
];
$genitiveForm = $audienceType['target_participants_genitive']
    ?? $genitiveFallbacks[$audienceSlug]
    ?? mb_strtolower($audienceType['name']);

$heroTitle = 'Конкурсы для ' . $genitiveForm;

// Meta / redesign-переменные шапки
$pageTitle       = $heroTitle . ' | ' . SITE_NAME;
$pageDescription = $audienceType['description'];
$canonicalUrl = SITE_URL . catalogPageUrl('/'.$audienceSlug.'/', $currentPage);
if($currentPage>1) $pageTitle .= ' — страница '.$currentPage;
if($q !== '' || $category !== 'all' || $specialization !== '') $noindex=true;
$ogImage         = SITE_URL . '/assets/images/og-competitions.jpg';
$rdActivePage    = 'konkursy';
$additionalCSS   = ['/assets/css/competition-detail.css'];
$earlyHeadScripts = ['<script>' . file_get_contents(__DIR__ . '/../assets/js/catalog-scroll.js') . '</script>'];
$h1Html          = htmlspecialchars($heroTitle, ENT_QUOTES, 'UTF-8');

if ($totalCompetitions === 0) {
    $noindex = true;
}

// Лёгкий массив для клиентского поиска / догрузки


// Видимые ответы и FAQPage формируются из одного набора.
require_once __DIR__ . '/../includes/faq-helper.php';
$faqItems = [
    ['q' => 'Подходит ли диплом для аттестации педагога?', 'a' => 'Диплом можно включить в портфолио. Возможность его учёта уточните по требованиям вашей аттестационной комиссии.'],
    ['q' => 'Когда можно скачать диплом?', 'a' => 'После подтверждения оплаты или оформления по подписке готовый диплом доступен в личном кабинете.'],
    ['q' => 'Сколько стоит оформление?', 'a' => $paymentHint],
    ['q' => 'Как оформить участие?', 'a' => competitionProcessText()],
    ['q' => 'Можно ли оформить участие ученика?', 'a' => 'Выберите конкурс, условия которого подходят возрасту ученика, и укажите его данные в поле участника. Данные заявителя и руководителя вносятся отдельно.'],
];
if (!$pmSubscriptionOnly) {
    $faqItems[] = ['q' => 'Как действуют акция «2+1» и скидка группы?', 'a' => competitionDiscountText()];
}
$faqItems = $archiveCatalogCopy['faq'] ?? $faqItems;
$jsonLdArray = [buildFaqJsonLd($faqItems)];

/**
 * Ссылка на страницу направления с набором фильтров.
 * slug берётся из пути (/spo/), category/specialization — из query ([QSA] в .htaccess:333).
 */
function audienceFilterUrl($slug, $category, $spec) {
    $p = [];
    if ($category && $category !== 'all') $p['category'] = $category;
    if ($spec) $p['specialization'] = $spec;
    return '/' . $slug . '/' . ($p ? '?' . http_build_query($p) : '') . '#catalog';
}

include __DIR__ . '/../includes/header-redesign.php';
?>

<!-- HERO каталога -->
<section class="rd-hero-catalog">
  <div class="rd-wrap">

  </div>
  <div class="rd-wrap rd-hero-grid" style="margin-top:24px;">
    <div>
      <div class="rd-pill-row reveal-stagger">
        <span class="rd-pill"><span class="dot"></span>Активных конкурсов: <?= $totalCompetitions ?></span>
        <span class="rd-pill indigo">Электронный диплом</span>
      </div>
      <h1 class="rd-hero-title rd-hero-title-sm reveal"><?php echo !empty($seoPage['seo_h1']) ? htmlspecialchars(seoHeading(''), ENT_QUOTES, 'UTF-8') : $h1Html; ?></h1>
      <?= renderSeoEditorial($seoPage ?? []) ?>
      <p class="rd-hero-sub reveal"><?php if ($archiveCatalogCopy): ?>
          <?= htmlspecialchars($archiveCatalogCopy['hero'], ENT_QUOTES, 'UTF-8') ?>
        <?php else: ?><?php echo htmlspecialchars($audienceType['description'], ENT_QUOTES, 'UTF-8'); ?><?php endif; ?></p>
      <div class="rd-hero-bullets reveal-stagger">
        <div class="rd-hb"><span class="check"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></span>Условия участия и номинации указаны в карточке</div>
        <div class="rd-hb"><span class="check"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></span>Готовый диплом можно скачать в личном кабинете</div>
      </div>
      <div class="rd-hero-cta reveal">
        <a href="#catalog" class="rd-btn rd-btn-primary"><?= htmlspecialchars($archiveCatalogCopy['primary_cta']['text'] ?? 'Выбрать конкурс', ENT_QUOTES, 'UTF-8') ?>
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14m-6-6 6 6-6 6"/></svg>
        </a>
        <?php if ($totalCompetitions > 0): ?>
          <span style="font-size:13px;color:var(--ink-500);"><?= htmlspecialchars($paymentHint, ENT_QUOTES, 'UTF-8') ?></span>
        <?php endif; ?>
      </div>
    </div>

    <div class="rd-hero-art rd-hero-art-cat reveal">
      <div class="rd-blob"></div>
      <!-- ВЕЕР ДИПЛОМОВ — НЕ МЕНЯТЬ -->
      <div class="hero-diploma" style="position:absolute;inset:0;padding:0;">
        <div class="diploma-stack">
          <div class="diploma-item diploma-1">
            <img src="/assets/images/diplomas/previews/diploma-1.svg" alt="Диплом вариант 1" loading="lazy" decoding="async">
          </div>
          <div class="diploma-item diploma-2">
            <img src="/assets/images/diplomas/previews/diploma-2.svg" alt="Диплом вариант 2" loading="lazy" decoding="async">
          </div>
          <div class="diploma-item diploma-3">
            <img src="/assets/images/diplomas/previews/diploma-3.svg" alt="Диплом вариант 3" loading="lazy" decoding="async">
          </div>
          <div class="diploma-item diploma-4">
            <img src="/assets/images/diplomas/previews/diploma-4.svg" alt="Диплом вариант 4" loading="lazy" decoding="async">
          </div>
          <div class="diploma-item diploma-5">
            <img src="/assets/images/diplomas/previews/diploma-5.svg" alt="Диплом вариант 5" loading="lazy" decoding="async">
          </div>
          <div class="diploma-item diploma-6">
            <img src="/assets/images/diplomas/previews/diploma-6.svg" alt="Диплом вариант 6" loading="lazy" decoding="async">
          </div>
        </div>
      </div>
      <div class="rd-float-card rd-fc-cat-1">
        <div class="rd-fc-icon">⚡</div>
        <div class="rd-fc-text"><div class="rd-fc-t">Диплом в кабинете</div><div class="rd-fc-s">после оформления</div></div>
      </div>
      <div class="rd-float-card rd-fc-cat-2">
        <div class="rd-fc-icon">✓</div>
        <div class="rd-fc-text"><div class="rd-fc-t">Для портфолио</div><div class="rd-fc-s">учёт по правилам комиссии</div></div>
      </div>
    </div>
  </div>
</section>

<!-- USP-полоска -->
<div class="rd-usps">
  <div class="rd-wrap rd-usp-grid reveal-stagger">
    <div class="rd-usp"><div class="ic">⚡</div><div><div class="t">Дистанционное участие</div><div class="s">заявка на сайте</div></div></div>
    <div class="rd-usp"><div class="ic">📜</div><div><div class="t">Электронный диплом</div><div class="s">скачивание в кабинете</div></div></div>
    <div class="rd-usp"><div class="ic">👥</div><div><div class="t">Групповая заявка</div><div class="s">у каждого участника свои данные</div></div></div>
    <div class="rd-usp"><div class="ic">🔒</div><div><div class="t">Безопасная оплата</div><div class="s">ЮКасса · PCI DSS</div></div></div>
  </div>
</div>

<!-- Каталог -->
<?php renderArchiveCatalogInfo($archiveCatalogCopy); ?>
<section class="rd-section" id="catalog">
  <div class="rd-wrap">
    <div class="rd-section-head reveal">
      <div>
        <div class="rd-eyebrow">Каталог конкурсов</div>
        <h2 class="rd-section-title"><?= htmlspecialchars($archiveCatalogCopy['catalog_h2'] ?? 'Выберите конкурс для ' . mb_strtolower($audienceType['name']), ENT_QUOTES, 'UTF-8') ?></h2>
      </div>
      <p class="rd-section-sub">Найдено: <strong><?php echo (int)$totalCompetitions; ?></strong> конкурсов. Все с дипломом победителя или участника.</p>
      <button class="rd-filter-toggle" id="rdFilterToggle" type="button">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 6h18M6 12h12M10 18h4"/></svg>
        Фильтры
      </button>
    </div>

    <div class="rd-catalog">
      <!-- Поиск (на мобильных — над фильтрами) -->
      <div class="rd-comp-search" style="margin-bottom:16px;">
        <div style="position:relative;">
          <svg style="position:absolute;left:16px;top:50%;transform:translateY(-50%);color:var(--ink-400);pointer-events:none;" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
          <form method="get" action="/<?= htmlspecialchars($audienceSlug, ENT_QUOTES, 'UTF-8') ?>/"><input type="hidden" name="category" value="<?= htmlspecialchars($category, ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="specialization" value="<?= htmlspecialchars($specialization, ENT_QUOTES, 'UTF-8') ?>"><input name="q" value="<?= htmlspecialchars($q, ENT_QUOTES, 'UTF-8') ?>" type="search" id="competitionSearchInput" placeholder="Поиск по конкурсам — например, «рисунок» или «методическая разработка»" autocomplete="off" style="width:100%;padding:14px 44px 14px 46px;font-size:15px;border:1.5px solid var(--ink-200,#e5e7eb);border-radius:12px;background:#fff;outline:none;transition:border-color .15s, box-shadow .15s;" onfocus="this.style.borderColor='var(--indigo-500,#6366f1)';this.style.boxShadow='0 0 0 4px rgba(99,102,241,.12)';" onblur="this.style.borderColor='var(--ink-200,#e5e7eb)';this.style.boxShadow='none';">
          <button type="button" id="competitionSearchClear" aria-label="Очистить" style="display:none;position:absolute;right:10px;top:50%;transform:translateY(-50%);background:transparent;border:0;cursor:pointer;padding:8px;color:var(--ink-400);line-height:0;">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18M6 6l12 12"/></svg>
          </button>
        <button type="submit">Найти</button></form>
        </div>
        <div id="competitionSearchStatus" style="display:none;margin-top:10px;font-size:14px;color:var(--ink-500,#6b7280);"></div>
      </div>

      <!-- Sidebar фильтры -->
      <aside class="rd-filters" id="rdFiltersPanel">

        <!-- Категория конкурса -->
        <h4>Категория</h4>
        <div class="rd-chip-list">
          <div class="rd-chip-row<?php echo $category === 'all' ? ' active' : ''; ?>">
            <label>
              <a href="<?php echo audienceFilterUrl($audienceSlug, '', $specialization); ?>" style="text-decoration:none;color:inherit;">Все конкурсы</a>
            </label>
          </div>
          <?php foreach (COMPETITION_CATEGORIES as $cat => $label): ?>
          <div class="rd-chip-row<?php echo $category === $cat ? ' active' : ''; ?>">
            <label>
              <a href="<?php echo audienceFilterUrl($audienceSlug, $cat, $specialization); ?>" style="text-decoration:none;color:inherit;"><?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?></a>
            </label>
          </div>
          <?php endforeach; ?>
        </div>

        <!-- Специализация -->
        <?php if (!empty($specializations)): ?>
        <h4>Предмет / специализация</h4>
        <div class="rd-chip-list">
          <div class="rd-chip-row<?php echo empty($specialization) ? ' active' : ''; ?>">
            <label>
              <a href="<?php echo audienceFilterUrl($audienceSlug, $category, ''); ?>" style="text-decoration:none;color:inherit;">Все специализации</a>
            </label>
          </div>
          <?php foreach ($specializations as $spec): ?>
          <div class="rd-chip-row<?php echo $specialization === $spec['slug'] ? ' active' : ''; ?>">
            <label>
              <a href="<?php echo audienceFilterUrl($audienceSlug, $category, $spec['slug']); ?>" style="text-decoration:none;color:inherit;"><?php echo htmlspecialchars($spec['name'], ENT_QUOTES, 'UTF-8'); ?></a>
            </label>
          </div>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <a href="/<?php echo htmlspecialchars($audienceSlug, ENT_QUOTES, 'UTF-8'); ?>/" class="rd-reset-btn">Сбросить фильтры</a>
      </aside>

      <!-- Каталог + карточки -->
      <div class="rd-catalog-main">
<?php if ($audienceSlug === 'dou') { require_once __DIR__ . '/../includes/competition-presentation.php'; echo competitionRelatedLinks('/dou/'); } ?>
        <?php if (empty($competitions)): ?>
          <div style="text-align:center;padding:60px 0;color:var(--ink-500);">
            <p style="font-size:18px;margin-bottom:16px;">Конкурсы не найдены</p>
            <p>Попробуйте выбрать другую категорию или <a href="/<?php echo htmlspecialchars($audienceSlug, ENT_QUOTES, 'UTF-8'); ?>/" style="color:var(--indigo-600);">сбросить фильтры</a>.</p>
          </div>
        <?php else: ?>
          <div class="rd-grid reveal-stagger" id="competitionsGrid">
            <?php foreach ($competitions as $competition):
                $compUrl  = '/konkursy/' . urlencode($competition['slug']) . '/';
                $catLabel = Competition::getCategoryLabel($competition['category']);
            ?>
              <a class="rd-card" href="<?php echo $compUrl; ?>">
                <div class="rd-card-pat"></div>
                <div class="rd-card-tags">
                  <span class="rd-tag indigo"><?php echo htmlspecialchars($catLabel, ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
                <h4><?php echo htmlspecialchars($competition['title'], ENT_QUOTES, 'UTF-8'); ?></h4>
                <div class="rd-card-meta">
                  <?php echo htmlspecialchars(mb_substr(strip_tags($competition['description']), 0, 120), ENT_QUOTES, 'UTF-8'); ?>…
                </div>
                <div class="rd-card-foot">
                  <div class="rd-price-now"><?= $pmSubscriptionOnly ? '' : formatRub((float)$competition['price']) ?></div>
                  <span class="rd-join-btn">Участвовать</span>
                </div>
              </a>
            <?php endforeach; ?>
          </div>

<?= renderCatalogPagination($catalogRequest,$totalCompetitions) ?>
        <?php endif; ?>
      </div>
    </div>
  </div>
</section>
<?php renderArchiveCatalogLinks($archiveCatalogCopy); ?>

<!-- 4 шага -->
<section class="rd-path rd-section">
  <div class="rd-wrap">
    <div class="rd-section-head reveal">
      <div>
        <div class="rd-eyebrow">Как это работает</div>
        <h2 class="rd-section-title">Четыре шага до диплома</h2>
      </div>
      <p class="rd-section-sub">От выбора конкурса до скачивания диплома в личном кабинете.</p>
    </div>
    <div class="rd-steps four reveal-stagger">
      <div class="rd-step">
        <div class="rd-step-n">1</div>
        <h4>Выберите конкурс</h4>
        <p>Используйте фильтры по уровню, предмету и формату — подберём за секунды.</p>
      </div>
      <div class="rd-step">
        <div class="rd-step-n">2</div>
        <h4>Заполните заявку</h4>
        <p>Укажите участника, номинацию, название работы и выбранное место.</p>
      </div>
      <div class="rd-step">
        <div class="rd-step-n">3</div>
        <h4>Оформите участие</h4>
        <p><?= htmlspecialchars($paymentHint, ENT_QUOTES, 'UTF-8') ?></p>
      </div>
      <div class="rd-step">
        <div class="rd-step-n">4</div>
        <h4>Получите диплом</h4>
        <p>После подтверждения оплаты или оформления по подписке скачайте готовый диплом в личном кабинете.</p>
      </div>
    </div>
  </div>
</section>

<!-- Trust band -->
<section class="rd-section">
  <div class="rd-wrap">
    <div class="rd-trust-band reveal">
      <div class="rd-trust-grid">
        <div>
          <div class="rd-eyebrow">Документы и аккредитации</div>
          <h2>Диплом конкурса для портфолио</h2>
          <p>Возможность учёта диплома при аттестации зависит от требований вашей комиссии. <a href="/svedeniya/dokumenty/">Документы и реквизиты организатора</a>.</p>
        </div>
        <div class="rd-tc-grid">
          <div class="rd-tc"><div class="badge">📜</div><h5>Лицензия</h5><p>№ Л035-01212-59 от 17.12.2021</p></div>
          <div class="rd-tc"><div class="badge">📰</div><h5>СМИ</h5><p>Эл. №ФС 77-74524 от 24.12.2018</p></div>
          <div class="rd-tc"><div class="badge">⚡</div><h5>Сколково</h5><p>Резидент №1127165 от 18.02.2025</p></div>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- FAQ -->
<section class="rd-section">
  <div class="rd-wrap">
    <div class="rd-faq">
      <div class="reveal">
        <div class="rd-eyebrow">FAQ</div>
        <h2 class="rd-section-title"><?= htmlspecialchars($archiveCatalogCopy['faq_h2'] ?? 'Вопросы о конкурсах', ENT_QUOTES, 'UTF-8') ?></h2>
        <p class="rd-section-sub">Не нашли ответ? Напишите <a href="mailto:info@fgos.pro" style="color:var(--indigo-600)">info@fgos.pro</a> или позвоните <a href="tel:+79223044413" style="color:var(--indigo-600)">+7 (922) 304-44-13</a>. Ежедневно 9:00–21:00.</p>
      </div>
      <?php renderFaqList($faqItems); ?>
    </div>
  </div>
</section>

<!-- Final CTA -->
<section class="rd-section" style="padding-bottom:64px;">
  <div class="rd-wrap">
    <div class="rd-final-cta reveal">
      <div>
        <div class="rd-eyebrow">Готовы участвовать?</div>
        <?php if ($archiveCatalogCopy): ?>
          <h2><?= htmlspecialchars($archiveCatalogCopy['bottom_h2'], ENT_QUOTES, 'UTF-8') ?></h2>
          <p><?= htmlspecialchars($archiveCatalogCopy['bottom_text'], ENT_QUOTES, 'UTF-8') ?></p>
        <?php else: ?>
        <h2>Выберите конкурс</h2>
        <p>Проверьте требования к участнику, номинации и условия оформления в карточке конкурса.</p>
        <?php endif; ?>
      </div>
      <div class="actions">
        <a href="#catalog" class="rd-btn rd-btn-primary">К каталогу
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14m-6-6 6 6-6 6"/></svg>
        </a>
        <a href="/pages/contacts.php" class="rd-btn rd-btn-ghost">Связаться с нами</a>
      </div>
    </div>
  </div>
</section>

<!-- E-commerce: Impressions -->
<script>
window.dataLayer = window.dataLayer || [];
<?php if (!empty($competitions)): ?>
window.dataLayer.push({
  ecommerce: {
    impressions: [
      <?php foreach ($competitions as $i => $c): ?>
      {
        id: '<?php echo $c['id']; ?>',
        name: <?php echo json_encode($c['title'], JSON_UNESCAPED_UNICODE); ?>,
        category: <?php echo json_encode($c['category'] ?? '', JSON_UNESCAPED_UNICODE); ?>,
        price: <?php echo $c['price']; ?>,
        position: <?php echo $i + 1; ?>,
        list: 'Catalog'
      }<?php echo $i < count($competitions) - 1 ? ',' : ''; ?>
      <?php endforeach; ?>
    ]
  }
});
<?php endif; ?>
</script>



<?php include __DIR__ . '/../includes/footer-redesign.php'; ?>
