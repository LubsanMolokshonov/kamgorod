<?php
/**
 * Лендинг раздела «Материалы ФОП» — /materialy/
 *
 * Продаёт педагогу идею: создавай материалы через ИИ и адаптируй готовые
 * под свой класс / ОВЗ / ФОП-2026. Ведёт на /material-generator/,
 * /material-adapter/, /materialy/katalog/ и тарифы токенов.
 */

session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/Material.php';
require_once __DIR__ . '/../classes/MaterialType.php';
require_once __DIR__ . '/../classes/TokenPackage.php';
require_once __DIR__ . '/../classes/UserTokens.php';
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/material-terms.php';
require_once __DIR__ . '/../includes/material-tracking.php';

// Логируем визит и захватываем UTM/funnel_session_id (точка входа воронки материалов)
trackMaterialVisit($db, '/materialy/');

$materialObj = new Material($db);
$typeObj     = new MaterialType($db);
$materialTerms = materialAccessTerms($db);
$unlimited = $materialTerms['unlimited'];

$types        = $typeObj->getWithCounts();
$packages     = !$unlimited && !$materialTerms['subscriptionOnly'] ? (new TokenPackage($db))->getActive() : [];
$latest       = $materialObj->getPublished(8, 0, ['sort' => 'date']);
$totalCount   = $materialObj->countPublished([]);

$userId  = $_SESSION['user_id'] ?? null;
$balance = null;
if ($userId && !$unlimited) {
    $tokens  = new UserTokens($db);
    $balance = $tokens->getBalance((int)$userId);
}

// Иконки типов: в БД хранятся FontAwesome-классы, но FA на сайте не подключён —
// показываем эмодзи по слагу.
$typeEmoji = [
    'tehkarta-uroka'  => '🗺️',
    'konspekt-uroka'  => '📝',
    'rabochiy-list'   => '📋',
    'test-kontrolnaya' => '✅',
    'prezentatsiya'   => '📊',
    'klassnyy-chas'   => '👥',
    'ktp-fragment'    => '📅',
];

$pageTitle = 'Материалы ФОП через ИИ — создание и адаптация материалов к урокам | ' . PUBLIC_SITE_NAME;
$pageDescription = 'Генерируйте техкарты, конспекты, рабочие листы, тесты, презентации и классные часы под ФОП и ФАОП ОВЗ. Адаптируйте свои материалы под класс через ИИ. Предпросмотр бесплатный. ' . $materialTerms['download'];
$canonicalUrl = SITE_URL . '/materialy/';
$rdActivePage = 'materialy';
$additionalCSS = ['/assets/css/materials.css?v=' . filemtime(__DIR__ . '/../assets/css/materials.css')];

$schema = [
    '@context' => 'https://schema.org',
    '@type'    => 'Service',
    'name'     => 'ИИ-генератор и адаптер материалов ФОП',
    'description' => $pageDescription,
    'url'      => $canonicalUrl,
    'provider' => ['@type' => 'Organization', '@id' => rtrim(SITE_URL, '/') . '/#organization', 'name' => PUBLIC_SITE_NAME, 'url' => SITE_URL],
    'areaServed' => 'RU',
    'audience'   => ['@type' => 'EducationalAudience', 'educationalRole' => 'teacher'],
];

require_once __DIR__ . '/../includes/faq-helper.php';
require_once __DIR__ . '/../classes/MaterialAdapter.php';
$signupBonus = UserTokens::signupBonus();
$adaptTerms = materialAdaptationTerms(MaterialAdapter::tokenCost(), $unlimited);
$downloadTerms = 'Предпросмотр бесплатный. ' . $materialTerms['download'];
if (!$unlimited) {
    $downloadTerms .= ' Стоимость зависит от типа материала и указана в форме. При регистрации начисляется ' . $signupBonus . ' токенов.';
}
$faqItems = [
    ['q' => 'Сколько стоит скачивание файла?', 'a' => $downloadTerms],
    ['q' => 'Как проверить соответствие программе?', 'a' => 'Укажите класс и программу в задании. Сверьте предложенные цели, содержание и планируемые результаты с вашей рабочей программой. Проверьте задания и ответы перед уроком.'],
    ['q' => 'В каком формате я получу материал?', 'a' => 'Формат зависит от типа материала. Например, для рабочего листа это PDF, для конспекта — DOCX, для презентации — PPTX. Формат указан на карточке.'],
    ['q' => 'Чем адаптация отличается от генерации?', 'a' => 'Генератор создаёт черновик по заданной теме. Адаптер перерабатывает ваш текст по инструкции. ' . $adaptTerms . ' Результат можно скопировать со страницы.'],
    ['q' => 'Сколько времени занимает подготовка?', 'a' => 'Срок зависит от объёма задания и загрузки сервиса. Статус генерации появится на странице. Дождитесь предпросмотра и проверьте результат перед скачиванием.'],
];

require_once __DIR__ . '/../includes/breadcrumb-jsonld-helper.php';
$breadcrumbJsonLd = buildBreadcrumbJsonLd([
    ['label' => 'Главная', 'url' => '/'],
    ['label' => 'Материалы ФОП'],
]);

$jsonLdArray = [$schema, buildFaqJsonLd($faqItems)];

include __DIR__ . '/../includes/header-redesign.php';
?>

<!-- HERO -->
<section class="rd-hero-catalog mat-hero">
  <div class="rd-wrap">

  </div>
  <div class="rd-wrap rd-hero-grid" style="margin-top:24px;">
    <div>
      <div class="rd-pill-row reveal-stagger">
        <span class="rd-pill"><span class="dot"></span>ФОП · ФАОП ОВЗ</span>
        <span class="rd-pill indigo">Бесплатный предпросмотр</span>
        <span class="rd-pill">DOCX · PDF · PPTX</span>
      </div>
      <h1 class="rd-hero-title rd-hero-title-sm reveal">Материалы к урокам <span class="accent">с помощью ИИ</span></h1>
      <p class="rd-hero-sub reveal">Создавайте технологические карты, конспекты, рабочие листы, тесты, презентации и классные часы под свой предмет и класс. Или вставьте готовый материал — ИИ адаптирует его под ОВЗ, другой класс или требования ФОП-2026.</p>
      <div class="rd-hero-bullets reveal-stagger">
        <div class="rd-hb"><span class="check"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></span><?= $materialTerms['download'] ?></div>
        <div class="rd-hb"><span class="check"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></span>Выбор класса, программы и учебной цели</div>
        <div class="rd-hb"><span class="check"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></span>Можно адаптировать свой текст</div>
      </div>
      <div class="rd-hero-cta reveal">
        <a href="/material-generator/" class="rd-btn rd-btn-primary">Сгенерировать материал
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14m-6-6 6 6-6 6"/></svg>
        </a>
        <a href="/material-adapter/" class="rd-btn rd-btn-ghost">Адаптировать свой материал</a>
        <a href="/materialy/fop-do/" class="rd-btn rd-btn-ghost">Календарь и материалы для воспитателей</a>
      </div>
      <?php if ($unlimited): ?>
        <p class="mat-hero-balance">У вас безлимитный доступ к генератору и адаптации.</p>
      <?php elseif ($userId): ?>
        <p class="mat-hero-balance">Ваш баланс: <strong><?= number_format((int)$balance, 0, '', ' ') ?> токенов</strong> · <a href="/material-balance/"><?= $materialTerms['balanceAction'] ?></a></p>
      <?php else: ?>
        <p class="mat-hero-balance">При регистрации начислим <strong><?= $signupBonus ?> токенов</strong>. Стоимость скачивания указана на карточке.</p>
      <?php endif; ?>
    </div>

    <div class="rd-hero-art rd-hero-art-cat reveal">
      <div class="rd-blob"></div>
      <div class="mat-hero-deck">
        <div class="mat-hero-doc mat-doc-6">
          <div class="mat-hero-doc-top"><span class="mat-doc-badge">DOCX</span> Фрагмент КТП</div>
          <div class="mat-hero-doc-lines"><span></span><span></span><span></span><span></span><span></span></div>
          <div class="mat-hero-doc-foot">Темы · Часы · УУД · Контроль</div>
        </div>
        <div class="mat-hero-doc mat-doc-5">
          <div class="mat-hero-doc-top"><span class="mat-doc-badge">DOCX</span> Классный час</div>
          <div class="mat-hero-doc-lines"><span></span><span></span><span></span><span></span><span></span></div>
          <div class="mat-hero-doc-foot">Сценарий · Игры · Обсуждение</div>
        </div>
        <div class="mat-hero-doc mat-doc-4">
          <div class="mat-hero-doc-top"><span class="mat-doc-badge">PPTX</span> Презентация</div>
          <div class="mat-hero-doc-lines"><span></span><span></span><span></span><span></span><span></span></div>
          <div class="mat-hero-doc-foot">10–20 слайдов · Заметки учителя</div>
        </div>
        <div class="mat-hero-doc mat-doc-3">
          <div class="mat-hero-doc-top"><span class="mat-doc-badge">DOCX</span> Тест или контрольная</div>
          <div class="mat-hero-doc-lines"><span></span><span></span><span></span><span></span><span></span></div>
          <div class="mat-hero-doc-foot">Вопросы · Варианты · Ключи</div>
        </div>
        <div class="mat-hero-doc mat-doc-2">
          <div class="mat-hero-doc-top"><span class="mat-doc-badge">PDF</span> Рабочий лист</div>
          <div class="mat-hero-doc-lines"><span></span><span></span><span></span><span></span><span></span></div>
          <div class="mat-hero-doc-foot">Задания · Печать A4 · Ключи</div>
        </div>
        <div class="mat-hero-doc mat-doc-1">
          <div class="mat-hero-doc-top"><span class="mat-doc-badge">DOCX</span> Конспект урока</div>
          <div class="mat-hero-doc-lines"><span></span><span></span><span></span><span></span><span></span></div>
          <div class="mat-hero-doc-foot">Цели · Оборудование · Этапы · ДЗ</div>
        </div>
        <div class="mat-hero-doc mat-doc-0">
          <div class="mat-hero-doc-top"><span class="mat-doc-badge">DOCX</span> Технологическая карта урока</div>
          <div class="mat-hero-doc-lines"><span></span><span></span><span></span><span></span><span></span></div>
          <div class="mat-hero-doc-foot">Этапы · Цели · УУД · Рефлексия</div>
        </div>
      </div>
      <div class="rd-float-card rd-fc-cat-2">
        <div class="rd-fc-icon">⚡</div>
        <div class="rd-fc-text"><div class="rd-fc-t">Предпросмотр</div><div class="rd-fc-s">Проверьте черновик</div></div>
      </div>
    </div>
  </div>
</section>

<!-- USP-полоска -->
<div class="rd-usps">
  <div class="rd-wrap rd-usp-grid reveal-stagger">
    <div class="rd-usp"><div class="ic">🤖</div><div><div class="t">Генерация через ИИ</div><div class="s">По теме и классу</div></div></div>
    <div class="rd-usp"><div class="ic">🔄</div><div><div class="t">Адаптация под класс</div><div class="s">ОВЗ · ФАОП · ФОП-2026</div></div></div>
    <div class="rd-usp"><div class="ic">📄</div><div><div class="t">DOCX · PDF · PPTX</div><div class="s">готово к печати</div></div></div>
    <div class="rd-usp"><div class="ic">⚡</div><div><div class="t">Предпросмотр</div><div class="s">без списания токенов</div></div></div>
  </div>
</div>

<!-- Боль → решение -->
<section class="rd-section tight">
  <div class="rd-wrap">
    <div class="rd-section-head reveal">
      <div>
        <div class="rd-eyebrow">Зачем это нужно</div>
        <h2 class="rd-section-title">Подготовка к урокам отнимает вечера. ИИ возвращает их вам.</h2>
      </div>
      <p class="rd-section-sub">Техкарты, конспекты, тесты и презентации по новым требованиям ФОП — это часы рутины. Опишите тему и класс — получите готовый материал, который останется только проверить и распечатать.</p>
    </div>
    <div class="mat-pains reveal-stagger">
      <div class="mat-pain">
        <div class="mat-pain-no">Без генератора</div>
        <ul>
          <li>Часы на оформление техкарты под ФГОС</li>
          <li>Поиск формулировок УУД и этапов</li>
          <li>Переделка чужих материалов под свой класс вручную</li>
          <li>Отдельно — презентация, отдельно — рабочий лист</li>
        </ul>
      </div>
      <div class="mat-pain mat-pain-yes">
        <div class="mat-pain-no">С генератором ФГОС-практикума</div>
        <ul>
          <li>Укажите тему и класс, чтобы получить черновик</li>
          <li>Проверьте структуру и УУД по своей программе</li>
          <li>Адаптация своего текста под другой класс</li>
          <li>DOCX, PDF или PPTX в зависимости от типа материала</li>
        </ul>
      </div>
    </div>
  </div>
</section>

<!-- Витрина типов материалов -->
<section class="rd-section" style="background:var(--ink-50);">
  <div class="rd-wrap">
    <div class="rd-section-head reveal">
      <div>
        <div class="rd-eyebrow">Что можно создать</div>
        <h2 class="rd-section-title">Выберите материал для урока</h2>
      </div>
      <p class="rd-section-sub">Укажите предмет, класс и тему. ИИ подготовит черновик в выбранном формате.</p>
    </div>
    <div class="mat-types-grid reveal-stagger">
      <?php foreach ($types as $t): ?>
        <a href="/material-generator/<?= htmlspecialchars($t['slug'], ENT_QUOTES, 'UTF-8') ?>/" class="mat-type-card">
          <div class="mat-type-ic"><?= $typeEmoji[$t['slug']] ?? '📄' ?></div>
          <h3><?= htmlspecialchars($t['name'], ENT_QUOTES, 'UTF-8') ?></h3>
          <p><?= htmlspecialchars($t['description'] ?? '', ENT_QUOTES, 'UTF-8') ?></p>
          <div class="mat-type-foot">
            <span class="mat-fmt"><?= strtoupper(htmlspecialchars($t['output_format'], ENT_QUOTES, 'UTF-8')) ?></span>
            <span class="mat-cost"><strong><?= materialCostLabel((int)$t['token_cost_default'], $unlimited) ?></strong></span>
          </div>
        </a>
      <?php endforeach; ?>
    </div>
    <div class="mat-center"><a href="/material-generator/" class="rd-btn rd-btn-primary">Открыть генератор
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14m-6-6 6 6-6 6"/></svg>
    </a></div>
  </div>
</section>

<!-- Как это работает -->
<section class="rd-path rd-section tight">
  <div class="rd-wrap">
    <div class="reveal">
      <div class="rd-eyebrow">Как это работает</div>
      <h2 class="rd-section-title">Три шага до готового материала</h2>
    </div>
    <div class="rd-steps reveal-stagger">
      <div class="rd-step">
        <div class="rd-step-n">1</div>
        <h4>Выберите тип</h4>
        <p>Техкарта, конспект, рабочий лист, тест, презентация, классный час или фрагмент КТП.</p>
      </div>
      <div class="rd-step">
        <div class="rd-step-n">2</div>
        <h4>Заполните поля</h4>
        <p>Предмет, класс, тему и особенности группы. 3–5 полей — без долгих настроек.</p>
      </div>
      <div class="rd-step">
        <div class="rd-step-n">3</div>
        <h4>Скачайте файл</h4>
        <p>Посмотрите результат бесплатно. <?= $materialTerms['download'] ?></p>
      </div>
    </div>
  </div>
</section>

<!-- Блок адаптации -->
<section class="rd-section">
  <div class="rd-wrap">
    <div class="mat-adapt reveal">
      <div class="mat-adapt-text">
        <div class="rd-eyebrow">Адаптация материалов</div>
        <h2 class="rd-section-title">Уже есть материал? Адаптируйте его под свой класс</h2>
        <p>Вставьте конспект, рабочую программу или техкарту и опишите, что изменить: упростить под ОВЗ, переделать под другой класс, привести к ФОП-2026 или добавить УУД. <?= $adaptTerms ?> Скопируйте результат и проверьте его перед занятием.</p>
        <div class="rd-hero-cta">
          <a href="/material-adapter/" class="rd-btn rd-btn-primary">Адаптировать материал
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14m-6-6 6 6-6 6"/></svg>
          </a>
        </div>
      </div>
      <div class="mat-adapt-chips">
        <span class="mat-chip">→ под лёгкую ЗПР, 2 класс</span>
        <span class="mat-chip">→ под ФОП-2026 + УУД</span>
        <span class="mat-chip">→ короче и проще</span>
        <span class="mat-chip">→ под ФАОП ОВЗ</span>
        <span class="mat-chip">→ с другого класса на свой</span>
      </div>
    </div>
  </div>
</section>

<?php if (!$unlimited && $materialTerms['subscriptionOnly']): ?>
<section class="rd-section tight">
  <div class="rd-wrap">
    <?php
    $ctaHeading = 'Пополнение токенов по подписке';
    $ctaText = 'Используйте токены на балансе. Если их не хватит, выберите подписку. Тариф «Про» позволяет скачивать и адаптировать материалы без списания токенов.';
    $ctaButton = 'Смотреть тарифы';
    $ctaReturn = '/materialy/';
    include __DIR__ . '/../includes/subscribe-cta.php';
    ?>
  </div>
</section>
<?php elseif ($packages): ?>
<!-- Тарифы токенов -->
<section class="rd-section" style="background:var(--ink-50);">
  <div class="rd-wrap">
    <div class="rd-section-head reveal">
      <div>
        <div class="rd-eyebrow">Тарифы</div>
        <h2 class="rd-section-title">Токены для скачивания и адаптации</h2>
      </div>
      <p class="rd-section-sub">При регистрации начислим <?= $signupBonus ?> токенов. Если их не хватит, можно пополнить баланс.</p>
    </div>
    <div class="mat-packs reveal-stagger">
      <?php foreach ($packages as $i => $p):
          $totalTokens = (int)$p['tokens'] + (int)$p['bonus_tokens'];
          $perToken = $totalTokens > 0 ? (float)$p['price_rub'] / $totalTokens : 0;
          $featured = ($i === 1);
      ?>
        <div class="mat-pack<?= $featured ? ' mat-pack-featured' : '' ?>">
          <?php if ($featured): ?><div class="mat-pack-tag">Выгодно</div><?php endif; ?>
          <h3><?= htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8') ?></h3>
          <div class="mat-pack-tokens"><?= number_format($totalTokens, 0, '', ' ') ?> <span>токенов</span></div>
          <?php if ((int)$p['bonus_tokens'] > 0): ?>
            <div class="mat-pack-bonus">+<?= (int)$p['bonus_tokens'] ?> бонусных</div>
          <?php endif; ?>
          <?php if (!empty($p['description'])): ?>
            <p class="mat-pack-desc"><?= htmlspecialchars($p['description'], ENT_QUOTES, 'UTF-8') ?></p>
          <?php endif; ?>
          <div class="mat-pack-price"><?= number_format((float)$p['price_rub'], 0, '', ' ') ?> ₽</div>
          <div class="mat-pack-per">~ <?= number_format($perToken, 2, ',', '') ?> ₽ за токен</div>
          <a href="/material-balance/" class="rd-btn <?= $featured ? 'rd-btn-primary' : 'rd-btn-ghost' ?>" style="width:100%;justify-content:center;">Купить</a>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<?php endif; ?>

<!-- Trust band -->
<section class="rd-section">
  <div class="rd-wrap">
    <div class="rd-trust-band reveal">
      <div class="rd-trust-head rd-section-head">
        <div>
          <div class="rd-eyebrow">Почему нам можно доверять</div>
          <h2 class="rd-section-title">Что проверить перед уроком</h2>
        </div>
        <p class="rd-section-sub">Сравните черновик с рабочей программой. Уточните формулировки, задания и примеры с учётом особенностей вашего класса.</p>
      </div>
      <div class="rd-trust-cards reveal-stagger">
        <div class="rd-trust-card">
          <div class="badge">📚</div>
          <h4>Цель занятия</h4>
          <p>Соотнесите цели и задания с планируемыми результатами.</p>
        </div>
        <div class="rd-trust-card">
          <div class="badge">♿</div>
          <h4>Инклюзия и ОВЗ</h4>
          <p>Проверьте доступность заданий и инструкций для каждого ребёнка.</p>
        </div>
        <div class="rd-trust-card">
          <div class="badge">⚡</div>
          <h4>Точность ответов</h4>
          <p>Решите задания сами и сверьте ответы с ключом.</p>
        </div>
      </div>
    </div>
  </div>
</section>

<?php if (!empty($latest)): ?>
<!-- Витрина каталога -->
<section class="rd-section tight">
  <div class="rd-wrap">
    <div class="rd-section-head reveal">
      <div>
        <div class="rd-eyebrow">Готовые материалы</div>
        <h2 class="rd-section-title">Свежее в каталоге<?= $totalCount > 0 ? ' · ' . number_format($totalCount, 0, '', ' ') : '' ?></h2>
      </div>
      <p class="rd-section-sub">Берите готовое или используйте как основу для генерации похожего под свой класс.</p>
    </div>
    <div class="mat-cards-grid reveal-stagger">
      <?php foreach ($latest as $m): ?>
        <a href="/material/<?= htmlspecialchars($m['slug'], ENT_QUOTES, 'UTF-8') ?>/" class="mat-card">
          <?php if (!empty($m['type_name'])): ?>
            <div class="mat-card-type"><?= htmlspecialchars($m['type_name'], ENT_QUOTES, 'UTF-8') ?><?php if (!empty($m['file_format'])): ?> · <?= strtoupper(htmlspecialchars($m['file_format'], ENT_QUOTES, 'UTF-8')) ?><?php endif; ?></div>
          <?php endif; ?>
          <h3><?= htmlspecialchars($m['title'], ENT_QUOTES, 'UTF-8') ?></h3>
          <?php if (!empty($m['description'])): ?>
            <p><?= htmlspecialchars(mb_substr($m['description'], 0, 100), ENT_QUOTES, 'UTF-8') ?><?= mb_strlen($m['description']) > 100 ? '…' : '' ?></p>
          <?php endif; ?>
          <div class="mat-card-foot">
            <span>↓ <?= (int)$m['downloads_count'] ?></span>
            <span><?= materialCostLabel((int)$m['token_cost'], $unlimited) ?></span>
          </div>
        </a>
      <?php endforeach; ?>
    </div>
    <div class="mat-center"><a href="/materialy/katalog/" class="rd-btn rd-btn-ghost">Весь каталог материалов</a></div>
  </div>
</section>
<?php endif; ?>

<!-- FAQ -->
<section class="rd-section">
  <div class="rd-wrap">
    <div class="rd-faq">
      <div class="reveal">
        <div class="rd-eyebrow">FAQ</div>
        <h2 class="rd-section-title">Частые вопросы</h2>
        <p class="rd-section-sub">Не нашли ответ? Напишите на <a href="mailto:info@fgos.pro" style="color:var(--indigo-600)">info@fgos.pro</a> или позвоните <a href="tel:+79223044413" style="color:var(--indigo-600)">+7 (922) 304-44-13</a>.</p>
      </div>
      <?php renderFaqList($faqItems); ?>
    </div>
  </div>
</section>

<!-- Финальный CTA -->
<section class="rd-section tight">
  <div class="rd-wrap">
    <div class="mat-final reveal">
      <h2>Соберите первый материал прямо сейчас</h2>
      <p>Посмотрите черновик бесплатно. <?= $materialTerms['download'] ?></p>
      <div class="rd-hero-cta" style="justify-content:center;">
        <a href="/material-generator/" class="rd-btn rd-btn-primary">Сгенерировать материал
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14m-6-6 6 6-6 6"/></svg>
        </a>
        <a href="/material-adapter/" class="rd-btn rd-btn-ghost">Адаптировать готовый</a>
      </div>
    </div>
  </div>
</section>

<?php include __DIR__ . '/../includes/footer-redesign.php'; ?>
