<?php
/**
 * Олимпиада: 24ч после успешного теста — не заказал диплом
 * Напоминание оформить диплом
 */
$footer_reason = 'прошли олимпиаду на нашем портале';
$total = (int)($total_questions ?? 10);
if (!empty($h15_result_url)) {
    $footer_reason = 'Вы получили это письмо, потому что прошли олимпиаду на портале «ФГОС-практикум»';
    ob_start();
    ?>
    <p>Здравствуйте<?= empty($user_name) ? '' : ', ' . htmlspecialchars($user_name, ENT_QUOTES, 'UTF-8') ?>!</p>
    <p>Ваш результат на олимпиаде «<?= htmlspecialchars($olympiad_title, ENT_QUOTES, 'UTF-8') ?>» сохранён.
        Вы правильно ответили на <?= (int)$score ?> из <?= $total ?> вопросов и заняли
        <strong><?= htmlspecialchars($placement_text, ENT_QUOTES, 'UTF-8') ?></strong>.</p>
    <p>Проходить тест заново не нужно. Если хотите оформить диплом, откройте результат
        и проверьте данные участника.</p>
    <p><a href="<?= htmlspecialchars($h15_result_url, ENT_QUOTES, 'UTF-8') ?>">Открыть мой результат</a></p>
    <p>Это личная ссылка для входа. Она действует семь дней. Не пересылайте её другим людям.</p>
    <?php
    $content = ob_get_clean();
    include __DIR__ . '/_personal_layout.php';
    return;
}

$utm = 'utm_source=email&utm_campaign=olympiad-quiz-24h';
ob_start();
?>
<div class="email-header">
    <div class="email-header-content">
        <div class="logo" style="text-align: center;">
            <img src="<?php echo SITE_URL; ?>/assets/images/logo-white.png" alt="ФГОС-Практикум" style="height: 40px;">
        </div>
        <h1>Ваш результат ждёт оформления</h1>
        <p>Не забудьте забрать диплом</p>
    </div>
</div>

<div class="email-content">
    <p class="greeting">Здравствуйте, <?php echo htmlspecialchars($user_name); ?>!</p>

    <p>Вчера вы блестяще прошли олимпиаду <strong>"<?php echo htmlspecialchars($olympiad_title); ?>"</strong> и заняли <strong><?php echo htmlspecialchars($placement_text); ?></strong> с результатом <strong><?php echo intval($score); ?> из <?= $total ?></strong>.</p>

    <p>Но вы ещё не оформили диплом. Не упустите возможность подтвердить свой результат официальным документом!</p>

    <div class="competition-card">
        <span class="badge badge-orange">Диплом не оформлен</span>
        <h3><?php echo htmlspecialchars($olympiad_title); ?></h3>
        <div class="competition-details">
            <p><strong>Результат:</strong> <?php echo intval($score); ?> из <?= $total ?>, <?php echo htmlspecialchars($placement_text); ?></p>
        </div>
        <div class="price-tag"><?php echo number_format($olympiad_price, 0, ',', ' '); ?> &#8381;</div>
    </div>

    <div class="text-center">
        <?php
        $target = !empty($diploma_url) ? $diploma_url : $olympiad_url;
        $oly_link = $target . (strpos($target, '?') !== false ? '&' : '?') . $utm;
        ?>
        <a href="<?php echo htmlspecialchars($oly_link); ?>" class="cta-button">
            Оформить диплом за <?php echo intval($olympiad_price); ?> &#8381;
        </a>
    </div>

    <div class="promo-banner" style="margin-top: 30px;">
        <h2>Акция 2+1</h2>
        <p>При оплате 2 дипломов — третий в подарок!</p>
        <a href="<?php echo htmlspecialchars($site_url . '/olimpiady/?' . $utm); ?>" style="color: white; text-decoration: underline; display: inline-block; margin-top: 10px;">Пройти ещё олимпиады</a>
    </div>
</div>
<?php
$content = ob_get_clean();
include __DIR__ . '/_base_layout.php';
