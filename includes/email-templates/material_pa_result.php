<?php
/** Возврат к готовому предпросмотру для обеих точек варианта B. */
if (empty($h22_preview)) return;
$cost = (int)$h22_preview['cost'];
$available = (int)$balance;
$tokens = static function (int $number): string {
    $form = match (true) {
        $number % 100 >= 11 && $number % 100 <= 14 => 'токенов',
        $number % 10 === 1 => 'токен',
        in_array($number % 10, [2, 3, 4], true) => 'токена',
        default => 'токенов',
    };
    return number_format($number, 0, '', ' ') . ' ' . $form;
};
ob_start();
?>
<div class="email-header">
    <div class="email-header-content">
        <div class="logo logo-text">ФГОС-практикум</div>
        <h1>Ваш материал готов</h1>
    </div>
</div>
<div class="email-content">
    <p class="greeting">Здравствуйте, <?= htmlspecialchars($user_name, ENT_QUOTES, 'UTF-8') ?>!</p>
    <p>Посмотрите фрагмент материала перед скачиванием.</p>
    <p style="border-left:3px solid #465dd9;padding:8px 16px;overflow-wrap:anywhere">
        <?= htmlspecialchars($h22_preview['sample'], ENT_QUOTES, 'UTF-8') ?>
    </p>
    <p>Разблокировка файла стоит <strong><?= $tokens($cost) ?></strong>.<br>
        На вашем балансе <strong><?= $tokens($available) ?></strong>.</p>
    <?php if ($available >= $cost): ?>
        <p>Токенов хватает. Откройте материал и нажмите «Скачать».</p>
    <?php else: ?>
        <p>Для скачивания нужно ещё <?= $tokens($cost - $available) ?>. Посмотреть превью можно бесплатно.</p>
    <?php endif; ?>
    <div class="text-center">
        <a href="<?= htmlspecialchars($materialUrl, ENT_QUOTES, 'UTF-8') ?>" class="cta-button">Открыть мой материал</a>
    </div>
    <?php if (!empty($discount_percent) && !empty($discount_deadline)): ?>
        <p>До <?= htmlspecialchars($discount_deadline, ENT_QUOTES, 'UTF-8') ?> действует
            <a href="<?= htmlspecialchars($buy_url_with_discount, ENT_QUOTES, 'UTF-8') ?>">скидка <?= (int)$discount_percent ?>% на пакет токенов</a>.</p>
    <?php endif; ?>
    <p class="text-muted text-small">С уважением, <?= htmlspecialchars($senderName, ENT_QUOTES, 'UTF-8') ?>, ФГОС-практикум.</p>
</div>
<?php
$content = ob_get_clean();
include __DIR__ . '/_base_layout.php';
