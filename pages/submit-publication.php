<?php
/**
 * Submit Publication Page (redesigned)
 * /opublikovat/
 */

session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/Publication.php';
require_once __DIR__ . '/../classes/PublicationType.php';
require_once __DIR__ . '/../classes/PublicationTag.php';
require_once __DIR__ . '/../includes/session.php';

$accountId = verifiedAccountId($db);
$rdActivePage = 'zhurnal';
$additionalCSS = [
    '/assets/css/competition-detail.css',
    '/assets/css/journal-redesign.css',
];

if (isset($_GET['sent'])) {
    $publicationId = filter_var($_GET['sent'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $publication = $publicationId ? (new Publication($db))->getById($publicationId) : null;
    header('Cache-Control: private, no-store');
    header('Referrer-Policy: same-origin');
    if (!$publication) {
        header('Location: /opublikovat/', true, 303);
        exit;
    }
    if (!canAccessPurchaseResource($db, 'publication', $publicationId, (int)$publication['user_id'])) {
        if ($accountId !== null) {
            http_response_code(403);
            $pageTitle = 'Доступ к публикации | ' . PUBLIC_SITE_NAME;
            $noindex = true;
            include __DIR__ . '/../includes/header-redesign.php';
            ?>
            <section class="rd-section"><div class="rd-wrap">
              <h1>Проверьте, в какой кабинет вы вошли</h1>
              <p>Выйдите из текущего кабинета и войдите по почте, которую указали при отправке материала.</p>
              <a class="rd-btn rd-btn-primary" href="/kabinet/">Открыть кабинет</a>
            </div></section>
            <?php
            include __DIR__ . '/../includes/footer-redesign.php';
            return;
        }
        header('Location: /vhod/?return=' . rawurlencode('/opublikovat/?sent=' . $publicationId), true, 303);
        exit;
    }

    $pageTitle = 'Статус публикации | ' . PUBLIC_SITE_NAME;
    $noindex = true;
    $published = $publication['status'] === 'published';
    $rejected = $publication['status'] === 'rejected';
    $heading = match ($publication['status']) {
        'published' => 'Материал опубликован',
        'rejected' => 'Материал не прошёл проверку',
        'draft' => 'Материал сохранён как черновик',
        default => 'Материал на проверке',
    };
    include __DIR__ . '/../includes/header-redesign.php';
    ?>
    <section class="rd-section">
      <div class="rd-wrap">
        <div class="rd-form-card rd-submission-result">
          <div class="rd-form-card-head">
            <h1><?= $heading ?></h1>
            <p><?= htmlspecialchars($publication['title'], ENT_QUOTES, 'UTF-8') ?></p>
          </div>
          <?php if ($published): ?>
            <p>Материал бесплатно размещён в журнале. Свидетельство можно оформить отдельно по желанию.</p>
            <div class="rd-submission-actions">
              <a class="rd-btn rd-btn-primary" href="/sertifikat-publikacii/?id=<?= $publicationId ?>">Свидетельство о публикации</a>
              <a class="rd-btn rd-btn-ghost" href="/publikaciya/<?= rawurlencode($publication['slug']) ?>/" target="_blank" rel="noopener">Открыть публикацию в новой вкладке</a>
            </div>
          <?php else: ?>
            <?php if ($rejected): ?>
              <?php if (!empty($publication['moderation_comment'])): ?>
                <p><?= htmlspecialchars($publication['moderation_comment'], ENT_QUOTES, 'UTF-8') ?></p>
              <?php endif; ?>
              <p>С требованиями к материалу можно ознакомиться <a href="/publikaciya-dlya-pedagogov/#pravila">в правилах журнала</a>.</p>
            <?php elseif ($publication['status'] === 'pending'): ?>
              <p>После успешной проверки материал бесплатно появится в журнале.</p>
            <?php endif; ?>
            <div class="rd-submission-actions">
              <a class="rd-btn rd-btn-primary" href="/kabinet/">Перейти в личный кабинет</a>
              <a class="rd-btn rd-btn-ghost" href="<?= $rejected ? '/opublikovat/' : '/zhurnal/' ?>"><?= $rejected ? 'Отправить другой материал' : 'Перейти в журнал' ?></a>
            </div>
            <?php if ($accountId === null): ?>
              <p>Для входа в кабинет используйте почту, которую указали при отправке.</p>
            <?php endif; ?>
          <?php endif; ?>
        </div>
      </div>
    </section>
    <?php
    include __DIR__ . '/../includes/footer-redesign.php';
    return;
}

$typeObj = new PublicationType($db);
$types = $typeObj->getAll();

$tagObj = new PublicationTag($db);
$directions = $tagObj->getDirections();
$subjects = $tagObj->getSubjects();

$userData = [];
if ($accountId !== null) {
    $userStmt = $db->prepare("SELECT * FROM users WHERE id = ?");
    $userStmt->execute([$accountId]);
    $userData = $userStmt->fetch(PDO::FETCH_ASSOC) ?: [];
}

require_once __DIR__ . '/../includes/document-terms.php';
$totalPublications = (new Publication($db))->countPublished();
$certificateOffer = currentDocumentOffer($db, (float)PUBLICATION_CERTIFICATE_PRICE);

$pageTitle = 'Бесплатная публикация в педагогическом журнале | ' . PUBLIC_SITE_NAME;
$pageDescription = 'Опубликуйте статью бесплатно в электронном педагогическом журнале — материал разместят после проверки, свидетельство о публикации оформляется отдельно.';

$additionalJS = ['/assets/js/publication-form.js'];

include __DIR__ . '/../includes/header-redesign.php';
?>

<!-- HERO -->
<section class="rd-hero-catalog" style="padding-bottom:32px;">
  <div class="rd-wrap">

  </div>
  <div class="rd-wrap" style="margin-top:24px;text-align:center;">
    <div class="rd-pill-row reveal-stagger" style="justify-content:center;">
      <span class="rd-pill"><span class="dot"></span>Работ в журнале — <?= number_format($totalPublications, 0, ',', ' ') ?></span>
      <span class="rd-pill indigo"><?= documentTermsLabel('Свидетельство', $certificateOffer) ?></span>
      <span class="rd-pill">После проверки материала</span>
    </div>
    <h1 class="rd-hero-title rd-hero-title-sm reveal" style="max-width:880px;margin:0 auto;">Опубликуйте материал в <span class="accent">педагогическом журнале</span></h1>
    <p class="rd-hero-sub reveal" style="max-width:720px;margin:14px auto 0;">Загрузите свою работу. После успешной проверки она бесплатно появится в журнале. Свидетельство можно оформить отдельно.</p>
  </div>
</section>

<section class="rd-section" style="padding-top:0;">
  <div class="rd-wrap">

    <!-- Generator promo -->
    <a href="/generator-statej/" class="rd-gen-promo">
      <div class="ic">
        <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M13 2L3 14h9l-1 8 10-12h-9l1-8z"/></svg>
      </div>
      <div class="body">
        <div class="badge">Новое · ИИ‑генератор</div>
        <h2>Нет готовой статьи?</h2>
        <p>ИИ подготовит черновик по вашей теме. Проверьте его и дополните своими примерами.</p>
      </div>
      <div class="arrow">Сгенерировать →</div>
    </a>

    <div class="rd-submit-layout">
      <!-- LEFT: Form -->
      <div>
        <div class="rd-form-card">
          <div class="rd-form-card-head">
            <h2>Загрузите публикацию</h2>
            <p>Заполните форму и&nbsp;прикрепите файл с&nbsp;материалом</p>
          </div>

          <form id="publicationForm" method="post" action="/ajax/save-publication.php" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?php echo generateCSRFToken(); ?>">

            <!-- Author -->
            <div class="rd-form-section">
              <h3 class="rd-form-section-title"><span class="n">1</span>Информация об&nbsp;авторе</h3>

              <div class="rd-form-row">
                <div class="rd-form-group">
                  <label for="email">Email <span class="required">*</span></label>
                  <input type="email" class="form-control" id="email" name="email"
                         value="<?php echo htmlspecialchars($userData['email'] ?? ''); ?>"
                         placeholder="example@mail.ru" required <?= $accountId !== null ? 'readonly' : '' ?>>
                  <div class="error-message"></div>
                </div>
                <div class="rd-form-group">
                  <label for="author_name">ФИО автора <span class="required">*</span></label>
                  <input type="text" class="form-control" id="author_name" name="author_name" maxlength="55"
                         value="<?php echo htmlspecialchars($userData['full_name'] ?? ''); ?>"
                         placeholder="Иванова Мария Владимировна" required>
                  <div class="error-message"></div>
                </div>
              </div>

              <div class="rd-form-row">
                <div class="rd-form-group">
                  <label for="organization">Образовательное учреждение <span class="required">*</span></label>
                  <input type="text" class="form-control" id="organization" name="organization" maxlength="255"
                         value="<?php echo htmlspecialchars($userData['organization'] ?? ''); ?>"
                         placeholder="МБОУ СОШ №1 г. Москва" required>
                  <div class="error-message"></div>
                </div>
                <div class="rd-form-group">
                  <label for="position">Должность</label>
                  <input type="text" class="form-control" id="position" name="position" maxlength="100"
                         value="<?php echo htmlspecialchars($userData['profession'] ?? ''); ?>"
                         placeholder="Учитель начальных классов">
                  <div class="error-message"></div>
                </div>
              </div>

              <div class="rd-form-row">
                <div class="rd-form-group">
                  <label for="phone">Телефон <span class="required">*</span></label>
                  <input type="tel" class="form-control" id="phone" name="phone"
                         value="<?php echo htmlspecialchars($userData['phone'] ?? ''); ?>"
                         placeholder="+7 (___) ___-__-__" required>
                  <div class="error-message"></div>
                </div>
              </div>
            </div>

            <!-- File upload -->
            <div class="rd-form-section">
              <h3 class="rd-form-section-title"><span class="n">2</span>Материал</h3>

              <div class="rd-form-group">
                <label for="publication_file">Файл публикации <span class="required" aria-hidden="true">*</span></label>
                <div class="rd-file-upload" id="fileUploadArea">
                  <input type="file" id="publication_file" name="publication_file"
                         accept=".pdf,.doc,.docx" class="file-input" aria-describedby="publication_file_hint publication_file_error" required>
                  <div class="file-upload-content">
                    <div class="upload-icon">
                      <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6">
                        <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
                        <polyline points="17 8 12 3 7 8"></polyline>
                        <line x1="12" y1="3" x2="12" y2="15"></line>
                      </svg>
                    </div>
                    <p class="upload-text">
                      <strong>Перетащите файл сюда</strong> или <span class="upload-link">выберите на&nbsp;компьютере</span>
                    </p>
                  </div>
                  <div class="file-preview" style="display:none;">
                    <div class="file-icon">
                      <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                        <polyline points="14 2 14 8 20 8"></polyline>
                      </svg>
                    </div>
                    <div class="file-info">
                      <span class="file-name"></span>
                      <span class="file-size"></span>
                    </div>
                    <button type="button" class="file-remove" aria-label="Удалить выбранный файл">
                      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
                    </button>
                  </div>
                </div>
                <p class="publication-file-hint" id="publication_file_hint">PDF, DOC или DOCX до&nbsp;10&nbsp;МБ.</p>
                <div class="error-message" id="publication_file_error" aria-live="polite"></div>
                <div id="analysisIndicatorContainer" aria-live="polite"></div>
              </div>
            </div>

            <!-- Publication info -->
            <div class="rd-form-section" id="publicationInfoSection">
              <h3 class="rd-form-section-title"><span class="n">3</span>О&nbsp;публикации</h3>

              <div class="rd-form-group">
                <label for="title">Название публикации <span class="required">*</span></label>
                <input type="text" class="form-control" id="title" name="title" maxlength="500"
                       placeholder="Современные методы развития речи у дошкольников" required>
                <div class="error-message"></div>
              </div>

              <div class="rd-form-group">
                <label for="annotation">Краткое описание <span class="required">*</span></label>
                <textarea class="form-control" id="annotation" name="annotation" rows="3" maxlength="500"
                          placeholder="Краткое описание вашего материала (до 500 символов)" required></textarea>
                <div class="char-counter"><span id="annotationCount">0</span>/500</div>
                <div class="error-message"></div>
              </div>

              <div class="rd-form-row">
                <div class="rd-form-group">
                  <label for="publication_type">Тип публикации <span class="required">*</span></label>
                  <select class="form-control" id="publication_type" name="publication_type_id" required>
                    <option value="">Выберите тип</option>
                    <?php foreach ($types as $type): ?>
                      <option value="<?php echo $type['id']; ?>"<?= $type['slug'] === 'article' ? ' data-article="1"' : '' ?>><?php echo htmlspecialchars($type['name']); ?></option>
                    <?php endforeach; ?>
                  </select>
                  <div class="error-message"></div>
                </div>
                <div class="rd-form-group"></div>
              </div>

              <div class="rd-form-group">
                <label>Направление <span class="required">*</span></label>
                <div class="rd-tag-selector" id="directionsSelector">
                  <?php foreach ($directions as $tag): ?>
                    <label class="rd-tag-chk">
                      <input type="checkbox" name="tag_ids[]" value="<?php echo $tag['id']; ?>">
                      <span class="tag-label"><?php echo htmlspecialchars($tag['name']); ?></span>
                    </label>
                  <?php endforeach; ?>
                </div>
                <div class="error-message"></div>
              </div>

              <div class="rd-form-group">
                <label>Предмет <span class="hint-text">(необязательно)</span></label>
                <div class="rd-tag-selector" id="subjectsSelector">
                  <?php foreach ($subjects as $tag): ?>
                    <label class="rd-tag-chk">
                      <input type="checkbox" name="tag_ids[]" value="<?php echo $tag['id']; ?>">
                      <span class="tag-label"><?php echo htmlspecialchars($tag['name']); ?></span>
                    </label>
                  <?php endforeach; ?>
                </div>
              </div>
            </div>

            <div id="articleNoticeBlock" hidden>
              <?php require __DIR__ . '/../includes/publication-editorial-notice.php'; ?>
            </div>

            <!-- Agreement -->
            <div class="rd-form-agreement">
              <input type="checkbox" name="agreement" id="agreement" required autocomplete="off">
              <label for="agreement">
                Я подтверждаю, что являюсь автором материала, принимаю условия
                <a href="/polzovatelskoe-soglashenie/" target="_blank">Пользовательского соглашения</a>,
                <a href="/oferta-meropriyatiya/" target="_blank">Договора‑оферты</a>
                и&nbsp;даю согласие на&nbsp;<a href="/politika-konfidencialnosti/" target="_blank">обработку персональных данных</a>
              </label>
            </div>

            <!-- Submit -->
            <div class="rd-form-submit">
              <button type="submit" class="rd-btn rd-btn-primary" id="submitBtn">
                <span class="btn-text">Отправить на&nbsp;проверку</span>
                <span class="btn-loader" style="display:none;">
                  <span class="spinner-small"></span>
                  Загрузка...
                </span>
              </button>
              <p class="submit-hint"><?= publicationTerms($certificateOffer) ?></p>
              <p id="publicationSubmitError" class="publication-submit-error" role="alert"></p>
            </div>
          </form>
        </div>
      </div>

      <!-- RIGHT: Info -->
      <aside class="rd-side-info">
        <!-- Mockup журнала -->
        <div class="rd-journal-mockup">
          <div class="head">
            <div class="dots"><span></span><span></span><span></span></div>
            <div class="title">Педагогический журнал</div>
          </div>
          <div class="body">
            <div>
              <span class="article-badge">Новая публикация</span>
              <div class="ttl-line"></div>
              <div class="ttl-line short"></div>
              <div class="meta-line"><span></span><span></span></div>
              <div class="text-line"></div>
              <div class="text-line"></div>
              <div class="text-line medium"></div>
            </div>
            <div>
              <div class="side-item"></div>
              <div class="side-item"></div>
              <div class="side-item"></div>
            </div>
          </div>
        </div>

        <!-- Benefits -->
        <div class="rd-side-benefits">
          <h3>Почему стоит опубликоваться?</h3>
          <ul>
            <li><span class="ic"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"></polyline></svg></span><span>Свидетельство для портфолио</span></li>
            <li><span class="ic"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"></polyline></svg></span><span>Публикация в&nbsp;СМИ (Эл.&nbsp;№ФС&nbsp;77‑74524)</span></li>
            <li><span class="ic"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"></polyline></svg></span><span>Доступ коллегам по&nbsp;всей России</span></li>
            <li><span class="ic"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"></polyline></svg></span><span>Ссылка на опубликованную работу</span></li>
          </ul>
        </div>

        <!-- FAQ mini -->
        <div class="rd-side-faq">
          <h3>Частые вопросы</h3>
          <details>
            <summary>Как отправить статью на публикацию?</summary>
            <p>Заполните форму слева: укажите данные автора, прикрепите файл статьи (PDF, DOC или DOCX) и отправьте — материал сразу уйдёт на модерацию, регистрация на сайте не обязательна.</p>
          </details>
          <details>
            <summary>Какие материалы можно публиковать?</summary>
            <p>Методические разработки, статьи, исследования, программы, презентации, мастер‑классы и&nbsp;другие авторские педагогические материалы.</p>
          </details>
          <details>
            <summary>Как быстро появится в&nbsp;журнале?</summary>
            <p>После успешной автоматической или ручной проверки публикация появится в&nbsp;каталоге журнала. Точный срок зависит от проверки материала.</p>
          </details>
          <details>
            <summary>Какие форматы файлов?</summary>
            <p>PDF, DOC и&nbsp;DOCX размером до&nbsp;10&nbsp;МБ.</p>
          </details>
          <details>
            <summary>Сколько стоит свидетельство о публикации статьи?</summary>
            <p><?= publicationTerms($certificateOffer) ?> Оформить документ можно после публикации. Учёт документа при аттестации зависит от требований вашей комиссии.</p>
          </details>
        </div>
      </aside>
    </div>
  </div>
</section>

<?php include __DIR__ . '/../includes/footer-redesign.php'; ?>
