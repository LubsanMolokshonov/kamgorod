<?php
/** H02. Продолжение оформления конкретной заявки КПК. */
$name = trim((string)$user_name);
$total = number_format($amount_kopecks / 100, $amount_kopecks % 100 === 0 ? 0 : 2, ',', ' ');
ob_start();
?>
<div class="email-header">
    <div class="email-header-content">
        <div class="logo" style="text-align: center;">
            <img src="<?= htmlspecialchars($site_url, ENT_QUOTES, 'UTF-8') ?>/assets/images/logo-white.png" alt="ФГОС-практикум" style="height: 40px;">
        </div>
        <h1>Ваша заявка сохранена</h1>
    </div>
</div>
<div class="email-content">
    <p class="greeting">Здравствуйте<?= $name === '' ? '' : ', ' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>!</p>

    <div class="competition-card">
        <span class="badge"><?= htmlspecialchars($program_label, ENT_QUOTES, 'UTF-8') ?> · <?= (int)$course_hours ?> ч.</span>
        <h3><?= htmlspecialchars($course_title, ENT_QUOTES, 'UTF-8') ?></h3>
        <div class="competition-details">
            <p>Заочное обучение с применением дистанционных технологий</p>
            <p><?= htmlspecialchars($document_label, ENT_QUOTES, 'UTF-8') ?></p>
        </div>
    </div>

    <p>Кнопка откроет вашу заявку на этот курс. Для входа используйте адрес, на который пришло письмо.</p>
    <div class="text-center">
        <a href="<?= htmlspecialchars($payment_url, ENT_QUOTES, 'UTF-8') ?>" class="cta-button" style="background-color: #1e3aa8; color: #ffffff;">
            Продолжить оформление за <?= $total ?> ₽
        </a>
    </div>
    <p class="text-muted text-small">Полная сумма рассчитана на момент отправки письма. Если срок скидки истечёт, цена может измениться. Проверьте сумму перед оплатой.</p>
    <p>Уже оплатили курс? Повторно платить не нужно. По любым вопросам ответьте на это письмо.</p>
</div>
<?php
$content = ob_get_clean();
include __DIR__ . '/_base_layout.php';
