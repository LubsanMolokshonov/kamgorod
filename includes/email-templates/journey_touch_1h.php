<?php
/**
 * Touch 1: 1 час после регистрации — личный тон, _personal_layout (anti-«Промоакции»).
 */
$utm = 'utm_source=email&utm_medium=chain&utm_campaign=competition-touch-1h';
$footer_reason = $footer_reason ?? 'оставили заявку на участие в конкурсе на fgos.pro';
$sender_signature = $sender_signature ?? 'Анна, ФГОС-Практикум';

ob_start();
if (!empty($registrationHelp)):
    $escape = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
?>
<p>Здравствуйте, <?= $escape($user_name) ?>.</p>

<p>Мы сохранили вашу заявку на конкурс «<?= $escape($competition_title) ?>».</p>
<p>Работа — <?= $registrationHelp['work'] !== '' ? '«' . $escape($registrationHelp['work']) . '»' : 'название пока не указано' ?>.<br>
Номинация — «<?= $escape($registrationHelp['nomination']) ?>».</p>

<?php if ($registrationHelp['in_order']): ?>
<p>Заявка уже в заказе. Сумма всего заказа — <?= $escape($registrationHelp['amount']) ?> ₽. В корзине можно проверить оплату. Если нужно исправить данные, ответьте на это письмо.</p>
<?php else: ?>
<p>Если оформить только эту заявку, к оплате сейчас <?= $escape($registrationHelp['amount']) ?> ₽. Итог за все позиции вы увидите в корзине.</p>
<p>До оплаты можно исправить название работы, номинацию и данные участника. Если всё верно, просто продолжите оформление.</p>
<?php endif; ?>

<?php // htmlToPlainText удаляет href. Оставляем тот же адрес и в текстовой части. ?>
<p><a href="<?= $escape($registrationHelp['url']) ?>"><?= $registrationHelp['in_order'] ? 'Проверить заявку и заказ' : 'Проверить заявку и продолжить' ?></a><span hidden style="display:none"> <?= $escape($registrationHelp['url']) ?></span></p>
<?php if (!$registrationHelp['in_order']): ?>
<p>Если нужна помощь, ответьте на это письмо.</p>
<?php endif; ?>
<?php
else:
    $pay_link = $payment_url . (strpos($payment_url, '?') !== false ? '&' : '?') . $utm;
?>
<p>Здравствуйте, <?php echo htmlspecialchars($user_name); ?>.</p>

<p>Вы оставили заявку на конкурс «<?php echo htmlspecialchars($competition_title); ?>»<?php if (!empty($nomination)): ?> (номинация «<?php echo htmlspecialchars($nomination); ?>»)<?php endif; ?>, но не завершили оформление. Заявка сохранена — её можно дооформить в любой момент.</p>

<p><a href="<?php echo htmlspecialchars($pay_link); ?>">Дооформить заявку на конкурс</a><?php if (empty($hideUnverifiedPrice)): ?> — <?php echo number_format($competition_price, 0, ',', ' '); ?> ₽<?php endif; ?>.</p>

<p>Диплом приходит в личный кабинет сразу после оплаты. Если возник вопрос — просто ответьте на это письмо.</p>
<?php
    $course_block_style = 'personal';
    include __DIR__ . '/partials/_course_recommendation.php';
endif;
$content = ob_get_clean();
include __DIR__ . '/_personal_layout.php';
