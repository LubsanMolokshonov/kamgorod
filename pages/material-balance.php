<?php
/**
 * Личный баланс токенов для генератора материалов ФОП — /material-balance/
 *
 * Показывает текущий баланс, кнопки покупки пакетов (создаёт Yookassa payment
 * через ajax/buy-tokens.php) и историю транзакций (последние 50).
 *
 * GET ?paid=1 — флаг успешного возврата от Yookassa, показывает баннер
 * «Платёж принят, баланс обновится в течение минуты» (webhook асинхронный).
 */

session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/UserTokens.php';
require_once __DIR__ . '/../classes/TokenPackage.php';
require_once __DIR__ . '/../classes/MaterialTokenEmailChain.php';
require_once __DIR__ . '/../includes/session.php';

$userId = $_SESSION['user_id'] ?? null;
if (!$userId) {
    header('Location: /vhod/?return=' . urlencode($_SERVER['REQUEST_URI']));
    exit;
}

$tokens = new UserTokens($db);
$packages = (new TokenPackage($db))->getActive();

// Идемпотентный стартовый бонус — на случай если пользователь до этого не заходил в генератор
$tokens->grantSignupBonusIfNeeded((int)$userId);
// Месячный грант токенов подписчику Базового тарифа (идемпотентно по слоту периода).
require_once __DIR__ . '/../classes/SubscriptionService.php';
require_once __DIR__ . '/../classes/PricingMode.php';
$pmSubSvc = new SubscriptionService($db);
$pmSubSvc->grantMonthlyTokensIfDue((int)$userId);
// A/B-тест: в варианте B пакеты токенов поштучно не продаются — только подписка (Про = безлимит).
$pmSubscriptionOnly = PricingMode::isSubscriptionOnly();
$pmHasUnlimited     = $pmSubSvc->hasUnlimitedGenerations((int)$userId);

$record = $tokens->getRecord((int)$userId);
$history = $tokens->getHistory((int)$userId, 50);

$justPaid = !empty($_GET['paid']);
$csrf = generateCSRFToken();

// Брошенная корзина: пришли с paywall конкретного материала — после оплаты вернём к нему.
$dbh = new Database($db);
$returnTo = '/material-balance/?paid=1';
$pendingMaterial = null;
$unlockMaterialId = (int)($_GET['unlock_material'] ?? 0);
if ($unlockMaterialId > 0) {
    $pm = $dbh->queryOne("SELECT slug, title FROM materials WHERE id = ? AND user_id = ?", [$unlockMaterialId, (int)$userId]);
    if ($pm) {
        $pendingMaterial = $pm;
        $returnTo = '/material/' . rawurlencode($pm['slug']) . '/?paid=1';
    }
}

// Социальное доказательство и оценка «сколько материалов хватит»
$generatedCount = (int)($dbh->queryOne("SELECT COUNT(*) AS c FROM materials WHERE is_generated = 1")['c'] ?? 0);
$avgCost = (int)($dbh->queryOne("SELECT ROUND(AVG(token_cost_default)) AS a FROM material_types WHERE is_active = 1")['a'] ?? 0);
if ($avgCost < 1) { $avgCost = 17; }
// База для «экономии %» — самая дорогая цена за токен среди пакетов (обычно мелкий пакет)
$maxPerToken = 0.0;
foreach ($packages as $p) {
    $tt = (int)$p['tokens'] + (int)$p['bonus_tokens'];
    if ($tt > 0) {
        $pt = (float)$p['price_rub'] / $tt;
        if ($pt > $maxPerToken) { $maxPerToken = $pt; }
    }
}

// Скидка из письма (HMAC-токен). Влияет только на цену пакета, не на число токенов.
$discountToken = trim((string)($_GET['discount'] ?? ''));
$discountPercent = 0;
$discountDeadline = null;
if ($discountToken !== '') {
    $dd = MaterialTokenEmailChain::validateDiscountToken($discountToken);
    if ($dd && (int)$dd['user_id'] === (int)$userId) {
        $discountPercent = (int)$dd['percent'];
        $discountDeadline = date('d.m.Y H:i', (int)$dd['expiry']);
    } else {
        $discountToken = ''; // невалиден/просрочен/чужой — игнорируем
    }
}

$reasonLabels = [
    'signup_bonus' => 'Стартовый бонус',
    'subscription' => 'Ежемесячное начисление по подписке',
    'purchase'     => 'Покупка пакета',
    'generation'   => 'Генерация материала',
    'adaptation'   => 'Адаптация материала',
    'download'     => 'Скачивание материала',
    'refund'       => 'Возврат (ошибка генерации)',
    'admin_grant'  => 'Начисление администратором',
    'admin_deduct' => 'Списание администратором',
];

$pageTitle = 'Мои токены — генератор материалов ФОП | ' . SITE_NAME;
$pageDescription = 'Баланс токенов для генерации материалов и история транзакций.';
$noindex = true;
$rdActivePage = 'materialy';
$additionalCSS = ['/assets/css/materials.css?v=' . filemtime(__DIR__ . '/../assets/css/materials.css')];

include __DIR__ . '/../includes/header-redesign.php';
?>

<section class="rd-hero-catalog">
  <div class="rd-wrap">
    <div class="rd-crumbs">
      <a href="/">Главная</a>
      <span class="sep">/</span>
      <a href="/materialy/">Материалы ФОП</a>
      <span class="sep">/</span>
      <strong>Мои токены</strong>
    </div>
    <h1 class="rd-hero-title rd-hero-title-sm" style="margin-top:18px;">Мои токены</h1>
  </div>
</section>

<section class="mat-page">
  <div class="rd-wrap" style="max-width:920px;">
    <?php if ($justPaid): ?>
      <div class="mat-notice" style="background:#e7f5e7;border-color:#a7d8a7;">
        <strong>Платёж принят.</strong> Токены зачислятся на счёт в течение минуты — обновите страницу.
      </div>
    <?php endif; ?>

    <?php if ($pendingMaterial): ?>
      <div class="mat-notice" style="background:#eef2ff;border-color:#c7d2fe;">
        <strong>Ваш материал «<?= htmlspecialchars($pendingMaterial['title'], ENT_QUOTES, 'UTF-8') ?>» ждёт.</strong>
        <?php if ($pmHasUnlimited): ?>
          <a href="/material/<?= rawurlencode($pendingMaterial['slug']) ?>/">Скачать по подписке</a>
        <?php else: ?>
          Пополните баланс — и сразу вернётесь к нему, чтобы скачать.
        <?php endif; ?>
      </div>
    <?php endif; ?>

    <div class="mat-balance-hero">
      <div>
        <div class="bh-label">Текущий баланс</div>
        <div class="bh-num"><?= number_format((int)$record['balance'], 0, '', ' ') ?></div>
        <div class="bh-sub">
          Получено за всё время: <?= number_format((int)$record['lifetime_earned'], 0, '', ' ') ?> ·
          Потрачено: <?= number_format((int)$record['lifetime_spent'], 0, '', ' ') ?>
        </div>
      </div>
      <a href="/material-generator/" class="rd-btn rd-btn-primary" style="background:#fff;color:var(--indigo-700,#1a2f8a);">К генератору →</a>
    </div>

    <?php if (!$pmHasUnlimited): ?>
    <h2 class="rd-section-title" style="font-size:24px;margin-top:40px;">Пополнить баланс</h2>
    <?php if ($generatedCount > 0): ?>
      <p style="color:var(--ink-400,#64748b);margin-top:-4px;">На платформе уже сгенерировано <strong><?= number_format($generatedCount, 0, '', ' ') ?></strong> материалов. Токены не сгорают.</p>
    <?php endif; ?>
    <?php if ($discountPercent > 0): ?>
      <div class="mat-notice" style="background:#fff0f3;border-color:#fbc8d1;color:#a01030;">
        <strong>Скидка <?= (int)$discountPercent ?>% активна.</strong>
        Действует до <?= htmlspecialchars($discountDeadline, ENT_QUOTES, 'UTF-8') ?> — применяется автоматически при оплате.
      </div>
    <?php endif; ?>
    <?php endif; ?>
    <?php if ($pmHasUnlimited): ?>
      <div class="mat-notice" style="background:#eafbf0;border-color:#b7ecc8;color:#13703a;margin-top:16px;">
        <strong>У вас тариф «Про» — безлимит генерации.</strong> Токены докупать не нужно.
      </div>
    <?php elseif ($pmSubscriptionOnly): ?>
      <?php
      $ctaHeading = 'Генерируйте без лимита по подписке';
      $ctaText    = 'Тариф «Про» даёт безлимит генерации материалов ФОП — без покупки пакетов токенов.';
      $ctaButton  = 'Смотреть тарифы';
      $ctaReturn  = '/pages/material-balance.php';
      include __DIR__ . '/../includes/subscribe-cta.php';
      ?>
    <?php else: ?>
    <div class="mat-packs" style="margin-top:16px;">
      <?php foreach ($packages as $i => $p):
          $totalTokens = (int)$p['tokens'] + (int)$p['bonus_tokens'];
          $origPrice = (float)$p['price_rub'];
          $finalPrice = $discountPercent > 0 ? round($origPrice * (100 - $discountPercent) / 100) : $origPrice;
          $perToken = $totalTokens > 0 ? $finalPrice / $totalTokens : 0;
          $featured = ($i === 1);
          $materialsEstimate = $avgCost > 0 ? (int)floor($totalTokens / $avgCost) : 0;
          $savingsPercent = ($maxPerToken > 0 && $perToken > 0) ? (int)round((1 - $perToken / $maxPerToken) * 100) : 0;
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
          <?php if ($discountPercent > 0): ?>
            <div class="mat-pack-price">
              <span style="text-decoration:line-through;opacity:.5;font-size:.7em;"><?= number_format($origPrice, 0, '', ' ') ?> ₽</span>
              <?= number_format($finalPrice, 0, '', ' ') ?> ₽
            </div>
          <?php else: ?>
            <div class="mat-pack-price"><?= number_format($origPrice, 0, '', ' ') ?> ₽</div>
          <?php endif; ?>
          <div class="mat-pack-per">~ <?= number_format($perToken, 2, ',', '') ?> ₽ за токен<?php if ($savingsPercent > 0): ?> · <span style="color:#16a34a;font-weight:600;">выгода <?= $savingsPercent ?>%</span><?php endif; ?></div>
          <?php if ($materialsEstimate > 0): ?>
            <div class="mat-pack-per">≈ <?= $materialsEstimate ?> материалов</div>
          <?php endif; ?>
          <button type="button" class="buy-tokens-btn rd-btn <?= $featured ? 'rd-btn-primary' : 'rd-btn-ghost' ?>" data-package-id="<?= (int)$p['id'] ?>" style="width:100%;justify-content:center;">Купить</button>
        </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <h2 class="rd-section-title" style="font-size:24px;margin-top:40px;">История транзакций</h2>
    <?php if (empty($history)): ?>
      <p style="color:var(--ink-400,#8b90a8);">Пока пусто. Первые транзакции появятся после генерации материалов.</p>
    <?php else: ?>
      <table class="mat-table">
        <thead>
          <tr><th>Дата</th><th>Операция</th><th style="text-align:right;">Сумма</th></tr>
        </thead>
        <tbody>
          <?php foreach ($history as $h): ?>
            <tr>
              <td><?= htmlspecialchars(date('d.m.Y H:i', strtotime($h['created_at'])), ENT_QUOTES, 'UTF-8') ?></td>
              <td>
                <?= htmlspecialchars($reasonLabels[$h['reason']] ?? $h['reason'], ENT_QUOTES, 'UTF-8') ?>
                <?php if (!empty($h['notes'])): ?>
                  <div style="font-size:11px;color:var(--ink-400,#8b90a8);"><?= htmlspecialchars($h['notes'], ENT_QUOTES, 'UTF-8') ?></div>
                <?php endif; ?>
              </td>
              <td class="<?= (int)$h['delta'] >= 0 ? 'delta-plus' : 'delta-minus' ?>">
                <?= (int)$h['delta'] >= 0 ? '+' : '' ?><?= number_format((int)$h['delta'], 0, '', ' ') ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>

    <input type="hidden" id="csrf-token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" id="discount-token" value="<?= htmlspecialchars($discountToken, ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" id="return-to" value="<?= htmlspecialchars($returnTo, ENT_QUOTES, 'UTF-8') ?>">

    <script>
    <?php if ($justPaid): ?>
    if (typeof ym === 'function') { ym(106465857, 'reachGoal', 'material_tokens_paid'); }
    <?php endif; ?>
    document.querySelectorAll('.buy-tokens-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var packageId = btn.dataset.packageId;
            var csrf = document.getElementById('csrf-token').value;
            var discount = document.getElementById('discount-token').value;
            var returnTo = document.getElementById('return-to').value;
            btn.disabled = true;
            btn.style.opacity = '0.5';
            btn.textContent = 'Создаём платёж…';

            var fd = new FormData();
            fd.append('csrf', csrf);
            fd.append('package_id', packageId);
            if (discount) { fd.append('discount', discount); }
            if (returnTo) { fd.append('return_to', returnTo); }

            fetch('/ajax/buy-tokens.php', { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (res.success && res.confirmation_url) {
                        window.location.href = res.confirmation_url;
                        return;
                    }
                    if (res.requires_subscription && res.redirect_url) {
                        window.location.href = res.redirect_url;
                        return;
                    }
                    alert(res.error || 'Не удалось создать платёж');
                    btn.disabled = false;
                    btn.style.opacity = '1';
                    btn.textContent = 'Купить';
                })
                .catch(function () {
                    alert('Сеть прервалась');
                    btn.disabled = false;
                    btn.style.opacity = '1';
                    btn.textContent = 'Купить';
                });
        });
    });
    </script>
  </div>
</section>

<?php include __DIR__ . '/../includes/footer-redesign.php'; ?>
