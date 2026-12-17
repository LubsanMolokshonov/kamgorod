<?php
/**
 * Третий день. Одного discount_rate недостаточно для обещания скидки.
 */
$utm = 'utm_source=email&utm_medium=chain&utm_campaign=competition-touch-3d';
$footer_reason = $footer_reason ?? 'оставили заявку на участие в конкурсе на fgos.pro';
$sender_signature = $sender_signature ?? 'Анна, ФГОС-Практикум';

$pay_link = $payment_url . (strpos($payment_url, '?') !== false ? '&' : '?') . $utm;
$discountPercent = !empty($discount_rate) ? (int)round($discount_rate * 100) : 0;
$discountDays = !empty($discount_hours) ? (int)round($discount_hours / 24) : 0;

ob_start();
?>
<p>Здравствуйте, <?php echo htmlspecialchars($user_name); ?>.</p>

<p>Несколько дней назад вы оставили заявку на конкурс «<?php echo htmlspecialchars($competition_title); ?>», но не завершили оформление. Заявка ещё активна.</p>

<?php if (empty($h23Variant)): ?>
<?php if ($discountPercent > 0): ?>
<p>Чтобы было проще решиться, я закрепила за вами персональную скидку <strong><?php echo $discountPercent; ?>%</strong><?php if ($discountDays > 0): ?> на ближайшие <?php echo $discountDays; ?> дня<?php endif; ?> — она применится в корзине автоматически.</p>
<?php endif; ?>

<p><a href="<?php echo htmlspecialchars($pay_link); ?>">Дооформить заявку на конкурс</a><?php if ($discountPercent > 0): ?> со скидкой<?php endif; ?>.</p>

<p>Диплом приходит в личный кабинет сразу после оплаты. Если вопрос отпал — ничего делать не нужно, либо просто ответьте на это письмо.</p>
<?php else: ?>
<?php if (!empty($singleWorkOffer)): ?>
<p>За одну работу<?php if ($singleWorkOffer['percent']): ?> со скидкой <?= (int)$singleWorkOffer['percent'] ?>%<?php endif; ?> — <strong><?= htmlspecialchars($singleWorkOffer['amount'], ENT_QUOTES, 'UTF-8') ?> ₽</strong>.
<?php if ($singleWorkOffer['percent']): ?>
Скидка применится в корзине автоматически и действует до <?= htmlspecialchars($singleWorkOffer['until'], ENT_QUOTES, 'UTF-8') ?> (мск).
<?php endif; ?>
</p>
<?php endif; ?>

<p><a href="<?= htmlspecialchars($pay_link, ENT_QUOTES, 'UTF-8') ?>">Дооформить заявку на конкурс</a>. Перед оплатой проверьте состав корзины и итоговую сумму.</p>

<p>Если в корзине нет вашей работы или платёж не проходит, ответьте на это письмо. Поможем разобраться. Если участие уже неактуально, ничего делать не нужно.</p>
<?php endif; ?>
<?php
$content = ob_get_clean();
include __DIR__ . '/_personal_layout.php';
