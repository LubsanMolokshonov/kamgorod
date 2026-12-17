<?php
require_once __DIR__ . '/../../classes/PaymentRecoveryH10.php';
require_once __DIR__ . '/../group-pricing.php';
$url = $recovery_url . '?utm_source=email&utm_medium=transactional&utm_campaign=payment_recovery';
$sender_signature = 'Поддержка «ФГОС-практикум»';
$footer_reason = 'Вы получили письмо, потому что оформляли заказ на портале «ФГОС-практикум»';
ob_start();
?>
<p>Здравствуйте!</p>
<p><strong>Оплату не удалось завершить.</strong> Проверьте статус заказа и продолжите с сохранёнными данными.</p>
<p>Заказ № <?= htmlspecialchars($order_number, ENT_QUOTES, 'UTF-8') ?> на сумму <?= groupFormatMoney((float)$final_amount) ?> ₽</p>
<ul>
    <?php foreach (PaymentRecoveryH10::descriptions($items) as $description): ?>
        <li><?= htmlspecialchars($description, ENT_QUOTES, 'UTF-8') ?></li>
    <?php endforeach; ?>
</ul>
<p>Если банк уже списал деньги или платёж ещё обрабатывается, не платите повторно. Ответьте на это письмо и укажите номер заказа. Мы проверим оплату.</p>
<p><a href="<?= htmlspecialchars($url, ENT_QUOTES, 'UTF-8') ?>" style="display:inline-block;padding:12px 22px;background:#233eaf;color:#fff;border-radius:10px;font-weight:600;text-decoration:none">Проверить заказ</a></p>
<p>Ссылка действует до 72 часов. При переходе вы увидите статус заказа. Деньги при этом не спишутся. Перед оплатой сверьте состав и итоговую сумму в корзине.</p>
<?php
$content = ob_get_clean();
include __DIR__ . '/_personal_layout.php';
