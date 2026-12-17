<?php
/** H01. Данные заявки и условия оплаты уже подготовлены в EmailGrowthH01. */
$escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
$name = trim((string)($user_name ?? ''));
ob_start();
?>
<div class="email-header" style="background-color: #182f8a;">
    <div class="email-header-content">
        <div class="logo">
            <img src="<?= $escape($site_url) ?>/assets/images/logo-white.png" alt="ФГОС-практикум" style="height: 40px;">
        </div>
        <h1>План обучения</h1>
        <p>Заявка от <?= $escape($application_date) ?> принята</p>
    </div>
</div>
<div class="email-content">
    <p class="greeting" style="overflow-wrap: anywhere;">Здравствуйте<?= $name !== '' ? ', ' . $escape($name) : '' ?>!</p>
    <div class="competition-card">
        <span class="badge"><?= $escape($program_label) ?></span>
        <h3 style="overflow-wrap: anywhere;"><?= $escape($course_title) ?></h3>
        <div class="competition-details">
            <p><b><?= $escape($hours_label) ?></b> · Дистанционное обучение</p>
            <?php if ($study_months !== null): ?>
                <p>Если заниматься по <?= $escape($monthly_hours) ?> в месяц, понадобится примерно <?= $escape($study_months) ?></p>
            <?php endif; ?>
            <p><?= $escape($document_label) ?> вы получите после успешного завершения программы.</p>
        </div>
        <div class="price-tag">
            <small style="display: block; line-height: 1.35; letter-spacing: normal;">Полная стоимость до дополнительных скидок</small>
            <?= $escape($full_price) ?>
        </div>
    </div>

    <p><strong>График занятий</strong><br>
        Чтобы уточнить у менеджера даты начала и окончания обучения, <strong>ответьте на это письмо</strong>.
        Напишите, когда вам удобно начать и сколько часов в неделю вы можете заниматься.</p>

    <p><strong>Как оплатить обучение</strong></p>
    <ul style="padding-left: 20px; margin-bottom: 0;">
        <li>В личном кабинете можно оплатить курс целиком картой или через СБП.</li>
        <?php if ($installment_months !== null): ?>
            <li>Если рядом с программой есть кнопка «Оформить рассрочку», можно подать заявку на <?= (int)$installment_months ?> мес.
                Решение принимает банк. График платежей уточните у менеджера.</li>
        <?php endif; ?>
        <li>Если платит организация, запросите счёт у менеджера в ответе на это письмо.</li>
    </ul>
    <div class="text-center">
        <a href="<?= $escape($payment_url) ?>" class="cta-button" style="background-color: #1e3aa8; color: #ffffff;">Выбрать способ оплаты</a>
        <p class="text-muted text-small" style="margin-top: 0;">На вкладке «Курсы» проверьте итоговую сумму с учётом действующих скидок.</p>
    </div>
</div>
<?php
$content = ob_get_clean();
include __DIR__ . '/_base_layout.php';
