<?php
$email_subject = 'Как оформить свидетельство о публикации';
$title = trim($publication_title);
$intro = "Для работы «{$title}» можно оформить именное свидетельство в PDF.";
$details = 'Проверьте, как написаны ваши фамилия, имя и организация в образце. После оформления PDF можно скачать в личном кабинете.';
if (empty($subscription_only)) {
    require_once __DIR__ . '/../group-pricing.php';
    $details .= ' Стоимость свидетельства — ' . groupFormatMoney((float)$certificate_price) . ' ₽.';
}
$action = 'Проверить данные и выбрать образец';
$actionUrl = $certificate_url;
require __DIR__ . '/publication_message.php';
