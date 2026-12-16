<?php
$email_subject = 'Свидетельство для вашего портфолио';
$title = trim($publication_title);
$intro = "Если вы собираете портфолио, к работе «{$title}» можно приложить свидетельство о публикации.";
$details = 'В нём будут указаны имя автора, название работы, дата публикации и номер документа. Перед оформлением вы увидите образец.';
if (empty($subscription_only)) {
    require_once __DIR__ . '/../group-pricing.php';
    $details .= ' Стоимость свидетельства — ' . groupFormatMoney((float)$certificate_price) . ' ₽.';
}
$action = 'Посмотреть образец свидетельства';
$actionUrl = $certificate_url;
require __DIR__ . '/publication_message.php';
