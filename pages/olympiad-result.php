<?php
/**
 * Olympiad Result Page
 * Shows the result after completing the olympiad quiz
 * Celebratory design with placement, score, and CTA buttons
 */

session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/Olympiad.php';
require_once __DIR__ . '/../classes/OlympiadQuiz.php';
require_once __DIR__ . '/../classes/OlympiadResultH03.php';
require_once __DIR__ . '/../includes/session.php';

// Get result ID from URL
$resultId = intval($_GET['result_id'] ?? 0);

if (!$resultId) {
    header('Location: /olimpiady');
    exit;
}

// Load result with olympiad and user info
$quizObj = new OlympiadQuiz($db);
$result = $quizObj->getResultById($resultId);

if (!$result || !canAccessPurchaseResource($db, 'olympiad_result', $resultId, (int)$result['user_id'])) {
    header('Location: /olimpiady');
    exit;
}

$resultOwnerId = (int)$result['user_id'];
$placement = in_array($result['placement'], ['1', '2', '3'], true) ? $result['placement'] : null;
$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($requestMethod === 'POST' && isset($_POST['h03_event'])) {
    if ($placement) {
        OlympiadResultH03::track($db, $resultOwnerId, $resultId, $_POST);
    }
    http_response_code(204);
    exit;
}

$resultRegistration = $placement ? OlympiadResultH03::registration($db, $resultOwnerId, $resultId) : null;
$diplomaPaid = in_array($resultRegistration['status'] ?? null, ['paid', 'diploma_ready'], true);
$h03Variant = null;
if ($placement && !$resultRegistration && $requestMethod === 'GET'
    && !str_contains($_SERVER['HTTP_SEC_PURPOSE'] ?? $_SERVER['HTTP_PURPOSE'] ?? '', 'prefetch')) {
    $h03Variant = OlympiadResultH03::variant($db, $resultOwnerId, $resultId, true);
}
$h03B = $h03Variant === 'B';

// Гость видит только сведения, которые ввёл в этой заявке.
if (verifiedAccountId($db) === null) {
    $submitted = $_SESSION['guest_result_details'][$resultId] ?? [];
    foreach (['full_name', 'email', 'organization', 'city'] as $key) $result[$key] = $submitted[$key] ?? '';
}

// Extract result data
$score = intval($result['score']);
$totalQuestions = intval($result['total_questions']);
$olympiadTitle = $result['olympiad_title'];
$olympiadSlug = $result['olympiad_slug'];
$olympiadId = $result['olympiad_id'];
$fullName = $result['full_name'];
$diplomaPrice = $result['diploma_price'] ?? OLYMPIAD_DIPLOMA_PRICE;

// A/B-тест: в варианте B диплом олимпиады оформляется только по подписке (не-подписчику).
require_once __DIR__ . '/../classes/SubscriptionService.php';
require_once __DIR__ . '/../classes/PricingMode.php';
require_once __DIR__ . '/../includes/olympiad-terms.php';
$pmOlympUserId      = $_SESSION['user_id'] ?? null;
$pmIsSubscriber     = $pmOlympUserId ? (new SubscriptionService($db))->coversCertificates((int)$pmOlympUserId) : false;
$pmSubscriptionOnly = PricingMode::isSubscriptionOnly() && !$pmIsSubscriber;
$diplomaCartLabel = olympiadDiplomaCta((float)$diplomaPrice, $pmIsSubscriber, $pmSubscriptionOnly, true);
$diplomaCtaLabel = olympiadDiplomaCta((float)$diplomaPrice, $pmIsSubscriber, $pmSubscriptionOnly);

// Кросс-сейл «2+1»: родственные олимпиады (та же аудитория/предмет).
// Показываем только тем, кто заработал диплом (есть мотивация добрать до 3).
$relatedOlympiads = [];
$showResultPromo = !$pmIsSubscriber && !$pmSubscriptionOnly;
if ($placement && ($h03B || $showResultPromo)) {
    $relatedOlympiads = (new Olympiad($db))->getRelatedOlympiads((int)$olympiadId, 3);
}

// Determine display data based on placement
$placementData = [
    '1' => [
        'medal' => '<svg width="80" height="80" viewBox="0 0 80 80" fill="none" xmlns="http://www.w3.org/2000/svg"><circle cx="40" cy="40" r="36" fill="url(#goldGrad)" stroke="#DAA520" stroke-width="3"/><circle cx="40" cy="40" r="28" fill="url(#goldGrad2)" stroke="#B8860B" stroke-width="1.5"/><text x="40" y="48" text-anchor="middle" fill="#7B5B00" font-size="28" font-weight="bold">1</text><defs><linearGradient id="goldGrad" x1="4" y1="4" x2="76" y2="76"><stop stop-color="#FFD700"/><stop offset="1" stop-color="#FFA500"/></linearGradient><linearGradient id="goldGrad2" x1="12" y1="12" x2="68" y2="68"><stop stop-color="#FFEC8B"/><stop offset="1" stop-color="#FFD700"/></linearGradient></defs></svg>',
        'title' => 'Поздравляем! 1 место!',
        'subtitle' => 'Превосходный результат! Вы показали отличные знания.',
        'color' => '#FFD700',
        'bg' => 'linear-gradient(135deg, #FFF9E6 0%, #FFF3CC 100%)',
        'border' => '#FFD700',
        'showConfetti' => true,
    ],
    '2' => [
        'medal' => '<svg width="80" height="80" viewBox="0 0 80 80" fill="none" xmlns="http://www.w3.org/2000/svg"><circle cx="40" cy="40" r="36" fill="url(#silverGrad)" stroke="#A9A9A9" stroke-width="3"/><circle cx="40" cy="40" r="28" fill="url(#silverGrad2)" stroke="#808080" stroke-width="1.5"/><text x="40" y="48" text-anchor="middle" fill="#555" font-size="28" font-weight="bold">2</text><defs><linearGradient id="silverGrad" x1="4" y1="4" x2="76" y2="76"><stop stop-color="#E8E8E8"/><stop offset="1" stop-color="#C0C0C0"/></linearGradient><linearGradient id="silverGrad2" x1="12" y1="12" x2="68" y2="68"><stop stop-color="#F5F5F5"/><stop offset="1" stop-color="#D3D3D3"/></linearGradient></defs></svg>',
        'title' => 'Отличный результат! 2 место!',
        'subtitle' => 'Вы показали высокий уровень знаний.',
        'color' => '#A9A9A9',
        'bg' => 'linear-gradient(135deg, #F8F8F8 0%, #EFEFEF 100%)',
        'border' => '#C0C0C0',
        'showConfetti' => true,
    ],
    '3' => [
        'medal' => '<svg width="80" height="80" viewBox="0 0 80 80" fill="none" xmlns="http://www.w3.org/2000/svg"><circle cx="40" cy="40" r="36" fill="url(#bronzeGrad)" stroke="#CD7F32" stroke-width="3"/><circle cx="40" cy="40" r="28" fill="url(#bronzeGrad2)" stroke="#8B5A2B" stroke-width="1.5"/><text x="40" y="48" text-anchor="middle" fill="#5C3A1E" font-size="28" font-weight="bold">3</text><defs><linearGradient id="bronzeGrad" x1="4" y1="4" x2="76" y2="76"><stop stop-color="#DEB887"/><stop offset="1" stop-color="#CD7F32"/></linearGradient><linearGradient id="bronzeGrad2" x1="12" y1="12" x2="68" y2="68"><stop stop-color="#F5DEB3"/><stop offset="1" stop-color="#DEB887"/></linearGradient></defs></svg>',
        'title' => 'Хороший результат! 3 место!',
        'subtitle' => 'Вы хорошо справились с заданиями.',
        'color' => '#CD7F32',
        'bg' => 'linear-gradient(135deg, #FFF8F0 0%, #FAEBD7 100%)',
        'border' => '#CD7F32',
        'showConfetti' => true,
    ],
];

$noPlaceData = [
    'medal' => '<svg width="80" height="80" viewBox="0 0 80 80" fill="none" xmlns="http://www.w3.org/2000/svg"><circle cx="40" cy="40" r="36" fill="#F0F4FF" stroke="#CBD5E1" stroke-width="3"/><circle cx="40" cy="40" r="28" fill="#F8FAFF" stroke="#E2E8F0" stroke-width="1.5"/><path d="M32 48L40 28L48 48" stroke="#94A3B8" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/><line x1="34" y1="42" x2="46" y2="42" stroke="#94A3B8" stroke-width="2.5" stroke-linecap="round"/></svg>',
    'title' => 'Попробуйте ещё раз!',
    'subtitle' => 'Для получения диплома необходимо набрать минимум 7 баллов.',
    'color' => '#94A3B8',
    'bg' => 'linear-gradient(135deg, #F8FAFC 0%, #F0F4FF 100%)',
    'border' => '#CBD5E1',
    'showConfetti' => false,
];

$display = $placement ? $placementData[$placement] : $noPlaceData;

// Quick-checkout: подтягиваем prefill из результата (email/fio/organization/city)
$prefillEmail = $result['email'] ?? '';
$prefillFio = $result['full_name'] ?? '';
$prefillOrg = $result['organization'] ?? '';
$prefillCity = $result['city'] ?? '';
// Полный набор данных собирается на этапе регистрации (форма /olimpiada-test/).
// Если в профиле не хватает organization или city (легаси-пользователи) —
// fallback на полную форму /olimpiada-diplom/{result_id}.
$canQuickCheckout = $placement
    && !$h03B && !$diplomaPaid && !$pmSubscriptionOnly
    && !empty($prefillEmail)
    && !empty($prefillFio)
    && !empty($prefillOrg)
    && !empty($prefillCity);

// Дефолтный шаблон диплома (первый активный для участника).
$defaultTemplate = null;
if ($canQuickCheckout) {
    $tplStmt = $db->prepare(
        "SELECT id, name, thumbnail_image FROM diploma_templates
          WHERE is_active = 1 AND type = 'participant'
          ORDER BY display_order ASC, id ASC
          LIMIT 1"
    );
    $tplStmt->execute();
    $defaultTemplate = $tplStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!$defaultTemplate) {
        $canQuickCheckout = false;
    }
}

$csrfToken = generateCSRFToken();

// Page metadata
$pageTitle = 'Результат олимпиады — ' . htmlspecialchars($olympiadTitle) . ' | ' . PUBLIC_SITE_NAME;
$pageDescription = 'Результат олимпиады «' . htmlspecialchars($olympiadTitle) . '». Оформите диплом с указанием места.';
$noindex = true;

include __DIR__ . '/../includes/header.php';
?>

<style>
/* ============================================
   Olympiad Result Page Styles
   ============================================ */

.olympiad-result-page {
    background: #F5F7FA;
    min-height: 100vh;
    padding: 40px 0 80px;
}

.olympiad-result-container {
    max-width: 680px;
    margin: 0 auto;
    padding: 0 20px;
}

/* ---------- Congratulations Card ---------- */
.olympiad-result-card {
    background: #fff;
    border-radius: 32px;
    padding: 48px 40px;
    box-shadow: 0 8px 40px rgba(0, 0, 0, 0.08);
    text-align: center;
    position: relative;
    overflow: hidden;
}

.olympiad-result-card::before {
    content: '';
    position: absolute;
    top: 0;
    left: 0;
    right: 0;
    height: 6px;
    background: <?php echo $display['color']; ?>;
    border-radius: 32px 32px 0 0;
}

/* ---------- Medal ---------- */
.olympiad-result-medal {
    margin-bottom: 24px;
    display: inline-block;
    animation: medalBounce 0.8s ease-out;
}

@keyframes medalBounce {
    0% { transform: scale(0) rotate(-20deg); opacity: 0; }
    50% { transform: scale(1.15) rotate(5deg); opacity: 1; }
    70% { transform: scale(0.95) rotate(-2deg); }
    100% { transform: scale(1) rotate(0deg); }
}

/* ---------- Title & Subtitle ---------- */
.olympiad-result-title {
    font-size: 28px;
    font-weight: 800;
    color: #2C3E50;
    margin: 0 0 10px;
    line-height: 1.3;
}

.olympiad-result-subtitle {
    font-size: 16px;
    color: #7F8C9B;
    margin: 0 0 32px;
    line-height: 1.5;
}

/* ---------- Score Display ---------- */
.olympiad-score-display {
    background: <?php echo $display['bg']; ?>;
    border: 2px solid <?php echo $display['border']; ?>;
    border-radius: 20px;
    padding: 28px 32px;
    margin-bottom: 32px;
    display: inline-block;
    min-width: 280px;
}

.olympiad-score-label {
    font-size: 14px;
    color: #7F8C9B;
    text-transform: uppercase;
    letter-spacing: 1px;
    font-weight: 600;
    margin: 0 0 8px;
}

.olympiad-score-value {
    font-size: 48px;
    font-weight: 800;
    color: #2C3E50;
    line-height: 1;
    margin: 0 0 4px;
}

.olympiad-score-value span {
    font-size: 24px;
    font-weight: 600;
    color: #7F8C9B;
}

.olympiad-score-total {
    font-size: 14px;
    color: #94A3B8;
    margin: 0;
}

/* ---------- Placement Badge ---------- */
.olympiad-placement-badge {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 10px 24px;
    border-radius: 50px;
    font-size: 15px;
    font-weight: 700;
    margin-bottom: 36px;
}

.olympiad-placement-badge.place-1 {
    background: linear-gradient(135deg, #FFF9E6, #FFECB3);
    color: #7B5B00;
    border: 1px solid #FFD700;
}

.olympiad-placement-badge.place-2 {
    background: linear-gradient(135deg, #F5F5F5, #E8E8E8);
    color: #555;
    border: 1px solid #C0C0C0;
}

.olympiad-placement-badge.place-3 {
    background: linear-gradient(135deg, #FFF5EB, #FFE4C4);
    color: #5C3A1E;
    border: 1px solid #CD7F32;
}

.olympiad-placement-badge.no-place {
    background: #F0F4FF;
    color: #64748B;
    border: 1px solid #CBD5E1;
}

/* ---------- Name ---------- */
.olympiad-result-name {
    font-size: 15px;
    color: #94A3B8;
    margin: 0 0 36px;
}

.olympiad-result-name strong {
    color: #2C3E50;
}

/* ---------- CTA Buttons ---------- */
.olympiad-cta-section {
    display: flex;
    flex-direction: column;
    gap: 14px;
    align-items: center;
}

.olympiad-cta-primary {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 10px;
    padding: 18px 40px;
    background: #0077FF;
    color: #fff;
    border: none;
    border-radius: 16px;
    font-size: 17px;
    font-weight: 700;
    text-decoration: none;
    cursor: pointer;
    transition: background 0.2s, transform 0.1s, box-shadow 0.2s;
    box-shadow: 0 4px 20px rgba(0, 119, 255, 0.35);
    width: 100%;
    max-width: 420px;
    text-align: center;
}

.olympiad-cta-primary:hover {
    background: #0060D0;
    box-shadow: 0 6px 28px rgba(0, 119, 255, 0.45);
    color: #fff;
    text-decoration: none;
}

.olympiad-cta-primary:active {
    transform: scale(0.98);
}

.olympiad-cta-primary svg {
    flex-shrink: 0;
}

.olympiad-cta-secondary {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    padding: 14px 32px;
    background: transparent;
    color: #64748B;
    border: 2px solid #E2E8F0;
    border-radius: 14px;
    font-size: 15px;
    font-weight: 600;
    text-decoration: none;
    cursor: pointer;
    transition: all 0.2s;
    width: 100%;
    max-width: 420px;
    text-align: center;
}

.olympiad-cta-secondary:hover {
    border-color: #CBD5E1;
    background: #F8FAFC;
    color: #475569;
    text-decoration: none;
}

.olympiad-cta-hint {
    font-size: 13px;
    color: #94A3B8;
    margin: 4px 0 0;
    line-height: 1.4;
}

/* ---------- Olympiad Info ---------- */
.olympiad-result-info {
    margin-top: 32px;
    padding-top: 24px;
    border-top: 1px solid #F0F0F0;
    font-size: 14px;
    color: #94A3B8;
}

.olympiad-result-info strong {
    color: #2C3E50;
}

/* ---------- Confetti ---------- */
.confetti-canvas {
    position: fixed;
    top: 0;
    left: 0;
    width: 100%;
    height: 100%;
    pointer-events: none;
    z-index: 9999;
}

/* ---------- Responsive ---------- */
@media (max-width: 768px) {
    .olympiad-result-page {
        padding: 12px 0 60px;
    }

    .olympiad-result-card {
        padding: 20px 20px 28px;
        border-radius: 24px;
    }

    .olympiad-result-medal {
        margin-bottom: 10px;
    }
    .olympiad-result-medal svg {
        width: 56px;
        height: 56px;
    }

    .olympiad-result-title {
        font-size: 20px;
        margin-bottom: 6px;
    }

    .olympiad-result-subtitle {
        font-size: 13px;
        margin-bottom: 14px;
    }

    .olympiad-score-display {
        min-width: auto;
        width: 100%;
        box-sizing: border-box;
        padding: 12px 16px;
        margin-bottom: 14px;
        border-radius: 14px;
    }
    .olympiad-score-label {
        font-size: 12px;
        margin-bottom: 2px;
        letter-spacing: 0.5px;
    }
    .olympiad-score-value {
        font-size: 28px;
    }
    .olympiad-score-value span {
        font-size: 18px;
    }
    .olympiad-score-total {
        font-size: 12px;
    }

    .olympiad-placement-badge {
        padding: 6px 16px;
        font-size: 13px;
        margin-bottom: 12px;
    }

    .olympiad-result-name {
        font-size: 13px;
        margin-bottom: 14px;
    }

    .olympiad-cta-primary {
        padding: 16px 28px;
        font-size: 16px;
    }

    .olympiad-cta-secondary {
        padding: 12px 24px;
        font-size: 14px;
    }
}

@media (max-width: 480px) {
    .olympiad-result-container {
        padding: 0 12px;
    }

    .olympiad-result-card {
        padding: 16px 16px 24px;
        border-radius: 20px;
    }
}

/* ---------- Quick Checkout (A1) ---------- */
.olympiad-quickform {
    margin: 8px 0 8px;
    padding: 16px 16px 18px;
    background: linear-gradient(135deg, #F0F7FF, #E8F1FF);
    border: 1px solid #BCDCFF;
    border-radius: 18px;
    text-align: left;
}

.olympiad-quickform-title {
    font-size: 15px;
    font-weight: 700;
    color: #1E3A8A;
    margin: 0 0 4px;
}

.olympiad-quickform-hint {
    font-size: 13px;
    color: #64748B;
    margin: 0 0 14px;
}

.olympiad-quickform-rows {
    display: flex;
    flex-direction: column;
    gap: 8px;
    margin-bottom: 14px;
}

.olympiad-quickform-row {
    display: flex;
    gap: 10px;
    font-size: 14px;
    line-height: 1.4;
    align-items: baseline;
}

.olympiad-quickform-row .label {
    min-width: 96px;
    color: #7F8C9B;
    font-weight: 500;
    flex-shrink: 0;
}

.olympiad-quickform-row .value {
    color: #1E293B;
    font-weight: 600;
    word-break: break-word;
}

.olympiad-quickform-template {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 8px 12px;
    background: #fff;
    border: 1px solid #E2E8F0;
    border-radius: 10px;
    margin-bottom: 14px;
    font-size: 13px;
    color: #475569;
}

.olympiad-quickform-template strong {
    color: #1E293B;
    font-weight: 600;
}

.olympiad-quickform-input {
    margin-bottom: 14px;
}

.olympiad-quickform-input label {
    display: block;
    font-size: 13px;
    color: #475569;
    font-weight: 500;
    margin-bottom: 6px;
}

.olympiad-quickform-input input {
    width: 100%;
    padding: 12px 14px;
    font-size: 15px;
    border: 1px solid #CBD5E1;
    border-radius: 10px;
    background: #fff;
    color: #1E293B;
    box-sizing: border-box;
    transition: border-color 0.15s, box-shadow 0.15s;
}

.olympiad-quickform-input input:focus {
    outline: none;
    border-color: #0077FF;
    box-shadow: 0 0 0 3px rgba(0, 119, 255, 0.12);
}

.olympiad-quickform-edit {
    display: inline-block;
    margin-top: 6px;
    color: #0077FF;
    font-size: 13px;
    text-decoration: none;
    font-weight: 500;
}

.olympiad-quickform-edit:hover {
    text-decoration: underline;
}

.olympiad-quickform-error {
    display: none;
    margin-top: 10px;
    padding: 8px 12px;
    background: #FEF2F2;
    color: #991B1B;
    border: 1px solid #FECACA;
    border-radius: 8px;
    font-size: 13px;
}

/* ---------- Diploma Preview ---------- */
.olympiad-diploma-preview {
    position: relative;
    width: 100%;
    max-width: 480px;
    margin: 4px auto 16px;
    aspect-ratio: 1.414 / 1;
    border-radius: 12px;
    overflow: hidden;
    background: #fff;
    box-shadow: 0 6px 24px rgba(0, 0, 0, 0.12);
    border: 1px solid #E2E8F0;
}

.olympiad-diploma-preview-skeleton {
    position: absolute;
    inset: 0;
    background: linear-gradient(90deg, #F1F5F9 0%, #E2E8F0 50%, #F1F5F9 100%);
    background-size: 200% 100%;
    animation: olympiad-skeleton 1.4s linear infinite;
}

.olympiad-diploma-preview.loaded .olympiad-diploma-preview-skeleton {
    display: none;
}

.olympiad-diploma-preview img {
    display: block;
    width: 100%;
    height: 100%;
    object-fit: contain;
    position: relative;
    z-index: 1;
}

@keyframes olympiad-skeleton {
    0% { background-position: 200% 0; }
    100% { background-position: -200% 0; }
}

/* ---------- Cross-sell 2+1 ---------- */
.olympiad-upsell {
    margin-top: 24px;
    background: linear-gradient(135deg, #FFF7ED, #FFEFD9);
    border: 1px solid #FFD9A8;
    border-radius: 24px;
    padding: 28px 28px 24px;
}

.olympiad-upsell-head {
    text-align: center;
    margin-bottom: 20px;
}

.olympiad-upsell-badge {
    display: inline-block;
    background: #FB923C;
    color: #fff;
    font-size: 13px;
    font-weight: 700;
    padding: 5px 14px;
    border-radius: 50px;
    margin-bottom: 10px;
}

.olympiad-upsell-title {
    font-size: 22px;
    font-weight: 800;
    color: #7C2D12;
    margin: 0 0 8px;
}

.olympiad-upsell-sub {
    font-size: 14px;
    color: #9A5B2C;
    line-height: 1.5;
    margin: 0;
    max-width: 460px;
    margin-left: auto;
    margin-right: auto;
}

.olympiad-upsell-grid {
    display: grid;
    grid-template-columns: 1fr;
    gap: 10px;
    margin-bottom: 16px;
}

.olympiad-upsell-card {
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    gap: 10px;
    background: #fff;
    border: 1px solid #FFE3BF;
    border-radius: 14px;
    padding: 14px 16px;
    text-decoration: none;
    transition: border-color 0.15s, box-shadow 0.15s, transform 0.1s;
}

.olympiad-upsell-card:hover {
    border-color: #FB923C;
    box-shadow: 0 4px 16px rgba(251, 146, 60, 0.18);
    text-decoration: none;
}

.olympiad-upsell-card:active {
    transform: scale(0.99);
}

.olympiad-upsell-tag {
    display: inline-block;
    font-size: 11px;
    font-weight: 600;
    color: #B45309;
    background: #FEF3C7;
    padding: 3px 9px;
    border-radius: 50px;
    margin-bottom: 8px;
}

.olympiad-upsell-card h3 {
    font-size: 15px;
    font-weight: 700;
    color: #1E293B;
    margin: 0;
    line-height: 1.35;
}

.olympiad-upsell-card-foot {
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.olympiad-upsell-free {
    font-size: 13px;
    font-weight: 600;
    color: #16A34A;
}

.olympiad-upsell-go {
    font-size: 14px;
    font-weight: 700;
    color: #EA580C;
    white-space: nowrap;
}

.olympiad-upsell-cross {
    text-align: center;
    font-size: 13px;
    color: #9A5B2C;
    margin: 0;
    line-height: 1.5;
}

.olympiad-upsell-cross a {
    color: #EA580C;
    font-weight: 600;
    text-decoration: none;
}

.olympiad-upsell-cross a:hover {
    text-decoration: underline;
}

@media (min-width: 560px) {
    .olympiad-upsell-grid {
        grid-template-columns: 1fr 1fr 1fr;
    }
    .olympiad-upsell-card {
        min-height: 130px;
    }
}

/* ---------- Sticky CTA (A4) ---------- */
.olympiad-sticky-cta {
    display: none;
}

@media (max-width: 640px) {
    .olympiad-sticky-cta {
        display: block;
        position: fixed;
        bottom: 0;
        left: 0;
        right: 0;
        padding: 10px 14px calc(10px + env(safe-area-inset-bottom));
        background: #fff;
        box-shadow: 0 -4px 20px rgba(0, 0, 0, 0.08);
        border-top: 1px solid #E2E8F0;
        z-index: 90;
    }
    .olympiad-sticky-cta .olympiad-cta-primary {
        padding: 14px 20px;
        font-size: 15px;
        max-width: none;
        box-shadow: none;
    }
    .olympiad-result-page {
        padding-bottom: 96px;
    }
}

.olympiad-quickform .olympiad-quickform-agreement {
    display: flex;
    align-items: flex-start;
    gap: 8px;
    font-size: 13px;
    line-height: 1.45;
    color: #475569;
    margin-bottom: 16px;
}
.olympiad-quickform-agreement input { width: 18px; height: 18px; flex-shrink: 0; }
@media (max-width: 480px) {
    .olympiad-quickform .olympiad-cta-primary { padding-inline: 10px; text-wrap: balance; }
    .olympiad-quickform-input input { font-size: 16px; }
}

<?php if ($h03B): ?>
/* H03. Результат и данные диплома на одном экране. */
main:has(> .olympiad-h03) { margin-top: 0; }
.olympiad-h03 { font-family: Onest, sans-serif; color: #182e47; }
.olympiad-h03 .olympiad-result-card { padding: clamp(20px, 5vw, 36px); }
.olympiad-h03-heading { display: flex; align-items: center; gap: 18px; text-align: left; }
.olympiad-h03-heading svg { display: block; width: clamp(48px, 12vw, 72px); height: auto; }
.olympiad-h03-heading h1 {
    color: inherit;
    font-size: clamp(20px, 4vw, 28px);
    line-height: 1.2;
    margin: 0 0 6px;
    text-wrap: balance;
}
.olympiad-h03-heading p, .olympiad-h03-note {
    font-size: 15px;
    color: #52657a;
    line-height: 1.45;
    margin: 0;
}
.olympiad-h03-details {
    border-block: 1px solid #dfe6ef;
    margin: 24px 0 20px;
    padding: 22px 0;
    text-align: left;
}
.olympiad-h03-details h2 { font-size: 20px; color: inherit; margin: 0 0 16px; line-height: 1.25; }
.olympiad-h03-details dl { display: grid; grid-template-columns: auto 1fr; gap: 12px 20px; margin: 0; }
.olympiad-h03-details dt { font-size: 15px; color: #52657a; }
.olympiad-h03-details dd { margin: 0; font-size: 17px; line-height: 1.35; overflow-wrap: anywhere; }
.olympiad-h03-details dd:first-of-type { font-weight: 700; }
.olympiad-h03-note { margin: 0 auto 16px; max-width: 430px; text-wrap: pretty; }
.olympiad-h03 .olympiad-cta-primary {
    padding: 16px 12px;
    background: #075dcc;
    box-shadow: none;
    line-height: 1.3;
    text-wrap: balance;
}
.olympiad-h03 .olympiad-cta-primary:hover { background: #064da8; }
.olympiad-h03 .olympiad-cta-secondary { padding: 10px 0; border: 0; color: #455f7b; }
.olympiad-h03 .olympiad-cta-secondary:hover { text-decoration: underline; }
.olympiad-h03 .olympiad-upsell { background: none; border: 0; padding: 0; }
.olympiad-h03 .olympiad-upsell-title { color: inherit; font-size: 20px; text-align: left; }
.olympiad-h03 .olympiad-upsell-card { border-color: #dfe6ef; overflow-wrap: anywhere; }
.olympiad-h03 .olympiad-upsell-card:hover { border-color: #075dcc; box-shadow: none; }
.olympiad-h03 .olympiad-upsell-card-foot { gap: 5px; flex-wrap: wrap; }
.olympiad-h03 .olympiad-upsell-free { color: #117447; }
.olympiad-h03 .olympiad-upsell-go, .olympiad-h03 .olympiad-upsell-cross a { color: #075dcc; }
.olympiad-h03 .olympiad-upsell-cross { color: #52657a; }
@media (max-width: 540px) {
    .olympiad-h03 .olympiad-result-card { padding: 20px 16px 12px; }
    .olympiad-h03-heading { gap: 12px; }
    .olympiad-h03-heading p, .olympiad-h03-note { font-size: 14px; }
    .olympiad-h03-details { margin: 16px 0; padding: 16px 0; }
    .olympiad-h03-details h2 { font-size: 18px; margin-bottom: 12px; }
    .olympiad-h03-details dl { grid-template-columns: 1fr; gap: 3px; }
    .olympiad-h03-details dt { font-size: 13px; }
    .olympiad-h03-details dt:not(:first-child) { margin-top: 8px; }
    .olympiad-h03-details dd { font-size: 16px; }
    .olympiad-h03 .olympiad-cta-section { gap: 6px; }
}
<?php endif; ?>
</style>

<div class="olympiad-result-page<?= $h03B ? ' olympiad-h03' : '' ?>">
    <div class="olympiad-result-container">

        <div class="olympiad-result-card">

            <?php if ($h03B): ?>
            <div class="olympiad-h03-heading">
                <span aria-hidden="true"><?= $display['medal'] ?></span>
                <div>
                    <h1>Ваш результат — <?= (int)$placement ?>&nbsp;место</h1>
                    <p><?= $score ?> из <?= $totalQuestions ?> ответов верны</p>
                </div>
            </div>
            <div class="olympiad-h03-details">
                <h2>Проверьте данные для диплома</h2>
                <dl>
                    <dt>Участник</dt>
                    <dd><?= trim((string)$fullName) !== '' ? htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8') : 'Укажите ФИО при оформлении' ?></dd>
                    <dt>Олимпиада</dt>
                    <dd><?= htmlspecialchars($olympiadTitle, ENT_QUOTES, 'UTF-8') ?></dd>
                </dl>
            </div>
            <p class="olympiad-h03-note">
                <?php if ($pmIsSubscriber): ?>
                    Диплом входит в вашу подписку. Доплата не нужна.
                <?php elseif ($pmSubscriptionOnly): ?>
                    Для диплома нужна подписка. Выбрать тариф можно при оформлении.
                <?php else: ?>
                    Дальше можно исправить данные и выбрать шаблон диплома.
                <?php endif; ?>
            </p>
            <?php else: ?>
            <!-- Medal -->
            <div class="olympiad-result-medal">
                <?php echo $display['medal']; ?>
            </div>

            <!-- Title -->
            <h1 class="olympiad-result-title"><?php echo htmlspecialchars($display['title']); ?></h1>
            <p class="olympiad-result-subtitle"><?php echo htmlspecialchars($display['subtitle']); ?></p>

            <!-- Score -->
            <div class="olympiad-score-display">
                <p class="olympiad-score-label">Ваш результат</p>
                <p class="olympiad-score-value"><?php echo $score; ?> <span>из <?php echo $totalQuestions; ?></span></p>
                <p class="olympiad-score-total">правильных ответов</p>
            </div>

            <!-- Placement Badge -->
            <div>
                <?php if ($placement === '1'): ?>
                    <div class="olympiad-placement-badge place-1">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="10" fill="#FFD700" stroke="#B8860B" stroke-width="1.5"/><text x="12" y="16" text-anchor="middle" fill="#7B5B00" font-size="12" font-weight="bold">1</text></svg>
                        1 место
                    </div>
                <?php elseif ($placement === '2'): ?>
                    <div class="olympiad-placement-badge place-2">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="10" fill="#D3D3D3" stroke="#A9A9A9" stroke-width="1.5"/><text x="12" y="16" text-anchor="middle" fill="#555" font-size="12" font-weight="bold">2</text></svg>
                        2 место
                    </div>
                <?php elseif ($placement === '3'): ?>
                    <div class="olympiad-placement-badge place-3">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="10" fill="#DEB887" stroke="#CD7F32" stroke-width="1.5"/><text x="12" y="16" text-anchor="middle" fill="#5C3A1E" font-size="12" font-weight="bold">3</text></svg>
                        3 место
                    </div>
                <?php else: ?>
                    <div class="olympiad-placement-badge no-place">
                        Участник
                    </div>
                <?php endif; ?>
            </div>

            <!-- Name -->
            <?php if (!empty($fullName) && !$canQuickCheckout): ?>
            <p class="olympiad-result-name">Участник: <strong><?php echo htmlspecialchars($fullName); ?></strong></p>
            <?php endif; ?>
            <?php endif; ?>

            <!-- CTA Buttons -->
            <div class="olympiad-cta-section" id="olympiad-quickform">

                <?php if ($diplomaPaid): ?>
                    <?php $paidId = (int)$resultRegistration['id']; ?>
                    <?php if (canAccessPurchaseResource($db, 'olympiad_reg', $paidId, $resultOwnerId)): ?>
                        <a class="olympiad-cta-primary" href="/ajax/download-olympiad-diploma.php?id=<?= $paidId ?>&amp;type=participant">Скачать диплом</a>
                        <?php if (!empty($resultRegistration['has_supervisor'])): ?>
                            <a class="olympiad-cta-secondary" href="/ajax/download-olympiad-diploma.php?id=<?= $paidId ?>&amp;type=supervisor">Скачать диплом руководителя</a>
                        <?php endif; ?>
                    <?php else: ?>
                        <a class="olympiad-cta-primary" href="/kabinet/">Войти в кабинет, чтобы скачать диплом</a>
                    <?php endif; ?>
                <?php elseif ($h03B): ?>
                    <a class="olympiad-cta-primary" href="/olimpiada-diplom/<?= $resultId ?>/">
                        <?= htmlspecialchars($diplomaCtaLabel, ENT_QUOTES, 'UTF-8') ?>
                    </a>
                <?php elseif ($canQuickCheckout): ?>
                <div class="olympiad-quickform">
                    <p class="olympiad-quickform-title">Оформление диплома</p>
                    <p class="olympiad-quickform-hint">Проверьте данные — именно так они будут указаны в дипломе.</p>

                    <div class="olympiad-diploma-preview" id="olympiadDiplomaPreviewBox">
                        <div class="olympiad-diploma-preview-skeleton"></div>
                        <img id="olympiadDiplomaPreview" alt="Пример вашего диплома" style="display:none;">
                    </div>

                    <div class="olympiad-quickform-rows">
                        <div class="olympiad-quickform-row">
                            <span class="label">ФИО:</span>
                            <span class="value"><?php echo htmlspecialchars($prefillFio); ?></span>
                        </div>
                        <div class="olympiad-quickform-row">
                            <span class="label">Организация:</span>
                            <span class="value"><?php echo htmlspecialchars($prefillOrg); ?></span>
                        </div>
                        <div class="olympiad-quickform-row">
                            <span class="label">Город:</span>
                            <span class="value"><?php echo htmlspecialchars($prefillCity); ?></span>
                        </div>
                        <div class="olympiad-quickform-row">
                            <span class="label">Email:</span>
                            <span class="value"><?php echo htmlspecialchars($prefillEmail); ?></span>
                        </div>
                    </div>
                    <div class="olympiad-quickform-input">
                        <label for="olympiadQuickPhone">Телефон для связи</label>
                        <input type="tel" id="olympiadQuickPhone" name="phone" autocomplete="tel" required>
                    </div>
                    <label class="olympiad-quickform-agreement">
                        <input type="checkbox" id="olympiadQuickAgreement" required>
                        <span>Принимаю условия <a href="/pages/terms.php" target="_blank" rel="noopener">пользовательского соглашения</a>
                            и даю согласие на обработку персональных данных в соответствии с
                            <a href="/pages/privacy.php" target="_blank" rel="noopener">политикой конфиденциальности</a>.</span>
                    </label>
                    <button type="button" id="olympiadQuickSubmit" class="olympiad-cta-primary">
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                            <path d="M9 12L11 14L15 10M7.835 4.697a3.42 3.42 0 001.946-.806 3.42 3.42 0 014.438 0 3.42 3.42 0 001.946.806 3.42 3.42 0 013.138 3.138 3.42 3.42 0 00.806 1.946 3.42 3.42 0 010 4.438 3.42 3.42 0 00-.806 1.946 3.42 3.42 0 01-3.138 3.138 3.42 3.42 0 00-1.946.806 3.42 3.42 0 01-4.438 0 3.42 3.42 0 00-1.946-.806 3.42 3.42 0 01-3.138-3.138 3.42 3.42 0 00-.806-1.946 3.42 3.42 0 010-4.438 3.42 3.42 0 00.806-1.946 3.42 3.42 0 013.138-3.138z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                        <span><?php echo htmlspecialchars($diplomaCartLabel, ENT_QUOTES, 'UTF-8'); ?></span>
                    </button>
                    <div style="margin-top: 10px; text-align: center;">
                        <a href="/olimpiada-diplom/<?php echo $resultId; ?>" class="olympiad-quickform-edit">
                            Изменить данные или добавить диплом руководителя →
                        </a>
                    </div>
                    <div class="olympiad-quickform-error" id="olympiadQuickError"></div>
                </div>
                <?php elseif ($placement): ?>
                <a href="/olimpiada-diplom/<?php echo $resultId; ?>" class="olympiad-cta-primary">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                        <path d="M9 12L11 14L15 10M7.835 4.697a3.42 3.42 0 001.946-.806 3.42 3.42 0 014.438 0 3.42 3.42 0 001.946.806 3.42 3.42 0 013.138 3.138 3.42 3.42 0 00.806 1.946 3.42 3.42 0 010 4.438 3.42 3.42 0 00-.806 1.946 3.42 3.42 0 01-3.138 3.138 3.42 3.42 0 00-1.946.806 3.42 3.42 0 01-4.438 0 3.42 3.42 0 00-1.946-.806 3.42 3.42 0 01-3.138-3.138 3.42 3.42 0 00-.806-1.946 3.42 3.42 0 010-4.438 3.42 3.42 0 00.806-1.946 3.42 3.42 0 013.138-3.138z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                    <?= htmlspecialchars($diplomaCtaLabel, ENT_QUOTES, 'UTF-8') ?>
                </a>
                <p class="olympiad-cta-hint">Диплом будет сгенерирован автоматически с вашими данными</p>
                <?php endif; ?>

                <a href="/olimpiada-test/<?php echo $olympiadId; ?>/" class="olympiad-cta-secondary">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                        <path d="M4 4V9H4.582M4.582 9C5.247 6.603 7.414 4.83 10 4.83C13.038 4.83 15.5 7.292 15.5 10.33C15.5 13.368 13.038 15.83 10 15.83C7.95 15.83 6.163 14.68 5.233 12.987M4.582 9H9" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" transform="translate(2, 2)"/>
                    </svg>
                    Пройти тестирование повторно
                </a>
            </div>

            <?php if (!$h03B): ?>
            <!-- Olympiad Info -->
            <div class="olympiad-result-info">
                Олимпиада: <strong><?php echo htmlspecialchars($olympiadTitle); ?></strong>
            </div>
            <?php endif; ?>

        </div>

        <?php if ($placement && !empty($relatedOlympiads)): ?>
        <!-- Cross-sell 2+1 (рычаги 1 и 3) -->
        <div class="olympiad-upsell">
            <?php if ($h03B): ?>
                <h2 class="olympiad-upsell-title">Похожие олимпиады</h2>
            <?php else: ?>
            <div class="olympiad-upsell-head">
                <span class="olympiad-upsell-badge">🎁 Акция «2+1»</span>
                <h2 class="olympiad-upsell-title">Соберите три диплома в одной корзине</h2>
                <p class="olympiad-upsell-sub">
                    Среди трёх индивидуальных заявок бесплатной станет самая недорогая. Для групп действуют отдельные скидки.
                </p>
            </div>
            <?php endif; ?>

            <div class="olympiad-upsell-grid">
                <?php foreach ($relatedOlympiads as $rel): ?>
                    <a class="olympiad-upsell-card" href="/olimpiada-test/<?php echo (int)$rel['id']; ?>/">
                        <div class="olympiad-upsell-card-body">
                            <?php if (!empty($rel['subject'])): ?>
                                <span class="olympiad-upsell-tag"><?php echo htmlspecialchars($rel['subject']); ?></span>
                            <?php endif; ?>
                            <h3><?php echo htmlspecialchars($rel['title']); ?></h3>
                        </div>
                        <div class="olympiad-upsell-card-foot">
                            <span class="olympiad-upsell-free">Тест бесплатно</span>
                            <span class="olympiad-upsell-go">Пройти&nbsp;→</span>
                        </div>
                    </a>
                <?php endforeach; ?>
            </div>

            <?php if ($h03B && $showResultPromo): ?>
            <p class="olympiad-upsell-cross">
                По акции «2+1» самая недорогая из трёх индивидуальных заявок в одной корзине станет бесплатной.
                В акции участвуют также <a href="/konkursy/">конкурсы</a> и <a href="/vebinary/">вебинары</a>.
            </p>
            <?php elseif (!$h03B): ?>
            <p class="olympiad-upsell-cross">
                Или соберите комплект из <a href="/konkursy/">конкурсов</a> и
                <a href="/vebinary/">вебинаров</a> — для индивидуальных заявок действует акция «2+1».
            </p>
            <?php endif; ?>
        </div>
        <?php endif; ?>

    </div>
</div>

<?php if ($placement && !$h03B && !$diplomaPaid): ?>
<div class="olympiad-sticky-cta" aria-hidden="true">
    <?php if ($canQuickCheckout): ?>
        <a href="#olympiad-quickform" class="olympiad-cta-primary" id="olympiadStickyCta">
            <?php echo htmlspecialchars($diplomaCtaLabel, ENT_QUOTES, 'UTF-8'); ?>
        </a>
    <?php else: ?>
        <a href="<?php echo $pmSubscriptionOnly ? '/podpiska/' : '/olimpiada-diplom/' . $resultId; ?>" class="olympiad-cta-primary">
            <?php echo htmlspecialchars($diplomaCtaLabel, ENT_QUOTES, 'UTF-8'); ?>
        </a>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($h03Variant !== null): ?>
<script>
(function () {
    'use strict';
    const sent = new Set();
    function track(event) {
        if (sent.has(event)) return;
        sent.add(event);
        const body = new FormData();
        body.append('h03_event', event);
        body.append('csrf_token', <?= json_encode($csrfToken) ?>);
        fetch('/olimpiada-rezultat/<?= $resultId ?>/', {
            method: 'POST', credentials: 'same-origin', body, keepalive: true
        }).catch(function () {});
    }

    // Учитываем видимый результат в обеих группах, даже если кнопка ниже экрана.
    const card = document.querySelector('.olympiad-result-card');
    function shown() {
        if (document.visibilityState !== 'visible') return;
        const rect = card.getBoundingClientRect();
        if (rect.top >= window.innerHeight || rect.bottom <= 0) return;
        track('shown');
        document.removeEventListener('visibilitychange', shown);
        window.removeEventListener('scroll', shown);
    }
    document.addEventListener('visibilitychange', shown);
    window.addEventListener('scroll', shown, { passive: true });
    shown();
    document.querySelectorAll(
        '.olympiad-cta-section .olympiad-cta-primary, .olympiad-quickform-edit, .olympiad-sticky-cta a:not([href^="#"])'
    ).forEach(function (action) {
        action.addEventListener('click', function (event) {
            if (!event.isTrusted) return;
            if (action.id === 'olympiadQuickSubmit' && card.querySelector('input:invalid')) return;
            track('clicked');
        });
    });
})();
</script>
<?php endif; ?>

<?php if ($canQuickCheckout): ?>
<script>
(function() {
    'use strict';
    var btn = document.getElementById('olympiadQuickSubmit');
    var errBox = document.getElementById('olympiadQuickError');
    if (!btn) return;

    var payload = {
        csrf_token: <?php echo json_encode($csrfToken); ?>,
        result_id: <?php echo (int)$resultId; ?>,
        template_id: <?php echo (int)$defaultTemplate['id']; ?>,
        email: <?php echo json_encode($prefillEmail); ?>,
        fio: <?php echo json_encode($prefillFio); ?>,
        organization: <?php echo json_encode($prefillOrg); ?>,
        city: <?php echo json_encode($prefillCity); ?>,
        competition_type: 'всероссийская',
        participation_date: <?php echo json_encode(date('Y-m-d')); ?>,
        placement: <?php echo json_encode((string)$placement); ?>
    };

    function showError(msg) {
        errBox.textContent = msg || 'Произошла ошибка. Попробуйте оформить через полную форму.';
        errBox.style.display = 'block';
    }

    // Загрузка превью диплома с данными участника
    (function loadDiplomaPreview() {
        var previewBox = document.getElementById('olympiadDiplomaPreviewBox');
        var previewImg = document.getElementById('olympiadDiplomaPreview');
        if (!previewBox || !previewImg) return;

        var fd = new FormData();
        fd.append('template_id', payload.template_id);
        fd.append('result_id', payload.result_id);
        fd.append('recipient_type', 'participant');
        fd.append('fio', payload.fio);
        fd.append('email', payload.email);
        fd.append('organization', payload.organization);
        fd.append('city', payload.city);
        fd.append('placement', payload.placement);
        fd.append('competition_type', payload.competition_type);
        fd.append('participation_date', payload.participation_date);

        fetch('/ajax/preview-olympiad-diploma.php', {
            method: 'POST',
            body: fd,
            credentials: 'same-origin'
        })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            if (data && data.success && data.preview_url) {
                previewImg.onload = function() {
                    previewBox.classList.add('loaded');
                    previewImg.style.display = 'block';
                };
                previewImg.src = data.preview_url;
            } else {
                // Не блокируем оформление — просто прячем блок превью
                previewBox.style.display = 'none';
            }
        })
        .catch(function() {
            previewBox.style.display = 'none';
        });
    })();

    btn.addEventListener('click', function() {
        var phone = document.getElementById('olympiadQuickPhone');
        var agreement = document.getElementById('olympiadQuickAgreement');
        if (!phone.reportValidity() || !agreement.reportValidity()) return;
        btn.disabled = true;
        var originalHTML = btn.innerHTML;
        btn.innerHTML = '<span>Добавляем в корзину…</span>';
        errBox.style.display = 'none';

        var formData = new FormData();
        Object.keys(payload).forEach(function(k) { formData.append(k, payload[k]); });
        formData.append('phone', phone.value);
        formData.append('agreement', '1');

        fetch('/ajax/save-olympiad-registration.php', {
            method: 'POST',
            body: formData,
            credentials: 'same-origin'
        })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            if (data && data.success) {
                if (data.ecommerce) {
                    window.dataLayer = window.dataLayer || [];
                    window.dataLayer.push({
                        "ecommerce": {
                            "currencyCode": "RUB",
                            "add": {
                                "products": [{
                                    "id": String(data.ecommerce.id),
                                    "name": data.ecommerce.name,
                                    "price": parseFloat(data.ecommerce.price),
                                    "brand": "Педпортал",
                                    "category": data.ecommerce.category,
                                    "variant": data.ecommerce.placement,
                                    "quantity": 1
                                }]
                            }
                        }
                    });
                }
                var redirected = false;
                function olympResultRedirect() {
                    if (!redirected) { redirected = true; window.location.href = '/korzina/'; }
                }
                if (typeof ym === 'function') {
                    ym(106465857, 'reachGoal', 'add_to_cart_olympiad', null, olympResultRedirect);
                    setTimeout(olympResultRedirect, 1000);
                } else {
                    setTimeout(olympResultRedirect, 300);
                }
            } else {
                btn.disabled = false;
                btn.innerHTML = originalHTML;
                showError((data && data.message) || 'Не удалось добавить в корзину.');
            }
        })
        .catch(function() {
            btn.disabled = false;
            btn.innerHTML = originalHTML;
            showError('Ошибка сети. Попробуйте ещё раз.');
        });
    });

    // Плавный скролл при клике на sticky-кнопку
    var sticky = document.getElementById('olympiadStickyCta');
    if (sticky) {
        sticky.addEventListener('click', function(e) {
            e.preventDefault();
            var target = document.getElementById('olympiad-quickform');
            if (target) {
                target.scrollIntoView({ behavior: 'smooth', block: 'center' });
                btn.focus({ preventScroll: true });
            }
        });
    }
})();
</script>
<?php endif; ?>

<?php if ($display['showConfetti']): ?>
<!-- Confetti Animation -->
<canvas class="confetti-canvas" id="confettiCanvas"></canvas>
<script>
(function() {
    'use strict';

    var canvas = document.getElementById('confettiCanvas');
    if (!canvas) return;

    var ctx = canvas.getContext('2d');
    var W = window.innerWidth;
    var H = window.innerHeight;
    canvas.width = W;
    canvas.height = H;

    var particles = [];
    var totalParticles = 120;
    var colors = ['#FFD700', '#FF6B6B', '#4ECDC4', '#45B7D1', '#FFA07A', '#98D8C8', '#F7DC6F', '#BB8FCE', '#0077FF', '#FF69B4'];

    <?php if ($placement === '1'): ?>
    colors = ['#FFD700', '#FFA500', '#FF6347', '#FFD700', '#FFEC8B', '#FF4500', '#FFB700', '#FFC300', '#0077FF', '#00AAFF'];
    <?php elseif ($placement === '2'): ?>
    colors = ['#C0C0C0', '#A9A9A9', '#D3D3D3', '#87CEEB', '#B0C4DE', '#778899', '#0077FF', '#4682B4', '#F0F0F0', '#E0E0E0'];
    <?php elseif ($placement === '3'): ?>
    colors = ['#CD7F32', '#DEB887', '#D2691E', '#F4A460', '#FFDEAD', '#D2B48C', '#0077FF', '#8B4513', '#FFE4C4', '#DAA520'];
    <?php endif; ?>

    function randomRange(min, max) {
        return Math.random() * (max - min) + min;
    }

    function Particle() {
        this.x = randomRange(0, W);
        this.y = randomRange(-H, 0);
        this.w = randomRange(6, 14);
        this.h = randomRange(6, 14);
        this.color = colors[Math.floor(Math.random() * colors.length)];
        this.vx = randomRange(-2, 2);
        this.vy = randomRange(2, 6);
        this.rotation = randomRange(0, 360);
        this.rotationSpeed = randomRange(-6, 6);
        this.opacity = 1;
        this.shape = Math.random() > 0.5 ? 'rect' : 'circle';
    }

    Particle.prototype.update = function() {
        this.x += this.vx;
        this.y += this.vy;
        this.rotation += this.rotationSpeed;
        this.vy += 0.05; // gravity
        this.vx *= 0.99; // air resistance

        if (this.y > H + 20) {
            this.opacity -= 0.02;
        }
    };

    Particle.prototype.draw = function() {
        ctx.save();
        ctx.translate(this.x, this.y);
        ctx.rotate((this.rotation * Math.PI) / 180);
        ctx.globalAlpha = Math.max(0, this.opacity);
        ctx.fillStyle = this.color;

        if (this.shape === 'rect') {
            ctx.fillRect(-this.w / 2, -this.h / 2, this.w, this.h);
        } else {
            ctx.beginPath();
            ctx.arc(0, 0, this.w / 2, 0, Math.PI * 2);
            ctx.fill();
        }

        ctx.restore();
    };

    // Create particles in waves
    function createWave(count) {
        for (var i = 0; i < count; i++) {
            particles.push(new Particle());
        }
    }

    createWave(totalParticles);

    // Second wave after a short delay
    setTimeout(function() { createWave(60); }, 600);

    var startTime = Date.now();
    var duration = 4500; // 4.5 seconds

    function animate() {
        var elapsed = Date.now() - startTime;

        ctx.clearRect(0, 0, W, H);

        var alive = false;
        for (var i = 0; i < particles.length; i++) {
            particles[i].update();
            if (particles[i].opacity > 0) {
                particles[i].draw();
                alive = true;
            }
        }

        if (alive && elapsed < duration) {
            requestAnimationFrame(animate);
        } else {
            // Fade out canvas
            canvas.style.transition = 'opacity 0.8s';
            canvas.style.opacity = '0';
            setTimeout(function() {
                canvas.remove();
            }, 800);
        }
    }

    animate();

    // Handle window resize
    window.addEventListener('resize', function() {
        W = window.innerWidth;
        H = window.innerHeight;
        canvas.width = W;
        canvas.height = H;
    });
})();
</script>
<?php endif; ?>

<?php include __DIR__ . '/../includes/footer.php'; ?>
