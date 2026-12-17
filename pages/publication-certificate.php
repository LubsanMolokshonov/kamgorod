<?php
/**
 * Publication Certificate Page
 * Select template and pay for certificate
 * Design matching registration.php (diploma form)
 */

session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/Publication.php';
require_once __DIR__ . '/../classes/PublicationCertificate.php';
require_once __DIR__ . '/../classes/CertificatePreview.php';
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/group-pricing.php';

// Get publication ID from URL
$publicationId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

if (!$publicationId) {
    header('Location: /pages/submit-publication.php');
    exit;
}

$database = new Database($db);
$publicationObj = new Publication($db);
$certObj = new PublicationCertificate($db);

// Get publication
$publication = $publicationObj->getById($publicationId);

if (!$publication) {
    header('Location: /pages/submit-publication.php');
    exit;
}

// Кабинет или браузер, в котором отправлен материал.
if (!canAccessPurchaseResource($db, 'publication', (int)$publicationId, (int)$publication['user_id'])) {
    $switch = verifiedAccountId($db) !== null ? '&switch=1' : '';
    header('Location: /vhod/?return=' . rawurlencode('/sertifikat-publikacii/?id=' . (int)$publicationId) . $switch, true, 303);
    exit;
}

// Get existing certificate if any
$existingCert = $certObj->getByPublicationId($publicationId);
if ($publication['status'] !== 'published' && !in_array($existingCert['status'] ?? null, ['paid', 'ready'], true)) {
    header('Location: /opublikovat/?sent=' . $publicationId, true, 303);
    exit;
}
$certificatePrice = (float)($existingCert['price'] ?? PUBLICATION_CERTIFICATE_PRICE);

// Get publication tags for direction
$publicationTags = $publicationObj->getTags($publicationId);
$directionTag = '';
foreach ($publicationTags as $tag) {
    if ($tag['tag_type'] === 'direction') {
        $directionTag = $tag['name'];
        break;
    }
}

// Certificate templates - use static array since we have SVG files
$templates = [
    ['id' => 1, 'name' => 'Синий классический'],
    ['id' => 2, 'name' => 'Зелёный'],
    ['id' => 3, 'name' => 'Фиолетовый'],
    ['id' => 4, 'name' => 'Красный'],
    ['id' => 5, 'name' => 'Оранжевый'],
    ['id' => 6, 'name' => 'Бирюзовый']
];

// При возврате из письма важны данные именно этой работы. Гостю профиль не показываем.
if ($existingCert && (int)$existingCert['user_id'] !== (int)$publication['user_id']) {
    http_response_code(409);
    exit('Для проверки владельца свидетельства обратитесь в поддержку.');
}
$account = verifiedAccountId($db);
$userData = $account ? ($database->queryOne(
    'SELECT full_name,organization,city,profession FROM users WHERE id=?', [$account]
) ?: []) : [];
foreach (['full_name'=>'author_name','organization'=>'organization','city'=>'city','profession'=>'position'] as $field=>$saved) {
    $value = trim((string)($existingCert[$saved] ?? ''));
    if ($value !== '') $userData[$field] = $value;
}
$publication['author_name'] = $userData['full_name'] ?? '';
$selectedTemplate = (int)($existingCert['template_id'] ?? 1);
if (!in_array($selectedTemplate, array_column($templates, 'id'), true)) $selectedTemplate = 1;
$publicationDate = date('Y-m-d');
foreach ([$existingCert['publication_date'] ?? null, $publication['published_at'] ?? null, $publication['created_at'] ?? null] as $candidate) {
    $value = substr((string)$candidate, 0, 10);
    if (preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D', $value, $parts)
        && checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) {
        $publicationDate = $value;
        break;
    }
}

// A/B-тест: в варианте B свидетельство выдаётся только по подписке (не-подписчику).
require_once __DIR__ . '/../classes/SubscriptionService.php';
require_once __DIR__ . '/../classes/PricingMode.php';
$pmCertUserId       = $_SESSION['user_id'] ?? null;
$pmIsSubscriber     = $pmCertUserId ? (new SubscriptionService($db))->coversCertificates((int)$pmCertUserId) : false;
$pmSubscriptionOnly = PricingMode::isSubscriptionOnly() && !$pmIsSubscriber;

// Generate initial dynamic preview
$previewData = [
    'author_name'        => $userData['full_name'] ?? '',
    'organization'       => $userData['organization'] ?? '',
    'city'               => $userData['city'] ?? '',
    'position'           => $userData['profession'] ?? '',
    'publication_title'  => $publication['title'],
    'publication_type'   => $publication['type_name'] ?? '',
    'direction'          => $directionTag,
    'publication_date'   => $publicationDate,
    'certificate_number' => ''
];
$initialPreview = new CertificatePreview($selectedTemplate, $previewData);
$initialPreviewUri = $initialPreview->getDataUri();

$h06Preview = false;
if ($existingCert && !$pmIsSubscriber && !$pmSubscriptionOnly && ($_GET['utm_content'] ?? '') === 'pub_pay_1h') {
    require_once __DIR__ . '/../classes/EmailGrowthH06.php';
    $h06Preview = EmailGrowthH06::isPreviewVisit($db, $account, $publication, $existingCert, $_GET);
}

// Социальное доказательство для блока «поделитесь» на success-экране
$shareViews = (int)($publication['views_count'] ?? 0);

// Page metadata
$pageTitle = 'Оформление свидетельства о публикации | ' . SITE_NAME;
$pageDescription = 'Оформите свидетельство о публикации в электронном журнале';
$additionalCSS = [
    '/assets/css/form.css?v=' . filemtime(__DIR__ . '/../assets/css/form.css'),
    '/assets/css/share-publication.css?v=' . filemtime(__DIR__ . '/../assets/css/share-publication.css'),
];
$additionalJS = [
    '/assets/js/certificate-form.js?v=' . filemtime(__DIR__ . '/../assets/js/certificate-form.js'),
    '/assets/js/share-publication.js?v=' . filemtime(__DIR__ . '/../assets/js/share-publication.js'),
];
$noindex = true;

include __DIR__ . '/../includes/header.php';
?>

<div class="diploma-form-wrapper<?= $h06Preview ? ' h06-preview' : '' ?>">
    <div class="diploma-form-container">
        <?php if ($h06Preview): ?>
            <h1 class="diploma-form-title">Проверьте <span class="highlight-blue">свидетельство</span> перед оплатой</h1>
            <p class="h06-note">Публикация и просмотр образца бесплатны.
                Свидетельство можно оформить по желанию за <?= groupFormatMoney($certificatePrice) ?> ₽.
                <a href="#author_name">Исправить данные</a></p>
        <?php else: ?>
            <h1 class="diploma-form-title">Оформите <span class="highlight-blue">свидетельство</span> о публикации</h1>
        <?php endif; ?>

        <div class="diploma-form-content">
            <!-- Left side: Form -->
            <div class="diploma-form-left">
                <?php if ($existingCert && in_array($existingCert['status'], ['ready','paid'], true)): ?>
                    <div class="certificate-ready-card">
                        <h3>Свидетельство оформлено</h3>
                        <?php if ($publication['status'] !== 'published' && $existingCert['status'] !== 'ready'): ?>
                            <p>Публикация ещё не подтверждена. Обратитесь в поддержку. Повторно оплачивать не нужно.</p>
                        <?php elseif (canAccessPurchaseResource($db, 'publication_cert', (int)$existingCert['id'], (int)$publication['user_id'])): ?>
                            <a class="btn btn-submit" href="/ajax/download-certificate.php?id=<?= (int)$existingCert['id'] ?>">Скачать свидетельство</a>
                        <?php else: ?>
                            <a href="/vhod/?return=<?= rawurlencode('/sertifikat-publikacii/?id=' . (int)$publicationId) ?>" class="btn btn-submit">Войти для скачивания</a>
                        <?php endif; ?>
                        <?php if ($publication['status'] === 'published'): ?>
                            <div class="share-cta-block">
                                <div class="share-cta-title">Поделитесь своей публикацией с коллегами</div>
                                <?php if ($shareViews > 0): ?>
                                    <div class="share-cta-proof">Просмотры работы — <?= number_format($shareViews, 0, '', ' ') ?>.</div>
                                <?php endif; ?>
                                <?php $shareContext = 'certificate'; include __DIR__ . '/../includes/share-publication.php'; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <!-- Publication info card -->
                    <div class="publication-info-block">
                        <div class="pub-info-label">Ваша публикация:</div>
                        <div class="pub-info-title"><?php echo htmlspecialchars($publication['title']); ?></div>
                        <?php if ($h06Preview): ?>
                            <div class="pub-info-author">Проверьте ФИО и место работы. Если исправите данные в форме, образец обновится.</div>
                        <?php else: ?>
                            <div class="pub-info-author">Автор: <?php echo htmlspecialchars($publication['author_name'] ?? $userData['full_name'] ?? ''); ?></div>
                        <?php endif; ?>
                    </div>

                    <!-- Form Container -->
                    <form id="certificateForm" method="POST">
                        <input type="hidden" name="csrf_token" value="<?php echo generateCSRFToken(); ?>">
                        <input type="hidden" name="publication_id" value="<?php echo $publicationId; ?>">
                        <input type="hidden" name="template_id" id="selectedTemplateId" value="<?php echo $selectedTemplate; ?>">

                        <div class="form-section-title">Данные для свидетельства</div>

                        <div class="form-group">
                            <?php if ($h06Preview): ?><label for="author_name">ФИО автора</label><?php endif; ?>
                            <input type="text"
                                   class="form-control"
                                   id="author_name"
                                   name="author_name"
                                   maxlength="55"
                                   value="<?php echo htmlspecialchars($userData['full_name'] ?? ''); ?>"
                                   placeholder="ФИО автора"
                                   required>
                            <div class="error-message" style="display:none; color: #ef4444; font-size: 12px; margin-top: 4px;"></div>
                        </div>

                        <div class="form-group">
                            <?php if ($h06Preview): ?><label for="organization">Образовательное учреждение</label><?php endif; ?>
                            <input type="text"
                                   class="form-control"
                                   id="organization"
                                   name="organization" maxlength="255"
                                   value="<?php echo htmlspecialchars($userData['organization'] ?? ''); ?>"
                                   placeholder="Образовательное учреждение"
                                   required>
                            <div class="error-message" style="display:none; color: #ef4444; font-size: 12px; margin-top: 4px;"></div>
                        </div>

                        <div class="form-group">
                            <?php if ($h06Preview): ?><label for="city">Населённый пункт</label><?php endif; ?>
                            <input type="text"
                                   class="form-control"
                                   id="city"
                                   name="city" maxlength="255"
                                   value="<?php echo htmlspecialchars($userData['city'] ?? ''); ?>"
                                   placeholder="Населенный пункт">
                        </div>

                        <div class="form-group">
                            <?php if ($h06Preview): ?><label for="position">Должность</label><?php endif; ?>
                            <input type="text"
                                   class="form-control"
                                   id="position"
                                   name="position" maxlength="255"
                                   value="<?php echo htmlspecialchars($userData['profession'] ?? ''); ?>"
                                   placeholder="Должность">
                        </div>

                        <div class="form-group">
                            <label class="form-label-small" for="publication_date">Дата публикации:</label>
                            <input type="date"
                                   class="form-control"
                                   id="publication_date"
                                   name="publication_date"
                                   value="<?php echo $publicationDate; ?>"
                                   required>
                            <div class="error-message" style="display:none; color: #ef4444; font-size: 12px; margin-top: 4px;"></div>
                        </div>

                        <?php if ($pmSubscriptionOnly): ?>
                            <?php
                            $ctaHeading = 'Свидетельство — по подписке';
                            $ctaText    = 'Оформите подписку и получайте свидетельства о публикации и другие документы для портфолио без поштучной оплаты.';
                            $ctaButton  = 'Оформить подписку';
                            $ctaReturn  = $_SERVER['REQUEST_URI'] ?? '/pages/cabinet.php';
                            include __DIR__ . '/../includes/subscribe-cta.php';
                            ?>
                        <?php elseif ($pmIsSubscriber): ?>
                            <p class="form-hint">Свидетельство входит в вашу подписку. В корзине проверьте данные и подтвердите оформление.</p>
                            <button type="submit" class="btn btn-submit">Оформить по подписке</button>
                        <?php else: ?>
                            <div class="price-block">
                                <span class="price-label">Стоимость свидетельства:</span>
                                <span class="price-value"><?php echo groupFormatMoney($certificatePrice); ?> ₽</span>
                            </div>

                            <button type="submit" class="btn btn-submit">
                                <?= $h06Preview ? 'Сохранить и перейти в корзину' : 'Добавить в корзину' ?>
                            </button>

                            <p class="form-hint">
                                <?php if ($h06Preview): ?>
                                    При сохранении деньги не списываются. Проверьте сумму заказа в корзине.
                                <?php else: ?>
                                    Свидетельство будет доступно для скачивания в личном кабинете после оформления
                                <?php endif; ?>
                            </p>
                        <?php endif; ?>
                    </form>
                <?php endif; ?>
            </div>

            <!-- Right side: Certificate Preview -->
            <div class="diploma-form-right">
                <div class="diploma-preview-container">
                    <!-- Main Preview -->
                    <div class="diploma-preview-main">
                        <img id="diplomaPreview"
                             src="<?php echo $initialPreviewUri; ?>"
                             alt="Предпросмотр свидетельства">
                        <?php if ($h06Preview) EmailGrowthExperiment::event($db, 6, $account, 'shown', $publicationId); ?>
                    </div>

                    <!-- Template Gallery - Vertical on the right -->
                    <div class="diploma-gallery">
                        <?php foreach ($templates as $index => $template):
                            $thumbFile = '/assets/images/diplomas/templates/backgrounds/template-' . $template['id'] . '.svg';
                        ?>
                            <div class="diploma-gallery-item <?php echo $template['id'] === $selectedTemplate ? 'active' : ''; ?>"
                                 data-template-id="<?php echo $template['id']; ?>">
                                <img src="<?php echo $thumbFile; ?>"
                                     alt="<?php echo htmlspecialchars($template['name']); ?>">
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Pass publication data to JS for dynamic preview -->
<script>
    window.certificateData = {
        publicationTitle: <?php echo json_encode($publication['title']); ?>,
        publicationType: <?php echo json_encode($publication['type_name'] ?? ''); ?>,
        direction: <?php echo json_encode($directionTag); ?>
    };
</script>

<!-- Loading Overlay -->
<div class="loading-overlay" id="loadingOverlay">
    <div class="spinner"></div>
</div>

<style>
.h06-preview .h06-note {
    margin: 0 auto 18px;
    max-width: 640px;
    text-align: center;
    line-height: 1.5;
    color: #374151;
}
.h06-preview .form-group label {
    display: block;
    margin-bottom: 5px;
    font-size: 14px;
}
.h06-preview #author_name { scroll-margin-top: 120px; }
.h06-preview .price-block { flex-wrap: wrap; gap: 4px 12px; }
.h06-preview .price-value { white-space: nowrap; }
.h06-preview .form-hint { color: #4b5563; }
.h06-preview .h06-note a { color: #0056a6; text-decoration: underline; white-space: nowrap; }
@media (max-width: 1200px) {
    .h06-preview .diploma-form-right { order: -1; min-width: 0; }
    .h06-preview .diploma-preview-main { width: 100%; box-sizing: border-box; }
    .h06-preview .diploma-preview-main img { max-height: 550px !important; }
}

/* Publication Certificate specific styles */
.publication-info-block {
    background: #f0f9ff;
    border-radius: 10px;
    padding: 16px 18px;
    margin-bottom: 24px;
    border-left: 4px solid #0065B1;
}

.pub-info-label {
    font-size: 12px;
    color: #6b7280;
    margin-bottom: 6px;
}

.pub-info-title {
    font-size: 16px;
    font-weight: 600;
    color: #1f2937;
    margin-bottom: 4px;
    line-height: 1.4;
}

.pub-info-author {
    font-size: 13px;
    color: #4b5563;
}

.form-section-title {
    font-size: 15px;
    font-weight: 600;
    color: #1f2937;
    margin-bottom: 16px;
    padding-bottom: 10px;
    border-bottom: 1px solid #e5e7eb;
}

.price-block {
    display: flex;
    justify-content: space-between;
    align-items: center;
    background: #f0fdf4;
    border-radius: 10px;
    padding: 16px 18px;
    margin: 20px 0;
    border: 1px solid #bbf7d0;
}

.price-label {
    font-size: 14px;
    color: #374151;
    font-weight: 500;
}

.price-value {
    font-size: 24px;
    font-weight: 700;
    color: #059669;
}

.form-hint {
    text-align: center;
    font-size: 12px;
    color: #9ca3af;
    margin-top: 16px;
    line-height: 1.5;
}

/* Certificate ready/pending cards */
.certificate-ready-card,
.certificate-pending-card {
    text-align: center;
    padding: 40px 20px;
}

.certificate-ready-card .success-icon,
.certificate-pending-card .pending-icon {
    margin-bottom: 20px;
}

.certificate-ready-card h3,
.certificate-pending-card h3 {
    font-size: 20px;
    color: #1f2937;
    margin-bottom: 10px;
}

.certificate-ready-card p,
.certificate-pending-card p {
    color: #6b7280;
    margin-bottom: 24px;
}

.certificate-pending-card .spinner {
    width: 48px;
    height: 48px;
    border: 4px solid #e5e7eb;
    border-top-color: #0065B1;
    border-radius: 50%;
    animation: spin 0.8s linear infinite;
    margin: 0 auto;
}
</style>

<!-- E-commerce: Detail (просмотр товара — свидетельство о публикации) -->
<script>
window.dataLayer = window.dataLayer || [];
window.dataLayer.push({
    "ecommerce": {
        "currencyCode": "RUB",
        "detail": {
            "products": [{
                "id": "pub-<?php echo $publicationId; ?>",
                "name": <?php echo json_encode($publication['title'], JSON_HEX_TAG | JSON_UNESCAPED_UNICODE); ?>,
                "price": <?php echo $pmIsSubscriber ? 0 : $certificatePrice; ?>,
                "brand": "Педпортал",
                "category": "Публикации"
            }]
        }
    }
});
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
