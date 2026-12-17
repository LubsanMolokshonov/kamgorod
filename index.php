<?php
require_once __DIR__ . '/config/config.php';
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/classes/Database.php';
require_once __DIR__ . '/classes/Competition.php';
require_once __DIR__ . '/classes/Webinar.php';
require_once __DIR__ . '/classes/Publication.php';
require_once __DIR__ . '/classes/AudienceType.php';
require_once __DIR__ . '/classes/Olympiad.php';
require_once __DIR__ . '/classes/Course.php';
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/includes/url-helper.php';

require_once __DIR__ . '/classes/CatalogListing.php';
require_once __DIR__ . '/includes/document-terms.php';
require_once __DIR__ . '/includes/material-terms.php';
require_once __DIR__ . '/includes/public-brand.php';
require_once __DIR__ . '/includes/webinar-schema-helper.php';
require_once __DIR__ . '/classes/CoursePriceAB.php';
require_once __DIR__ . '/includes/commercial-answers.php';
require_once __DIR__ . '/includes/faq-helper.php';

$pageTitle = PUBLIC_SITE_NAME . ' — конкурсы, курсы и вебинары для педагогов';
$pageDescription = 'Всероссийский педагогический портал. Конкурсы и олимпиады с официальными дипломами, курсы повышения квалификации и публикации в зарегистрированном СМИ. Резидент Сколково.';
$canonicalUrl = SITE_URL . '/';
$ogImage = SITE_URL . '/assets/images/og-home.jpg';

$jsonLd = [
    '@context' => 'https://schema.org',
    '@graph' => [
        [
            '@type' => 'WebSite',
            '@id' => rtrim(SITE_URL, '/') . '/#website',
            'name'  => PUBLIC_SITE_NAME,
            'publisher' => ['@id' => rtrim(SITE_URL, '/') . '/#organization'],
            'url'   => SITE_URL . '/',
            'description' => $pageDescription,
        ],
        [
            '@type' => 'EducationalOrganization',
            '@id' => rtrim(SITE_URL, '/') . '/#organization',
            'name'  => PUBLIC_SITE_NAME,
            'url'   => SITE_URL . '/',
            'logo'  => SITE_URL . '/assets/images/logo.svg',
            'description' => 'Официальное СМИ и резидент Сколково. '
                . 'Лицензия на образовательную деятельность.',
            'founder' => [
                '@type' => 'Person',
                'name'  => 'Александр Дмитриевич Воронов',
            ],
            'foundingDate' => '2018-12-24',
            'address' => [
                '@type' => 'PostalAddress',
                'addressCountry' => 'RU',
                'addressLocality' => 'Пермь',
            ],
            'sameAs' => [
                'https://vk.com/fgospro',
                'https://t.me/merovospitatel',
                'https://t.me/eduregion_do',
            ],
        ],
    ],
];

// Данные из БД
$competitionObj = new Competition($db);
$webinarObj     = new Webinar($db);
$publicationObj = new Publication($db);
$olympiadObj    = new Olympiad($db);
$courseObj      = new Course($db);

// Главная не должна падать в 500 из-за одного проблемного запроса — каждый блок
// изолирован, при сбое секция просто отрисуется с нулевыми/пустыми данными.
try {
    $competitionListing = new CatalogListing($db, 'konkursy');
    $competitionPrices = $competitionListing->priceSummary();
    $totalCompetitions = $competitionPrices['count'];
    $topCompetitions   = $competitionObj->getTopCompetitions(6);
} catch (Throwable $e) {
    error_log('index.php competitions block: ' . $e->getMessage());
    $competitionPrices = ['count' => 0];
    $totalCompetitions = 0;
    $topCompetitions   = [];
}

try {
    $totalWebinars = (new CatalogListing($db, 'vebinary'))->count();
    $topWebinars   = $webinarObj->getTopWebinars(6);
} catch (Throwable $e) {
    error_log('index.php webinars block: ' . $e->getMessage());
    $totalWebinars = 0;
    $topWebinars   = [];
}

try {
    $publicationCount = $publicationObj->countPublished();
    $topPublications  = $publicationObj->getPopular(6);
} catch (Throwable $e) {
    error_log('index.php publications block: ' . $e->getMessage());
    $publicationCount = 0;
    $topPublications  = [];
}

try {
    $totalOlympiads = $olympiadObj->count();
    $topOlympiads   = $olympiadObj->getTopOlympiads(6);
} catch (Throwable $e) {
    error_log('index.php olympiads block: ' . $e->getMessage());
    $totalOlympiads = 0;
    $topOlympiads   = [];
}

try {
    $totalCourses = $courseObj->count();
    $topCourses   = array_slice($courseObj->getActiveCourses(), 0, 6);
} catch (Throwable $e) {
    error_log('index.php courses block: ' . $e->getMessage());
    $totalCourses = 0;
    $topCourses   = [];
}

try {
    $totalMaterials = (int)$db->query("SELECT COUNT(*) AS c FROM materials WHERE status = 'published'")
        ->fetch(PDO::FETCH_ASSOC)['c'];
} catch (Throwable $e) {
    $totalMaterials = 0;
}

$inPlan = !empty($_SESSION['user_id']) && (new SubscriptionService($db))->coversCertificates((int)$_SESSION['user_id']);
$showUnitPrice = !$inPlan && !PricingMode::isSubscriptionOnly();
$competitionCost = $showUnitPrice
    ? (competitionPaymentText($competitionPrices, false) ?: 'Стоимость указана в карточке конкурса.')
    : ($inPlan ? 'Диплом входит в вашу подписку.' : 'Оформление диплома доступно по подписке.');
$homeFaq = [
    ['q' => 'Как оформить участие в конкурсе?', 'a' => competitionProcessText()],
    ['q' => 'Сколько стоит участие в конкурсе?', 'a' => $competitionCost . ' Перед оформлением проверьте итоговую сумму в корзине.'],
    ['q' => 'Когда можно скачать диплом конкурса?', 'a' => competitionDiplomaAvailabilityText()],
    ['q' => 'Можно ли приложить диплом к портфолио?', 'a' => competitionPortfolioText(['pedagogi'])],
    ['q' => 'Как получить диплом олимпиады?', 'a' => 'Пройдите бесплатный тест. За 1–3 место можно оформить именной диплом на условиях, указанных в карточке олимпиады.'],
    ['q' => 'Есть ли образовательная лицензия?', 'a' => 'Лицензия № Л035-01212-59/00203856 от 17.12.2021. Реквизиты и ссылки на реестры приведены в разделе «Документы».'],
];
if ($showUnitPrice) {
    $homeFaq[] = ['q' => 'Как действует акция «2+1»?', 'a' => competitionPromotionText()];
}
$homeFaq[] = ['q' => 'В чём разница между курсом и вебинаром?', 'a' => 'После <a href="/vebinary/">вебинара</a> можно оформить сертификат участника. После успешного завершения <a href="/kursy/povyshenie-kvalifikatsii/">курса повышения квалификации</a> вы получите удостоверение.'];
$homeFaq[] = ['q' => 'Что можно получить бесплатно?', 'a' => 'В <a href="/olimpiady/">олимпиадах</a> можно пройти тест и узнать результат. В <a href="/publikaciya-dlya-pedagogov/">журнале</a> можно опубликовать материал после проверки. Диплом и свидетельство о публикации оформляются отдельно по желанию.'];
$jsonLd['@graph'][] = buildFaqJsonLd($homeFaq);

// Данные для JS-табов
$homeVariant = CoursePriceAB::getVariant();
$offersData = [
    'kursy' => array_map(function ($c) use ($homeVariant) {
        return [
            'tag'   => ($c['program_type'] === 'pp' ? 'Переподготовка' : 'Повышение квалификации') . ' · ' . $c['hours'] . ' ч',
            'title' => $c['title'],
            'meta'  => $c['hours'] . ' ч · ' . ($c['program_type'] === 'pp' ? 'диплом' : 'удостоверение'),
            'price' => formatRub(CoursePriceAB::getAdjustedPrice((float)$c['price'], $homeVariant, $c['program_type'])),
            'url'   => getCourseUrl($c['slug'], $c['id']),
        ];
    }, $topCourses),
    'konk' => array_map(function ($c) use ($showUnitPrice) {
        return [
            'tag'   => 'Конкурс',
            'title' => $c['title'],
            'meta'  => 'Индивидуальное участие',
            'price' => $showUnitPrice ? groupFormatMoney((float)$c['price']) . ' ₽' : 'По подписке',
            'url'   => '/konkursy/' . $c['slug'] . '/',
        ];
    }, $topCompetitions),
    'veb' => array_map(function ($w) {
        $format = webinarFormat($w, new DateTimeImmutable());
        $unavailable = $format['type'] === 'lecture' && !lectureRecordingAvailable($w);
        return [
            'tag'   => $format['label'],
            'title' => $w['title'],
            'meta'  => $unavailable ? 'Ссылка на видео временно недоступна' : (!empty($w['speaker_name']) ? 'Спикер: ' . $w['speaker_name'] : ''),
            'price' => !empty($w['is_free']) ? ($unavailable ? 'Бесплатная регистрация' : 'Участие бесплатно') : (isset($w['price']) ? number_format($w['price'], 0, ',', ' ') . ' ₽' : ''),
            'free'  => !empty($w['is_free']),
            'url'   => '/vebinar/' . $w['slug'] . '/',
        ];
    }, $topWebinars),
    'ol' => array_map(function ($o) {
        return [
            'tag'   => 'Олимпиада',
            'title' => $o['title'],
            'meta'  => 'Диплом за 1–3 место по желанию',
            'price' => 'Бесплатный тест',
            'free'  => true,
            'url'   => '/olimpiady/' . $o['slug'] . '/',
        ];
    }, $topOlympiads),
    'pub' => array_map(function ($p) {
        return [
            'tag'   => $p['type_name'] ?? 'Публикация',
            'title' => $p['title'],
            'meta'  => portalPublicationByline($p) . ' · ' . date('d.m.Y', strtotime($p['published_at'])),
            'price' => 'Читать',
            'url'   => getPublicationUrl($p) ?? '/zhurnal/',
        ];
    }, $topPublications),
];

$latestNews = [];
try {
    require_once __DIR__ . '/classes/News.php';
    $latestNews = (new News($db))->published(3);
} catch (Throwable $e) {
    // Отсутствие таблиц новостей во время выпуска не должно прерывать работу главной.
    error_log('Не удалось получить новости для главной: ' . $e->getCode());
}
if ($latestNews) $additionalCSS[] = '/assets/css/news.css';

include __DIR__ . '/includes/header-redesign.php';
?>

<!-- HERO -->
<section class="rd-hero">
  <div class="rd-grid-bg"></div>
  <div class="rd-wrap rd-hero-grid">
    <div>
      <div class="rd-pill-row reveal-stagger">
        <span class="rd-pill"><span class="dot"></span>Разрешение Сколково № 068</span>
        <span class="rd-pill indigo">Лицензия № Л035-01212-59/00203856</span>
        <span class="rd-pill">СМИ Эл. №ФС 77-74524</span>
      </div>
      <h1 class="rd-hero-title">Найдите конкурс, курс или вебинар <span class="accent">за пару кликов</span></h1>
      <p class="rd-hero-sub">Всероссийский педагогический портал. Конкурсы и олимпиады с официальными дипломами, курсы повышения квалификации и публикации в зарегистрированном СМИ.</p>
      <div class="rd-hero-cta">
        <a href="/konkursy/" class="rd-btn rd-btn-primary">Подобрать конкурс
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14m-6-6 6 6-6 6"/></svg>
        </a>
        <a href="/kursy/perepodgotovka/" class="rd-btn rd-btn-ghost">Все курсы профессиональной переподготовки</a>
      </div>
      <div class="rd-hero-trust reveal-stagger">
        <div class="rd-trust-item">
          <div class="rd-trust-num"><?php echo $totalCompetitions; ?>+</div>
          <div class="rd-trust-label">активных конкурсов</div>
        </div>
        <div class="rd-trust-item">
          <div class="rd-trust-num"><?php echo $totalOlympiads; ?>+</div>
          <div class="rd-trust-label">олимпиад с дипломом</div>
        </div>
        <div class="rd-trust-item">
          <div class="rd-trust-num"><?php echo $totalCourses; ?>+</div>
          <div class="rd-trust-label">программ обучения</div>
        </div>
        <div class="rd-trust-item">
          <div class="rd-trust-num"><?php echo $publicationCount; ?></div>
          <div class="rd-trust-label">опубликованных работ</div>
        </div>
      </div>
    </div>

    <div class="rd-hero-art rd-hero-art-cat reveal">
      <div class="rd-blob"></div>
      <a class="rd-skolkovo-doc" href="/assets/images/razreshenie-skolkovo-068.png" aria-label="Увеличить разрешение Сколково № 068">
        <span class="rd-skolkovo-badge"><img src="/assets/images/skolkovo.webp" alt="" width="20" height="20">Фонд «Сколково» · № 068</span>
        <img class="rd-skolkovo-img" src="/assets/images/razreshenie-skolkovo-068.png" alt="Разрешение Фонда «Сколково» № 068 на образовательную деятельность" loading="eager" fetchpriority="high">
        <span class="rd-skolkovo-caption">Нажмите, чтобы увеличить</span>
      </a>
    </div>
  </div>
</section>

<!-- 5 направлений -->
<section class="rd-section">
  <div class="rd-wrap">
    <div class="rd-section-head reveal">
      <div>
        <div class="rd-eyebrow">Что вы найдёте на портале</div>
        <h2 class="rd-section-title">Пять направлений для развития педагога</h2>
      </div>
      <p class="rd-section-sub">Выберите формат, чтобы узнать условия участия и получения документов.</p>
    </div>
    <div class="rd-feat-grid reveal-stagger">
      <a class="rd-feat rd-feat-1 span-6" href="/konkursy/">
        <div class="rd-feat-pat"></div>
        <div class="ic">🏆</div>
        <h3>Всероссийские конкурсы</h3>
        <p>Для работ педагогов и учеников. <?= $competitionCost ?></p>
        <div class="rd-feat-foot">
          <div class="rd-feat-num"><?php echo $totalCompetitions; ?>+ <small>активных конкурсов</small></div>
          <div class="rd-feat-go">→</div>
        </div>
      </a>
      <a class="rd-feat rd-feat-2 span-6" href="/olimpiady/">
        <div class="rd-feat-pat"></div>
        <div class="ic">🎓</div>
        <h3>Всероссийские олимпиады</h3>
        <p>Тест и результат бесплатны. Диплом за 1–3 место можно оформить отдельно.</p>
        <div class="rd-feat-foot">
          <div class="rd-feat-num"><?php echo $totalOlympiads; ?>+ <small>олимпиад</small></div>
          <div class="rd-feat-go">→</div>
        </div>
      </a>
      <a class="rd-feat rd-feat-3" href="/vebinary/">
        <div class="rd-feat-pat"></div>
        <div class="ic">🎤</div>
        <h3>Вебинары</h3>
        <p>Выберите тему и формат. Сертификат участника оформляется отдельно.</p>
        <div class="rd-feat-foot">
          <div class="rd-feat-num"><?php echo $totalWebinars; ?> <small>в каталоге вебинаров</small></div>
          <div class="rd-feat-go">→</div>
        </div>
      </a>
      <a class="rd-feat rd-feat-4" href="/zhurnal/">
        <div class="rd-feat-pat"></div>
        <div class="ic">📝</div>
        <h3>Журнал</h3>
        <p>Публикация работы бесплатна. Свидетельство оформляется по желанию.</p>
        <div class="rd-feat-foot">
          <div class="rd-feat-num"><?php echo $publicationCount; ?> <small>публикаций в журнале</small></div>
          <div class="rd-feat-go">→</div>
        </div>
      </a>
      <a class="rd-feat rd-feat-5" href="/kursy/">
        <div class="rd-feat-pat"></div>
        <div class="ic">📚</div>
        <h3>Курсы повышения квалификации и переподготовки</h3>
        <p>После успешного обучения — удостоверение о повышении квалификации или диплом о переподготовке.</p>
        <div class="rd-feat-foot">
          <div class="rd-feat-num"><?php echo $totalCourses; ?>+ <small>программ</small></div>
          <div class="rd-feat-go">→</div>
        </div>
      </a>
    </div>
  </div>
</section>

<!-- Материалы ФОП: каталог + ИИ-генератор -->
<section class="rd-section tight">
  <div class="rd-wrap">
    <div class="reveal" style="background:linear-gradient(135deg,#eef2ff,#f8fafc); border:1px solid #e0e7ff; border-radius:20px; padding:28px 32px; display:flex; flex-wrap:wrap; gap:20px; align-items:center; justify-content:space-between;">
      <div style="max-width:640px;">
        <h2 style="margin:0 0 8px; font-size:24px;">Готовые материалы ФОП<?php if ($totalMaterials >= 50): ?> — <?php echo $totalMaterials; ?>+ разработок<?php endif; ?></h2>
        <p style="margin:0; color:#475569;">Выберите материал из каталога или создайте свой с помощью ИИ. Предпросмотр бесплатный. <?= htmlspecialchars(materialAccessTerms($db)['download'], ENT_QUOTES, 'UTF-8') ?></p>
      </div>
      <div style="display:flex; gap:12px; flex-wrap:wrap;">
        <a href="/materialy/katalog/" class="rd-btn rd-btn-primary">Каталог материалов</a>
        <a href="/material-generator/" class="rd-btn rd-btn-ghost">ИИ-генератор</a>
      </div>
    </div>
  </div>
</section>

<?php if ($latestNews) include __DIR__ . '/includes/news-home.php'; ?>

<!-- Преимущества (GEO-блок) -->
<section class="rd-section tight rd-advantages-section">
  <div class="rd-wrap">
    <div class="reveal">
      <div class="rd-eyebrow">Почему мы</div>
      <h2 class="rd-section-title">Почему педагоги выбирают «<?= htmlspecialchars(PUBLIC_SITE_NAME, ENT_QUOTES, 'UTF-8') ?>»</h2>
    </div>
    <ul class="rd-advantages reveal">
      <li>✅ Готовый диплом — в личном кабинете после подтверждения оплаты или оформления по подписке</li>
      <li>✅ Диплом можно включить в портфолио</li>
      <li>✅ Резидент Сколково и официальное СМИ (проверьте в реестре)</li>
      <li>✅ <?= $competitionCost ?></li>
      <li>✅ Можно оформить групповую заявку</li>
    </ul>
  </div>
</section>

<!-- 3 шага до диплома -->
<section class="rd-path rd-section tight">
  <div class="rd-wrap">
    <div class="reveal">
      <div class="rd-eyebrow">Как это работает</div>
      <h2 class="rd-section-title">Как получить диплом конкурса</h2>
    </div>
    <div class="rd-steps reveal-stagger">
      <div class="rd-step">
        <div class="rd-step-n">1</div>
        <h4>Выберите мероприятие</h4>
        <p>Выберите конкурс по возрасту участника и теме работы.</p>
      </div>
      <div class="rd-step">
        <div class="rd-step-n">2</div>
        <h4>Оформите участие</h4>
        <p>Проверьте данные участника, номинацию и условия оформления.</p>
      </div>
      <div class="rd-step">
        <div class="rd-step-n">3</div>
        <h4>Получите документ</h4>
        <p><?= competitionDiplomaAvailabilityText() ?></p>
      </div>
    </div>
  </div>
</section>

<!-- Актуальные предложения (табы) -->
<section class="rd-section" style="background:var(--ink-50);">
  <div class="rd-wrap">
    <div class="rd-section-head reveal">
      <div>
        <div class="rd-eyebrow">Актуальные предложения</div>
        <h2 class="rd-section-title">Самые популярные мероприятия портала</h2>
      </div>
    </div>
    <div class="rd-tabs-bar reveal" id="rdTabsBar">
      <button class="rd-tab active" data-tab="kursy">ТОП курсы</button>
      <button class="rd-tab" data-tab="konk">ТОП конкурсы</button>
      <button class="rd-tab" data-tab="veb">ТОП вебинары</button>
      <button class="rd-tab" data-tab="ol">ТОП олимпиады</button>
      <button class="rd-tab" data-tab="pub">ТОП публикации</button>
    </div>
    <div class="rd-offers-grid" id="rdOffersGrid"></div>
  </div>
</section>
<script>
window.rdOffersData = <?php $offersData['kursy'] = array_values(array_filter($offersData['kursy'], static fn($card) => !empty($card['url']))); echo json_encode($offersData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>;
</script>

<!-- Trust band -->
<section class="rd-section">
  <div class="rd-wrap">
    <div class="rd-trust-band reveal">
      <div class="rd-trust-head rd-section-head">
        <div>
          <div class="rd-eyebrow">Документы и аккредитации</div>
          <h2 class="rd-section-title">Документы и реестры</h2>
        </div>
        <p class="rd-section-sub">Здесь собраны сведения о лицензии на образовательную деятельность, регистрации СМИ и статусе резидента Сколково.</p>
      </div>
      <div class="rd-trust-cards reveal-stagger">
        <div class="rd-trust-card">
          <div class="badge">📜</div>
          <h4>Образовательная лицензия</h4>
          <p>№ Л035-01212-59/00203856 от 17.12.2021</p>
          <a href="https://islod.obrnadzor.gov.ru/rlic/details/c197b78b-ee10-1b2e-3837-6f0b1295bc1f/" target="_blank" rel="noopener noreferrer nofollow">Проверить в реестре <span>→</span></a>
        </div>
        <div class="rd-trust-card">
          <div class="badge">📰</div>
          <h4>Официальное СМИ</h4>
          <p>Свидетельство Эл. №ФС 77-74524 от 24.12.2018</p>
          <a href="https://rkn.gov.ru/activity/mass-media/for-founders/media/?id=700411&page=" target="_blank" rel="noopener noreferrer nofollow">Проверить в Роскомнадзоре <span>→</span></a>
        </div>
        <div class="rd-trust-card">
          <div class="badge">⚡</div>
          <h4>Резидент Сколково</h4>
          <p>№1127165 от 18.02.2025 — инновационный центр</p>
          <a href="/assets/files/Выписка_из_реестра_Сколково_12_01_2026.pdf" download>Скачать выписку <span>→</span></a>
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
        <h2 class="rd-section-title">Частые вопросы</h2>
        <p class="rd-section-sub">Не нашли ответ? Напишите на <a href="mailto:info@fgos.pro" style="color:var(--indigo-600)">info@fgos.pro</a> или позвоните <a href="tel:+79223044413" style="color:var(--indigo-600)">+7 (922) 304-44-13</a>. Ежедневно 9:00–21:00.</p>
      </div>
      <?php renderFaqList($homeFaq); ?>
    </div>
  </div>
</section>

<!-- Соцсети -->
<section class="rd-section tight">
  <div class="rd-wrap">
    <div class="rd-section-head reveal">
      <div>
        <div class="rd-eyebrow">Сообщество</div>
        <h2 class="rd-section-title">Мы в социальных сетях</h2>
      </div>
      <p class="rd-section-sub">Подписывайтесь, чтобы быть в курсе новостей и обновлений</p>
    </div>
    <div class="rd-socials reveal-stagger">
      <a class="rd-social" href="https://vk.com/fgospro" target="_blank" rel="noopener noreferrer nofollow">
        <div class="si si-vk">VK</div>
        <div><div class="st">ВКонтакте</div><div class="ss">700+ подписчиков</div></div>
      </a>
      <a class="rd-social" href="https://t.me/merovospitatel" target="_blank" rel="noopener noreferrer nofollow">
        <div class="si si-tg">TG</div>
        <div><div class="st">Telegram-канал</div><div class="ss">200+ подписчиков</div></div>
      </a>
      <a class="rd-social" href="https://t.me/eduregion_do" target="_blank" rel="noopener noreferrer nofollow">
        <div class="si si-tg2">⌬</div>
        <div><div class="st">Telegram-чат</div><div class="ss">900+ участников</div></div>
      </a>
      <a class="rd-social" href="https://max.ru/id5904368615_biz" target="_blank" rel="noopener noreferrer nofollow">
        <div class="si si-mx">МАX</div>
        <div><div class="st">Макс</div><div class="ss">100+ подписчиков</div></div>
      </a>
      <a class="rd-social" href="https://yandex.ru/maps/-/CPcmAX~R" target="_blank" rel="noopener noreferrer">
        <div class="si si-ya">Я</div>
        <div><div class="st">Яндекс.Карты</div><div class="ss">Карточка организации</div></div>
      </a>
      <a class="rd-social" href="https://2gis.ru/moscow/firm/70000001112964399" target="_blank" rel="noopener noreferrer">
        <div class="si si-2gis">2ГИС</div>
        <div><div class="st">2ГИС</div><div class="ss">Карточка организации</div></div>
      </a>
    </div>
  </div>
</section>

<?php include __DIR__ . '/includes/footer-redesign.php'; ?>
