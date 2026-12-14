<?php
/**
 * Olympiad Detail Page — редизайн (стиль competition-detail)
 */

session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/Olympiad.php';
require_once __DIR__ . '/../classes/OlympiadPageContent.php';
require_once __DIR__ . '/../includes/session.php';

$slug = $_GET['slug'] ?? '';

if (empty($slug)) {
    header('Location: /olimpiady');
    exit;
}

$olympiadObj = new Olympiad($db);
$olympiad = $olympiadObj->getBySlug($slug);

if (!$olympiad) {
    // Удалённые/перезаписанные олимпиады (дробление по классам, migrate_olympiads_to_grades.php)
    // — 301 на каталог предмета/роли. Таблица наполнена миграцией 169 (см. её шапку).
    $rstmt = $db->prepare("SELECT target_url FROM olympiad_slug_redirects WHERE old_slug = ?");
    $rstmt->execute([$slug]);
    if ($to = $rstmt->fetchColumn()) {
        header('Location: ' . $to, true, 301);
        exit;
    }
}

if (!$olympiad) {
    http_response_code(404);
    $pageTitle = 'Олимпиада не найдена | ' . PUBLIC_SITE_NAME;
    $pageDescription = 'Запрашиваемая олимпиада не найдена';
    $noindex = true;
    $rdActivePage = 'olimpiady';
    include __DIR__ . '/../includes/header-redesign.php';
    ?>
    <main>
      <section class="rd-section">
        <div class="rd-wrap" style="text-align:center;">
          <h1 style="font:700 36px var(--font-sans);color:var(--ink-900);margin-bottom:12px;">Олимпиада не найдена</h1>
          <p style="color:var(--ink-500);margin-bottom:24px;">Возможно, она была удалена или перемещена.</p>
          <a href="/olimpiady/" class="rd-btn rd-btn-primary">Все олимпиады</a>
        </div>
      </section>
    </main>
    <?php
    include __DIR__ . '/../includes/footer-redesign.php';
    exit;
}

require_once __DIR__ . '/../includes/seo-catalog-archive.php';
$audienceLabel = olympiadVisibleAudience($olympiad);
$diplomaPrice  = (float)($olympiad['diploma_price'] ?? OLYMPIAD_DIPLOMA_PRICE);
$academicYear  = $olympiad['academic_year'] ?? '';

// A/B-тест: в варианте B (не-подписчик) цены диплома нет — он доступен только по подписке.
require_once __DIR__ . '/../includes/olympiad-terms.php';
require_once __DIR__ . '/../includes/competition-presentation.php';
$pmUserId = $_SESSION['user_id'] ?? null;
$pmIsSubscriber = $pmUserId ? (new SubscriptionService($db))->coversCertificates((int)$pmUserId) : false;
$pmSubscriptionOnly = PricingMode::isSubscriptionOnly() || $pmIsSubscriber;
$diplomaText = olympiadDiplomaTerms($diplomaPrice, $pmIsSubscriber, $pmSubscriptionOnly);

$metadata = OlympiadPageContent::buildMetadata($olympiad, PUBLIC_SITE_NAME);
$pageTitle       = $metadata['title'];
$pageDescription = $metadata['description'];
$canonicalUrl    = SITE_URL . '/olimpiady/' . $olympiad['slug'] . '/';

$ogType  = 'article';
$ogImage = SITE_URL . '/og-image/olympiad/' . $olympiad['slug'] . '.jpg';

$rdActivePage  = 'olimpiady';
$additionalCSS = [
    '/assets/css/competition-detail.css?v=' . filemtime(__DIR__ . '/../assets/css/competition-detail.css'),
    '/assets/css/olympiad-detail.css?v=' . filemtime(__DIR__ . '/../assets/css/olympiad-detail.css'),
];

$testUrl = '/olimpiada-test/' . (int)$olympiad['id'] . '/';
$groupRegistrationUrl = '/pages/group-registration.php?product_type=olympiad&product_id=' . (int)$olympiad['id'];

// Уникальный контент деталки. До наполнения новой таблицы используется совместимый fallback.
$olympiadPageContent = (new OlympiadPageContent($db))->get($olympiad);
$olympiadDisplayTitle = $olympiadPageContent['title'];
$benefitBlocks = $olympiadPageContent['benefits'];
$stepBlocks = $olympiadPageContent['steps'];
$faqItems = olympiadFaqWithTerms($olympiadPageContent['faq'], $diplomaText);

$jsonLd = [
    '@context' => 'https://schema.org',
    '@type' => 'Quiz',
    'name' => $olympiadDisplayTitle,
    'description' => $pageDescription . ' ' . $diplomaText,
    'url' => $canonicalUrl,
    'image' => $ogImage,
    'isAccessibleForFree' => true,
    'offers' => [
        '@type' => 'Offer',
        'name' => 'Бесплатный тест',
        'price' => 0,
        'priceCurrency' => 'RUB',
        'availability' => 'https://schema.org/InStock',
        'url' => SITE_URL . $testUrl,
    ],
    'provider' => ['@type' => 'Organization', '@id' => rtrim(SITE_URL, '/') . '/#organization', 'name' => PUBLIC_SITE_NAME, 'url' => SITE_URL],
];
if ($metadata['grade'] !== null) $jsonLd['educationalLevel'] = $metadata['grade'];

// FAQ-блок + микроразметка Schema.org/FAQPage.
require_once __DIR__ . '/../includes/faq-helper.php';
// Отзывы продукта + микроразметка рейтинга (aggregateRating/review)
require_once __DIR__ . '/../classes/Review.php';
require_once __DIR__ . '/../includes/review-schema-helper.php';
$reviewEntityType = 'olympiad';
$reviewEntityId   = (int)$olympiad['id'];
$reviewEntityName = $olympiad['title'] ?? '';
$reviewObj   = new Review($db);
$reviewStats = $reviewObj->getStats($reviewEntityType, $reviewEntityId);
$reviewList  = $reviewObj->getApproved($reviewEntityType, $reviewEntityId, 20);
$jsonLd = applyUserReviewSchema($jsonLd, $reviewObj, $reviewEntityType, $reviewEntityId, $reviewList);
$additionalCSS[] = '/assets/css/reviews.css?v=' . filemtime(__DIR__ . '/../assets/css/reviews.css');
$additionalJS = $additionalJS ?? [];
$additionalJS[] = '/assets/js/reviews.js?v=' . filemtime(__DIR__ . '/../assets/js/reviews.js');

$jsonLdArray = [$jsonLd, buildFaqJsonLd($faqItems)];

include __DIR__ . '/../includes/header-redesign.php';
?>

<main>

<!-- HERO -->
<section class="cd-hero">
  <div class="rd-wrap">


    <div class="cd-hero-grid">
      <div class="cd-hero-content">
        <div class="rd-pill-row reveal-stagger">
          <span class="rd-pill free"><span class="dot"></span>Бесплатное участие</span>
          <?php if (!empty($audienceLabel)): ?>
            <span class="rd-pill indigo"><?php echo htmlspecialchars($audienceLabel); ?></span>
          <?php endif; ?>
          <?php if (!empty($olympiad['subject'])): ?>
            <span class="rd-pill"><?php echo htmlspecialchars($olympiad['subject']); ?></span>
          <?php endif; ?>
          <?php if ($metadata['grade'] !== null): ?>
            <span class="rd-pill"><?= htmlspecialchars($metadata['grade'], ENT_QUOTES, 'UTF-8') ?></span>
          <?php endif; ?>
          <?php if (!$pmSubscriptionOnly): ?><span class="rd-pill">Акция «2+1» для одиночных заявок</span><?php endif; ?>
        </div>

        <h1 class="cd-hero-title reveal"><?php echo htmlspecialchars(seoHeading($olympiad['title'])); ?></h1>
        <?= renderSeoEditorial($seoPage ?? []) ?>

        <p class="rd-hero-sub reveal" style="margin-top:18px;color:var(--ink-700);font-size:17px;line-height:1.55;">
          <?= htmlspecialchars($olympiadPageContent['hero_text'], ENT_QUOTES, 'UTF-8') ?>
          <?= htmlspecialchars($diplomaText, ENT_QUOTES, 'UTF-8') ?>
        </p>

        <div class="cd-hero-bullets reveal-stagger">
          <div class="b"><span class="check"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></span>Дистанционный формат</div>
          <div class="b"><span class="check"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></span>10 вопросов в тесте</div>
          <div class="b"><span class="check"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></span>Результат сразу</div>
          <div class="b"><span class="check"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></span>Диплом по желанию</div>
        </div>

        <div class="cd-hero-cta reveal">
          <a href="<?php echo $testUrl; ?>" class="rd-btn rd-btn-primary">
            Пройти олимпиаду бесплатно
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14m-6-6 6 6-6 6"/></svg>
          </a>
          <a href="<?php echo $groupRegistrationUrl; ?>" class="rd-btn rd-btn-ghost cd-group-cta">
            Оформить на группу / весь класс
          </a>
          <div class="cd-skolkovo">
            <img src="/assets/images/skolkovo.webp" alt="Резидент Сколково">
            <span>Резидент<br>Сколково</span>
          </div>
        </div>
      </div>

      <!-- ВЕЕР ДИПЛОМОВ -->
      <div class="cd-hero-art reveal">
        <div class="hero-diploma">
          <div class="diploma-stack">
            <div class="diploma-item diploma-1"><img src="/assets/images/diplomas/previews/diploma-1.svg" alt="Диплом вариант 1" loading="lazy" decoding="async"></div>
            <div class="diploma-item diploma-2"><img src="/assets/images/diplomas/previews/diploma-2.svg" alt="Диплом вариант 2" loading="lazy" decoding="async"></div>
            <div class="diploma-item diploma-3"><img src="/assets/images/diplomas/previews/diploma-3.svg" alt="Диплом вариант 3" loading="lazy" decoding="async"></div>
            <div class="diploma-item diploma-4"><img src="/assets/images/diplomas/previews/diploma-4.svg" alt="Диплом вариант 4" loading="lazy" decoding="async"></div>
            <div class="diploma-item diploma-5"><img src="/assets/images/diplomas/previews/diploma-5.svg" alt="Диплом вариант 5" loading="lazy" decoding="async"></div>
            <div class="diploma-item diploma-6"><img src="/assets/images/diplomas/previews/diploma-6.svg" alt="Диплом вариант 6" loading="lazy" decoding="async"></div>
          </div>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- BENEFITS -->
<section class="rd-section tight">
  <div class="rd-wrap">
    <div class="cd-benefits-grid reveal-stagger">
      <div class="cd-benefit">
        <div class="ic"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg></div>
        <h3><?php echo htmlspecialchars($benefitBlocks['remote']['title'], ENT_QUOTES, 'UTF-8'); ?></h3>
        <p><?php echo htmlspecialchars($benefitBlocks['remote']['text'], ENT_QUOTES, 'UTF-8'); ?></p>
      </div>
      <div class="cd-benefit">
        <div class="ic"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg></div>
        <h3><?php echo htmlspecialchars($benefitBlocks['fast']['title'], ENT_QUOTES, 'UTF-8'); ?></h3>
        <p><?php echo htmlspecialchars($benefitBlocks['fast']['text'], ENT_QUOTES, 'UTF-8'); ?></p>
      </div>
      <div class="cd-benefit">
        <div class="ic"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><path d="M9 15l2 2 4-4"/></svg></div>
        <h3><?php echo htmlspecialchars($benefitBlocks['document']['title'], ENT_QUOTES, 'UTF-8'); ?></h3>
        <p><?php echo htmlspecialchars($benefitBlocks['document']['text'], ENT_QUOTES, 'UTF-8'); ?></p>
      </div>
      <div class="cd-benefit">
        <div class="ic"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2v20M2 12h20"/></svg></div>
        <h3><?php echo htmlspecialchars($benefitBlocks['free']['title'], ENT_QUOTES, 'UTF-8'); ?></h3>
        <p><?php echo htmlspecialchars($benefitBlocks['free']['text'], ENT_QUOTES, 'UTF-8'); ?></p>
      </div>
    </div>
  </div>
</section>

<!-- ЛИЦЕНЗИИ И АККРЕДИТАЦИИ -->
<section class="rd-section">
  <div class="rd-wrap">
    <div class="rd-section-head reveal">
      <div>
        <div class="rd-eyebrow">Диплом для портфолио</div>
        <h2 class="rd-section-title">Документы организатора</h2>
      </div>
      <p class="rd-section-sub"><?= competitionPortfolioText(['pedagogi']) ?></p>
    </div>
    <div class="od-license-grid reveal-stagger">
      <div class="od-license-card">
        <img src="/assets/images/cropped-logo_rosobrnadzor-2.png" alt="Рособрнадзор" class="od-license-card-logo">
        <h3>Образовательная лицензия</h3>
        <p>Лицензия на образовательную деятельность № Л035-01212-59/00203856 от 17.12.2021 г.</p>
        <a href="https://islod.obrnadzor.gov.ru/rlic/details/c197b78b-ee10-1b2e-3837-6f0b1295bc1f/" target="_blank" rel="noopener noreferrer nofollow" class="od-license-card-link">
          Проверить лицензию
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>
        </a>
      </div>
      <div class="od-license-card">
        <img src="/assets/images/eagle_s.svg" alt="Роскомнадзор" class="od-license-card-logo">
        <h3>Официальное СМИ</h3>
        <p>Свидетельство о регистрации СМИ Эл. №ФС 77-74524 от 24.12.2018.</p>
        <a href="https://rkn.gov.ru/activity/mass-media/for-founders/media/?id=700411&page=" target="_blank" rel="noopener noreferrer nofollow" class="od-license-card-link">
          Проверить свидетельство
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>
        </a>
      </div>
      <div class="od-license-card">
        <img src="/assets/images/skolkovo-logo.svg" alt="Сколково" class="od-license-card-logo">
        <h3>Резидент Сколково</h3>
        <p>Резидент инновационного центра «Сколково» №1127165 от 18.02.2025.</p>
        <a href="/assets/files/Выписка_из_реестра_Сколково_12_01_2026.pdf" download class="od-license-card-link">
          Скачать выписку
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
        </a>
      </div>
    </div>
  </div>
</section>

<!-- КАК ПРОХОДИТ ОЛИМПИАДА -->
<section class="rd-section rd-path">
  <div class="rd-wrap">
    <div class="rd-section-head reveal">
      <div>
        <div class="rd-eyebrow">Как пройти</div>
        <h2 class="rd-section-title">4 шага до диплома</h2>
      </div>
      <p class="rd-section-sub">За 1–3 место можно оформить именной диплом для портфолио.</p>
    </div>
    <div class="rd-steps four reveal-stagger">
      <div class="rd-step">
        <div class="rd-step-n">1</div>
        <h4><?php echo htmlspecialchars($stepBlocks['registration']['title'], ENT_QUOTES, 'UTF-8'); ?></h4>
        <p><?php echo htmlspecialchars($stepBlocks['registration']['text'], ENT_QUOTES, 'UTF-8'); ?></p>
      </div>
      <div class="rd-step">
        <div class="rd-step-n">2</div>
        <h4><?php echo htmlspecialchars($stepBlocks['test']['title'], ENT_QUOTES, 'UTF-8'); ?></h4>
        <p><?php echo htmlspecialchars($stepBlocks['test']['text'], ENT_QUOTES, 'UTF-8'); ?></p>
      </div>
      <div class="rd-step">
        <div class="rd-step-n">3</div>
        <h4><?php echo htmlspecialchars($stepBlocks['result']['title'], ENT_QUOTES, 'UTF-8'); ?></h4>
        <p><?php echo htmlspecialchars($stepBlocks['result']['text'], ENT_QUOTES, 'UTF-8'); ?></p>
      </div>
      <div class="rd-step">
        <div class="rd-step-n">4</div>
        <h4><?php echo htmlspecialchars($stepBlocks['diploma']['title'], ENT_QUOTES, 'UTF-8'); ?></h4>
        <p><?php echo htmlspecialchars($stepBlocks['diploma']['text'], ENT_QUOTES, 'UTF-8'); ?></p>
      </div>
    </div>
  </div>
</section>

<!-- ОБ ОЛИМПИАДЕ -->
<?php if ($olympiadPageContent['about_html'] !== ''): ?>
<section class="rd-section">
  <div class="rd-wrap">
    <div class="rd-section-head reveal">
      <span class="rd-eyebrow">О содержании</span>
      <h2 class="rd-section-title">Об олимпиаде «<?php echo htmlspecialchars($olympiadDisplayTitle, ENT_QUOTES, 'UTF-8'); ?>»</h2>
    </div>

    <div class="cd-about-grid">
      <div class="reveal">
        <div class="rd-prose">
          <?php echo $olympiadPageContent['about_html']; ?>
        </div>
      </div>

      <div class="cd-info-cards reveal-stagger">
        <div class="cd-info-card cd-i-noms">
          <div style="display:flex;gap:12px;align-items:center;">
            <div class="ic"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="14" rx="2"/><line x1="3" y1="10" x2="21" y2="10"/></svg></div>
            <h3>Формат</h3>
          </div>
          <div class="body">Дистанционный, онлайн-тестирование из 10 вопросов</div>
        </div>

        <div class="cd-info-card cd-i-awards">
          <div style="display:flex;gap:12px;align-items:center;">
            <div class="ic"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="6"/><path d="M15.477 12.89 17 22l-5-3-5 3 1.523-9.11"/></svg></div>
            <h3>Награды</h3>
          </div>
          <div class="body">Диплом I, II, III степени в электронном виде</div>
        </div>

        <?php if ($academicYear !== ''): ?><div class="cd-info-card cd-i-year">
          <div style="display:flex;gap:12px;align-items:center;">
            <div class="ic"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg></div>
            <h3>Учебный год</h3>
          </div>
          <div class="body"><?php echo htmlspecialchars($academicYear); ?></div>
        </div>

        <?php endif; ?><div class="cd-info-card cd-i-price">
          <div style="display:flex;gap:12px;align-items:center;">
            <div class="ic"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21V3h5a4 4 0 0 1 0 8H6"/><path d="M6 15h8"/></svg></div>
            <h3>Стоимость диплома</h3>
          </div>
          <?php if ($pmSubscriptionOnly): ?>
          <div class="price-row">По подписке</div>
          <div class="price-note">Диплом входит в подписку для портфолио</div>
          <?php else: ?>
          <div class="price-row"><?php echo groupFormatMoney($diplomaPrice); ?> ₽</div>
          <div class="price-note">Тест — бесплатно, оплата только за оформление</div>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>
</section>
<?php endif; ?>

<!-- ЦЕНОВОЙ CTA-БАННЕР -->
<section class="rd-section tight">
  <div class="rd-wrap">
    <div class="cd-price-band reveal">
      <div class="label">Участие в олимпиаде</div>
      <div class="amount">Бесплатно</div>
      <div class="note">
        <?= htmlspecialchars($diplomaText, ENT_QUOTES, 'UTF-8') ?> <?= competitionDiplomaAvailabilityText() ?>
        <?php if (!$pmSubscriptionOnly): ?>Акция «2+1». <?= competitionPromotionText() ?><?php endif; ?>
      </div>
      <a href="<?php echo $testUrl; ?>" class="rd-btn rd-btn-primary">
        Пройти олимпиаду
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14m-6-6 6 6-6 6"/></svg>
      </a>
      <a href="<?php echo $groupRegistrationUrl; ?>" class="rd-btn rd-btn-ghost cd-group-cta">
        Оформить на группу / весь класс
      </a>
    </div>
  </div>
</section>

<?php
// CTA-баннер персонализируем названием олимпиады и детерминированно варьируем
// формулировку по её id — чтобы блок отличался между олимпиадами, но был стабилен.
$olTitleEsc = htmlspecialchars($olympiad['title'] ?? 'олимпиаду', ENT_QUOTES, 'UTF-8');
$olCtaSeed  = crc32('olympiad_cta:' . (int)$olympiad['id']);
$olCtaHeadings = [
    'Пройдите олимпиаду «' . $olTitleEsc . '» прямо сейчас',
    'Готовы пройти олимпиаду «' . $olTitleEsc . '»?',
    'Участвуйте в олимпиаде «' . $olTitleEsc . '» бесплатно',
];
$olCtaSubs = [
    '10 вопросов · бесплатно · результат сразу',
    'Проверьте знания по теме и оформите диплом для портфолио',
    'Узнайте результат теста и решите, нужен ли вам диплом',
];
$olCtaHeading = $olCtaHeadings[$olCtaSeed % count($olCtaHeadings)];
$olCtaSub     = $olCtaSubs[$olCtaSeed % count($olCtaSubs)];
?>
<!-- ТЁМНЫЙ CTA-БАННЕР -->
<section class="rd-section tight">
  <div class="rd-wrap">
    <div class="rd-trust-band reveal" style="text-align:center;">
      <div class="rd-trust-head" style="max-width:none;">
        <span class="rd-eyebrow">Готовы попробовать?</span>
        <h2 style="color:#fff;font:700 clamp(28px, 3vw, 40px) var(--font-sans);letter-spacing:-.02em;margin:0 0 12px;"><?php echo $olCtaHeading; ?></h2>
        <p style="color:#c2cdff;font-size:16px;line-height:1.55;margin:0 0 28px;"><?php echo $olCtaSub; ?></p>
        <a href="<?php echo $testUrl; ?>" class="rd-btn rd-btn-primary" style="background:#fff;color:var(--indigo-700);">
          Пройти бесплатно
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14m-6-6 6 6-6 6"/></svg>
        </a>
        <div style="margin-top:24px;display:flex;gap:24px;justify-content:center;flex-wrap:wrap;color:#d6deff;font-size:14px;">
          <span>✓ Бесплатно</span>
          <span>✓ Дистанционно</span>
          <span>✓ Диплом по желанию</span>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- FAQ -->
<section class="rd-section">
  <div class="rd-wrap">
    <div class="rd-section-head reveal">
      <span class="rd-eyebrow">Вопросы</span>
      <h2 class="rd-section-title">Вопросы и ответы об олимпиаде «<?php echo htmlspecialchars($olympiadDisplayTitle, ENT_QUOTES, 'UTF-8'); ?>»</h2>
    </div>
    <?php
    $faqRenderItems = array_map(static fn(array $item): array => [
        'q' => htmlspecialchars($item['q'], ENT_QUOTES, 'UTF-8'),
        'a' => nl2br(htmlspecialchars($item['a'], ENT_QUOTES, 'UTF-8')),
    ], $faqItems);
    renderFaqList($faqRenderItems, 'reveal-stagger', 'style="max-width:880px;margin:0 auto;"');
    ?>
  </div>
</section>

</main>

<!-- Фиксированная мобильная кнопка -->
<div class="cd-mobile-cta" id="cdMobileCta" inert>
  <a href="<?php echo $testUrl; ?>" class="rd-btn rd-btn-primary">
    Пройти олимпиаду бесплатно
    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14m-6-6 6 6-6 6"/></svg>
  </a>
</div>

<script>
(function(){
  // Mobile fixed CTA — показ после ухода hero за viewport
  if (window.innerWidth <= 768) {
    var heroCta = document.querySelector('.cd-hero-cta');
    var fixedCta = document.getElementById('cdMobileCta');
    if (heroCta && fixedCta) {
      var obs = new IntersectionObserver(function(entries){
        var show = !entries[0].isIntersecting && entries[0].boundingClientRect.bottom <= 0;
        fixedCta.classList.toggle('visible', show);
        fixedCta.inert = !show;
      }, { threshold: 0 });
      obs.observe(heroCta);
    }
  }
})();
</script>

<script>
window.dataLayer = window.dataLayer || [];
window.dataLayer.push({
    "ecommerce": {
        "currencyCode": "RUB",
        "detail": {
            "actionField": {"list": "<?php echo htmlspecialchars($audienceLabel, ENT_QUOTES); ?>"},
            "products": [{
                "id": "<?php echo (int)$olympiad['id']; ?>",
                "name": "<?php echo htmlspecialchars($olympiad['title'], ENT_QUOTES); ?>",
                "price": <?php echo $diplomaPrice; ?>,
                "brand": "Педпортал",
                "category": "Олимпиады"
            }]
        }
    }
});
</script>

<?php include __DIR__ . '/../includes/review-section.php'; ?>

<?php include __DIR__ . '/../includes/footer-redesign.php'; ?>
