<?php
/** H19, вариант B второго напоминания. Адрес поддержки совпадает с Reply-To. */
$utm = 'utm_source=email&utm_medium=transactional&utm_campaign=payment_recovery_2';
$url = $recovery_url . (str_contains($recovery_url, '?') ? '&' : '?') . $utm;
$amount = number_format($final_amount, (int)round($final_amount * 100) % 100 ? 2 : 0, ',', ' ');
$sender_signature = 'Анна, ФГОС-практикум';
$footer_reason = 'Вы получили это письмо, потому что оформили заказ на fgos.pro';

ob_start();
?>
<p>Здравствуйте!</p>

<p>Мы пока не получили подтверждение оплаты заказа № <?= htmlspecialchars($order_number, ENT_QUOTES, 'UTF-8') ?> на сумму <?= $amount ?> ₽. <strong>Если деньги уже списались, не платите повторно.</strong></p>

<p>Нужна помощь? Ответьте на это письмо или напишите на <a href="mailto:info@fgos.pro">info@fgos.pro</a>. Укажите номер заказа и расскажите, что произошло. Мы проверим оплату и подскажем, как получить документы. Данные карты и коды из СМС присылать не нужно.</p>

<p>Если списания не было, можно <a href="<?= htmlspecialchars($url, ENT_QUOTES, 'UTF-8') ?>">вернуться в корзину</a>. Проверьте состав заказа и итоговую сумму перед оплатой.</p>

<p>Если вы передумали, ничего делать не нужно. Это последнее напоминание по этому заказу.</p>
<?php
$content = ob_get_clean();
include __DIR__ . '/_personal_layout.php';
