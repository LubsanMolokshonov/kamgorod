<?php
/**
 * Webinar Detail/Landing Page (/vebinar/<slug>/) — редизайн.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/Webinar.php';
require_once __DIR__ . '/../classes/WebinarRegistration.php';
require_once __DIR__ . '/../includes/session.php';

initSession();

$database        = new Database($db);
$webinarObj      = new Webinar($db);
$registrationObj = new WebinarRegistration($db);

$slug = $_GET['slug'] ?? '';
if (empty($slug)) { header('Location: /vebinary/'); exit; }

$webinar = $webinarObj->getBySlug($slug);

if (!$webinar) {
    http_response_code(404);
    $pageTitle = 'Вебинар не найден | ' . PUBLIC_SITE_NAME;
    include __DIR__ . '/../includes/header-redesign.php';
    echo '<section class="rd-section"><div class="rd-wrap" style="text-align:center;padding:80px 0;">'
       . '<h1 class="rd-hero-title rd-hero-title-sm">Вебинар не найден</h1>'
       . '<p class="rd-hero-sub" style="margin:16px auto 28px;">Возможно, он был удалён или перемещён.</p>'
       . '<a href="/vebinary/" class="rd-btn rd-btn-primary">Все вебинары</a>'
       . '</div></section>';
    include __DIR__ . '/../includes/footer-redesign.php';
    exit;
}

$webinarObj->incrementViews($webinar['id']);
$audienceTypes = $webinarObj->getAudienceTypes($webinar['id']);

require_once __DIR__ . '/../includes/account-auth.php';
require_once __DIR__ . '/../includes/webinar-schema-helper.php';
require_once __DIR__ . '/../includes/document-terms.php';
require_once __DIR__ . '/../classes/WebinarQuiz.php';

$userEmail = $_SESSION['user_email'] ?? '';
$existingReg = $userEmail ? $registrationObj->getByWebinarAndEmail($webinar['id'], $userEmail) : null;
$isRegistered = $existingReg && canAccessPurchaseResource($db, 'webinar_registration', (int)$existingReg['id'], (int)$existingReg['user_id']);

$webinar = lecturePublicCopy($webinar);
$now = new DateTimeImmutable();
$format = webinarFormat($webinar, $now);
$isUpcoming = $format['type'] === 'event';
$isAutowebinar = $format['type'] === 'lecture';
$recordingUnavailable = $isAutowebinar && !lectureRecordingAvailable($webinar);
$canRegister = $format['type'] !== 'archive';
$isFree = !empty($webinar['is_free']);
$dateInfo = $isUpcoming ? Webinar::formatDateTime($webinar['scheduled_at']) : null;
$certificateHours = (int)($webinar['certificate_hours'] ?? 2);
$certificateOffer = currentDocumentOffer($db, (float)($webinar['certificate_price'] ?? 200));
$certificateText = documentTermsLabel("Сертификат на $certificateHours ак. ч.", $certificateOffer) . '.';
$freeLabel = $recordingUnavailable ? 'Бесплатная регистрация' : ($isUpcoming ? 'Участие бесплатно' : 'Бесплатный просмотр');
$participation = $isFree ? $freeLabel . '.' : 'Условия участия уточните у организатора.';
$accessText = match ($format['type']) {
    'lecture' => $recordingUnavailable
        ? 'Ссылка на видео временно недоступна. Регистрация и тест открыты. Напишите в поддержку на info@fgos.pro.'
        : 'После регистрации откройте видеолекцию в личном кабинете.',
    'recording' => 'Для просмотра нужна регистрация. Если у вас нет ссылки на запись, напишите на info@fgos.pro.',
    'event' => 'Зарегистрируйтесь и откройте трансляцию в день эфира.',
    default => 'Регистрация закрыта.',
};
$quizText = 'Для сертификата пройдите тест. Нужно не менее ' . WebinarQuiz::PASS_THRESHOLD . ' правильных ответов.';
$ctaText = $isRegistered ? 'К мероприятию' : 'Зарегистрироваться';

// В метаданных прошедшего эфира мог сохраниться анонс с датой регистрации.
$skipSeoPageMetadata = !$isUpcoming;
$pageTitle = ($isUpcoming && !empty($webinar['meta_title']) ? $webinar['meta_title'] : $format['label'] . ' «' . $webinar['title'] . '»') . ' | ' . PUBLIC_SITE_NAME;
$pageDescription = $isUpcoming && !empty($webinar['meta_description']) ? $webinar['meta_description']
    : ($webinar['short_description'] ?: $webinar['title']) . ' ' . $accessText;
$canonicalUrl    = SITE_URL . '/vebinar/' . $webinar['slug'] . '/';
$rdActivePage    = 'vebinary';
$additionalCSS   = [
    '/assets/css/webinar-detail.css?v=' . filemtime(__DIR__ . '/../assets/css/webinar-detail.css'),
];

$ogImage = !empty($webinar['cover_image'])
    ? SITE_URL . $webinar['cover_image']
    : SITE_URL . '/og-image/webinar/' . $webinar['slug'] . '.jpg';
$ogType = 'article';

// FAQ-блок + микроразметка Schema.org/FAQPage
require_once __DIR__ . '/../includes/faq-helper.php';
$faqItems = [
    ['q' => 'Как посмотреть ' . ($isAutowebinar ? 'видеолекцию' : 'вебинар') . '?', 'a' => $accessText],
];
if ($canRegister) {
    $faqItems[] = ['q' => 'Сколько стоит участие?', 'a' => $participation . ' Именной сертификат оформляется по желанию. ' . $certificateText];
    $faqItems[] = ['q' => 'Как получить сертификат?', 'a' => ($isAutowebinar ? $quizText . ' ' : '')
        . 'Откройте личный кабинет, проверьте свои данные и оформите сертификат ' . ($isUpcoming ? 'после эфира.' : 'участника.')];
}
// Отзывы продукта + микроразметка рейтинга (aggregateRating/review)
require_once __DIR__ . '/../classes/Review.php';
require_once __DIR__ . '/../includes/review-schema-helper.php';
$reviewEntityType = 'webinar';
$reviewEntityId   = (int)$webinar['id'];
$reviewObj   = new Review($db);
$reviewStats = $reviewObj->getStats($reviewEntityType, $reviewEntityId);
$reviewList  = $reviewObj->getApproved($reviewEntityType, $reviewEntityId, 20);
$jsonLd = buildWebinarJsonLd($webinar, $canonicalUrl, $ogImage, $now);
if ($canRegister) $jsonLd = applyUserReviewSchema($jsonLd, $reviewObj, $reviewEntityType, $reviewEntityId, $reviewList);
$additionalCSS[] = '/assets/css/reviews.css?v=' . filemtime(__DIR__ . '/../assets/css/reviews.css');
$additionalJS = $additionalJS ?? [];
$additionalJS[] = '/assets/js/reviews.js?v=' . filemtime(__DIR__ . '/../assets/js/reviews.js');

$jsonLdArray = [$jsonLd, buildFaqJsonLd($faqItems)];

include __DIR__ . '/../includes/header-redesign.php';
?>

<!-- HERO деталки -->
<section class="rd-hero">
  <div class="rd-wrap">

  </div>
  <div class="rd-wrap rd-hero-grid" style="margin-top:24px;">
    <div>
      <div class="rd-pill-row reveal-stagger">
        <?php if ($isUpcoming): ?>
          <span class="rd-pill indigo"><span class="dot"></span><?php echo htmlspecialchars($dateInfo['date_full']); ?> · <?php echo htmlspecialchars($dateInfo['time']); ?> МСК</span>
        <?php else: ?>
          <span class="rd-pill indigo"><span class="dot"></span><?= $format['label'] ?></span>
        <?php endif; ?>
        <?php if ($canRegister && $isFree): ?><span class="rd-pill"><?= $freeLabel ?></span><?php endif; ?>
      </div>
      <h1 class="rd-hero-title rd-hero-title-sm reveal"><?= htmlspecialchars(seoHeading($webinar['title']), ENT_QUOTES, 'UTF-8') ?></h1>
      <?= renderSeoEditorial($seoPage ?? []) ?>
      <?php if (empty($seoPage['intro_text']) && !empty($webinar['short_description'])): ?>
        <p class="rd-hero-sub reveal"><?php echo htmlspecialchars($webinar['short_description']); ?></p>
      <?php endif; ?>
      <?php if ($recordingUnavailable): ?>
        <div class="lecture-access-note">
          <strong>Видео временно недоступно</strong>
          <p>Регистрация и тест открыты. Если вам нужна запись, напишите в поддержку на <a href="mailto:info@fgos.pro">info@fgos.pro</a> и укажите тему видеолекции.</p>
        </div>
      <?php endif; ?>
      <ul class="lecture-terms">
        <?php if (!$recordingUnavailable): ?><li><?= $accessText ?></li><?php endif; ?>
        <?php if ($isAutowebinar): ?><li><?= $quizText ?></li><?php endif; ?>
        <?php if ($canRegister): ?><li>Именной сертификат оформляется по желанию.</li><?php endif; ?>
      </ul>
      <div class="rd-hero-cta reveal">
        <?php if ($canRegister): ?>
          <a href="#registration-form" class="rd-btn rd-btn-primary"><?= $ctaText ?></a>
          <span style="font-size:13px;color:var(--ink-500);"><?= htmlspecialchars($certificateText, ENT_QUOTES, 'UTF-8') ?></span>
        <?php else: ?>
          <a href="/vebinary/" class="rd-btn rd-btn-primary">Все вебинары</a>
        <?php endif; ?>
      </div>
    </div>

    <div class="rd-hero-art rd-hero-art-webinar reveal">
      <div class="rd-blob"></div>
      <div class="speaker-frame">
        <?php if (!empty($webinar['speaker_photo'])): ?>
          <img src="<?php echo htmlspecialchars($webinar['speaker_photo']); ?>"
               alt="<?php echo htmlspecialchars($webinar['speaker_name'] ?? ''); ?>"
               onerror="this.nextElementSibling.style.display='block';this.remove()">
        <?php endif; ?>
        <svg viewBox="0 0 300 300" width="100%" height="100%" aria-hidden="true" <?= !empty($webinar['speaker_photo']) ? 'style="display:none"' : '' ?>>
          <rect width="300" height="300" fill="#eef2ff"/>
          <circle cx="150" cy="106" r="52" fill="#818cf8"/>
          <path d="M43 300v-18a107 107 0 0 1 214 0v18" fill="#6366f1"/>
        </svg>
      </div>
      <div class="skolkovo-pill">
        <img src="/assets/images/skolkovo.webp" alt=""> Резидент Сколково
      </div>
    </div>
  </div>
</section>

<?php if ($canRegister): ?>
<section class="rd-path rd-section">
  <div class="rd-wrap">
    <div class="reveal">
      <div class="rd-eyebrow">Что вас ждёт</div>
      <h2 class="rd-section-title">Четыре шага до сертификата</h2>
    </div>
    <div class="rd-steps four reveal-stagger">
      <div class="rd-step"><div class="rd-step-n">1</div><h4>Регистрация</h4><p>Заполните форму и укажите свой адрес электронной почты.</p></div>
      <div class="rd-step"><div class="rd-step-n">2</div><h4><?= $format['label'] ?></h4><p><?= $accessText ?></p></div>
      <div class="rd-step"><div class="rd-step-n">3</div><h4><?= $isAutowebinar ? 'Тест' : 'Личный кабинет' ?></h4><p><?= $isAutowebinar ? $quizText : 'Перейдите в раздел мероприятий и выберите вебинар.' ?></p></div>
      <div class="rd-step"><div class="rd-step-n">4</div><h4>Оформление по желанию</h4><p><?= htmlspecialchars($certificateText, ENT_QUOTES, 'UTF-8') ?></p></div>
    </div>
  </div>
</section>
<?php endif; ?>

<!-- О вебинаре + сайдбар -->
<section class="rd-section">
  <div class="rd-wrap">
    <div class="reveal rd-detail-head" style="margin-bottom:28px;">
      <div class="rd-eyebrow">О <?php echo $isAutowebinar ? 'видеолекции' : 'вебинаре'; ?></div>
      <h2 class="rd-section-title"><?= $isAutowebinar ? 'Программа видеолекции' : 'Что внутри' ?></h2>
    </div>
    <div class="rd-detail-grid">
      <div class="rd-detail-content">
        <?php echo $webinar['description']; ?>
      </div>
      <aside class="rd-detail-sidebar">
        <?php if (!empty($webinar['speaker_name'])): ?>
          <div class="sb-card">
            <h3>Спикер</h3>
            <p style="font-weight:600;margin:6px 0 4px;"><?php echo htmlspecialchars($webinar['speaker_name']); ?></p>
            <?php if (!empty($webinar['speaker_position'])): ?>
              <p style="color:var(--ink-500);font-size:13px;margin:0 0 4px;"><?php echo htmlspecialchars($webinar['speaker_position']); ?></p>
            <?php endif; ?>
            <?php if (!empty($webinar['speaker_organization'])): ?>
              <p style="color:var(--ink-500);font-size:13px;margin:0;"><?php echo htmlspecialchars($webinar['speaker_organization']); ?></p>
            <?php endif; ?>
            <?php if (!empty($webinar['speaker_video_url'])): ?>
              <video controls playsinline style="width:100%;margin-top:14px;border-radius:10px;">
                <source src="<?php echo htmlspecialchars($webinar['speaker_video_url']); ?>" type="video/mp4">
              </video>
            <?php endif; ?>
          </div>
        <?php endif; ?>
        <?php if ($canRegister): ?>
        <div class="sb-card">
          <h3>Сертификат</h3>
          <p style="margin:6px 0 0;color:var(--ink-600);font-size:14px;">Именной сертификат участника на <?= $certificateHours ?> ак. ч. для портфолио.</p>
          <div class="price"><?= htmlspecialchars($certificateOffer, ENT_QUOTES, 'UTF-8') ?></div>
        </div>
        <?php endif; ?>
      </aside>
    </div>
  </div>
</section>

<?php if ($canRegister): ?>
<!-- Регистрация -->
<section class="rd-section" id="registration-form">
  <div class="rd-wrap">
    <div class="rd-reg-card reveal">
      <?php if ($isRegistered): ?>
        <div class="rd-already-registered" style="grid-column:1/-1;">
          <svg width="56" height="56" viewBox="0 0 24 24" fill="none">
            <circle cx="12" cy="12" r="10" stroke="#22c55e" stroke-width="2"/>
            <path d="M8 12l2.5 2.5L16 9" stroke="#22c55e" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
          </svg>
          <p>Вы уже зарегистрированы!</p>
          <?php if ($isAutowebinar): ?>
            <a href="/kabinet/videolektsiya/<?= (int)$existingReg['id'] ?>" class="rd-btn rd-btn-primary"><?= $recordingUnavailable ? 'Открыть тест в кабинете' : 'Перейти к видеолекции' ?></a>
          <?php elseif (!$isUpcoming): ?>
            <a href="mailto:info@fgos.pro" class="rd-btn rd-btn-primary">Уточнить доступ к записи</a>
          <?php else: ?>
            <a href="/kabinet/?tab=events" class="rd-btn rd-btn-primary">Мои мероприятия</a>
          <?php endif; ?>
        </div>
      <?php else: ?>
        <div>
          <div class="rd-eyebrow">Регистрация</div>
          <h2 class="reg-title">Зарегистрируйтесь на <span class="hl"><?= $isAutowebinar ? 'видеолекцию' : ($isUpcoming ? 'вебинар' : 'просмотр записи') ?></span></h2>
          <p style="color:var(--ink-600);margin:0;"><?= $participation ?></p>
          <ul class="reg-bullets">
            <li><?= $accessText ?></li>
            <?php if ($isAutowebinar): ?><li><?= $quizText ?></li><?php endif; ?>
            <li><?= htmlspecialchars($certificateText, ENT_QUOTES, 'UTF-8') ?></li>
          </ul>
        </div>
        <form id="webinarRegistrationForm" class="rd-reg-form">
          <input type="hidden" name="webinar_id" value="<?php echo (int)$webinar['id']; ?>">

          <div class="form-group">
            <input type="text" name="full_name" placeholder="Фамилия Имя Отчество *" required
                   value="<?php echo htmlspecialchars($_SESSION['user_name'] ?? ''); ?>">
          </div>
          <div class="form-group">
            <input type="email" name="email" placeholder="Email *" required
                   value="<?php echo htmlspecialchars($userEmail); ?>">
          </div>
          <div class="form-group">
            <div class="phone-input-wrapper">
              <span class="phone-flag">🇷🇺</span>
              <input type="tel" id="phone" name="phone" placeholder="+7 (___) ___-__-__">
            </div>
          </div>
          <div class="form-group">
            <label for="institution_type_id">Тип учреждения *</label>
            <select name="institution_type_id" id="institution_type_id" required>
              <option value="">Выберите тип учреждения</option>
              <?php
              require_once __DIR__ . '/../classes/AudienceType.php';
              $audienceTypeObj = new AudienceType($db);
              $institutionTypes = $audienceTypeObj->getAll(true);

              $userInstitutionTypeId = null;
              if (!empty($_SESSION['user_id'])) {
                  require_once __DIR__ . '/../classes/User.php';
                  $userObj = new User($db);
                  $currentUser = $userObj->getById($_SESSION['user_id']);
                  $userInstitutionTypeId = $currentUser['institution_type_id'] ?? null;
              }

              foreach ($institutionTypes as $type):
                  $selected = ($type['id'] == $userInstitutionTypeId) ? 'selected' : '';
              ?>
                <option value="<?php echo (int)$type['id']; ?>" <?php echo $selected; ?>>
                  <?php echo htmlspecialchars($type['name']); ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-checkbox">
            <label>
              <input type="checkbox" name="agree" required>
              <span>Я принимаю условия <a href="/polzovatelskoe-soglashenie/" target="_blank">Пользовательского соглашения</a>, <a href="/oferta-meropriyatiya/" target="_blank">Договора-оферты</a> и даю согласие на <a href="/politika-konfidencialnosti/" target="_blank">обработку персональных данных</a></span>
            </label>
          </div>
          <div class="form-message" id="formMessage"></div>
          <button type="submit" class="btn-register" id="submitBtn">Зарегистрироваться</button>
        </form>
      <?php endif; ?>
    </div>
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
      </div>
      <?php renderFaqList($faqItems); ?>
    </div>
  </div>
</section>

<?php if ($canRegister): ?>
<!-- Мобильная фиксированная кнопка -->
<div class="rd-mobile-cta" id="mobileFixedCta">
  <a href="#registration-form"><?= $ctaText ?></a>
</div>
<?php endif; ?>

<?php include __DIR__ . '/../includes/review-section.php'; ?>

<?php include __DIR__ . '/../includes/social-links.php'; ?>

<?php include __DIR__ . '/../includes/footer-redesign.php'; ?>

<script src="/assets/js/webinars.js?v=<?php echo filemtime(__DIR__ . '/../assets/js/webinars.js'); ?>" defer></script>

<script>
// Фиксированная мобильная кнопка
if (window.innerWidth <= 768) {
    var heroCta = document.querySelector('.rd-hero-cta');
    var fixedCta = document.getElementById('mobileFixedCta');
    if (heroCta && fixedCta) {
        var obs = new IntersectionObserver(function(entries) {
            fixedCta.classList.toggle('visible', !entries[0].isIntersecting);
        }, { threshold: 0 });
        obs.observe(heroCta);
    }
}
</script>
