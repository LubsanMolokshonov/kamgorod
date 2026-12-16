<?php
/**
 * Генератор статей для педагогов (редизайн в едином rd-* стиле)
 * Лендинг + многошаговый визард генерации
 */

session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../includes/session.php';

$database = new Database($db);

// Логируем уникальный визит на лендинг генератора (одна запись на PHP-сессию)
try {
    $sid = session_id();
    if ($sid) {
        $stmt = $db->prepare(
            "INSERT IGNORE INTO ai_generator_visits
             (php_session_id, user_id, ip_address, user_agent, referrer, utm_source, utm_campaign)
             VALUES (?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $sid,
            $_SESSION['user_id'] ?? null,
            $_SERVER['REMOTE_ADDR'] ?? null,
            substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500) ?: null,
            substr($_SERVER['HTTP_REFERER'] ?? '', 0, 500) ?: null,
            isset($_GET['utm_source']) ? substr($_GET['utm_source'], 0, 100) : null,
            isset($_GET['utm_campaign']) ? substr($_GET['utm_campaign'], 0, 100) : null,
        ]);
    }
} catch (\Throwable $e) {
    error_log('ai_generator_visits log: ' . $e->getMessage());
}

$audienceCategories = $database->query(
    "SELECT id, name, slug FROM audience_categories WHERE is_active = 1 ORDER BY display_order"
);

$userData = [];
if (isset($_SESSION['user_id'])) {
    $userStmt = $db->prepare("SELECT * FROM users WHERE id = ?");
    $userStmt->execute([$_SESSION['user_id']]);
    $userData = $userStmt->fetch(PDO::FETCH_ASSOC) ?: [];
}

require_once __DIR__ . '/../classes/Publication.php';
require_once __DIR__ . '/../includes/document-terms.php';
$totalPublications = (new Publication($db))->countPublished();
$certificateOffer = currentDocumentOffer($db, (float)PUBLICATION_CERTIFICATE_PRICE);

$pageTitle = 'Генератор статей для педагогов | ' . PUBLIC_SITE_NAME;
$pageDescription = 'Создайте черновик педагогической статьи с помощью ИИ. Проверьте текст и опубликуйте его бесплатно. Свидетельство оформляется отдельно.';
$canonicalUrl = SITE_URL . '/generator-statej/';

$rdActivePage = 'zhurnal';
$additionalCSS = [
    '/assets/css/competition-detail.css?v=' . filemtime(__DIR__ . '/../assets/css/competition-detail.css'),
    '/assets/css/journal-redesign.css?v=' . filemtime(__DIR__ . '/../assets/css/journal-redesign.css'),
    '/assets/css/article-generator.css?v=' . filemtime(__DIR__ . '/../assets/css/article-generator.css'),
];
$additionalJS = ['/assets/js/article-generator.js?v=' . filemtime(__DIR__ . '/../assets/js/article-generator.js')];

include __DIR__ . '/../includes/header-redesign.php';
?>

<!-- HERO -->
<section class="rd-hero-catalog generator-hero" style="padding-bottom:32px;">
  <div class="rd-wrap">
    <div class="rd-crumbs">
      <a href="/">Главная</a>
      <span class="sep">/</span>
      <a href="/zhurnal/">Журнал</a>
      <span class="sep">/</span>
      <strong>Генератор статей</strong>
    </div>
  </div>
  <div class="rd-wrap" style="margin-top:24px;text-align:center;">
    <div class="rd-pill-row reveal-stagger" style="justify-content:center;">
      <span class="rd-pill"><span class="dot"></span>ИИ‑генератор</span>
      <span class="rd-pill indigo">Черновик с помощью ИИ</span>
      <span class="rd-pill"><?= documentTermsLabel('Свидетельство', $certificateOffer) ?></span>
    </div>
    <h1 class="rd-hero-title rd-hero-title-sm reveal" style="max-width:920px;margin:0 auto;">
      Подготовьте <span class="accent">педагогическую статью</span>
    </h1>
    <p class="rd-hero-sub reveal" style="max-width:760px;margin:14px auto 0;">
      Опишите тему, проверьте предложенный текст и добавьте примеры из своей практики. Публикация бесплатна, свидетельство оформляется по желанию.
    </p>
    <div class="rd-hero-cta reveal" style="justify-content:center;margin-top:28px;">
      <button type="button" class="rd-btn rd-btn-primary" id="startGeneratorBtn">
        Создать статью
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14m-6-6 6 6-6 6"/></svg>
      </button>
      <button type="button" class="rd-btn rd-btn-ghost" id="resumeGeneratorBtn" hidden>Продолжить работу</button>
      <a href="#howItWorks" class="rd-btn rd-btn-ghost">Как это работает</a>
    </div>
  </div>
</section>

<!-- USP -->
<div class="rd-usps generator-hero">
  <div class="rd-wrap rd-usp-grid reveal-stagger" style="grid-template-columns:repeat(3, 1fr);">
    <div class="rd-usp">
      <div class="ic">📰</div>
      <div>
        <div class="t">Работ в журнале — <?= number_format($totalPublications, 0, ',', ' ') ?></div>
        <div class="s">в электронном журнале</div>
      </div>
    </div>
    <div class="rd-usp">
      <div class="ic">⚡</div>
      <div>
        <div class="t">Вы решаете</div>
        <div class="s">когда опубликовать статью</div>
      </div>
    </div>
    <div class="rd-usp">
      <div class="ic">📜</div>
      <div>
        <div class="t">Свидетельство СМИ</div>
        <div class="s"><?= $certificateOffer ?></div>
      </div>
    </div>
  </div>
</div>

<!-- Как это работает -->
<section class="rd-section generator-steps-section" id="howItWorks">
  <div class="rd-wrap">
    <div class="reveal" style="text-align:center;">
      <div class="rd-eyebrow" style="justify-content:center;">Как это работает</div>
      <h2 class="rd-section-title" style="margin-left:auto;margin-right:auto;">4 шага до публикации</h2>
      <p class="rd-section-sub" style="margin-left:auto;margin-right:auto;">До публикации вы сможете проверить и изменить текст.</p>
    </div>
    <div class="rd-steps four reveal-stagger" style="margin-top:32px;">
      <div class="rd-step">
        <div class="rd-step-n">1</div>
        <h4>Выберите тему</h4>
        <p>Опишите идею статьи, затем укажите данные автора.</p>
      </div>
      <div class="rd-step">
        <div class="rd-step-n">2</div>
        <h4>Получите черновик</h4>
        <p>ИИ предложит структуру и текст по вашей теме. Время подготовки зависит от объёма задания.</p>
      </div>
      <div class="rd-step">
        <div class="rd-step-n">3</div>
        <h4>Отредактируйте</h4>
        <p>Просмотрите и&nbsp;при необходимости скорректируйте любой раздел статьи.</p>
      </div>
      <div class="rd-step">
        <div class="rd-step-n">4</div>
        <h4>Опубликуйте</h4>
        <p>Подтвердите размещение в журнале. Затем вы сможете оформить свидетельство.</p>
      </div>
    </div>
  </div>
</section>

<!-- Преимущества -->
<section class="rd-section generator-benefits" id="benefits" style="padding-top:0;">
  <div class="rd-wrap">
    <div class="reveal" style="text-align:center;">
      <div class="rd-eyebrow" style="justify-content:center;">Преимущества</div>
      <h2 class="rd-section-title" style="margin-left:auto;margin-right:auto;">Почему это удобно</h2>
    </div>
    <div class="rd-grid reveal-stagger" style="grid-template-columns:repeat(4, 1fr);margin-top:32px;">
      <div class="rd-card">
        <div class="rd-card-pat"></div>
        <div class="gen-bn-ic">
          <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
        </div>
        <h4>Экономия времени</h4>
        <div class="rd-card-meta">Используйте предложенный план как основу для описания своего опыта.</div>
      </div>
      <div class="rd-card">
        <div class="rd-card-pat"></div>
        <div class="gen-bn-ic">
          <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>
        </div>
        <h4>Проверка перед публикацией</h4>
        <div class="rd-card-meta">Проверьте факты, ссылки на документы и соответствие вашей программе.</div>
      </div>
      <div class="rd-card">
        <div class="rd-card-pat"></div>
        <div class="gen-bn-ic">
          <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
        </div>
        <h4>Свидетельство СМИ</h4>
        <div class="rd-card-meta">Свидетельство о публикации можно приложить к портфолио.</div>
      </div>
      <div class="rd-card">
        <div class="rd-card-pat"></div>
        <div class="gen-bn-ic">
          <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
        </div>
        <h4>Полный контроль</h4>
        <div class="rd-card-meta">Редактируйте любой раздел до&nbsp;полного удовлетворения результатом.</div>
      </div>
    </div>
  </div>
</section>

<!-- Визард генератора -->
<section class="rd-section generator-wizard-section" id="generatorWizard" style="display:none;padding-top:24px;">
  <div class="rd-wrap" style="max-width:920px;">

    <!-- Прогресс-бар -->
    <p id="generatorMessage" role="alert" tabindex="-1" hidden></p>
    <div class="wizard-progress">
      <div class="progress-step active" data-step="1">
        <div class="progress-dot">1</div>
        <span>Тема</span>
      </div>
      <div class="progress-line"></div>
      <div class="progress-step" data-step="2">
        <div class="progress-dot">2</div>
        <span>Автор</span>
      </div>
      <div class="progress-line"></div>
      <div class="progress-step" data-step="3">
        <div class="progress-dot">3</div>
        <span>Генерация</span>
      </div>
      <div class="progress-line"></div>
      <div class="progress-step" data-step="4">
        <div class="progress-dot">4</div>
        <span>Редактирование</span>
      </div>
      <div class="progress-line"></div>
      <div class="progress-step" data-step="5">
        <div class="progress-dot">5</div>
        <span>Публикация</span>
      </div>
    </div>

    <!-- Шаг 1. Тема сохраняется на сервере только вместе с данными автора. -->
    <div class="wizard-step active" data-step="1">
      <div class="rd-form-card">
        <div class="rd-form-card-head">
          <h2>О чём будет ваша статья?</h2>
          <p>Для начала достаточно темы. Расскажите о своей практике, чтобы получить более точный черновик.</p>
        </div>
        <form id="step1Form" method="post">
          <div class="rd-form-group">
            <label for="gen_topic">Тема статьи <span class="required">*</span></label>
            <input type="text" class="form-control" id="gen_topic" name="topic" maxlength="500"
                   placeholder="Как научить детей работать в парах" required>
          </div>
          <div class="rd-form-group">
            <label for="gen_description">Пример из практики или пожелания</label>
            <textarea class="form-control" id="gen_description" name="description" rows="3" maxlength="4000"
                      placeholder="Например, в третьем классе дети по очереди объясняют друг другу решение задачи."></textarea>
            <div class="hint-text">Не указывайте имена детей и другие личные данные.</div>
          </div>
          <div class="rd-form-group">
            <label for="gen_audience">Для кого статья</label>
            <select class="form-control" id="gen_audience" name="audience_category_id">
              <option value="">Необязательно</option>
              <?php foreach ($audienceCategories as $cat): ?>
                <option value="<?= (int)$cat['id'] ?>"><?= htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8') ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="wizard-actions">
            <button type="submit" class="rd-btn rd-btn-primary">Далее</button>
          </div>
        </form>
      </div>
    </div>

    <!-- Шаг 2. Автор -->
    <div class="wizard-step" data-step="2">
      <div class="rd-form-card">
        <div class="rd-form-card-head">
          <h2>Укажите автора</h2>
          <p>Имя и учреждение появятся в журнале. Почта нужна для доступа к публикации.</p>
        </div>
        <form id="step2Form" method="post">
          <input type="hidden" name="csrf_token" value="<?= generateCSRFToken() ?>">
          <div class="rd-form-row">
            <div class="rd-form-group">
              <label for="gen_author_name">ФИО <span class="required">*</span></label>
              <input type="text" class="form-control" id="gen_author_name" name="author_name"
                     value="<?= htmlspecialchars($userData['full_name'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                     autocomplete="name" aria-describedby="genNameHint" placeholder="Иванова Мария Владимировна" required>
              <div class="hint-text" id="genNameHint">До 55 символов</div>
            </div>
            <div class="rd-form-group">
              <label for="gen_email">Электронная почта <span class="required">*</span></label>
              <input type="email" class="form-control" id="gen_email" name="email"
                     value="<?= htmlspecialchars($userData['email'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                     autocomplete="email" maxlength="255" placeholder="example@mail.ru" <?= !empty($userData['email']) ? 'readonly' : '' ?> required>
              <?php if (!empty($userData['email'])): ?>
                <div class="hint-text">Используется почта вашего кабинета.</div>
              <?php endif; ?>
            </div>
          </div>
          <div class="rd-form-group">
            <label for="gen_organization">Образовательное учреждение <span class="required">*</span></label>
            <input type="text" class="form-control" id="gen_organization" name="organization" maxlength="255"
                   value="<?= htmlspecialchars($userData['organization'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                   autocomplete="organization" placeholder="МБОУ СОШ № 1" required>
          </div>
          <details class="gen-optional">
            <summary>Должность и населённый пункт (необязательно)</summary>
            <div class="rd-form-row">
              <div class="rd-form-group">
                <label for="gen_position">Должность</label>
                <input type="text" class="form-control" id="gen_position" name="position" maxlength="100"
                       value="<?= htmlspecialchars($userData['profession'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                       autocomplete="organization-title" placeholder="Учитель начальных классов">
              </div>
              <div class="rd-form-group">
                <label for="gen_city">Населённый пункт</label>
                <input type="text" class="form-control" id="gen_city" name="city" maxlength="100"
                       value="<?= htmlspecialchars($userData['city'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                       autocomplete="address-level2" placeholder="Томск">
              </div>
            </div>
          </details>
          <div class="wizard-actions">
            <button type="button" class="rd-btn rd-btn-ghost wizard-back-btn" data-target="1">Изменить тему</button>
            <button type="submit" class="rd-btn rd-btn-primary">Сгенерировать статью</button>
          </div>
        </form>
      </div>
    </div>

    <!-- Шаг 3: Генерация -->
    <div class="wizard-step" data-step="3">
      <div class="rd-form-card wizard-card-centered">
        <div class="generation-loader">
          <div class="loader-spinner"></div>
          <h2>Генерируем статью...</h2>
          <p>Готовим черновик. Пожалуйста, не закрывайте страницу.</p>

        </div>
      </div>
    </div>

    <!-- Шаг 4: Просмотр и редактирование -->
    <div class="wizard-step" data-step="4">
      <div class="rd-form-card wizard-card-wide">
        <div class="rd-form-card-head">
          <h2>Ваша статья готова</h2>
          <p>Просмотрите текст и&nbsp;при необходимости отредактируйте любой раздел</p>
        </div>

        <p id="genLimitNotice" hidden>Создано пять вариантов. Вы можете редактировать разделы и опубликовать этот текст.</p>
        <div class="article-title-display" id="articleTitle"></div>

        <div class="article-sections" id="articleSections">
          <!-- Секции вставляются через JS -->
        </div>

        <div class="wizard-actions">
          <button type="button" class="rd-btn rd-btn-ghost" id="regenerateBtn">Перегенерировать</button>
          <button type="button" class="rd-btn rd-btn-primary" id="confirmArticleBtn">
            Подтвердить и&nbsp;опубликовать
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
          </button>
        </div>
      </div>
    </div>

    <!-- Шаг 5: Подтверждение -->
    <div class="wizard-step" data-step="5">
      <div class="rd-form-card wizard-card-centered">
        <div class="publish-loader" id="publishLoader" style="display:none;">
          <div class="loader-spinner"></div>
          <h2>Публикуем статью...</h2>
        </div>

        <div class="publish-confirm" id="publishConfirm">
          <div class="rd-form-card-head">
            <h2>Подтверждение публикации</h2>
            <p>После публикации статья будет доступна в&nbsp;журнале всем посетителям портала.</p>
          </div>

          <div class="confirm-details">
            <div class="confirm-item">
              <span class="confirm-label">Автор:</span>
              <span class="confirm-value" id="confirmAuthor"></span>
            </div>
            <div class="confirm-item">
              <span class="confirm-label">Организация:</span>
              <span class="confirm-value" id="confirmOrg"></span>
            </div>
            <div class="confirm-item">
              <span class="confirm-label">Статья:</span>
              <span class="confirm-value" id="confirmTitle"></span>
            </div>
          </div>

          <?php require __DIR__ . '/../includes/publication-editorial-notice.php'; ?>
          <label class="rd-form-agreement" style="margin-top:18px;cursor:pointer;">
            <input type="checkbox" id="agreePublish" aria-describedby="editionNotice" autocomplete="off">
            <span>Я&nbsp;подтверждаю публикацию и&nbsp;согласен с&nbsp;<a href="/polzovatelskoe-soglashenie/" target="_blank">условиями</a></span>
          </label>

          <div class="wizard-actions">
            <button type="button" class="rd-btn rd-btn-ghost wizard-back-btn" data-target="4">Вернуться к&nbsp;редактированию</button>
            <button type="button" class="rd-btn rd-btn-primary" id="publishBtn" disabled>Опубликовать в&nbsp;журнал</button>
          </div>
        </div>
      </div>
    </div>

    <!-- Шаг 6: Успех -->
    <div class="wizard-step" data-step="6">
      <div class="rd-form-card wizard-card-centered">
        <div class="success-content">
          <div class="success-icon">
            <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
              <polyline points="22 4 12 14.01 9 11.01"/>
            </svg>
          </div>
          <h2>Статья опубликована!</h2>
          <p>Ваш материал размещён в&nbsp;электронном педагогическом журнале</p>

          <div class="success-actions">
            <a href="#" class="rd-btn rd-btn-ghost" id="viewPublicationLink" target="_blank" rel="noopener">Посмотреть публикацию</a>
            <a href="#" class="rd-btn rd-btn-primary" id="getCertificateLink">
              Оформить свидетельство
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14m-6-6 6 6-6 6"/></svg>
            </a>
          </div>

          <div class="success-note">
            <p><?= documentTermsLabel('Свидетельство', $certificateOffer) ?>. Учёт документа при аттестации зависит от требований вашей комиссии.</p>
          </div>
        </div>
      </div>
    </div>

  </div>
</section>

<?php include __DIR__ . '/../includes/footer-redesign.php'; ?>
